<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Unit;

use Drupal\commerce_lms_entitlements\Entity\LmsOffer;
use Drupal\commerce_lms_entitlements\Entity\LmsSubscriptionCampaign;
use Drupal\commerce_lms_entitlements\EntitlementManager;
use Drupal\commerce_lms_entitlements\Plugin\Commerce\PromotionOffer\LmsSubscriptionCampaignOffer;
use Drupal\commerce_lms_entitlements\SubscriptionCampaignResolver;
use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\PriceSplitter;
use Drupal\commerce_price\Entity\CurrencyInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_price\Rounder;
use Drupal\commerce_promotion\Entity\CouponInterface;
use Drupal\commerce_promotion\Entity\PromotionInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Form\FormState;
use Drupal\Tests\UnitTestCase;
use Drupal\Core\DependencyInjection\ContainerBuilder;

/**
 * Tests one coupon's separate subscription and lifetime pricing paths.
 *
 * @group commerce_lms_entitlements
 */
final class LmsSubscriptionCampaignOfferTest extends UnitTestCase {

  private LmsSubscriptionCampaignOffer $plugin;
  private LmsSubscriptionCampaign $campaign;
  private EntityTypeManagerInterface $entityTypes;
  private SubscriptionCampaignResolver $resolver;
  private array $offers;
  private array $adjustments = [];
  private array $coupons = [];
  private string $selected = 'lifetime';
  private bool $vip = FALSE;
  private bool $enabled = TRUE;
  private int $itemCount = 1;
  private string $quantity = '1';
  private ?int $variationOverride = NULL;
  private string $currency = 'USD';
  private string $lifetimePrice = '100';
  private ?Price $totalOverride = NULL;
  private OrderInterface $order;
  private OrderItemInterface $item;
  private PromotionInterface $promotion;

  protected function setUp(): void {
    parent::setUp();
    $this->offers = [
      'monthly' => new LmsOffer(['id' => 'monthly', 'label' => 'Monthly', 'variation_id' => 12, 'purchase_type' => 'recurring', 'vip_enabled' => TRUE, 'vip_surcharge_number' => '12'], 'commerce_lms_offer'),
      'annual' => new LmsOffer(['id' => 'annual', 'label' => 'Annual', 'variation_id' => 13, 'purchase_type' => 'recurring', 'vip_enabled' => TRUE, 'vip_surcharge_number' => '127'], 'commerce_lms_offer'),
      'lifetime' => new LmsOffer(['id' => 'lifetime', 'label' => 'Lifetime', 'variation_id' => 14, 'purchase_type' => 'lifetime'], 'commerce_lms_offer'),
      'other_lifetime' => new LmsOffer(['id' => 'other_lifetime', 'label' => 'Other lifetime', 'variation_id' => 15, 'purchase_type' => 'lifetime'], 'commerce_lms_offer'),
    ];
    $this->campaign = new LmsSubscriptionCampaign([
      'id' => 'intro_30', 'label' => '30% introductory discount', 'status' => TRUE,
      'behavior' => LmsSubscriptionCampaign::BEHAVIOR_INTRO_DISCOUNT,
      'offer_mappings' => [
        'monthly' => ['intro_cycles' => 12, 'base_intro_number' => '13.30', 'base_intro_currency' => 'USD', 'vip_intro_number' => '21.70', 'vip_intro_currency' => 'USD', 'paypal_sandbox_base_plan_id' => 'P-MONTH', 'paypal_sandbox_vip_plan_id' => 'P-MONTH-VIP'],
        'annual' => ['intro_cycles' => 1, 'base_intro_number' => '137.90', 'base_intro_currency' => 'USD', 'vip_intro_number' => '226.80', 'vip_intro_currency' => 'USD', 'paypal_sandbox_base_plan_id' => 'P-YEAR', 'paypal_sandbox_vip_plan_id' => 'P-YEAR-VIP'],
      ],
    ], LmsSubscriptionCampaign::ENTITY_TYPE_ID);
    $offer_storage = $this->createMock(EntityStorageInterface::class);
    $offer_storage->method('load')->willReturnCallback(fn ($id) => $this->offers[$id] ?? NULL);
    $offer_storage->method('loadByProperties')->willReturnCallback(function (array $properties): array {
      return array_filter($this->offers, static function (LmsOffer $offer) use ($properties): bool {
        return isset($properties['variation_id'])
          ? $offer->getVariationId() === (int) $properties['variation_id']
          : $offer->getPurchaseType() === ($properties['purchase_type'] ?? '');
      });
    });
    $campaign_storage = $this->createMock(EntityStorageInterface::class);
    $campaign_storage->method('load')->willReturnCallback(fn ($id) => $id === 'intro_30' ? $this->campaign : NULL);
    $campaign_storage->method('loadMultiple')->willReturnCallback(fn () => [$this->campaign]);
    $variation_storage = $this->createMock(EntityStorageInterface::class);
    $variation_storage->method('load')->willReturnCallback(function ($id): object {
      return new class($id === 12 ? new Price('19', 'USD') : new Price('197', 'USD')) {
        public function __construct(private Price $price) {}
        public function getPrice(): Price { return $this->price; }
      };
    });
    $currency_storage = $this->createMock(EntityStorageInterface::class);
    $usd = $this->createMock(CurrencyInterface::class);
    $usd->method('getFractionDigits')->willReturn(2);
    $jpy = $this->createMock(CurrencyInterface::class);
    $jpy->method('getFractionDigits')->willReturn(0);
    $currency_storage->method('load')->willReturnCallback(static fn ($id) => $id === 'JPY' ? $jpy : $usd);
    $this->entityTypes = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityTypes->method('getDefinition')->willReturnCallback(static fn ($id) => new \Drupal\Core\Config\Entity\ConfigEntityType(['id' => $id, 'entity_keys' => ['id' => 'id', 'label' => 'label']]));
    $this->entityTypes->method('getStorage')->willReturnMap([
      ['commerce_lms_offer', $offer_storage], [LmsSubscriptionCampaign::ENTITY_TYPE_ID, $campaign_storage],
      ['commerce_product_variation', $variation_storage], ['commerce_currency', $currency_storage],
    ]);
    // Exercise the final manager's real read-only lookup without constructing
    // unrelated fulfillment services (including Drupal's legacy QueueFactory).
    $manager = (new \ReflectionClass(EntitlementManager::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(EntitlementManager::class, 'entityTypeManager'))->setValue($manager, $this->entityTypes);
    $this->resolver = new SubscriptionCampaignResolver($this->entityTypes);
    $rounder = new Rounder($this->entityTypes);
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $this->entityTypes);
    $adjustment_types = new class {
      public function getDefinitions(): array { return ['promotion' => ['label' => 'Promotion']]; }
    };
    $container->set('plugin.manager.commerce_adjustment_type', $adjustment_types);
    \Drupal::setContainer($container);
    $container->set('commerce_lms_entitlements.manager', $manager);
    $container->set('commerce_lms_entitlements.subscription_campaign_resolver', $this->resolver);
    $container->set('commerce_price.rounder', $rounder);
    $container->set('commerce_order.price_splitter', new PriceSplitter($this->entityTypes, $rounder));
    $this->plugin = LmsSubscriptionCampaignOffer::create($container, [
      'campaign_id' => 'intro_30', 'lifetime_offer_ids' => ['lifetime'], 'lifetime_percentage' => '0.3',
    ], 'lms_subscription_campaign', ['entity_type' => 'commerce_order']);
    $this->plugin->setStringTranslation($this->getStringTranslationStub());
    $this->promotion = $this->createMock(PromotionInterface::class);
    $this->promotion->method('id')->willReturn('9');
    $this->promotion->method('uuid')->willReturn('promotion-uuid');
    $this->promotion->method('isEnabled')->willReturnCallback(fn () => $this->enabled);
    $this->promotion->method('getDisplayName')->willReturn('30% off');
    $this->promotion->method('getOffer')->willReturn($this->plugin);
    $this->coupons = [$this->coupon('9')];
    $references = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $references->method('referencedEntities')->willReturnCallback(fn () => $this->coupons);
    $this->item = $this->createMock(OrderItemInterface::class);
    $this->item->method('id')->willReturn('1');
    $this->item->method('getPurchasedEntityId')->willReturnCallback(fn () => $this->variationOverride ?? $this->offers[$this->selected]->getVariationId());
    $this->item->method('getQuantity')->willReturnCallback(fn () => $this->quantity);
    $this->item->method('getTotalPrice')->willReturnCallback(fn () => $this->subtotal());
    $this->item->method('addAdjustment')->willReturnCallback(function (Adjustment $adjustment): void { $this->adjustments[] = $adjustment; });
    $this->order = $this->createMock(OrderInterface::class);
    $this->order->method('getEntityTypeId')->willReturn('commerce_order');
    $this->order->method('getItems')->willReturnCallback(fn () => array_fill(0, $this->itemCount, $this->item));
    $this->order->method('hasField')->with('coupons')->willReturn(TRUE);
    $this->order->method('get')->with('coupons')->willReturn($references);
    $this->order->method('getData')->willReturnCallback(fn ($key) => $key === 'commerce_lms_vip_selected' ? $this->vip : NULL);
    $this->order->method('getSubtotalPrice')->willReturnCallback(fn () => $this->subtotal());
    $this->order->method('getTotalPrice')->willReturnCallback(function (): Price {
      if ($this->totalOverride) { return $this->totalOverride; }
      $total = $this->subtotal();
      if ($this->vip && $this->offers[$this->selected]->getPurchaseType() === 'recurring' && !$this->campaign->forcesVip()) {
        $total = $total->add(new Price($this->offers[$this->selected]->getVipSurchargeNumber(), $this->currency));
      }
      foreach ($this->adjustments as $adjustment) { $total = $total->add($adjustment->getAmount()); }
      return $total;
    });
  }

  public function testLifetimeCouponDiscountsOnlyOnePayment(): void {
    $this->plugin->apply($this->order, $this->promotion);
    self::assertCount(1, $this->adjustments);
    self::assertSame('-30', $this->adjustments[0]->getAmount()->getNumber());
    self::assertSame('0.3', $this->adjustments[0]->getPercentage());
    self::assertSame('9', $this->adjustments[0]->getSourceId());
    self::assertSame('70', $this->order->getTotalPrice()->getNumber());
  }

  /** @dataProvider recurringProvider */
  public function testSameCouponRetainsExactRecurringPlanPricing(string $offer, bool $vip, string $amount, string $plan, int $cycles): void {
    $this->selected = $offer;
    $this->vip = $vip;
    $this->plugin->apply($this->order, $this->promotion);
    self::assertCount(1, $this->adjustments);
    self::assertSame(0, $this->order->getTotalPrice()->compareTo(new Price($amount, 'USD')));
    $selection = $this->resolver->selectPlan($this->order, $this->offers[$offer]);
    self::assertSame($plan, $selection->planId);
    self::assertSame($cycles, $selection->introCycles);
    self::assertSame($vip, $selection->vip);
    self::assertSame('intro_30', $selection->campaignId);
  }

  public static function recurringProvider(): array {
    return [
      ['monthly', FALSE, '13.30', 'P-MONTH', 12], ['monthly', TRUE, '21.70', 'P-MONTH-VIP', 12],
      ['annual', FALSE, '137.90', 'P-YEAR', 1], ['annual', TRUE, '226.80', 'P-YEAR-VIP', 1],
    ];
  }

  public function testExistingPromotionsRemainSubscriptionOnly(): void {
    $this->plugin->setConfiguration(['campaign_id' => 'intro_30']);
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
    self::assertSame([], $this->plugin->getConfiguration()['lifetime_offer_ids']);
    self::assertSame('0', $this->plugin->getConfiguration()['lifetime_percentage']);
  }

  public function testUnselectedLifetimeOfferIsNotDiscounted(): void {
    $this->selected = 'other_lifetime';
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testCouponMustBelongToThisPromotion(): void {
    $this->coupons = [$this->coupon('OTHER')];
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testCouponIsRequired(): void {
    $this->coupons = [];
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testStackedCouponsDoNotReceiveLifetimeDiscount(): void {
    $this->coupons[] = $this->coupon('OTHER');
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testDisabledPromotionDoesNotDiscount(): void {
    $this->enabled = FALSE;
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testDisabledCampaignDoesNotDiscountLifetime(): void {
    $this->campaign->setStatus(FALSE);
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  /** @dataProvider invalidPercentageProvider */
  public function testInvalidRuntimePercentageFailsClosed(string $percentage): void {
    $this->plugin->setConfiguration(['campaign_id' => 'intro_30', 'lifetime_offer_ids' => ['lifetime'], 'lifetime_percentage' => $percentage]);
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public static function invalidPercentageProvider(): array {
    return [['0'], ['-0.3'], ['1'], ['30'], ['invalid']];
  }

  /** @dataProvider roundingProvider */
  public function testDiscountUsesCurrencyRounding(string $currency, string $price, string $discount): void {
    $this->currency = $currency;
    $this->lifetimePrice = $price;
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame($discount, $this->adjustments[0]->getAmount()->getNumber());
  }

  public static function roundingProvider(): array {
    return [['USD', '19.99', '-6'], ['JPY', '1001', '-300']];
  }

  public function testDiscountCannotCreateZeroPricedCheckout(): void {
    $this->totalOverride = new Price('20', 'USD');
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testMultiItemCartIsNotDiscounted(): void {
    $this->itemCount = 2;
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testMultipleQuantityIsNotDiscounted(): void {
    $this->quantity = '2';
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testVariationWithoutLmsOfferIsNotDiscounted(): void {
    $this->variationOverride = 999;
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame([], $this->adjustments);
  }

  public function testExistingFreeVipCampaignKeepsItsPricing(): void {
    $this->selected = 'monthly';
    $this->vip = TRUE;
    $this->campaign->set('behavior', LmsSubscriptionCampaign::BEHAVIOR_FREE_VIP_LAUNCH);
    $mappings = $this->campaign->getOfferMappings();
    $mappings['monthly']['vip_intro_number'] = '13.30';
    $this->campaign->set('offer_mappings', $mappings);
    $this->plugin->apply($this->order, $this->promotion);
    self::assertSame(0, $this->order->getTotalPrice()->compareTo(new Price('13.30', 'USD')));
    $selection = $this->resolver->selectPlan($this->order, $this->offers['monthly']);
    self::assertSame('P-MONTH-VIP', $selection->planId);
    self::assertTrue($selection->vip);
    self::assertSame(12, $selection->introCycles);
  }

  public function testFormStoresDecimalPercentageAndSelectedOffers(): void {
    $form = ['#parents' => ['offer']];
    $state = new FormState();
    $state->setValues(['offer' => ['campaign_id' => 'intro_30', 'lifetime_offer_ids' => ['lifetime' => 'lifetime', 'other_lifetime' => 0], 'lifetime_percentage' => '30']]);
    $this->plugin->validateConfigurationForm($form, $state);
    self::assertSame([], $state->getErrors());
    $this->plugin->submitConfigurationForm($form, $state);
    self::assertSame('0.3', $this->plugin->getConfiguration()['lifetime_percentage']);
    self::assertSame(['lifetime'], $this->plugin->getConfiguration()['lifetime_offer_ids']);
    $build = $this->plugin->buildConfigurationForm($form, new FormState());
    self::assertSame('30', $build['lifetime_percentage']['#default_value']);
    self::assertSame(['lifetime'], $build['lifetime_offer_ids']['#default_value']);
  }

  /** @dataProvider invalidFormProvider */
  public function testInvalidLifetimeConfigurationIsRejected(array $values): void {
    $form = ['#parents' => ['offer']];
    $state = new FormState();
    $state->setValues(['offer' => $values + ['campaign_id' => 'intro_30']]);
    $this->plugin->validateConfigurationForm($form, $state);
    self::assertNotEmpty($state->getErrors());
  }

  public static function invalidFormProvider(): array {
    return [
      [['lifetime_offer_ids' => ['lifetime'], 'lifetime_percentage' => '0']],
      [['lifetime_offer_ids' => [], 'lifetime_percentage' => '30']],
      [['lifetime_offer_ids' => ['monthly'], 'lifetime_percentage' => '30']],
      [['lifetime_offer_ids' => ['missing'], 'lifetime_percentage' => '30']],
      [['lifetime_offer_ids' => ['lifetime'], 'lifetime_percentage' => '100']],
      [['lifetime_offer_ids' => ['lifetime'], 'lifetime_percentage' => 'invalid']],
    ];
  }

  private function coupon(string $promotion_id): CouponInterface {
    $coupon = $this->createMock(CouponInterface::class);
    $coupon->method('getPromotionId')->willReturn($promotion_id);
    $coupon->method('getPromotion')->willReturn($this->promotion);
    $coupon->method('uuid')->willReturn('coupon-uuid');
    return $coupon;
  }

  private function subtotal(): Price {
    return new Price(match ($this->selected) {
      'monthly' => '19', 'annual' => '197', default => $this->lifetimePrice,
    }, $this->currency);
  }

}
