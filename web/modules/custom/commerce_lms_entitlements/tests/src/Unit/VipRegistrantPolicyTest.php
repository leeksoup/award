<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Unit;

use Drupal\commerce_lms_entitlements\VipRegistrantPolicy;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountProxyInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Tests entity-level enforcement for native and programmatic VIP mutations.
 *
 * @group commerce_lms_entitlements
 */
final class VipRegistrantPolicyTest extends TestCase {

  private VipRegistrantPolicy $policy;
  private AccountProxyInterface $account;
  private bool $staff = FALSE;
  private array $originals = [];
  private ?ContainerInterface $previousContainer;

  protected function setUp(): void {
    parent::setUp();
    $this->previousContainer = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $config = new ImmutableConfig('commerce_lms_entitlements.vip', new MemoryStorage(), new EventDispatcher(), $this->createMock(TypedConfigManagerInterface::class));
    $config->initWithData(['event_series_ids' => [7]]);
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->with('commerce_lms_entitlements.vip')->willReturn($config);
    $registrants = $this->createMock(EntityStorageInterface::class);
    $registrants->method('loadUnchanged')->willReturnCallback(fn ($id) => $this->originals[$id] ?? NULL);
    $instances = [11 => $this->instance(7), 12 => $this->instance(8)];
    $instance_storage = $this->createMock(EntityStorageInterface::class);
    $instance_storage->method('load')->willReturnCallback(fn ($id) => $instances[$id] ?? NULL);
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $entities->method('getStorage')->willReturnMap([
      ['registrant', $registrants], ['eventinstance', $instance_storage],
    ]);
    $this->account = $this->createMock(AccountProxyInterface::class);
    // Even general registrant administration does not confer VIP authority.
    $this->account->method('hasPermission')->willReturnCallback(fn ($permission) => $permission === 'administer vip sessions' ? $this->staff : TRUE);
    $this->policy = new VipRegistrantPolicy($entities, $factory, $this->account);
    $container = new ContainerBuilder();
    $container->set('commerce_lms_entitlements.vip_registrant_policy', $this->policy);
    \Drupal::setContainer($container);
    require_once dirname(__DIR__, 3) . '/commerce_lms_entitlements.module';
  }

  protected function tearDown(): void {
    if ($this->previousContainer !== NULL) {
      \Drupal::setContainer($this->previousContainer);
    }
    else {
      \Drupal::unsetContainer();
    }
    parent::tearDown();
  }

  /**
   * Both write hooks reject protected entities independently of access calls.
   *
   * @dataProvider protectedMutationProvider
   */
  public function testUnmanagedMutationsAreRejected(string $hook, int $series, int $instance, ?int $original_instance): void {
    $entity = $this->registrant($series, $instance, $original_instance === NULL);
    if ($original_instance !== NULL) {
      $this->originals[1] = $this->registrant(0, $original_instance, FALSE);
    }
    $this->expectException(AccessDeniedHttpException::class);
    $hook($entity);
  }

  public static function protectedMutationProvider(): array {
    return [
      'native create' => ['commerce_lms_entitlements_entity_presave', 0, 11, NULL],
      'series registration' => ['commerce_lms_entitlements_entity_presave', 7, 0, NULL],
      'conflicting series and instance' => ['commerce_lms_entitlements_entity_presave', 8, 11, NULL],
      'update protected fields' => ['commerce_lms_entitlements_entity_presave', 0, 11, 11],
      'move into VIP' => ['commerce_lms_entitlements_entity_presave', 0, 11, 12],
      'move out of VIP' => ['commerce_lms_entitlements_entity_presave', 0, 12, 11],
      'clear event reference' => ['commerce_lms_entitlements_entity_presave', 0, 0, 11],
      'delete' => ['commerce_lms_entitlements_entity_predelete', 0, 11, 11],
      'delete after changing reference' => ['commerce_lms_entitlements_entity_predelete', 0, 12, 11],
    ];
  }

  /**
   * Native update/delete access is denied even with generic permissions.
   */
  public function testAccessCannotBypassVipPermission(): void {
    $entity = $this->registrant(0, 11);
    foreach (['update', 'delete', 'anon-update', 'anon-delete'] as $operation) {
      $access = commerce_lms_entitlements_entity_access($entity, $operation, $this->account);
      self::assertTrue($access->isForbidden());
      self::assertSame(0, $access->getCacheMaxAge());
    }
    self::assertTrue($this->policy->access($entity, 'view', $this->account)->isNeutral());
    self::assertTrue($this->policy->access($this->registrant(8, 12), 'update', $this->account)->isNeutral());
  }

  /**
   * Staff retain existing contrib checks, and ordinary series are unaffected.
   */
  public function testStaffAndUnprotectedEventsRemainAvailable(): void {
    commerce_lms_entitlements_entity_presave($this->registrant(8, 12));
    commerce_lms_entitlements_entity_predelete($this->registrant(8, 12));
    $this->staff = TRUE;
    $entity = $this->registrant(7, 11);
    commerce_lms_entitlements_entity_presave($entity);
    commerce_lms_entitlements_entity_predelete($entity);
    self::assertTrue($this->policy->access($entity, 'delete', $this->account)->isNeutral());
  }

  /**
   * Authorized save and delete still pass through the actual module hooks.
   */
  public function testManagedOperationsPassHooks(): void {
    $entity = $this->registrant(7, 11);
    $entity->expects(self::once())->method('save')->willReturnCallback(function () use ($entity) {
      commerce_lms_entitlements_entity_presave($entity);
      return 1;
    });
    $entity->expects(self::once())->method('delete')->willReturnCallback(function () use ($entity) {
      commerce_lms_entitlements_entity_predelete($entity);
    });
    $this->policy->saveManaged($entity);
    $this->policy->deleteManaged($entity);
    $this->expectException(AccessDeniedHttpException::class);
    $this->policy->assertMutationAllowed($entity);
  }

  /**
   * A managed operation cannot authorize writes to a different entity object.
   */
  public function testManagedPermissionIsLimitedToExactEntity(): void {
    $entity = $this->registrant(7, 11);
    $other = $this->registrant(7, 11);
    $entity->method('save')->willReturnCallback(function () use ($other) {
      commerce_lms_entitlements_entity_presave($other);
      return 1;
    });
    $this->expectException(AccessDeniedHttpException::class);
    $this->policy->saveManaged($entity);
  }

  /**
   * Failed writes cannot leave a reusable bypass in the shared service.
   */
  public function testManagedPermissionIsClearedAfterFailure(): void {
    $entity = $this->registrant(7, 11);
    $entity->method('save')->willThrowException(new \RuntimeException('Simulated storage failure.'));
    try {
      $this->policy->saveManaged($entity);
      self::fail('Expected the simulated storage failure.');
    }
    catch (\RuntimeException $exception) {
      self::assertSame('Simulated storage failure.', $exception->getMessage());
    }
    $this->expectException(AccessDeniedHttpException::class);
    commerce_lms_entitlements_entity_presave($entity);
  }

  private function registrant(int $series, int $instance, bool $new = TRUE): FieldableEntityInterface {
    $entity = $this->createMock(FieldableEntityInterface::class);
    $entity->method('getEntityTypeId')->willReturn('registrant');
    $entity->method('id')->willReturn($new ? NULL : 1);
    $entity->method('isNew')->willReturn($new);
    $entity->method('hasField')->willReturn(TRUE);
    $entity->method('get')->willReturnMap([
      ['eventseries_id', $this->reference($series)],
      ['eventinstance_id', $this->reference($instance)],
    ]);
    return $entity;
  }

  private function instance(int $series): FieldableEntityInterface {
    $entity = $this->createMock(FieldableEntityInterface::class);
    $entity->method('get')->with('eventseries_id')->willReturn($this->reference($series));
    return $entity;
  }

  private function reference(int $id): FieldItemListInterface {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('__get')->with('target_id')->willReturn($id);
    return $field;
  }

}
