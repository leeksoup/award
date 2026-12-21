<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements\Plugin\Commerce\PromotionOffer;

use Drupal\commerce_lms_entitlements\EntitlementManager;
use Drupal\commerce_lms_entitlements\Entity\LmsOffer;
use Drupal\commerce_lms_entitlements\Entity\LmsSubscriptionCampaign;
use Drupal\commerce_lms_entitlements\SubscriptionCampaignResolver;
use Drupal\commerce_order\Adjustment;
use Drupal\commerce_price\Calculator;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_promotion\Attribute\CommercePromotionOffer;
use Drupal\commerce_promotion\Entity\PromotionInterface;
use Drupal\commerce_promotion\Plugin\Commerce\PromotionOffer\OrderPromotionOfferBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Applies curated subscription prices and optional lifetime coupon discounts. */
#[CommercePromotionOffer(
  id: SubscriptionCampaignResolver::OFFER_PLUGIN_ID,
  label: new TranslatableMarkup('LMS subscription campaign'),
  entity_type: 'commerce_order',
)]
final class LmsSubscriptionCampaignOffer extends OrderPromotionOfferBase {

  protected EntityTypeManagerInterface $entityTypeManager;

  protected EntitlementManager $entitlementManager;

  protected SubscriptionCampaignResolver $campaignResolver;

  /** {@inheritdoc} */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->entitlementManager = $container->get('commerce_lms_entitlements.manager');
    $instance->campaignResolver = $container->get('commerce_lms_entitlements.subscription_campaign_resolver');
    return $instance;
  }

  /** {@inheritdoc} */
  public function defaultConfiguration(): array {
    return ['campaign_id' => '', 'lifetime_offer_ids' => [], 'lifetime_percentage' => '0'] + parent::defaultConfiguration();
  }

  /** {@inheritdoc} */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildConfigurationForm($form, $form_state);
    $options = [];
    foreach ($this->entityTypeManager->getStorage(LmsSubscriptionCampaign::ENTITY_TYPE_ID)->loadMultiple() as $campaign) {
      if ($campaign instanceof LmsSubscriptionCampaign && $campaign->status()) {
        $options[$campaign->id()] = $campaign->label();
      }
    }
    $form['campaign_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Subscription campaign'),
      '#options' => $options,
      '#empty_option' => $this->t('- Select -'),
      '#default_value' => $this->configuration['campaign_id'],
      '#required' => TRUE,
    ];
    $lifetime_options = [];
    foreach ($this->entityTypeManager->getStorage('commerce_lms_offer')->loadByProperties(['purchase_type' => 'lifetime']) as $offer) {
      if ($offer instanceof LmsOffer && $offer->getPurchaseType() === 'lifetime') {
        $lifetime_options[$offer->id()] = $offer->label();
      }
    }
    $form['lifetime_offer_ids'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Eligible lifetime offers'),
      '#options' => $lifetime_options,
      '#default_value' => $this->configuration['lifetime_offer_ids'],
      '#description' => $this->t('Optional: allow this same coupon to discount the selected one-time lifetime purchases.'),
    ];
    $form['lifetime_percentage'] = [
      '#type' => 'commerce_number',
      '#title' => $this->t('Lifetime percentage off'),
      '#default_value' => Calculator::multiply($this->configuration['lifetime_percentage'], '100'),
      '#min' => 0,
      '#max' => '99.99',
      '#field_suffix' => '%',
      '#description' => $this->t('Enter 30 for 30% off. Leave 0 with no lifetime offers selected to keep this promotion subscription-only.'),
    ];
    return $form;
  }

  /** {@inheritdoc} */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::validateConfigurationForm($form, $form_state);
    $values = $form_state->getValue($form['#parents']);
    $campaign_id = trim((string) ($values['campaign_id'] ?? ''));
    $campaign = $campaign_id !== ''
      ? $this->entityTypeManager->getStorage(LmsSubscriptionCampaign::ENTITY_TYPE_ID)->load($campaign_id)
      : NULL;
    if (!$campaign instanceof LmsSubscriptionCampaign || !$campaign->status()) {
      $form_state->setErrorByName('campaign_id', $this->t('Select an enabled subscription campaign.'));
    }
    $lifetime_ids = array_values(array_filter($values['lifetime_offer_ids'] ?? []));
    $percentage = trim((string) ($values['lifetime_percentage'] ?? '0'));
    if (!preg_match('/^\d+(?:\.\d+)?$/D', $percentage) || Calculator::compare($percentage, '0') < 0 || Calculator::compare($percentage, '100') >= 0) {
      $form_state->setErrorByName('lifetime_percentage', $this->t('Lifetime percentage must be at least 0 and less than 100.'));
    }
    elseif (($lifetime_ids && Calculator::compare($percentage, '0') === 0) || (!$lifetime_ids && Calculator::compare($percentage, '0') > 0)) {
      $form_state->setErrorByName('lifetime_percentage', $this->t('Select lifetime offers and a positive lifetime percentage together.'));
    }
    foreach ($lifetime_ids as $id) {
      $offer = $this->entityTypeManager->getStorage('commerce_lms_offer')->load($id);
      if (!$offer instanceof LmsOffer || $offer->getPurchaseType() !== 'lifetime') {
        $form_state->setErrorByName('lifetime_offer_ids', $this->t('Select only existing lifetime LMS offers.'));
      }
    }
  }

  /** {@inheritdoc} */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::submitConfigurationForm($form, $form_state);
    if (!$form_state->getErrors()) {
      $values = $form_state->getValue($form['#parents']);
      $this->configuration['campaign_id'] = trim((string) ($values['campaign_id'] ?? ''));
      $this->configuration['lifetime_offer_ids'] = array_values(array_filter($values['lifetime_offer_ids'] ?? []));
      $this->configuration['lifetime_percentage'] = Calculator::divide(trim((string) ($values['lifetime_percentage'] ?? '0')), '100');
    }
  }

  /** {@inheritdoc} */
  public function apply(EntityInterface $entity, PromotionInterface $promotion): void {
    $this->assertEntity($entity);
    assert($entity instanceof OrderInterface);
    try {
      $lms_offer = $this->entitlementManager->offerForOrder($entity);
      if ($lms_offer->getPurchaseType() === 'lifetime') {
        $this->applyLifetimeDiscount($entity, $promotion, $lms_offer);
        return;
      }
      if ($lms_offer->getPurchaseType() !== 'recurring') {
        return;
      }
      $context = $this->campaignResolver->resolve($entity, $lms_offer);
    }
    catch (\DomainException) {
      return;
    }
    if (!$context || $context['campaign']->id() !== $this->configuration['campaign_id']) {
      return;
    }

    $force_vip = $context['campaign']->forcesVip();
    $vip = $force_vip || ($lms_offer->isVipEnabled() && (bool) $entity->getData('commerce_lms_vip_selected'));
    $intro_price = $context['campaign']->getIntroPrice($lms_offer->id(), $vip);
    $variation = $this->entityTypeManager->getStorage('commerce_product_variation')->load($lms_offer->getVariationId());
    $regular_price = $variation?->getPrice();
    if (!$intro_price || !$regular_price || $intro_price->getCurrencyCode() !== $regular_price->getCurrencyCode()) {
      return;
    }
    if ($vip && !$force_vip) {
      if ($lms_offer->getVipSurchargeCurrency() !== $regular_price->getCurrencyCode()) {
        return;
      }
      $regular_price = $regular_price->add(new \Drupal\commerce_price\Price(
        $lms_offer->getVipSurchargeNumber(),
        $lms_offer->getVipSurchargeCurrency(),
      ));
    }
    if (!$regular_price->greaterThan($intro_price)) {
      return;
    }
    $discount = $regular_price->subtract($intro_price);
    $subtotal = $entity->getSubtotalPrice();
    if (!$subtotal || $discount->greaterThan($subtotal)) {
      return;
    }

    $amounts = $this->splitter->split($entity, $discount);
    foreach ($entity->getItems() as $order_item) {
      if (!isset($amounts[$order_item->id()])) {
        continue;
      }
      $order_item->addAdjustment(new Adjustment([
        'type' => 'promotion',
        'label' => $promotion->getDisplayName() ?: $this->t('Subscription introductory discount'),
        'amount' => $amounts[$order_item->id()]->multiply('-1'),
        'source_id' => $promotion->id(),
      ]));
    }
  }

  /** Applies a coupon-scoped one-time discount to explicitly selected offers. */
  private function applyLifetimeDiscount(OrderInterface $order, PromotionInterface $promotion, LmsOffer $offer): void {
    $percentage = (string) $this->configuration['lifetime_percentage'];
    if (!preg_match('/^\d+(?:\.\d+)?$/D', $percentage)
      || Calculator::compare($percentage, '0') <= 0 || Calculator::compare($percentage, '1') >= 0
      || !in_array($offer->id(), $this->configuration['lifetime_offer_ids'], TRUE)
      || !$promotion->isEnabled()) {
      return;
    }
    $campaign = $this->entityTypeManager->getStorage(LmsSubscriptionCampaign::ENTITY_TYPE_ID)->load($this->configuration['campaign_id']);
    if (!$campaign instanceof LmsSubscriptionCampaign || !$campaign->status() || !$order->hasField('coupons')) {
      return;
    }
    $coupons = $order->get('coupons')->referencedEntities();
    if (count($coupons) !== 1 || (string) reset($coupons)->getPromotionId() !== (string) $promotion->id()) {
      return;
    }
    $subtotal = $order->getSubtotalPrice();
    $total = $order->getTotalPrice();
    if (!$subtotal || !$subtotal->isPositive() || !$total || $total->getCurrencyCode() !== $subtotal->getCurrencyCode()) {
      return;
    }
    $discount = $this->rounder->round($subtotal->multiply($percentage));
    // Lifetime fulfillment requires an actual completed payment. Do not turn
    // a stacked or very small order into a zero/negative payment checkout.
    if (!$discount->isPositive() || !$discount->lessThan($total)) {
      return;
    }
    $amounts = $this->splitter->split($order, $discount, $percentage);
    foreach ($order->getItems() as $item) {
      if (isset($amounts[$item->id()])) {
        $item->addAdjustment(new Adjustment([
          'type' => 'promotion',
          'label' => $promotion->getDisplayName() ?: $this->t('Lifetime discount'),
          'amount' => $amounts[$item->id()]->multiply('-1'),
          'percentage' => $percentage,
          'source_id' => $promotion->id(),
        ]));
      }
    }
  }

}
