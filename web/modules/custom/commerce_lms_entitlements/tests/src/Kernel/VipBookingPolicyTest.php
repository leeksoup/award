<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Kernel;

use Drupal\commerce_lms_entitlements\Mailer\EntitlementMailerInterface;
use Drupal\commerce_lms_entitlements\VipBookingManager;
use Drupal\commerce_lms_entitlements\VipGroupAccessChecker;
use Drupal\commerce_lms_entitlements\VipRegistrantPolicy;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\recurring_events\Entity\EventInstance;
use Drupal\recurring_events\Entity\EventSeries;
use Drupal\recurring_events_registration\Entity\Registrant;
use Drupal\recurring_events_registration\RegistrationCreationService;
use Drupal\user\UserInterface;

/**
 * Tests booking writes through the policy with real ledger transactions.
 *
 * @group commerce_lms_entitlements
 */
final class VipBookingPolicyTest extends KernelTestBase {

  protected static $modules = ['system'];
  protected $strictConfigSchema = FALSE;
  private Connection $database;
  private VipBookingManager $manager;
  private bool $failDelete = FALSE;
  private int $capacity = 10;
  private bool $accessBusy = FALSE;

  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/commerce_lms_entitlements.install';
    require_once dirname(__DIR__, 3) . '/commerce_lms_entitlements.module';
    $this->database = $this->container->get('database');
    $schema = commerce_lms_entitlements_schema();
    $this->database->schema()->createTable('commerce_lms_vip_booking', $schema['commerce_lms_vip_booking']);
    $this->database->schema()->createTable('vip_test_registrant', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'instance_id' => ['type' => 'int', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $factory = $this->container->get('config.factory');
    $factory->getEditable('commerce_lms_entitlements.vip')->setData([
      'event_series_ids' => [7], 'hub_class_id' => 42,
      'change_cutoff_hours' => 24,
    ])->save();
    $factory->getEditable('system.date')->set('timezone.default', 'UTC')->save();
    $account = $this->createMock(UserInterface::class);
    $account->method('id')->willReturn(9);
    $account->method('getEmail')->willReturn('learner@example.com');
    $group = $this->createMock(GroupInterface::class);
    $group->method('getMember')->willReturn((object) ['uid' => 9]);
    $series = $this->createMock(EventSeries::class);
    $series->method('bundle')->willReturn('default');
    $instances = [];
    foreach ([101, 102] as $id) {
      $instance = $this->createMock(EventInstance::class);
      $instance->method('id')->willReturn($id);
      $instance->method('getEventSeries')->willReturn($series);
      $instance->method('label')->willReturn('Test VIP session');
      $instance->method('get')->willReturnMap([
        ['date', $this->field('value', '2030-05-20T18:00:00')],
        ['eventseries_id', $this->field('target_id', 7)],
      ]);
      $instances[$id] = $instance;
    }
    $instance_storage = $this->createMock(EntityStorageInterface::class);
    $instance_storage->method('load')->willReturnCallback(fn ($id) => $instances[$id] ?? NULL);
    $registrant_storage = $this->createMock(EntityStorageInterface::class);
    $registrant_storage->method('create')->willReturnCallback(fn () => $this->registrant());
    $load = function ($id): ?Registrant {
      $row = $this->database->select('vip_test_registrant', 'r')->fields('r')->condition('id', $id)->execute()->fetchAssoc();
      return $row ? $this->registrant((int) $row['id'], (int) $row['instance_id']) : NULL;
    };
    $registrant_storage->method('load')->willReturnCallback($load);
    $registrant_storage->method('loadUnchanged')->willReturnCallback($load);
    $user_storage = $this->createMock(EntityStorageInterface::class);
    $user_storage->method('load')->with(9)->willReturn($account);
    $group_storage = $this->createMock(EntityStorageInterface::class);
    $group_storage->method('load')->with(42)->willReturn($group);
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $entities->method('getStorage')->willReturnMap([
      ['eventinstance', $instance_storage], ['registrant', $registrant_storage],
      ['user', $user_storage], ['group', $group_storage],
    ]);
    $actor = $this->createMock(AccountProxyInterface::class);
    $actor->method('hasPermission')->willReturn(FALSE);
    $policy = new VipRegistrantPolicy($entities, $factory, $actor);
    $this->container->set('commerce_lms_entitlements.vip_registrant_policy', $policy);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(strtotime('2030-05-01 UTC'));
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $registration = $this->createMock(RegistrationCreationService::class);
    $registration->method('hasWaitlist')->willReturn(FALSE);
    $registration->method('retrieveAvailability')->willReturnCallback(fn () => $this->capacity);
    $cleanup = $this->createMock(\Drupal\commerce_lms_entitlements\VipBookingCleanupInterface::class);
    $cleanup->method('withAccessLock')->willReturnCallback(function (int $uid, callable $operation): void {
      if ($this->accessBusy) { throw new \RuntimeException('VIP access is being changed. Please retry.'); }
      $operation();
    });
    $this->manager = new VipBookingManager($this->database, $entities, $factory, $time, $lock, $registration,
      $this->createMock(EntitlementMailerInterface::class), new VipGroupAccessChecker($entities, $factory), $policy, $cleanup);
  }

  public function testBookingWaitsForConcurrentAccessChange(): void {
    $this->accessBusy = TRUE;
    try {
      $this->manager->book(9, 101);
      self::fail('An access change must block new bookings.');
    }
    catch (\RuntimeException $e) {
      self::assertStringContainsString('retry', $e->getMessage());
    }
    self::assertSame(0, $this->registrantCount());
    self::assertSame([], $this->manager->bookings(9));
  }

  public function testBookedTableUsesSameUtcInstantAsSelection(): void {
    $original_timezone = date_default_timezone_get();
    date_default_timezone_set('America/Los_Angeles');
    try {
      $this->manager->book(9, 101);
      $entities = (new \ReflectionProperty(VipBookingManager::class, 'entityTypeManager'))->getValue($this->manager);
      $instance = $entities->getStorage('eventinstance')->load(101);
      $expected = $this->manager->startTimestamp($instance);
      $formatter = $this->createMock(\Drupal\Core\Datetime\DateFormatterInterface::class);
      $formatter->expects(self::once())->method('format')->with($expected, 'long')->willReturn('May 20, 2030, 11:00 AM PDT');
      $controller = new \Drupal\commerce_lms_entitlements\Controller\VipSessionController($this->manager, $entities, $formatter);
      $account = $this->createMock(AccountProxyInterface::class);
      $account->method('id')->willReturn(9);
      (new \ReflectionProperty(\Drupal\Core\Controller\ControllerBase::class, 'currentUser'))->setValue($controller, $account);
      $forms = $this->createMock(\Drupal\Core\Form\FormBuilderInterface::class);
      $forms->method('getForm')->willReturn([]);
      (new \ReflectionProperty(\Drupal\Core\Controller\ControllerBase::class, 'formBuilder'))->setValue($controller, $forms);
      $page = $controller->page();
      self::assertSame('May 20, 2030, 11:00 AM PDT', $page['bookings']['#rows'][0][2]);
    }
    finally {
      date_default_timezone_set($original_timezone);
    }
  }

  /**
   * The protected service still books, switches, and cancels exactly once.
   */
  public function testBookingLifecycleUsesManagedWrites(): void {
    $this->manager->book(9, 101);
    $first = $this->manager->bookings(9)['2030-05'];
    $this->manager->book(9, 101);
    self::assertSame(1, $this->registrantCount());
    self::assertSame($first, $this->manager->bookings(9)['2030-05']);
    $this->manager->book(9, 102);
    self::assertSame(1, $this->registrantCount());
    self::assertSame(102, (int) $this->manager->bookings(9)['2030-05']['eventinstance_id']);
    $this->manager->cancel(9, '2030-05');
    self::assertSame(0, $this->registrantCount());
    self::assertSame([], $this->manager->bookings(9));
  }

  /**
   * A failed old-registration deletion rolls back a switch and new insert.
   */
  public function testFailedSwitchPreservesOriginalBooking(): void {
    $this->manager->book(9, 101);
    $first = $this->manager->bookings(9);
    $this->failDelete = TRUE;
    try {
      $this->manager->book(9, 102);
      self::fail('Expected simulated deletion failure.');
    }
    catch (\RuntimeException $exception) {
      self::assertSame('Simulated deletion failure.', $exception->getMessage());
    }
    self::assertSame($first, $this->manager->bookings(9));
    self::assertSame(1, $this->registrantCount());
    self::assertSame(101, (int) $this->database->select('vip_test_registrant', 'r')->fields('r', ['instance_id'])->execute()->fetchField());
  }

  /**
   * Failed cancellation restores the registrant as well as its quota ledger.
   */
  public function testFailedCancellationCanBeRetried(): void {
    $this->manager->book(9, 101);
    $first = $this->manager->bookings(9);
    $this->failDelete = TRUE;
    try {
      $this->manager->cancel(9, '2030-05');
      self::fail('Expected simulated deletion failure.');
    }
    catch (\RuntimeException $exception) {
      self::assertSame('Simulated deletion failure.', $exception->getMessage());
    }
    self::assertSame($first, $this->manager->bookings(9));
    self::assertSame(1, $this->registrantCount());
    $this->failDelete = FALSE;
    $this->manager->cancel(9, '2030-05');
    self::assertSame(0, $this->registrantCount());
    self::assertSame([], $this->manager->bookings(9));
  }

  /**
   * Capacity still blocks a managed booking before any entity is written.
   */
  public function testFullSessionRemainsBlocked(): void {
    $this->capacity = 0;
    try {
      $this->manager->book(9, 101);
      self::fail('Expected a capacity rejection.');
    }
    catch (\DomainException $exception) {
      self::assertStringContainsString('full', $exception->getMessage());
    }
    self::assertSame(0, $this->registrantCount());
    self::assertSame([], $this->manager->bookings(9));
  }

  /**
   * Stubs contrib entity I/O while invoking real policy hooks and database I/O.
   */
  private function registrant(?int $id = NULL, int $instance_id = 0): Registrant {
    $entity = $this->createMock(Registrant::class);
    $entity->method('getEntityTypeId')->willReturn('registrant');
    $entity->method('id')->willReturnCallback(static function () use (&$id) {
      return $id;
    });
    $entity->method('isNew')->willReturnCallback(static function () use (&$id) {
      return $id === NULL;
    });
    $entity->method('hasField')->willReturn(TRUE);
    $entity->method('setEventInstance')->willReturnCallback(static function (EventInstance $instance) use (&$instance_id, $entity) {
      $instance_id = (int) $instance->id();
      return $entity;
    });
    $entity->method('get')->willReturnCallback(function ($name) use (&$instance_id) {
      return $this->field('target_id', $name === 'eventinstance_id' ? $instance_id : 0);
    });
    $entity->method('save')->willReturnCallback(function () use ($entity, &$id, &$instance_id) {
      commerce_lms_entitlements_entity_presave($entity);
      $id = (int) $this->database->insert('vip_test_registrant')->fields(['instance_id' => $instance_id])->execute();
      return 1;
    });
    $entity->method('delete')->willReturnCallback(function () use ($entity, &$id) {
      commerce_lms_entitlements_entity_predelete($entity);
      $this->database->delete('vip_test_registrant')->condition('id', $id)->execute();
      if ($this->failDelete) {
        throw new \RuntimeException('Simulated deletion failure.');
      }
    });
    return $entity;
  }

  private function registrantCount(): int {
    return (int) $this->database->select('vip_test_registrant', 'r')->countQuery()->execute()->fetchField();
  }

  private function field(string $property, mixed $value): FieldItemListInterface {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('__get')->with($property)->willReturn($value);
    $field->method('__isset')->with($property)->willReturn(TRUE);
    return $field;
  }

}
