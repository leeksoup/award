<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements\Plugin\Commerce\CheckoutPane;

use CommerceGuys\Intl\Formatter\CurrencyFormatterInterface;
use Drupal\commerce_checkout\Attribute\CommerceCheckoutPane;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutPane\CheckoutPaneBase;
use Drupal\commerce_lms_entitlements\EntitlementManager;
use Drupal\commerce_lms_entitlements\SubscriptionCampaignResolver;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Validates and discloses a coupon-backed subscription campaign. */
#[CommerceCheckoutPane(
  id: 'commerce_lms_subscription_campaign',
  label: new TranslatableMarkup('Offer details'),
  default_step: 'order_information',
)]
final class SubscriptionCampaignPane extends CheckoutPaneBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    CheckoutFlowInterface $checkout_flow,
    EntityTypeManagerInterface $entity_type_manager,
    protected EntitlementManager $entitlementManager,
    protected SubscriptionCampaignResolver $campaignResolver,
    protected CurrencyFormatterInterface $currencyFormatter,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $checkout_flow, $entity_type_manager);
  }

  /** {@inheritdoc} */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition, ?CheckoutFlowInterface $checkout_flow = NULL): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $checkout_flow,
      $container->get('entity_type.manager'),
      $container->get('commerce_lms_entitlements.manager'),
      $container->get('commerce_lms_entitlements.subscription_campaign_resolver'),
      $container->get('commerce_price.currency_formatter'),
    );
  }

  /** {@inheritdoc} */
  public function isVisible(): bool {
    try {
      $offer = $this->entitlementManager->offerForOrder($this->order);
      if ($offer->getPurchaseType() === 'lifetime') {
        return TRUE;
      }
      return $offer->getPurchaseType() === 'recurring'
        && $this->order->hasField('coupons')
        && !$this->order->get('coupons')->isEmpty();
    }
    catch (\DomainException) {
      return FALSE;
    }
  }

  /** {@inheritdoc} */
  public function buildPaneForm(array $pane_form, FormStateInterface $form_state, array &$complete_form): array {
    try {
      $offer = $this->entitlementManager->offerForOrder($this->order);
      if ($offer->getPurchaseType() === 'lifetime') {
        $total = $this->order->getTotalPrice();
        $pane_form['summary'] = [
          '#type' => 'item',
          '#title' => $offer->label(),
          '#markup' => $total ? $this->currencyFormatter->format($total->getNumber(), $total->getCurrencyCode()) : $this->t('Price unavailable.'),
        ];
        $courses = $offer->getLifetimeCourseDescription() ?: $this->t('the courses in this offer');
        $pane_form['description'] = [
          '#markup' => $this->entitlementManager->offerIncludesVip($offer)
            ? $this->t('One-time payment. Includes @courses, and VIP live sessions.', ['@courses' => $courses])
            : $this->t('One-time payment. Includes @courses.', ['@courses' => $courses]),
        ];
        return $pane_form;
      }
      $context = $this->campaignResolver->resolve($this->order, $offer);
      if (!$context) {
        return $pane_form;
      }
      $campaign = $context['campaign'];
      $vip = $campaign->forcesVip() || ($offer->isVipEnabled() && (bool) $this->order->getData('commerce_lms_vip_selected'));
      $intro = $campaign->getIntroPrice($offer->id(), $vip);
      $variation = $this->entityTypeManager->getStorage('commerce_product_variation')->load($offer->getVariationId());
      $regular = $variation?->getPrice();
      if ($vip && $regular) {
        $regular = $regular->add(new \Drupal\commerce_price\Price($offer->getVipSurchargeNumber(), $offer->getVipSurchargeCurrency()));
      }
      $vip_message = $this->t('VIP not included.');
      if ($vip) {
        $vip_message = $this->t('VIP included.');
      }
      elseif ($offer->isVipEnabled()) {
        $vip_message = $this->t('Add VIP using the checkbox below.');
      }
      $arguments = [
        '@intro' => $intro ? $this->currencyFormatter->format($intro->getNumber(), $intro->getCurrencyCode()) : $this->t('Invalid introductory price'),
        '@regular' => $regular ? $this->currencyFormatter->format($regular->getNumber(), $regular->getCurrencyCode()) : $this->t('Invalid regular price'),
        '@vip' => $vip_message,
      ];
      $cycles = $campaign->getIntroCycles($offer->id());
      if ($offer->getBillingInterval() === 'monthly') {
        $summary = $this->formatPlural($cycles,
          '@intro for the first monthly payment, then @regular/month. @vip',
          '@intro/month for the first @count payments, then @regular/month. @vip',
          $arguments,
        );
      }
      else {
        $summary = $this->formatPlural($cycles,
          '@intro for the first year, then @regular/year. @vip',
          '@intro/year for the first @count payments, then @regular/year. @vip',
          $arguments,
        );
      }
      $pane_form['summary'] = [
        '#type' => 'item',
        '#title' => $campaign->label(),
        '#markup' => $summary,
      ];
      $pane_form['terms'] = [
        '#type' => 'details',
        '#title' => $this->t('Offer terms'),
        '#open' => FALSE,
        'text' => ['#plain_text' => $campaign->getTerms()],
      ];
    }
    catch (\DomainException $e) {
      $pane_form['error'] = [
        '#type' => 'item',
        '#title' => $this->t('Coupon problem'),
        '#plain_text' => $e->getMessage(),
      ];
    }
    return $pane_form;
  }

  /** {@inheritdoc} */
  public function validatePaneForm(array &$pane_form, FormStateInterface $form_state, array &$complete_form): void {
    try {
      $offer = $this->entitlementManager->offerForOrder($this->order);
      if ($offer->getPurchaseType() === 'recurring') {
        $this->campaignResolver->selectPlan($this->order, $offer);
      }
    }
    catch (\DomainException $e) {
      $form_state->setError($pane_form, $e->getMessage());
    }
  }

}
