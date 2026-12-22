<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements\Plugin\Commerce\CheckoutPane;

use CommerceGuys\Intl\Formatter\CurrencyFormatterInterface;
use Drupal\commerce\AjaxFormTrait;
use Drupal\commerce_checkout\Annotation\CommerceCheckoutPane;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutPane\CheckoutPaneBase;
use Drupal\commerce_lms_entitlements\EntitlementManager;
use Drupal\commerce_lms_entitlements\SubscriptionCampaignResolver;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Presents the optional VIP recurring upgrade before PayPal approval.
 *
 * @CommerceCheckoutPane(
 *   id = "commerce_lms_vip_upgrade",
 *   label = @Translation("VIP upgrade"),
 *   default_step = "order_information",
 *   weight = 25
 * )
 */
final class VipUpgradePane extends CheckoutPaneBase implements ContainerFactoryPluginInterface {

  use AjaxFormTrait;

  // Protected services are visible to PluginBase's dependency serialization.
  public function __construct(array $configuration, $plugin_id, $plugin_definition, CheckoutFlowInterface $checkout_flow, EntityTypeManagerInterface $entity_type_manager, protected EntitlementManager $manager, protected SubscriptionCampaignResolver $campaignResolver, protected CurrencyFormatterInterface $currencyFormatter) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $checkout_flow, $entity_type_manager);
  }

  /** {@inheritdoc} */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition, ?CheckoutFlowInterface $checkout_flow = NULL): static {
    return new static($configuration, $plugin_id, $plugin_definition, $checkout_flow, $container->get('entity_type.manager'), $container->get('commerce_lms_entitlements.manager'), $container->get('commerce_lms_entitlements.subscription_campaign_resolver'), $container->get('commerce_price.currency_formatter'));
  }

  /** {@inheritdoc} */
  public function isVisible(): bool {
    try {
      $offer = $this->manager->offerForOrder($this->order);
      return $offer->getPurchaseType() === 'recurring' && $offer->isVipEnabled();
    }
    catch (\DomainException) {
      return FALSE;
    }
  }

  /** {@inheritdoc} */
  public function buildPaneForm(array $pane_form, FormStateInterface $form_state, array &$complete_form): array {
    $offer = $this->manager->offerForOrder($this->order);
    $context = NULL;
    $force_vip = FALSE;
    try {
      $context = $this->campaignResolver->resolve($this->order, $offer);
      $force_vip = $context && $context['campaign']->forcesVip();
    }
    catch (\DomainException) {
      // The campaign pane reports invalid coupon configuration.
    }
    $surcharge = new Price($offer->getVipSurchargeNumber(), $offer->getVipSurchargeCurrency());
    $description = $this->t('Adds @amount per @interval billing period. Includes one live group session per calendar month.', [
      '@amount' => $this->currencyFormatter->format($surcharge->getNumber(), $surcharge->getCurrencyCode()),
      '@interval' => $offer->getBillingInterval(),
    ]);
    if ($context) {
      $campaign = $context['campaign'];
      $intro = $campaign->getIntroPrice($offer->id(), TRUE);
      $variation = $this->entityTypeManager->getStorage('commerce_product_variation')->load($offer->getVariationId());
      $regular = $variation?->getPrice()?->add($surcharge);
      if ($intro && $regular) {
        $arguments = [
          '@intro' => $this->currencyFormatter->format($intro->getNumber(), $intro->getCurrencyCode()),
          '@regular' => $this->currencyFormatter->format($regular->getNumber(), $regular->getCurrencyCode()),
        ];
        $cycles = $campaign->getIntroCycles($offer->id());
        if ($offer->getBillingInterval() === 'monthly') {
          $description = $this->formatPlural($cycles,
            'With VIP: @intro for the first monthly payment, then @regular/month. Includes one live group session per calendar month.',
            'With VIP: @intro/month for the first @count payments, then @regular/month. Includes one live group session per calendar month.',
            $arguments,
          );
        }
        else {
          $description = $this->formatPlural($cycles,
            'With VIP: @intro for the first year, then @regular/year. Includes one live group session per calendar month.',
            'With VIP: @intro/year for the first @count payments, then @regular/year. Includes one live group session per calendar month.',
            $arguments,
          );
        }
      }
    }
    $pane_form['selected'] = [
      '#type' => 'checkbox',
      '#title' => $force_vip ? $this->t('VIP live-session upgrade included') : $this->t('Add the VIP live-session upgrade'),
      '#description' => $description,
      '#default_value' => $force_vip || (bool) $this->order->getData('commerce_lms_vip_selected'),
      '#disabled' => $force_vip,
      '#ajax' => [
        'callback' => [static::class, 'ajaxRefreshForm'],
        'event' => 'change',
        'element' => $pane_form['#parents'],
      ],
      '#limit_validation_errors' => [array_merge($pane_form['#parents'], ['selected'])],
      '#element_validate' => [[$this, 'refreshSelection']],
    ];
    return $pane_form;
  }

  /** {@inheritdoc} */
  public function submitPaneForm(array &$pane_form, FormStateInterface $form_state, array &$complete_form): void {
    $values = $form_state->getValue($pane_form['#parents']);
    $this->saveSelection(!empty($values['selected']));
  }

  /** Saves checkbox changes before the checkout form and totals are rebuilt. */
  public function refreshSelection(array &$element, FormStateInterface $form_state, array &$complete_form): void {
    $trigger = $form_state->getTriggeringElement();
    if (($trigger['#parents'] ?? NULL) !== $element['#parents'] || $form_state->isSubmitted()) {
      return;
    }
    $this->saveSelection((bool) $form_state->getValue($element['#parents']));
    $form_state->setRebuild();
  }

  /** Persists the selected tier through Commerce's normal draft order refresh. */
  private function saveSelection(bool $selected): void {
    // A form-cached pane callback can hold an older serialized order, while
    // Commerce restores its checkout flow's order from storage on wakeup.
    // Use that current object, including coupon changes and its latest version.
    $this->order = $this->checkoutFlow->getOrder();
    $offer = $this->manager->offerForOrder($this->order);
    if ($this->order->getState()->getId() !== 'draft'
      || $offer->getPurchaseType() !== 'recurring' || !$offer->isVipEnabled()) {
      return;
    }
    $force_vip = FALSE;
    try {
      $context = $this->campaignResolver->resolve($this->order, $offer);
      $force_vip = $context && $context['campaign']->forcesVip();
    }
    catch (\DomainException) {
      // The campaign pane reports invalid coupon configuration.
    }
    $this->order->setData('commerce_lms_vip_selected', $force_vip || $selected);
    $this->order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $this->order->save();
  }

}
