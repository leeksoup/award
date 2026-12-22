<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Kernel;

use Drupal\commerce_lms_entitlements\EntitlementMembershipManager;
use Drupal\commerce_lms_entitlements\VipBookingCleanup;
use Drupal\commerce_lms_entitlements\VipGroupAccessChecker;
use Drupal\commerce_lms_entitlements\VipRegistrantPolicy;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;

/** Tests booking cleanup against real entitlement/membership/booking ledgers. */
final class VipBookingCleanupTest extends KernelTestBase {

  protected static $modules = ['system'];
  protected $strictConfigSchema = FALSE;
  private const NOW = 1_700_000_000;
  private VipBookingCleanup $cleanup;
  private EntitlementMembershipManager $memberships;
  private UserInterface $account;
  private array $members = [];
  private int $deleted = 0;
  private int $resets = 0;
  private bool $locked = FALSE;
  private bool $grantDuringLock = FALSE;
  private bool $failDelete = FALSE;
  private bool $accessLocked = FALSE;
  private int $accessAcquires = 0;
  private VipRegistrantPolicy $policy;

  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/commerce_lms_entitlements.install';
    $db = $this->container->get('database');
    $schema = commerce_lms_entitlements_schema();
    foreach (['commerce_lms_entitlement', 'commerce_lms_entitlement_membership', 'commerce_lms_vip_booking'] as $table) {
      $db->schema()->createTable($table, $schema[$table]);
    }
    $factory = $this->container->get('config.factory');
    $factory->getEditable('commerce_lms_entitlements.vip')->setData(['hub_course_id' => 10, 'hub_class_id' => 42])->save();
    $this->account = $this->createMock(UserInterface::class);
    $this->account->method('id')->willReturn(9);
    $groups = [];
    foreach ([10, 42, 99] as $id) {
      $group = $this->createMock(GroupInterface::class);
      $group->method('getMember')->willReturnCallback(fn () => !empty($this->members[$id]) ? (object) [] : FALSE);
      $group->method('addMember')->willReturnCallback(function () use ($id): void { $this->members[$id] = TRUE; });
      $group->method('removeMember')->willReturnCallback(function () use ($id): void { $this->members[$id] = FALSE; });
      $groups[$id] = $group;
    }
    $group_storage = $this->createMock(EntityStorageInterface::class);
    $group_storage->method('load')->willReturnCallback(static fn ($id) => $groups[$id] ?? NULL);
    $group_storage->method('resetCache')->willReturnCallback(function (): void { $this->resets++; });
    $users = $this->createMock(EntityStorageInterface::class);
    $users->method('load')->willReturn($this->account);
    $registrant = $this->createMock(EntityInterface::class);
    $registrant->method('getEntityTypeId')->willReturn('registrant');
    $registrant->method('delete')->willReturnCallback(function () use ($registrant): void {
      $this->policy->assertMutationAllowed($registrant);
      if ($this->failDelete) { throw new \RuntimeException('Test deletion failure.'); }
      $this->deleted++;
    });
    $registrants = $this->createMock(EntityStorageInterface::class);
    $registrants->method('load')->willReturn($registrant);
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->willReturnMap([['group', $group_storage], ['user', $users], ['registrant', $registrants]]);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(self::NOW);
    $time->method('getCurrentTime')->willReturn(self::NOW);
    $this->memberships = new EntitlementMembershipManager($db, $etm, $time);
    $this->policy = new VipRegistrantPolicy($etm, $factory, $this->createMock(AccountProxyInterface::class));
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback(function (string $key): bool {
      if ($key === 'commerce_lms_vip_access:9') {
        $this->accessAcquires++;
        return !$this->accessLocked;
      }
      self::assertSame('commerce_lms_vip_booking:9:2023-12', $key);
      if ($this->grantDuringLock) { $this->members[42] = TRUE; }
      return !$this->locked;
    });
    $this->cleanup = new VipBookingCleanup($db, $etm, $this->memberships, new VipGroupAccessChecker($etm, $factory), $this->policy, $time, $lock);
    $db->insert('commerce_lms_vip_booking')->fields([
      'uid' => 9, 'month_key' => '2023-12', 'registrant_id' => 5,
      'eventinstance_id' => 7, 'created' => self::NOW, 'changed' => self::NOW,
    ])->execute();
  }

  /** @dataProvider overlapProvider */
  public function testOtherPurchasePreservesBooking(string $first_type, string $second_type): void {
    $first = $this->purchase($first_type);
    $second = $this->purchase($second_type);
    $this->refund($first);
    $this->cleanup->cleanup(9);
    self::assertTrue($this->members[42]);
    self::assertSame(1, $this->bookings());
    self::assertSame(0, $this->deleted);
    $this->refund($second);
    $this->cleanup->cleanup(9);
    $this->cleanup->cleanup(9);
    self::assertFalse($this->members[42]);
    self::assertSame(0, $this->bookings());
    self::assertSame(1, $this->deleted);
    self::assertGreaterThan(0, $this->resets);
  }

  public static function overlapProvider(): array {
    return [['recurring', 'lifetime'], ['lifetime', 'recurring'], ['lifetime', 'lifetime']];
  }

  /** @dataProvider staleProvider */
  public function testStaleLedgerCannotPreserveBooking(string $status, ?int $deadline, ?int $guarantee): void {
    $this->purchase('lifetime', ['status' => $status, 'access_through' => $deadline, 'guarantee_requested' => $guarantee]);
    $this->cleanup->cleanup(9);
    self::assertFalse($this->members[42]);
    self::assertSame(0, $this->bookings());
  }

  public static function staleProvider(): array {
    return [
      ['guarantee_refunded', NULL, self::NOW], ['guarantee_refund_pending', NULL, self::NOW],
      ['expired', NULL, NULL], ['cancelled', self::NOW - 1, NULL],
      ['pending', NULL, NULL], ['active', NULL, self::NOW],
    ];
  }

  public function testPaidThroughCancellationKeepsBooking(): void {
    $this->purchase('recurring', ['status' => 'cancelled', 'access_through' => self::NOW + 86400]);
    $this->cleanup->cleanup(9);
    self::assertSame(1, $this->bookings());
  }

  public function testPaidThroughQuarantineKeepsBooking(): void {
    $this->purchase('recurring', ['status' => 'plan_mismatch', 'access_through' => self::NOW + 86400]);
    $this->cleanup->cleanup(9);
    self::assertSame(1, $this->bookings());
  }

  public function testEntitlementRevocationUsesTheSharedCleanup(): void {
    $purchase = $this->purchase('lifetime');
    $manager = (new \ReflectionClass(\Drupal\commerce_lms_entitlements\EntitlementManager::class))->newInstanceWithoutConstructor();
    foreach (['membershipManager' => $this->memberships, 'bookingCleanup' => $this->cleanup] as $property => $value) {
      (new \ReflectionProperty($manager, $property))->setValue($manager, $value);
    }
    (new \ReflectionMethod($manager, 'revokeBenefit'))->invoke($manager, $purchase);
    self::assertSame(0, $this->bookings());
    self::assertSame(1, $this->deleted);
  }

  /** @dataProvider manualProvider */
  public function testManualMembershipKeepsBooking(int $group_id): void {
    $this->members[$group_id] = TRUE;
    $purchase = $this->purchase('lifetime');
    $this->refund($purchase);
    $this->cleanup->cleanup(9);
    self::assertSame(1, $this->bookings());
  }

  public static function manualProvider(): array { return [[10], [42]]; }

  public function testUnrelatedCourseDoesNotKeepBooking(): void {
    $this->members[99] = TRUE;
    $this->cleanup->cleanup(9);
    self::assertSame(0, $this->bookings());
    self::assertTrue($this->members[99]);
  }

  public function testRemovingHubMappingCleansBookingAndKeepsOtherCourse(): void {
    $purchase = $this->purchase('lifetime');
    $this->memberships->reconcileTargets($purchase, $this->account, ['base' => [['class_id' => 99]], 'vip' => []]);
    $this->cleanup->cleanup(9);
    self::assertSame(0, $this->bookings());
    self::assertFalse($this->members[42]);
    self::assertTrue($this->members[99]);
  }

  public function testRemovingLastVipTierCleansBooking(): void {
    $purchase = $this->purchase('recurring');
    $this->memberships->revokeBenefit($purchase, 'vip');
    $this->cleanup->cleanup(9);
    self::assertSame(0, $this->bookings());
  }

  public function testNewGrantBeforeLockCheckKeepsBooking(): void {
    $this->grantDuringLock = TRUE;
    $this->cleanup->cleanup(9);
    self::assertSame(1, $this->bookings());
    self::assertSame(0, $this->deleted);
  }

  public function testLockContentionLeavesBookingForRetry(): void {
    $this->locked = TRUE;
    try {
      $this->cleanup->cleanup(9);
      self::fail('A busy booking must block cleanup.');
    }
    catch (\RuntimeException $e) {
      self::assertStringContainsString('retried', $e->getMessage());
    }
    self::assertSame(1, $this->bookings());
    $this->locked = FALSE;
    $this->cleanup->cleanup(9);
    self::assertSame(0, $this->bookings());
  }

  public function testAccessLockContentionDoesNotRunMembershipChanges(): void {
    $this->accessLocked = TRUE;
    $ran = FALSE;
    try {
      $this->cleanup->withAccessLock(9, function () use (&$ran): void { $ran = TRUE; });
      self::fail('The access change must wait for the existing operation.');
    }
    catch (\RuntimeException $e) {
      self::assertStringContainsString('retry', $e->getMessage());
    }
    self::assertFalse($ran);
    self::assertSame(1, $this->bookings());
  }

  public function testNestedAccessOperationsUseOneLock(): void {
    $this->members[42] = TRUE;
    $this->cleanup->withAccessLock(9, fn () => $this->cleanup->cleanup(9));
    self::assertSame(1, $this->accessAcquires);
    self::assertSame(1, $this->bookings());
  }

  public function testFailedDeletionLeavesBookingForRetry(): void {
    $this->failDelete = TRUE;
    try {
      $this->cleanup->cleanup(9);
      self::fail('The failed deletion must be retried.');
    }
    catch (\RuntimeException $e) {
      self::assertSame('Test deletion failure.', $e->getMessage());
    }
    self::assertSame(1, $this->bookings());
    $this->failDelete = FALSE;
    $this->cleanup->cleanup(9);
    self::assertSame(0, $this->bookings());
  }

  private function purchase(string $type, array $overrides = []): array {
    $db = $this->container->get('database');
    $row = $overrides + ['offer_id' => $type, 'purchase_type' => $type, 'purchaser_uid' => 1,
      'learner_uid' => 9, 'status' => 'active', 'vip_active' => $type === 'recurring' ? 1 : 0,
      'created' => self::NOW, 'changed' => self::NOW];
    $row['eid'] = (int) $db->insert('commerce_lms_entitlement')->fields($row)->execute();
    $this->memberships->grantTargets($row, $this->account, [['class_id' => 42]], $type === 'recurring' ? 'vip' : 'base');
    return $row;
  }

  private function refund(array $purchase): void {
    $this->container->get('database')->update('commerce_lms_entitlement')
      ->fields(['status' => 'guarantee_refunded', 'guarantee_requested' => self::NOW])
      ->condition('eid', $purchase['eid'])->execute();
    $this->memberships->revokeBenefit($purchase);
  }

  private function bookings(): int {
    return (int) $this->container->get('database')->select('commerce_lms_vip_booking')->countQuery()->execute()->fetchField();
  }

}
