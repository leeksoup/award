<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Kernel;

use Drupal\commerce_lms_entitlements\Controller\EntitlementController;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests cacheability of personalized entitlement output.
 */
#[Group('commerce_lms_entitlements')]
final class EntitlementControllerCacheTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * The controller under test.
   */
  private EntitlementController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    /** @var \Drupal\Core\Database\Connection $database */
    $database = $this->container->get('database');
    require_once dirname(__DIR__, 3) . '/commerce_lms_entitlements.install';
    $schema = commerce_lms_entitlements_schema();
    foreach (['commerce_lms_entitlement', 'commerce_lms_plan_change'] as $table) {
      $database->schema()->createTable($table, $schema[$table]);
    }
    $this->controller = EntitlementController::create($this->container);
  }

  /**
   * Purchaser-specific output cannot be reused for another account.
   */
  public function testPurchaserPageIsUncacheable(): void {
    $build = $this->controller->mine();

    self::assertSame(0, $build['#cache']['max-age']);
  }

  /**
   * Administrative output cannot retain stale custom-table data.
   */
  public function testAdministrativePageIsUncacheable(): void {
    $build = $this->controller->admin();

    self::assertSame(0, $build['#cache']['max-age']);
  }

  /**
   * Populated rows format database timestamps through the injected service.
   */
  public function testPaidThroughDateUsesFormatter(): void {
    $formatter = $this->createMock(DateFormatterInterface::class);
    $formatter->expects(self::once())
      ->method('format')
      ->with(1_700_000_000, 'short')
      ->willReturn('Formatted paid-through date');
    $this->container->set('date.formatter', $formatter);
    $controller = EntitlementController::create($this->container);

    $this->container->get('database')->insert('commerce_lms_entitlement')->fields([
      'purchaser_uid' => 7,
      'offer_id' => 'monthly',
      'purchase_type' => 'recurring',
      'status' => 'active',
      'learner_uid' => 8,
      'access_through' => 1_700_000_000,
      'created' => 1_700_000_000,
      'changed' => 1_700_000_000,
    ])->execute();

    $build = $controller->admin();
    self::assertSame('Formatted paid-through date', $build['table']['#rows'][0][6]);
    self::assertSame(0, $build['#cache']['max-age']);
  }

  /**
   * Purchaser actions reflect financial state without offering repeat changes.
   *
   * @dataProvider purchaserActionProvider
   */
  public function testPurchaserActionsMatchState(array $values, array $expected): void {
    $now = 1_700_000_000;
    $time = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $time->method('getRequestTime')->willReturn($now);
    $this->container->set('datetime.time', $time);
    $account = $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class);
    $account->method('id')->willReturn(7);
    $this->container->set('current_user', $account);
    $formatter = $this->createMock(DateFormatterInterface::class);
    $formatter->method('format')->willReturn('Paid-through date');
    $this->container->set('date.formatter', $formatter);
    $storage = $this->createMock(\Drupal\Core\Entity\EntityStorageInterface::class);
    $storage->method('load')->willReturn(new \Drupal\commerce_lms_entitlements\Entity\LmsOffer(['id' => 'monthly', 'vip_enabled' => TRUE], 'commerce_lms_offer'));
    $entity_types = $this->createMock(\Drupal\Core\Entity\EntityTypeManagerInterface::class);
    $entity_types->method('getStorage')->with('commerce_lms_offer')->willReturn($storage);
    $this->container->set('entity_type.manager', $entity_types);
    $this->container->get('database')->insert('commerce_lms_entitlement')->fields($values + [
      'purchaser_uid' => 7, 'offer_id' => 'monthly', 'purchase_type' => 'recurring',
      'status' => 'active', 'learner_uid' => 8, 'activated' => $now - 86400,
      'initial_capture_id' => 'CAPTURE-1', 'access_through' => $now + 3600,
      'created' => $now - 86400, 'changed' => $now,
    ])->execute();
    $build = EntitlementController::create($this->container)->mine();
    $actual = [];
    foreach ($build['table']['#rows'][0][7]['data'] as $key => $operation) {
      if (!str_starts_with($key, '#')) {
        $actual[$key] = (string) ($operation['#title'] ?? $operation['#markup']);
      }
    }
    self::assertSame($expected, $actual);
    self::assertSame(0, $build['#cache']['max-age']);
  }

  public static function purchaserActionProvider(): array {
    return [
      'active recurring' => [[], ['tier' => 'Add VIP', 'cancel' => 'Cancel subscription']],
      'suspended recurring' => [['status' => 'suspended'], ['cancel' => 'Cancel subscription']],
      'cancelled within guarantee' => [['status' => 'cancelled'], ['refund' => 'Request guarantee refund']],
      'cancelled outside guarantee' => [['status' => 'cancelled', 'activated' => 1_696_457_600], []],
      'cancelled recurring resolves missing payment' => [['status' => 'cancelled', 'initial_capture_id' => NULL], ['refund' => 'Request guarantee refund']],
      'eligible lifetime' => [['purchase_type' => 'lifetime'], ['refund' => 'Request guarantee refund']],
      'lifetime outside guarantee' => [['purchase_type' => 'lifetime', 'activated' => 1_696_457_600], []],
      'uncertain cancellation' => [['cancellation_requested' => 1_700_000_000], ['pending' => 'Cancellation awaiting verification']],
      'guarantee reserved' => [['guarantee_requested' => 1_700_000_000], []],
      'refund pending' => [['status' => 'guarantee_refund_pending', 'guarantee_requested' => 1_700_000_000], []],
      'refund completed' => [['status' => 'guarantee_refunded', 'refund_id' => 'REFUND-1'], []],
      'expired recurring' => [['status' => 'expired'], []],
      'ClickBank purchase' => [['purchase_type' => 'lifetime', 'source' => 'clickbank'], []],
    ];
  }

}
