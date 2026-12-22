<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Unit;

use CommerceGuys\Intl\Currency\CurrencyRepository;
use CommerceGuys\Intl\Formatter\CurrencyFormatter;
use CommerceGuys\Intl\NumberFormat\NumberFormatRepository;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface;
use Drupal\commerce_lms_entitlements\Entity\LmsOffer;
use Drupal\commerce_lms_entitlements\Entity\LmsSubscriptionCampaign;
use Drupal\commerce_lms_entitlements\EntitlementManager;
use Drupal\commerce_lms_entitlements\Plugin\Commerce\CheckoutPane\SubscriptionCampaignPane;
use Drupal\commerce_lms_entitlements\Plugin\Commerce\CheckoutPane\VipUpgradePane;
use Drupal\commerce_lms_entitlements\Plugin\Commerce\PromotionOffer\LmsSubscriptionCampaignOffer;
use Drupal\commerce_lms_entitlements\SubscriptionCampaignResolver;
use Drupal\commerce_lms_entitlements\VipOrderProcessor;
use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\PriceSplitter;
use Drupal\commerce_price\Entity\CurrencyInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\Rounder;
use Drupal\commerce_promotion\Entity\CouponInterface;
use Drupal\commerce_promotion\Entity\PromotionInterface;
use Drupal\Core\Config\Entity\ConfigEntityType;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Form\FormState;
use Drupal\Tests\UnitTestCase;

/** Tests checkbox refresh against real VIP and campaign price processors. */
final class VipCheckoutRefreshTest extends UnitTestCase {

  private LmsOffer $offer;
  private LmsSubscriptionCampaign $campaign;
  private OrderInterface $order;
  private VipUpgradePane $pane;
  private SubscriptionCampaignPane $summary;
  private SubscriptionCampaignResolver $resolver;
  private array $data = [];
  private array $fees = [];
  private array $discounts = [];
  private array $coupons = [];
  private int $saves = 0;
  private string $orderState = 'draft';
  private string $refreshState = '';

  protected function setUp(): void {
    parent::setUp();
    $this->offer = new LmsOffer([
      'id' => 'monthly', 'variation_id' => 1, 'vip_enabled' => TRUE,
      'vip_surcharge_number' => '12', 'vip_surcharge_currency' => 'USD',
      'paypal_sandbox_plan_id' => 'P-BASE', 'paypal_sandbox_vip_plan_id' => 'P-VIP',
    ], 'commerce_lms_offer');
    $this->campaign = new LmsSubscriptionCampaign([
      'id' => 'intro', 'status' => TRUE, 'label' => '30% introductory offer',
      'behavior' => LmsSubscriptionCampaign::BEHAVIOR_INTRO_DISCOUNT,
      'offer_mappings' => [
        'monthly' => ['intro_cycles' => 12, 'base_intro_number' => '13.30', 'base_intro_currency' => 'USD', 'vip_intro_number' => '21.70', 'vip_intro_currency' => 'USD', 'paypal_sandbox_base_plan_id' => 'P-MONTH', 'paypal_sandbox_vip_plan_id' => 'P-MONTH-VIP'],
        'annual' => ['intro_cycles' => 1, 'base_intro_number' => '137.90', 'base_intro_currency' => 'USD', 'vip_intro_number' => '226.80', 'vip_intro_currency' => 'USD', 'paypal_sandbox_base_plan_id' => 'P-YEAR', 'paypal_sandbox_vip_plan_id' => 'P-YEAR-VIP'],
      ],
    ], LmsSubscriptionCampaign::ENTITY_TYPE_ID);
    $offer_storage = $this->createMock(EntityStorageInterface::class);
    $offer_storage->method('loadByProperties')->willReturnCallback(fn () => [$this->offer]);
    $campaign_storage = $this->createMock(EntityStorageInterface::class);
    $campaign_storage->method('load')->willReturn($this->campaign);
    $variation_storage = $this->createMock(EntityStorageInterface::class);
    $variation_storage->method('load')->willReturnCallback(fn () => new class($this->basePrice()) {
      public function __construct(private Price $price) {}
      public function getPrice(): Price { return $this->price; }
    });
    $currency = $this->createMock(CurrencyInterface::class);
    $currency->method('getFractionDigits')->willReturn(2);
    $currency_storage = $this->createMock(EntityStorageInterface::class);
    $currency_storage->method('load')->willReturn($currency);
    $class = new class {
      public function id(): int { return 42; }
      public function bundle(): string { return 'lms_class'; }
    };
    $course = new class($class) {
      public function __construct(private object $class) {}
      public function bundle(): string { return 'lms_course'; }
      public function getRelationships(string $plugin): array {
        return [new class($this->class) {
          public function __construct(private object $class) {}
          public function getEntity(): object { return $this->class; }
        }];
      }
    };
    $groups = $this->createMock(EntityStorageInterface::class);
    $groups->method('load')->willReturnCallback(static fn ($id) => (int) $id === 10 ? $course : $class);
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->willReturnMap([
      ['commerce_lms_offer', $offer_storage], [LmsSubscriptionCampaign::ENTITY_TYPE_ID, $campaign_storage],
      ['commerce_product_variation', $variation_storage], ['commerce_currency', $currency_storage],
      ['group', $groups],
    ]);
    $etm->method('getDefinition')->willReturnCallback(static fn ($id) => new ConfigEntityType(['id' => $id, 'entity_keys' => ['id' => 'id', 'label' => 'label']]));
    $manager = (new \ReflectionClass(EntitlementManager::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(EntitlementManager::class, 'entityTypeManager'))->setValue($manager, $etm);
    (new \ReflectionProperty(EntitlementManager::class, 'configFactory'))->setValue($manager, $this->getConfigFactoryStub([
      'commerce_lms_entitlements.vip' => ['hub_course_id' => 10, 'hub_class_id' => 42],
    ]));
    $this->resolver = new SubscriptionCampaignResolver($etm);
    $formatter = new CurrencyFormatter(new NumberFormatRepository(), new CurrencyRepository(), ['locale' => 'en-US', 'maximum_fraction_digits' => 6, 'rounding_mode' => 'none']);
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $etm);
    $container->set('commerce_lms_entitlements.manager', $manager);
    $container->set('commerce_lms_entitlements.subscription_campaign_resolver', $this->resolver);
    $container->set('commerce_price.currency_formatter', $formatter);
    $rounder = new Rounder($etm);
    $container->set('commerce_price.rounder', $rounder);
    $container->set('commerce_order.price_splitter', new PriceSplitter($etm, $rounder));
    $container->set('plugin.manager.commerce_adjustment_type', new class {
      public function getDefinitions(): array { return ['promotion' => ['label' => 'Promotion'], 'fee' => ['label' => 'Fee']]; }
    });
    \Drupal::setContainer($container);
    $promotion_offer = LmsSubscriptionCampaignOffer::create($container, ['campaign_id' => 'intro'], 'lms_subscription_campaign', ['entity_type' => 'commerce_order']);
    $promotion = $this->createMock(PromotionInterface::class);
    $promotion->method('getOffer')->willReturn($promotion_offer);
    $promotion->method('isEnabled')->willReturn(TRUE);
    $promotion->method('id')->willReturn('1');
    $promotion->method('uuid')->willReturn('promotion-uuid');
    $promotion->method('getDisplayName')->willReturn('30% off');
    $coupon = $this->createMock(CouponInterface::class);
    $coupon->method('getPromotion')->willReturn($promotion);
    $coupon->method('getPromotionId')->willReturn('1');
    $coupon->method('uuid')->willReturn('coupon-uuid');
    $this->coupons = [$coupon];
    $references = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $references->method('referencedEntities')->willReturnCallback(fn () => $this->coupons);
    $item = $this->createMock(OrderItemInterface::class);
    $item->method('getPurchasedEntityId')->willReturn('1');
    $item->method('getQuantity')->willReturn('1');
    $item->method('getTotalPrice')->willReturnCallback(fn () => $this->basePrice());
    $item->method('id')->willReturn('1');
    $item->method('addAdjustment')->willReturnCallback(function (Adjustment $adjustment): void { $this->discounts[] = $adjustment; });
    $this->order = $this->createMock(OrderInterface::class);
    $this->order->method('getItems')->willReturn([$item]);
    $this->order->method('getEntityTypeId')->willReturn('commerce_order');
    $this->order->method('hasField')->with('coupons')->willReturn(TRUE);
    $this->order->method('get')->with('coupons')->willReturn($references);
    $this->order->method('getData')->willReturnCallback(fn ($key) => $this->data[$key] ?? NULL);
    $this->order->method('setData')->willReturnCallback(function ($key, $value): OrderInterface {
      $this->data[$key] = $value;
      return $this->order;
    });
    $this->order->method('getState')->willReturnCallback(fn () => new class($this->orderState) {
      public function __construct(private string $id) {}
      public function getId(): string { return $this->id; }
    });
    $this->order->method('setRefreshState')->willReturnCallback(function ($state): OrderInterface {
      $this->refreshState = $state;
      return $this->order;
    });
    $this->order->method('getSubtotalPrice')->willReturnCallback(fn () => $this->basePrice());
    $this->order->method('getTotalPrice')->willReturnCallback(function (): Price {
      $total = $this->basePrice();
      foreach (array_merge($this->fees, $this->discounts) as $adjustment) {
        $total = $total->add($adjustment->getAmount());
      }
      return $total;
    });
    $this->order->method('getAdjustments')->willReturnCallback(fn () => $this->fees);
    $this->order->method('addAdjustment')->willReturnCallback(function (Adjustment $adjustment): void { $this->fees[] = $adjustment; });
    $this->order->method('removeAdjustment')->willReturnCallback(function (Adjustment $adjustment): void {
      $this->fees = array_filter($this->fees, static fn ($fee) => $fee !== $adjustment);
    });
    $processor = new VipOrderProcessor($manager, $this->resolver);
    // Model the processors invoked by Commerce's REFRESH_ON_SAVE order storage.
    $this->order->method('save')->willReturnCallback(function () use ($processor, $promotion_offer, $promotion): int {
      self::assertSame(OrderInterface::REFRESH_ON_SAVE, $this->refreshState);
      $this->saves++;
      $this->discounts = [];
      $processor->process($this->order);
      if ($this->coupons) {
        $promotion_offer->apply($this->order, $promotion);
      }
      return 2;
    });
    $flow = $this->createMock(CheckoutFlowInterface::class);
    $flow->method('getOrder')->willReturn($this->order);
    $flow->method('getSteps')->willReturn(['order_information' => ['label' => 'Order information']]);
    $definition = ['default_step' => 'order_information', 'wrapper_element' => 'fieldset'];
    $this->pane = VipUpgradePane::create($container, [], 'commerce_lms_vip_upgrade', $definition, $flow);
    $this->pane->setStringTranslation($this->getStringTranslationStub());
    $this->summary = SubscriptionCampaignPane::create($container, [], 'commerce_lms_subscription_campaign', $definition, $flow);
    $this->summary->setStringTranslation($this->getStringTranslationStub());
  }

  public function testRepeatedMonthlyToggleUpdatesTotalsMessageAndPlan(): void {
    foreach ([TRUE, TRUE, FALSE, TRUE, FALSE] as $selected) {
      $this->toggle($selected);
      self::assertSame($selected, $this->data['commerce_lms_vip_selected']);
      self::assertSame(0, $this->order->getTotalPrice()->compareTo(new Price($selected ? '21.70' : '13.30', 'USD')));
      self::assertCount($selected ? 1 : 0, $this->fees);
      self::assertCount(1, $this->discounts);
      $selection = $this->resolver->selectPlan($this->order, $this->offer);
      self::assertSame($selected ? 'P-MONTH-VIP' : 'P-MONTH', $selection->planId);
      $form = [];
      $summary = $this->summary->buildPaneForm([], new FormState(), $form);
      self::assertStringContainsString($selected ? '$21.70/month' : '$13.30/month', (string) $summary['summary']['#markup']);
      self::assertStringContainsString($selected ? 'VIP included.' : 'Add VIP using the checkbox below.', (string) $summary['summary']['#markup']);
    }
  }

  public function testAnnualToggleAndCombinedVipDescription(): void {
    $this->offer->set('id', 'annual');
    $this->offer->set('billing_interval', 'annual');
    $this->offer->set('vip_surcharge_number', '127');
    $this->toggle(TRUE);
    self::assertSame(0, $this->order->getTotalPrice()->compareTo(new Price('226.80', 'USD')));
    self::assertSame('P-YEAR-VIP', $this->resolver->selectPlan($this->order, $this->offer)->planId);
    $form = [];
    $pane = $this->pane->buildPaneForm(['#parents' => ['vip']], new FormState(), $form);
    self::assertStringContainsString('$226.80 for the first year, then $324.00/year', (string) $pane['selected']['#description']);
    self::assertStringNotContainsString('Adds', (string) $pane['selected']['#description']);
    $this->toggle(FALSE);
    self::assertSame(0, $this->order->getTotalPrice()->compareTo(new Price('137.90', 'USD')));
    self::assertSame('P-YEAR', $this->resolver->selectPlan($this->order, $this->offer)->planId);
  }

  public function testUnrelatedAjaxDoesNotChangeVip(): void {
    $state = new FormState();
    $state->setTriggeringElement(['#parents' => ['coupon', 'apply']]);
    $element = ['#parents' => ['vip', 'selected']];
    $form = [];
    $this->pane->refreshSelection($element, $state, $form);
    self::assertSame(0, $this->saves);
    self::assertFalse($state->isRebuilding());
  }

  public function testCachedCallbackUsesCurrentCheckoutOrderAfterCouponChange(): void {
    // A cached pane callback can retain an old order object even though its
    // checkout flow has restored the current order from storage on wakeup.
    // Reading or saving this stale copy must never be needed for the refresh.
    $stale_order = $this->createMock(OrderInterface::class);
    $stale_order->expects(self::never())->method('getItems');
    $stale_order->expects(self::never())->method('save');
    (new \ReflectionProperty(\Drupal\commerce_checkout\Plugin\Commerce\CheckoutPane\CheckoutPaneBase::class, 'order'))->setValue($this->pane, $stale_order);
    // Start with the paid-tier checkbox selected before applying a coupon.
    // The flow's current order already has the newly applied campaign coupon.
    $this->data['commerce_lms_vip_selected'] = TRUE;
    $state = (new FormState())->setValues(['vip' => ['selected' => 0]]);
    $element = ['#parents' => ['vip', 'selected']];
    $state->setTriggeringElement($element);
    $form = [];
    $this->pane->refreshSelection($element, $state, $form);
    self::assertFalse($this->data['commerce_lms_vip_selected']);
    self::assertSame(0, $this->order->getTotalPrice()->compareTo(new Price('13.30', 'USD')));
    self::assertSame('P-MONTH', $this->resolver->selectPlan($this->order, $this->offer)->planId);
  }

  public function testSerializedCallbackRestoresInjectedServices(): void {
    $container = \Drupal::getContainer();
    $container->set(\Drupal\Component\DependencyInjection\ReverseContainer::class, new \Drupal\Component\DependencyInjection\ReverseContainer($container));
    // Keep closure-backed doubles out of the serialized graph while exercising
    // Drupal's actual inherited __sleep()/__wakeup() dependency restoration.
    $flow = (new \ReflectionProperty(\Drupal\commerce_checkout\Plugin\Commerce\CheckoutPane\CheckoutPaneBase::class, 'checkoutFlow'))->getValue($this->pane);
    $container->set('test.checkout_flow', $flow);
    $container->set('test.checkout_order', $this->order);
    $container->set('string_translation', $this->getStringTranslationStub());
    $this->pane->setStringTranslation($container->get('string_translation'));
    $form = [];
    $built = $this->pane->buildPaneForm(['#parents' => ['vip']], new FormState(), $form);
    [$restored_pane, $method] = unserialize(serialize($built['selected']['#element_validate'][0]));
    self::assertInstanceOf(VipUpgradePane::class, $restored_pane);
    foreach ([TRUE, FALSE] as $selected) {
      $state = (new FormState())->setValues(['vip' => ['selected' => (int) $selected]]);
      $element = ['#parents' => ['vip', 'selected']];
      $state->setTriggeringElement($element);
      $restored_pane->$method($element, $state, $form);
      $rebuilt = $restored_pane->buildPaneForm(['#parents' => ['vip']], $state, $form);
      self::assertSame($selected, $this->data['commerce_lms_vip_selected']);
      self::assertStringContainsString('$21.70/month', (string) $rebuilt['selected']['#description']);
      self::assertSame($selected ? 'P-MONTH-VIP' : 'P-MONTH', $this->resolver->selectPlan($this->order, $this->offer)->planId);
    }
  }

  public function testSubmittedCheckboxDoesNotRunAjaxRefresh(): void {
    $state = (new FormState())->setSubmitted();
    $element = ['#parents' => ['vip', 'selected']];
    $state->setTriggeringElement($element);
    $form = [];
    $this->pane->refreshSelection($element, $state, $form);
    self::assertSame(0, $this->saves);
  }

  public function testNormalSubmitUsesSamePricingPathWithoutJavascript(): void {
    $state = (new FormState())->setValues(['vip' => ['selected' => 1]]);
    $pane = ['#parents' => ['vip']];
    $form = [];
    $this->pane->submitPaneForm($pane, $state, $form);
    self::assertSame('P-MONTH-VIP', $this->resolver->selectPlan($this->order, $this->offer)->planId);
    $state->setValue(['vip', 'selected'], 0);
    $this->pane->submitPaneForm($pane, $state, $form);
    self::assertSame('P-MONTH', $this->resolver->selectPlan($this->order, $this->offer)->planId);
  }

  public function testCouponRemovalRestoresStandardVipPrice(): void {
    $this->toggle(TRUE);
    $this->coupons = [];
    $this->toggle(TRUE);
    self::assertSame(0, $this->order->getTotalPrice()->compareTo(new Price('31', 'USD')));
    self::assertSame('P-VIP', $this->resolver->selectPlan($this->order, $this->offer)->planId);
    $this->toggle(FALSE);
    self::assertSame(0, $this->order->getTotalPrice()->compareTo(new Price('19', 'USD')));
  }

  public function testForcedVipCannotBeUnchecked(): void {
    $this->campaign->set('behavior', LmsSubscriptionCampaign::BEHAVIOR_FREE_VIP_LAUNCH);
    $mappings = $this->campaign->get('offer_mappings');
    $mappings['monthly']['vip_intro_number'] = '13.30';
    $this->campaign->set('offer_mappings', $mappings);
    $this->toggle(FALSE);
    self::assertTrue($this->data['commerce_lms_vip_selected']);
    self::assertCount(0, $this->fees);
    $form = [];
    $pane = $this->pane->buildPaneForm(['#parents' => ['vip']], new FormState(), $form);
    self::assertTrue($pane['selected']['#disabled']);
    self::assertTrue($pane['selected']['#default_value']);
    self::assertSame('P-MONTH-VIP', $this->resolver->selectPlan($this->order, $this->offer)->planId);
  }

  public function testCompletedOrdersCannotBeChanged(): void {
    $this->orderState = 'completed';
    $this->toggle(TRUE);
    self::assertSame(0, $this->saves);
    self::assertArrayNotHasKey('commerce_lms_vip_selected', $this->data);
  }

  public function testLifetimeDetailsWithVipMappingAndCoupon(): void {
    $this->offer->set('purchase_type', 'lifetime');
    $this->offer->set('lifetime_course_description', 'all Equipped bundle courses, future course additions');
    $this->offer->set('course_class_map', [['course_id' => 10, 'class_id' => 42]]);
    $this->discounts[] = new Adjustment(['type' => 'promotion', 'label' => '30% off', 'amount' => new Price('-5.70', 'USD')]);
    // The disclosure must not resolve a subscription campaign or PayPal plan.
    $this->campaign->set('status', FALSE);
    self::assertTrue($this->summary->isVisible());
    $state = new FormState();
    $form = [];
    $pane = $this->summary->buildPaneForm([], $state, $form);
    self::assertSame('One-time payment. Includes all Equipped bundle courses, future course additions, and VIP live sessions.', (string) $pane['description']['#markup']);
    self::assertSame('$13.30', (string) $pane['summary']['#markup']);
    self::assertArrayNotHasKey('terms', $pane);
    $this->summary->validatePaneForm($pane, $state, $form);
    self::assertSame([], $state->getErrors());
  }

  public function testLifetimeDetailsWithoutCouponUseGenericCopyAndNoVip(): void {
    $this->offer->set('purchase_type', 'lifetime');
    $this->coupons = [];
    self::assertTrue($this->summary->isVisible());
    $form = [];
    $pane = $this->summary->buildPaneForm([], new FormState(), $form);
    self::assertSame('One-time payment. Includes the courses in this offer.', (string) $pane['description']['#markup']);
    self::assertFalse($this->pane->isVisible());
  }

  public function testLifetimeDescriptionEscapesConfiguredText(): void {
    $this->offer->set('purchase_type', 'lifetime');
    $this->offer->set('lifetime_course_description', '<script>alert(1)</script>');
    $form = [];
    $pane = $this->summary->buildPaneForm([], new FormState(), $form);
    self::assertStringNotContainsString('<script>', (string) $pane['description']['#markup']);
    self::assertStringContainsString('&lt;script&gt;', (string) $pane['description']['#markup']);
  }

  public function testLifetimeDisclosureSurvivesSerialization(): void {
    $this->offer->set('purchase_type', 'lifetime');
    $container = \Drupal::getContainer();
    $container->set(\Drupal\Component\DependencyInjection\ReverseContainer::class, new \Drupal\Component\DependencyInjection\ReverseContainer($container));
    $flow = (new \ReflectionProperty(\Drupal\commerce_checkout\Plugin\Commerce\CheckoutPane\CheckoutPaneBase::class, 'checkoutFlow'))->getValue($this->summary);
    $container->set('test.checkout_flow', $flow);
    $container->set('test.checkout_order', $this->order);
    $container->set('string_translation', $this->getStringTranslationStub());
    $this->summary->setStringTranslation($container->get('string_translation'));
    $restored = unserialize(serialize($this->summary));
    self::assertTrue($restored->isVisible());
    $form = [];
    $pane = $restored->buildPaneForm([], new FormState(), $form);
    self::assertSame('$19.00', (string) $pane['summary']['#markup']);
  }

  private function basePrice(): Price {
    return new Price($this->offer->id() === 'annual' ? '197' : '19', 'USD');
  }

  private function toggle(bool $selected): void {
    $state = (new FormState())->setValues(['vip' => ['selected' => (int) $selected]]);
    // Required learner/billing fields are intentionally absent during refresh.
    $form = [];
    $pane = $this->pane->buildPaneForm(['#parents' => ['vip']], $state, $form);
    $element = $pane['selected'] + ['#parents' => ['vip', 'selected']];
    self::assertSame([['vip', 'selected']], $element['#limit_validation_errors']);
    self::assertSame('change', $element['#ajax']['event']);
    $state->setTriggeringElement($element);
    $this->pane->refreshSelection($element, $state, $form);
    self::assertTrue($state->isRebuilding());
  }

}
