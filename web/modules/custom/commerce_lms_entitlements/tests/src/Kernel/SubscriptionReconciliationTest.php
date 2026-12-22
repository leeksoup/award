<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Kernel;

use Drupal\commerce_lms_entitlements\Entity\LmsOffer;
use Drupal\commerce_lms_entitlements\EntitlementManager;
use Drupal\commerce_lms_entitlements\EntitlementMembershipManager;
use Drupal\commerce_lms_entitlements\Form\CancelEntitlementForm;
use Drupal\commerce_lms_entitlements\Form\ChangeTierForm;
use Drupal\commerce_lms_entitlements\Mailer\EntitlementMailerInterface;
use Drupal\commerce_lms_entitlements\PayPalSubscriptionOperations;
use Drupal\commerce_lms_entitlements\PlanChangeManager;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\group\Entity\GroupInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Tests persisted subscription and membership transitions. */
final class SubscriptionReconciliationTest extends KernelTestBase {

  protected static $modules = ['system'];

  private const NOW = 1_700_000_000;

  private int $now = self::NOW;
  private Connection $database;
  private EntitlementManager $manager;
  private LmsOffer $offer;
  private EntityTypeManagerInterface $entityTypeManager;
  private TimeInterface $time;
  private string $gatewayMode = 'test';
  private bool $vipMember = TRUE;
  private bool $failRemoval = FALSE;

  protected function setUp(): void {
    parent::setUp();
    $this->database = $this->container->get('database');
    $this->container->set('lock', new \Drupal\Core\Lock\DatabaseLockBackend($this->database));
    require_once dirname(__DIR__, 3) . '/commerce_lms_entitlements.install';
    $schema = commerce_lms_entitlements_schema();
    foreach (['commerce_lms_entitlement', 'commerce_lms_plan_change', 'commerce_lms_entitlement_membership', 'commerce_lms_vip_booking'] as $table) {
      $this->database->schema()->createTable($table, $schema[$table]);
    }

    $this->offer = new LmsOffer([
      'id' => 'monthly',
      'label' => 'Monthly',
      'vip_enabled' => TRUE,
      'paypal_environment' => 'live',
      'paypal_sandbox_gateway_id' => 'sandbox',
      'paypal_sandbox_plan_id' => 'P-BASE',
      'paypal_sandbox_vip_plan_id' => 'P-VIP',
      'paypal_live_gateway_id' => 'live',
      'paypal_live_plan_id' => 'P-LIVE',
    ], 'commerce_lms_offer');
    $offer = $this->offer;
    $order = new class {
      public function get(string $field): object {
        return (object) ['target_id' => 'sandbox'];
      }
    };
    $gateway = new class(fn (): string => $this->gatewayMode) {
      public function __construct(private \Closure $mode) {}
      public function getPluginId(): string {
        return 'paypal_checkout_subscriptions';
      }
      public function getPlugin(): object {
        return $this;
      }
      public function getMode(): string {
        return ($this->mode)();
      }
      public function getPluginConfiguration(): array {
        return ['mode' => 'test', 'client_id' => 'test-client', 'client_secret' => 'test-secret'];
      }
      public function id(): string {
        return 'sandbox';
      }
    };
    $user = $this->createMock(UserInterface::class);
    $user->method('id')->willReturn(7);
    $this->container->set('current_user', $user);
    $group = $this->createMock(GroupInterface::class);
    $group->method('id')->willReturn(23);
    $group->method('bundle')->willReturn('lms_class');
    $group->method('addMember')->willReturnCallback(function (): void {
      $this->vipMember = TRUE;
    });
    $group->method('getMember')->willReturnCallback(fn (): object|false => $this->vipMember ? (object) [] : FALSE);
    $group->method('removeMember')->willReturnCallback(function (): void {
      if ($this->failRemoval) {
        throw new \RuntimeException('Simulated Group removal failure.');
      }
      $this->vipMember = FALSE;
    });

    $course = new class($group) {
      public function __construct(private GroupInterface $class) {}
      public function bundle(): string {
        return 'lms_course';
      }
      public function getRelationships(string $plugin): array {
        return [new class($this->class) {
          public function __construct(private GroupInterface $class) {}
          public function getEntity(): GroupInterface {
            return $this->class;
          }
        }];
      }
    };
    $storages = [];
    foreach (['commerce_lms_offer' => $offer, 'commerce_order' => $order, 'commerce_payment_gateway' => $gateway, 'user' => $user, 'group' => $group] as $type => $entity) {
      $storages[$type] = $this->createMock(EntityStorageInterface::class);
      if ($type === 'group') {
        $storages[$type]->method('load')->willReturnCallback(static fn ($id): ?object => match ((int) $id) {
          10 => $course,
          23 => $group,
          default => NULL,
        });
      }
      else {
        $storages[$type]->method('load')->willReturn($entity);
      }
    }
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnCallback(static fn (string $type): EntityStorageInterface => $storages[$type]);
    $this->entityTypeManager = $entity_type_manager;
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(fn (): int => $this->now);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    $this->time = $time;
    // Force a failed remote refresh after cron has checked the local deadline.
    $sdk_factory = new class {
      public function get(array $configuration): object {
        throw new \RuntimeException('Simulated PayPal outage.');
      }
    };
    $booking_cleanup = $this->createMock(\Drupal\commerce_lms_entitlements\VipBookingCleanupInterface::class);
    $booking_cleanup->method('withAccessLock')->willReturnCallback(static function (int $uid, callable $operation): void { $operation(); });
    $this->manager = new EntitlementManager(
      $this->database,
      $entity_type_manager,
      new EntitlementMembershipManager($this->database, $entity_type_manager, $time),
      $this->container->get('config.factory'),
      $this->createMock(QueueFactory::class),
      $time,
      new NullLogger(),
      $sdk_factory,
      $this->createMock(EntitlementMailerInterface::class),
      $this->createMock(UrlGeneratorInterface::class),
      new \Drupal\commerce_lms_entitlements\VipRegistrantPolicy(
        $entity_type_manager,
        $this->container->get('config.factory'),
        $this->createMock(\Drupal\Core\Session\AccountProxyInterface::class),
      ),
      $booking_cleanup,
    );
  }

  /**
   * Opening the cancellation confirmation renders without financial requests.
   *
   * @dataProvider cancellationFormProvider
   */
  public function testCancellationConfirmationRenders(string $purchase_type, bool $eligible, string $status = 'active'): void {
    $eid = $this->insertEntitlement([
      'status' => $status,
      'purchase_type' => $purchase_type,
      'activated' => self::NOW - ($eligible ? 86400 : 41 * 86400),
    ]);
    $request = Request::create('/my-lms-subscriptions/' . $eid . '/cancel');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $history = [];
    $form = new CancelEntitlementForm($this->manager, $this->cancellations($this->operations([], $history)));
    $build = $form->buildForm([], new FormState(), $eid);

    $refund_only = $purchase_type === 'lifetime' || $status === 'cancelled';
    self::assertSame($refund_only ? 'Request a guarantee refund?' : 'Cancel this course subscription?', $build['#title']);
    if ($eligible) {
      self::assertSame($refund_only, $build['guarantee']['#required']);
    }
    self::assertSame($eid, $build['eid']['#value']);
    self::assertSame($eligible, isset($build['guarantee']));
    self::assertSame('submit', $build['actions']['submit']['#type']);
    self::assertSame($status, $this->manager->load($eid)['status']);
    self::assertSame([], $history);
  }

  public static function cancellationFormProvider(): array {
    return [
      'recurring with guarantee' => ['recurring', TRUE],
      'recurring outside guarantee' => ['recurring', FALSE],
      'lifetime with guarantee' => ['lifetime', TRUE],
      'cancelled recurring with guarantee' => ['recurring', TRUE, 'cancelled'],
    ];
  }

  /** A stale cancellation form gives benign feedback and sends no second POST. */
  public function testDuplicateCancellationFormReportsAlreadyCancelled(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500, 'access_through' => self::NOW + 100]);
    $request = Request::create('/my-lms-subscriptions/' . $eid . '/cancel');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $history = [];
    $form = new CancelEntitlementForm($this->manager, $this->cancellations($this->operations([], $history)));
    $state = new FormState();
    $build = $form->buildForm([], $state, $eid);
    $this->manager->update($eid, ['status' => 'cancelled', 'cancellation_requested' => self::NOW]);
    $messenger = $this->createMock(\Drupal\Core\Messenger\MessengerInterface::class);
    $messenger->expects(self::once())->method('addStatus')->with(self::callback(static fn ($message): bool => (string) $message === 'This subscription is already cancelled. No further cancellation was sent.'));
    $messenger->expects(self::never())->method('addError');
    $form->setMessenger($messenger);
    $state->setValues(['eid' => $eid, 'guarantee' => FALSE]);
    $form->submitForm($build, $state);
    self::assertSame([], $history);
    self::assertSame('cancelled', $this->manager->load($eid)['status']);
    self::assertSame(self::NOW + 100, (int) $this->manager->load($eid)['access_through']);
    self::assertNull($this->manager->load($eid)['guarantee_requested']);
    self::assertNull($this->manager->load($eid)['refund_id']);
  }

  /** A normal tier-change submission can redirect to PayPal for approval. */
  public function testTierChangeFormUsesTrustedApprovalRedirect(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $approval = 'https://www.sandbox.paypal.com/webapps/billing/subscriptions/update?ba_token=test';
    $plan = [
      'status' => 'ACTIVE',
      'product_id' => 'PROD-TEST',
      'billing_cycles' => [[
        'tenure_type' => 'REGULAR',
        'frequency' => ['interval_unit' => 'MONTH', 'interval_count' => 1],
      ]],
    ];
    $responses = [];
    foreach ([$this->remote('P-BASE'), $plan, $plan, ['links' => [['rel' => 'approve', 'href' => $approval]]]] as $body) {
      $responses[] = new Response(200, [], '{"access_token":"test-token"}');
      $responses[] = new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR));
    }
    $operations = new PayPalSubscriptionOperations(new Client([
      'handler' => HandlerStack::create(new MockHandler($responses)),
    ]));
    $changes = new PlanChangeManager($this->database, $this->entityTypeManager, $this->time, $this->manager, $operations, new \Drupal\commerce_lms_entitlements\FinancialTransitionLock($this->container->get('lock')));
    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->method('generateFromRoute')->willReturn('https://staging.example.com/revision-return');
    $this->container->set('url_generator', $url_generator);
    $request = Request::create('/my-lms-subscriptions/' . $eid . '/change-tier');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $form = new ChangeTierForm($this->manager, $changes);
    $form_state = new FormState();
    $build = $form->buildForm([], $form_state, $eid);
    $form->submitForm($build, $form_state);

    $response = $form_state->getResponse();
    self::assertInstanceOf(TrustedRedirectResponse::class, $response);
    self::assertSame(303, $response->getStatusCode());
    self::assertSame($approval, $response->getTargetUrl());
    self::assertSame('approval_pending', $this->manager->pendingPlanChange($eid)['status']);
    self::assertSame(0, (int) $this->manager->load($eid)['vip_active']);
  }

  /** An unexpected plan cannot activate a purchase; valid data recovers it. */
  public function testPendingMismatchRecovers(): void {
    $eid = $this->insertEntitlement();
    $this->reject($eid, $this->remote('P-LIVE'));
    $row = $this->manager->load($eid);
    self::assertSame('plan_mismatch', $row['status']);
    self::assertSame('P-BASE', $row['paypal_plan_id']);
    self::assertNull($row['access_through']);
    self::assertNull($row['activated']);
    $this->manager->applyRemoteSubscription($row, $this->remote('P-BASE'));
    self::assertSame('active', $this->manager->load($eid)['status']);
  }

  /** Gateway mode is verified against the historical checkout environment. */
  public function testWrongGatewayModeCannotActivate(): void {
    $eid = $this->insertEntitlement();
    $this->gatewayMode = 'live';
    $this->reject($eid, $this->remote('P-BASE'));
    self::assertSame('plan_mismatch', $this->manager->load($eid)['status']);
  }

  /** An unexpected base plan cannot extend paid VIP through a new boundary. */
  public function testMismatchExpiresDuringPayPalOutage(): void {
    $eid = $this->insertEntitlement([
      'status' => 'active', 'paypal_plan_id' => 'P-VIP', 'vip_active' => 1,
      'activated' => self::NOW - 500, 'access_through' => self::NOW + 10,
    ]);
    $this->insertVipMembership($eid);
    $this->reject($eid, $this->remote('P-BASE'));
    self::assertSame(self::NOW + 10, (int) $this->manager->load($eid)['access_through']);
    self::assertTrue($this->vipMember);
    $this->now += 10;
    $this->manager->reconcile();
    self::assertSame('plan_mismatch', $this->manager->load($eid)['status']);
    self::assertFalse($this->vipMember);
  }

  /** Paid downgrade and membership removal must both succeed or retry. */
  public function testPaidDowngradeRetriesFailedVipRemoval(): void {
    $eid = $this->insertEntitlement([
      'status' => 'active', 'paypal_plan_id' => 'P-VIP', 'vip_active' => 1,
      'activated' => self::NOW - 500,
    ]);
    $this->insertVipMembership($eid);
    $this->database->insert('commerce_lms_plan_change')->fields([
      'eid' => $eid, 'from_tier' => 'vip', 'to_tier' => 'base',
      'from_plan_id' => 'P-VIP', 'target_plan_id' => 'P-BASE',
      'state_hash' => hash('sha256', 'test'), 'status' => 'approved',
      'requested' => self::NOW - 200, 'effective' => self::NOW - 100,
      'changed' => self::NOW - 200,
    ])->execute();
    $this->failRemoval = TRUE;
    try {
      $this->manager->applyRemoteSubscription($this->manager->load($eid), $this->remote('P-BASE'));
      self::fail('A failed VIP removal must propagate.');
    }
    catch (\RuntimeException $e) {
      self::assertSame('Simulated Group removal failure.', $e->getMessage());
    }
    self::assertSame('P-VIP', $this->manager->load($eid)['paypal_plan_id']);
    self::assertSame('approved', $this->manager->pendingPlanChange($eid)['status']);
    self::assertTrue($this->vipMember);

    $this->failRemoval = FALSE;
    $this->manager->applyRemoteSubscription($this->manager->load($eid), $this->remote('P-BASE'));
    $current = $this->manager->load($eid);
    self::assertSame('P-BASE', $current['paypal_plan_id']);
    self::assertSame(0, (int) $current['vip_active']);
    self::assertNull($this->manager->pendingPlanChange($eid));
    self::assertFalse($this->vipMember);
  }

  /** Cron updates lifetime purchases whose learners are already resolved. */
  public function testLifetimeCronReconcilesLiveBundle(): void {
    $this->vipMember = FALSE;
    $this->offer->set('purchase_type', 'lifetime');
    $eid = $this->insertEntitlement([
      'purchase_type' => 'lifetime', 'paypal_subscription_id' => NULL,
      'status' => 'active', 'activated' => self::NOW - 500,
    ]);
    $this->offer->set('course_class_map', [['course_id' => 10, 'class_id' => 23]]);
    $this->manager->reconcile();
    self::assertTrue($this->vipMember);
    $this->manager->reconcile();
    $ledger = $this->database->select('commerce_lms_entitlement_membership', 'm')->fields('m')->condition('eid', $eid)->execute()->fetchAssoc();
    self::assertSame(1, (int) $ledger['membership_created']);
    self::assertSame(1, (int) $ledger['active']);

    $this->offer->set('course_class_map', []);
    $this->manager->reconcile();
    self::assertFalse($this->vipMember);
    $active = $this->database->select('commerce_lms_entitlement_membership', 'm')->condition('eid', $eid)->condition('active', 1)->countQuery()->execute()->fetchField();
    self::assertSame(0, (int) $active);
  }

  /** Paid-through cancellations receive new targets until their deadline. */
  public function testPaidThroughCancellationReconcilesUntilExpiry(): void {
    $this->vipMember = FALSE;
    $this->offer->set('course_class_map', [['course_id' => 10, 'class_id' => 23]]);
    $eid = $this->insertEntitlement([
      'status' => 'cancelled', 'activated' => self::NOW - 500,
      'access_through' => self::NOW + 100,
    ]);
    $remote = $this->remote('P-BASE');
    $remote['status'] = 'CANCELLED';
    unset($remote['billing_info']['next_billing_time']);
    $this->manager->applyRemoteSubscription($this->manager->load($eid), $remote);
    self::assertTrue($this->vipMember);
    $this->now += 101;
    $this->manager->applyRemoteSubscription($this->manager->load($eid), $remote);
    self::assertFalse($this->vipMember);
  }

  /** A suspended subscription cannot gain newly added bundle targets. */
  public function testSuspendedSubscriptionDoesNotGainNewTargets(): void {
    $this->vipMember = FALSE;
    $this->offer->set('course_class_map', [['course_id' => 10, 'class_id' => 23]]);
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $remote = $this->remote('P-BASE');
    $remote['status'] = 'SUSPENDED';
    $this->manager->applyRemoteSubscription($this->manager->load($eid), $remote);
    self::assertFalse($this->vipMember);
    self::assertSame('suspended', $this->manager->load($eid)['status']);
  }

  /** Refund reservation survives failures and duplicate purchaser submissions. */
  public function testGuaranteeRefundIsIssuedOnlyOnce(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500, 'purchase_type' => 'lifetime', 'paypal_subscription_id' => NULL, 'initial_capture_id' => 'CAPTURE-1']);
    $history = [];
    $operations = $this->operations([['id' => 'REFUND-1', 'status' => 'COMPLETED']], $history);
    $cancel = $this->cancellations($operations);
    $cancel->cancel($eid, 7, TRUE);
    self::assertSame('guarantee_refunded', $this->manager->load($eid)['status']);
    self::assertSame('REFUND-1', $this->manager->load($eid)['refund_id']);
    self::assertFalse($this->manager->isGuaranteeEligible($this->manager->load($eid)));
    try {
      $cancel->cancel($eid, 7, TRUE);
      self::fail('A second refund must be rejected.');
    }
    catch (\DomainException) {
      self::assertCount(2, $history);
    }
    self::assertNotEmpty($history[1]['request']->getHeaderLine('PayPal-Request-Id'));
  }

  /** A lost response retains a refund reservation and blocks a fresh request. */
  public function testUncertainRefundCannotBeResubmitted(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500, 'purchase_type' => 'lifetime', 'paypal_subscription_id' => NULL, 'initial_capture_id' => 'CAPTURE-1']);
    $history = [];
    $operations = $this->operations([new \GuzzleHttp\Exception\ConnectException('Simulated lost refund response.', new \GuzzleHttp\Psr7\Request('POST', 'https://api-m.sandbox.paypal.com/refund'))], $history);
    $cancel = $this->cancellations($operations);
    try {
      $cancel->cancel($eid, 7, TRUE);
      self::fail('The network failure must propagate.');
    }
    catch (\GuzzleHttp\Exception\ConnectException) {
      self::assertSame('guarantee_refund_pending', $this->manager->load($eid)['status']);
      self::assertSame(self::NOW, (int) $this->manager->load($eid)['guarantee_requested']);
    }
    try {
      $cancel->cancel($eid, 7, TRUE);
      self::fail('An uncertain refund must require recovery.');
    }
    catch (\DomainException) {
      self::assertCount(2, $history);
    }
  }

  /** Cancellation cannot be repeated or overwritten by an earlier ACTIVE GET. */
  public function testCancellationFencesStaleRemoteAndTierRequests(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500, 'access_through' => self::NOW + 100]);
    $old = $this->manager->load($eid);
    $remote = $this->remote('P-BASE');
    $remote['status'] = 'CANCELLED';
    unset($remote['billing_info']['next_billing_time']);
    $history = [];
    $operations = $this->operations([new Response(204), $remote], $history);
    $cancel = $this->cancellations($operations);
    $cancel->cancel($eid, 7, FALSE);
    self::assertSame('cancelled', $this->manager->load($eid)['status']);
    $this->manager->applyRemoteSubscription($old, $this->remote('P-BASE'));
    self::assertSame('cancelled', $this->manager->load($eid)['status']);
    self::assertSame(self::NOW + 100, (int) $this->manager->load($eid)['access_through']);
    try {
      $cancel->cancel($eid, 7, FALSE);
      self::fail('Duplicate cancellation must be rejected.');
    }
    catch (\DomainException) {
      self::assertCount(4, $history);
    }
    $this->expectException(\DomainException::class);
    $this->changes($operations)->request($eid, 7);
  }

  /** Ownership is rechecked at execution, even if a form was built earlier. */
  public function testCancellationRechecksOwnership(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $this->manager->update($eid, ['purchaser_uid' => 8]);
    $history = [];
    try {
      $this->cancellations($this->operations([], $history))->cancel($eid, 7, FALSE);
      self::fail('A former owner cannot cancel.');
    }
    catch (\DomainException) {
      self::assertSame([], $history);
      self::assertNull($this->manager->load($eid)['cancellation_requested']);
    }
  }

  /** Pending cancellation is durable even if PayPal returns no usable reply. */
  public function testUncertainCancellationExpiresAtLastPaidBoundary(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500, 'access_through' => self::NOW + 10, 'vip_active' => 1]);
    $this->insertVipMembership($eid);
    $history = [];
    $operations = $this->operations([new Response(500)], $history);
    try {
      $this->cancellations($operations)->cancel($eid, 7, FALSE);
      self::fail('The failed cancellation must propagate.');
    }
    catch (\GuzzleHttp\Exception\ServerException) {
      self::assertSame(self::NOW, (int) $this->manager->load($eid)['cancellation_requested']);
    }
    $this->now += 11;
    $this->manager->reconcile();
    self::assertFalse($this->vipMember);
    self::assertCount(2, $history);
  }

  /** A failed revision retains its reservation, preventing a second revise. */
  public function testUncertainRevisionCannotBeRepeated(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $plan = ['status' => 'ACTIVE', 'product_id' => 'PROD-TEST', 'billing_cycles' => [['tenure_type' => 'REGULAR', 'frequency' => ['interval_unit' => 'MONTH', 'interval_count' => 1]]]];
    $history = [];
    $operations = $this->operations([$this->remote('P-BASE'), $plan, $plan, new Response(500)], $history);
    $generator = $this->createMock(UrlGeneratorInterface::class);
    $generator->method('generateFromRoute')->willReturn('https://staging.example.com/return');
    $this->container->set('url_generator', $generator);
    $changes = $this->changes($operations);
    try {
      $changes->request($eid, 7);
      self::fail('The failed revision must propagate.');
    }
    catch (\GuzzleHttp\Exception\ServerException) {
      self::assertSame('approval_pending', $this->manager->pendingPlanChange($eid)['status']);
    }
    try {
      $changes->request($eid, 7);
      self::fail('A second revision must be rejected.');
    }
    catch (\DomainException) {
      self::assertCount(8, $history);
    }
  }

  /** Completion and abandonment cannot overwrite each other or a webhook. */
  public function testTierCompletionCannotBeAbandonedAfterApproval(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $this->insertApproval($eid);
    $history = [];
    $changes = $this->changes($this->operations([$this->remote('P-VIP')], $history));
    $changes->complete('approval-token', 7, FALSE);
    self::assertSame('approved', $this->manager->pendingPlanChange($eid)['status']);
    try {
      $changes->complete('approval-token', 7, TRUE);
      self::fail('An approved transition cannot be abandoned.');
    }
    catch (\DomainException) {
      self::assertSame('approved', $this->manager->pendingPlanChange($eid)['status']);
      self::assertCount(2, $history);
    }
  }

  /** An already approved remote revision cannot be blindly abandoned. */
  public function testAbandonmentChecksRemoteState(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $this->insertApproval($eid);
    $history = [];
    try {
      $this->changes($this->operations([$this->remote('P-VIP')], $history))->complete('approval-token', 7, TRUE);
      self::fail('PayPal already switched the remote plan.');
    }
    catch (\DomainException) {
      self::assertSame('approval_pending', $this->manager->pendingPlanChange($eid)['status']);
    }
  }

  /** An outstanding approval cannot run after cancellation has started. */
  public function testApprovalReturnCannotRaceCancellation(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500, 'cancellation_requested' => self::NOW]);
    $this->insertApproval($eid);
    $history = [];
    try {
      $this->changes($this->operations([], $history))->complete('approval-token', 7, FALSE);
      self::fail('Cancellation must fence the approval return.');
    }
    catch (\DomainException) {
      self::assertSame([], $history);
      self::assertSame('approval_pending', $this->manager->pendingPlanChange($eid)['status']);
    }
  }

  /** Two independent database lock owners cannot perform competing operations. */
  public function testCompetingFinancialOperationCannotContactPayPal(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $owner = new \Drupal\Core\Lock\DatabaseLockBackend($this->database);
    $contender = new \Drupal\Core\Lock\DatabaseLockBackend($this->database);
    self::assertTrue($owner->acquire('commerce_lms_financial:' . $eid, 300.0));
    $history = [];
    $operations = $this->operations([], $history);
    $transitions = new \Drupal\commerce_lms_entitlements\FinancialTransitionLock($contender);
    $cancellations = new \Drupal\commerce_lms_entitlements\CancellationManager($this->database, $this->manager, $operations, $this->entityTypeManager, $transitions, $this->time);
    try {
      foreach ([fn () => $cancellations->cancel($eid, 7, FALSE), fn () => (new PlanChangeManager($this->database, $this->entityTypeManager, $this->time, $this->manager, $operations, $transitions))->request($eid, 7)] as $operation) {
        try {
          $operation();
          self::fail('A competing transition must be rejected.');
        }
        catch (\DomainException) {
          self::assertSame([], $history);
          self::assertNull($this->manager->load($eid)['cancellation_requested']);
        }
      }
    }
    finally {
      $owner->release('commerce_lms_financial:' . $eid);
    }
    self::assertSame('released', $transitions->run($eid, static fn () => 'released'));
  }

  /** An existing installation can safely run the new schema addition twice. */
  public function testCancellationSchemaUpdatePreservesPurchases(): void {
    $eid = $this->insertEntitlement();
    $this->database->schema()->dropField('commerce_lms_entitlement', 'cancellation_requested');
    commerce_lms_entitlements_update_10021();
    commerce_lms_entitlements_update_10021();
    self::assertNull($this->manager->load($eid)['cancellation_requested']);
    self::assertSame(7, (int) $this->manager->load($eid)['purchaser_uid']);
  }

  /** Ownership changes during PayPal preflight invalidate the pending request. */
  public function testTierRequestRechecksOwnershipAfterRemotePreflight(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $plan = ['status' => 'ACTIVE', 'product_id' => 'PROD-TEST', 'billing_cycles' => [['tenure_type' => 'REGULAR', 'frequency' => ['interval_unit' => 'MONTH', 'interval_count' => 1]]]];
    $history = [];
    $operations = $this->operations([$this->remote('P-BASE'), $plan, function () use ($eid, $plan): Response {
      $this->manager->update($eid, ['purchaser_uid' => 8]);
      return new Response(200, [], json_encode($plan, JSON_THROW_ON_ERROR));
    }], $history);
    try {
      $this->changes($operations)->request($eid, 7);
      self::fail('The former purchaser cannot issue the revision.');
    }
    catch (\DomainException) {
      self::assertNull($this->manager->pendingPlanChange($eid));
      self::assertCount(6, $history);
    }
  }

  /** Neither a reservation nor a POST may be hidden in a caller transaction. */
  public function testFinancialPostsRejectOuterTransaction(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $history = [];
    $operations = $this->operations([], $history);
    $transaction = $this->database->startTransaction();
    foreach ([fn () => $this->changes($operations)->request($eid, 7), fn () => $this->cancellations($operations)->cancel($eid, 7, FALSE)] as $operation) {
      try {
        $operation();
        self::fail('Remote POST must require a separately committed reservation.');
      }
      catch (\LogicException) {
        self::assertSame([], $history);
      }
    }
    $transaction->rollBack();
  }

  /** A legacy missing ID is resolved before reserving/revoking for a refund. */
  public function testRecurringGuaranteeResolvesPaymentBeforeFinancialPosts(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500, 'vip_active' => 1]);
    $this->insertVipMembership($eid);
    $remote = $this->remote('P-BASE');
    $remote['status'] = 'CANCELLED';
    $history = [];
    $operations = $this->operations(array_merge($this->refundPreflight(), [['access_token' => 'test-token'], function () use ($eid): Response {
      self::assertFalse($this->database->inTransaction());
      self::assertSame('guarantee_refund_pending', $this->manager->load($eid)['status']);
      self::assertSame('CAPTURE-1', $this->manager->load($eid)['initial_capture_id']);
      self::assertSame(self::NOW, (int) $this->manager->load($eid)['cancellation_requested']);
      self::assertFalse($this->vipMember);
      return new Response(204);
    }, ['access_token' => 'test-token'], $remote, ['access_token' => 'test-token'], ['id' => 'REFUND-1', 'status' => 'COMPLETED']]), $history, FALSE);
    $this->cancellations($operations)->cancel($eid, 7, TRUE);
    self::assertSame('guarantee_refunded', $this->manager->load($eid)['status']);
    self::assertCount(11, $history);
    try {
      $this->cancellations($operations)->cancel($eid, 7, TRUE);
      self::fail('The recurring guarantee cannot issue another refund.');
    }
    catch (\DomainException) {
      self::assertCount(11, $history);
    }
  }

  /** Legacy subscription sales use the sale refund API after the same guards. */
  public function testRecurringSaleRefundUsesVerifiedOriginalPayment(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $remote = $this->remote('P-BASE');
    $remote['status'] = 'CANCELLED';
    $history = [];
    $operations = $this->operations(array_merge($this->refundPreflight(TRUE), [
      ['access_token' => 'test-token'], new Response(204),
      ['access_token' => 'test-token'], $remote,
      ['access_token' => 'test-token'], ['id' => 'REFUND-1', 'state' => 'completed', 'sale_id' => 'SALE-FIRST'],
    ]), $history, FALSE);
    $this->cancellations($operations)->cancel($eid, 7, TRUE);
    self::assertSame('SALE-FIRST', $this->manager->load($eid)['initial_capture_id']);
    self::assertSame('guarantee_refunded', $this->manager->load($eid)['status']);
    self::assertSame('REFUND-1', $this->manager->load($eid)['refund_id']);
    self::assertSame('/v1/payments/sale/SALE-FIRST/refund', $history[11]['request']->getUri()->getPath());
  }

  /** No payment history means no reservation, revocation, or financial POST. */
  public function testMissingSubscriptionPaymentLeavesPurchaseUnchanged(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500, 'vip_active' => 1]);
    $this->insertVipMembership($eid);
    $history = [];
    $operations = $this->operations([$this->remote('P-BASE'), ['transactions' => [], 'total_items' => 0]], $history);
    try {
      $this->cancellations($operations)->cancel($eid, 7, TRUE);
      self::fail('A refund requires an actual original payment.');
    }
    catch (\DomainException) {
      $row = $this->manager->load($eid);
      self::assertSame('active', $row['status']);
      self::assertNull($row['initial_capture_id']);
      self::assertNull($row['guarantee_requested']);
      self::assertNull($row['cancellation_requested']);
      self::assertTrue($this->vipMember);
      self::assertCount(4, $history);
    }
  }

  /** Ownership changes during GET preflight stop the later financial action. */
  public function testRefundRechecksOwnershipAfterPaymentLookup(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $responses = $this->refundPreflight();
    $payment = array_pop($responses);
    $responses[] = function () use ($eid, $payment): Response {
      self::assertFalse($this->database->inTransaction());
      $this->manager->update($eid, ['purchaser_uid' => 8]);
      return new Response(200, [], json_encode($payment, JSON_THROW_ON_ERROR));
    };
    $history = [];
    try {
      $this->cancellations($this->operations($responses, $history, FALSE))->cancel($eid, 7, TRUE);
      self::fail('A former purchaser cannot continue after preflight.');
    }
    catch (\DomainException) {
      self::assertCount(5, $history);
      self::assertNull($this->manager->load($eid)['guarantee_requested']);
      self::assertNull($this->manager->load($eid)['cancellation_requested']);
      self::assertNull($this->manager->load($eid)['initial_capture_id']);
    }
  }

  /** A lost legacy-sale refund reply retains intent and forbids blind retries. */
  public function testUncertainRecurringSaleRefundRetainsResolvedPayment(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $remote = $this->remote('P-BASE');
    $remote['status'] = 'CANCELLED';
    $history = [];
    $operations = $this->operations(array_merge($this->refundPreflight(TRUE), [
      ['access_token' => 'test-token'], new Response(204),
      ['access_token' => 'test-token'], $remote,
      ['access_token' => 'test-token'], new \GuzzleHttp\Exception\ConnectException('Simulated lost sale refund reply.', new \GuzzleHttp\Psr7\Request('POST', 'https://api-m.sandbox.paypal.com/v1/payments/sale/SALE-FIRST/refund')),
    ]), $history, FALSE);
    $cancel = $this->cancellations($operations);
    try {
      $cancel->cancel($eid, 7, TRUE);
      self::fail('The lost refund reply must propagate.');
    }
    catch (\GuzzleHttp\Exception\ConnectException) {
      self::assertSame('guarantee_refund_pending', $this->manager->load($eid)['status']);
      self::assertSame('SALE-FIRST', $this->manager->load($eid)['initial_capture_id']);
      self::assertSame(self::NOW, (int) $this->manager->load($eid)['guarantee_requested']);
    }
    try {
      $cancel->cancel($eid, 7, TRUE);
      self::fail('An uncertain sale refund cannot be resent.');
    }
    catch (\DomainException) {
      self::assertCount(12, $history);
    }
  }

  /** Already cancelled purchases can refund without sending another cancel. */
  public function testCancelledRecurringPurchaseCanResolveItsRefundPayment(): void {
    $eid = $this->insertEntitlement(['status' => 'cancelled', 'activated' => self::NOW - 500, 'cancellation_requested' => self::NOW - 10]);
    $responses = $this->refundPreflight();
    $responses[1]['status'] = 'CANCELLED';
    $history = [];
    $operations = $this->operations(array_merge($responses, [
      ['access_token' => 'test-token'], ['id' => 'REFUND-1', 'status' => 'COMPLETED'],
    ]), $history, FALSE);
    $this->cancellations($operations)->cancel($eid, 7, TRUE);
    self::assertSame('guarantee_refunded', $this->manager->load($eid)['status']);
    self::assertCount(7, $history);
    self::assertSame('/v2/payments/captures/CAPTURE-1/refund', $history[6]['request']->getUri()->getPath());
  }

  /** A reviewed 415 retries the same refund key without a second cancellation. */
  public function testPendingRecurringRefundRecoveryReusesOriginalRequest(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $remote = $this->remote('P-BASE');
    $remote['status'] = 'CANCELLED';
    $recovery = $this->refundPreflight();
    $recovery[1] = $remote;
    $history = [];
    $operations = $this->operations(array_merge($this->refundPreflight(), [
      ['access_token' => 'test-token'], new Response(204),
      ['access_token' => 'test-token'], $remote,
      ['access_token' => 'test-token'], new Response(415, [], '{"name":"UNSUPPORTED_MEDIA_TYPE"}'),
    ], $recovery, [
      ['access_token' => 'test-token'], ['id' => 'REFUND-1', 'status' => 'COMPLETED'],
    ]), $history, FALSE);
    $cancel = $this->cancellations($operations);
    try {
      $cancel->cancel($eid, 7, TRUE);
      self::fail('The original rejected refund must remain pending.');
    }
    catch (\GuzzleHttp\Exception\ClientException) {
      self::assertSame('guarantee_refund_pending', $this->manager->load($eid)['status']);
      self::assertSame('CAPTURE-1', $this->manager->load($eid)['initial_capture_id']);
    }
    $cancel->retryPendingRecurringRefund($eid, 7, 'CAPTURE-1', 'capture');
    $row = $this->manager->load($eid);
    self::assertSame('guarantee_refunded', $row['status']);
    self::assertSame('REFUND-1', $row['refund_id']);
    self::assertSame(self::NOW, (int) $row['guarantee_requested']);
    self::assertSame(self::NOW, (int) $row['cancellation_requested']);
    self::assertSame($history[10]['request']->getHeaderLine('PayPal-Request-Id'), $history[17]['request']->getHeaderLine('PayPal-Request-Id'));
    self::assertSame('{}', (string) $history[17]['request']->getBody());
    self::assertSame('application/json', $history[17]['request']->getHeaderLine('Content-Type'));
    $cancellations = array_filter($history, static fn (array $exchange): bool => str_ends_with($exchange['request']->getUri()->getPath(), '/cancel'));
    self::assertCount(1, $cancellations);
    try {
      $cancel->retryPendingRecurringRefund($eid, 7, 'CAPTURE-1', 'capture');
      self::fail('A completed recovery cannot be repeated.');
    }
    catch (\DomainException) {
      self::assertCount(18, $history);
    }
  }

  /**
   * Recovery cannot change ownership/target or outlive the safe replay window.
   *
   * @dataProvider invalidRecoveryProvider
   */
  public function testPendingRefundRecoveryRejectsInvalidState(array $overrides, int $purchaser_uid = 7, string $payment_id = 'CAPTURE-1'): void {
    $eid = $this->insertEntitlement($overrides + [
      'status' => 'guarantee_refund_pending', 'activated' => self::NOW - 500,
      'guarantee_requested' => self::NOW, 'cancellation_requested' => self::NOW,
      'initial_capture_id' => 'CAPTURE-1',
    ]);
    $history = [];
    try {
      $this->cancellations($this->operations([], $history))->retryPendingRecurringRefund($eid, $purchaser_uid, $payment_id, 'capture');
      self::fail('The invalid recovery must be rejected.');
    }
    catch (\DomainException) {
      self::assertSame([], $history);
      self::assertSame($overrides['status'] ?? 'guarantee_refund_pending', $this->manager->load($eid)['status']);
    }
  }

  public static function invalidRecoveryProvider(): array {
    return [
      'wrong purchaser' => [[], 8],
      'wrong payment' => [[], 7, 'OTHER'],
      'not pending' => [['status' => 'active']],
      'completed refund' => [['refund_id' => 'REFUND-EXISTING']],
      'missing guarantee intent' => [['guarantee_requested' => NULL]],
      'missing cancellation intent' => [['cancellation_requested' => NULL]],
      'expired replay window' => [['guarantee_requested' => self::NOW - 30 * 86400]],
      'future intent' => [['guarantee_requested' => self::NOW + 1]],
      'lifetime purchase' => [['purchase_type' => 'lifetime']],
      'different provider' => [['source' => 'clickbank']],
    ];
  }

  /** Recovery must explicitly match the gateway environment before any GET. */
  public function testPendingRecoveryRequiresExpectedGatewayMode(): void {
    $eid = $this->insertPendingGuarantee();
    $history = [];
    try {
      $this->cancellations($this->operations([], $history))->retryPendingRecurringRefund($eid, 7, 'CAPTURE-1', 'capture', 'live');
      self::fail('Recovery cannot silently use another gateway environment.');
    }
    catch (\DomainException) {
      self::assertSame([], $history);
      self::assertSame('guarantee_refund_pending', $this->manager->load($eid)['status']);
    }
  }

  /** A local intent does not replace authoritative cancellation evidence. */
  public function testPendingRecoveryRequiresRemoteCancellation(): void {
    $eid = $this->insertPendingGuarantee();
    $history = [];
    try {
      $this->cancellations($this->operations([$this->remote('P-BASE')], $history))->retryPendingRecurringRefund($eid, 7, 'CAPTURE-1', 'capture');
      self::fail('An active remote subscription requires separate recovery.');
    }
    catch (\DomainException) {
      self::assertCount(2, $history);
      self::assertSame('guarantee_refund_pending', $this->manager->load($eid)['status']);
    }
  }

  /** Already refunded payment evidence must not produce another refund POST. */
  public function testPendingRecoveryRejectsAlreadyRefundedPayment(): void {
    $eid = $this->insertPendingGuarantee();
    $responses = $this->refundPreflight();
    $responses[1]['status'] = 'CANCELLED';
    $responses[3]['transactions'][0]['status'] = 'REFUNDED';
    $history = [];
    try {
      $this->cancellations($this->operations($responses, $history, FALSE))->retryPendingRecurringRefund($eid, 7, 'CAPTURE-1', 'capture');
      self::fail('An earlier refund must be reviewed rather than reissued.');
    }
    catch (\DomainException) {
      self::assertCount(4, $history);
      self::assertNull($this->manager->load($eid)['refund_id']);
    }
  }

  /** A retry cannot switch between sale/capture idempotency namespaces. */
  public function testPendingRecoveryRefusesDifferentResourceType(): void {
    $eid = $this->insertPendingGuarantee();
    $responses = $this->refundPreflight();
    $responses[1]['status'] = 'CANCELLED';
    $history = [];
    try {
      $this->cancellations($this->operations($responses, $history, FALSE))->retryPendingRecurringRefund($eid, 7, 'CAPTURE-1', 'sale');
      self::fail('A retry cannot use a different refund resource.');
    }
    catch (\DomainException) {
      self::assertCount(5, $history);
      self::assertSame('guarantee_refund_pending', $this->manager->load($eid)['status']);
    }
  }

  /** Ownership is rechecked again after read-only recovery preflight. */
  public function testPendingRecoveryRechecksOwnerAfterPreflight(): void {
    $eid = $this->insertPendingGuarantee();
    $responses = $this->refundPreflight();
    $responses[1]['status'] = 'CANCELLED';
    $payment = array_pop($responses);
    $responses[] = function () use ($eid, $payment): Response {
      $this->manager->update($eid, ['purchaser_uid' => 8]);
      return new Response(200, [], json_encode($payment, JSON_THROW_ON_ERROR));
    };
    $history = [];
    try {
      $this->cancellations($this->operations($responses, $history, FALSE))->retryPendingRecurringRefund($eid, 7, 'CAPTURE-1', 'capture');
      self::fail('A former owner cannot recover a refund.');
    }
    catch (\DomainException) {
      self::assertCount(5, $history);
      self::assertSame(self::NOW, (int) $this->manager->load($eid)['guarantee_requested']);
    }
  }

  private function insertPendingGuarantee(): int {
    return $this->insertEntitlement([
      'status' => 'guarantee_refund_pending', 'activated' => self::NOW - 500,
      'guarantee_requested' => self::NOW, 'cancellation_requested' => self::NOW,
      'initial_capture_id' => 'CAPTURE-1',
    ]);
  }

  /** Abandoning a source-plan approval cannot later be changed by its return. */
  public function testAbandonedApprovalCannotBeCompleted(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $this->insertApproval($eid);
    $history = [];
    $changes = $this->changes($this->operations([$this->remote('P-BASE')], $history));
    $changes->complete('approval-token', 7, TRUE);
    self::assertNull($this->manager->pendingPlanChange($eid));
    try {
      $changes->complete('approval-token', 7, FALSE);
      self::fail('An abandoned approval cannot be completed.');
    }
    catch (\DomainException) {
      self::assertCount(2, $history);
    }
  }

  /** Resolved historical rows cannot hide an earlier unresolved reservation. */
  public function testResolvedRowCannotHidePendingChange(): void {
    $eid = $this->insertEntitlement(['status' => 'active', 'activated' => self::NOW - 500]);
    $this->insertApproval($eid);
    $this->database->insert('commerce_lms_plan_change')->fields([
      'eid' => $eid, 'from_tier' => 'base', 'to_tier' => 'vip',
      'from_plan_id' => 'P-BASE', 'target_plan_id' => 'P-VIP',
      'state_hash' => hash('sha256', 'later-resolved-token'), 'status' => 'failed',
      'requested' => self::NOW - 100, 'effective' => self::NOW + 1000,
      'changed' => self::NOW - 100,
    ])->execute();
    self::assertSame('approval_pending', $this->manager->pendingPlanChange($eid)['status']);
    $history = [];
    $this->expectException(\DomainException::class);
    $this->changes($this->operations([], $history))->request($eid, 7);
  }

  private function insertApproval(int $eid): void {
    $this->database->insert('commerce_lms_plan_change')->fields([
      'eid' => $eid, 'from_tier' => 'base', 'to_tier' => 'vip',
      'from_plan_id' => 'P-BASE', 'target_plan_id' => 'P-VIP',
      'state_hash' => hash('sha256', 'approval-token'), 'status' => 'approval_pending',
      'requested' => self::NOW - 200, 'effective' => self::NOW + 1000,
      'changed' => self::NOW - 200,
    ])->execute();
  }

  /** Builds a real adapter with recorded, deterministic HTTP exchanges. */
  private function operations(array $bodies, array &$history, bool $authenticate_each = TRUE): PayPalSubscriptionOperations {
    $responses = [];
    foreach ($bodies as $body) {
      if ($authenticate_each) {
        $responses[] = new Response(200, [], '{"access_token":"test-token"}');
      }
      $responses[] = is_array($body) ? new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR)) : $body;
    }
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(\GuzzleHttp\Middleware::history($history));
    return new PayPalSubscriptionOperations(new Client(['handler' => $stack]));
  }

  /** Read-only subscription/history/resource exchanges preceding any refund. */
  private function refundPreflight(bool $sale = FALSE): array {
    $id = $sale ? 'SALE-FIRST' : 'CAPTURE-1';
    $responses = [
      ['access_token' => 'test-token'], $this->remote('P-BASE'),
      ['access_token' => 'test-token'],
      ['transactions' => [[
        'id' => $id, 'status' => 'COMPLETED', 'time' => gmdate('c', self::NOW - 450),
        'amount_with_breakdown' => ['gross_amount' => ['currency_code' => 'USD', 'value' => '10.00']],
      ]], 'total_pages' => 1, 'total_items' => 1],
    ];
    if ($sale) {
      $responses[] = new Response(404, [], '{"name":"RESOURCE_NOT_FOUND"}');
      $responses[] = ['id' => $id, 'state' => 'completed', 'amount' => ['currency' => 'USD', 'total' => '10.00']];
    }
    else {
      $responses[] = ['id' => $id, 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '10.00']];
    }
    return $responses;
  }

  private function changes(PayPalSubscriptionOperations $operations): PlanChangeManager {
    return new PlanChangeManager($this->database, $this->entityTypeManager, $this->time, $this->manager, $operations, new \Drupal\commerce_lms_entitlements\FinancialTransitionLock($this->container->get('lock')));
  }

  private function cancellations(PayPalSubscriptionOperations $operations): \Drupal\commerce_lms_entitlements\CancellationManager {
    return new \Drupal\commerce_lms_entitlements\CancellationManager($this->database, $this->manager, $operations, $this->entityTypeManager, new \Drupal\commerce_lms_entitlements\FinancialTransitionLock($this->container->get('lock')), $this->time);
  }

  private function insertEntitlement(array $overrides = []): int {
    return (int) $this->database->insert('commerce_lms_entitlement')->fields(array_replace([
      'offer_id' => 'monthly', 'purchase_type' => 'recurring',
      'purchaser_uid' => 7, 'learner_uid' => 7, 'order_id' => 1,
      'paypal_subscription_id' => 'I-SUB', 'paypal_plan_id' => 'P-BASE',
      'status' => 'pending', 'created' => self::NOW - 500, 'changed' => self::NOW - 500,
    ], $overrides))->execute();
  }

  private function insertVipMembership(int $eid): void {
    $this->database->insert('commerce_lms_entitlement_membership')->fields([
      'eid' => $eid, 'class_id' => 23, 'uid' => 7, 'membership_created' => 1,
      'benefit' => 'vip', 'active' => 1, 'created' => self::NOW - 500,
    ])->execute();
  }

  private function remote(string $plan): array {
    return [
      'id' => 'I-SUB', 'plan_id' => $plan, 'status' => 'ACTIVE',
      'create_time' => gmdate('c', self::NOW - 500),
      'billing_info' => [
        'next_billing_time' => gmdate('c', self::NOW + 3600),
        'last_payment' => ['time' => gmdate('c', self::NOW - 100)],
      ],
    ];
  }

  private function reject(int $eid, array $remote): void {
    try {
      $this->manager->applyRemoteSubscription($this->manager->load($eid), $remote);
      self::fail('The remote subscription should have been rejected.');
    }
    catch (\DomainException) {
      // Check persisted state after the expected rejection.
    }
  }

}
