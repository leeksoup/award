<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements\Form;

use Drupal\commerce_lms_entitlements\CancellationManager;
use Drupal\commerce_lms_entitlements\EntitlementManager;
use Drupal\commerce_lms_entitlements\SubscriptionAlreadyCancelledException;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Cancels renewal or carries out the time-limited guarantee workflow. */
final class CancelEntitlementForm extends ConfirmFormBase {
  private ?array $entitlement = NULL;

  public function __construct(private EntitlementManager $manager, private CancellationManager $cancellations) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('commerce_lms_entitlements.manager'), $container->get('commerce_lms_entitlements.cancellation_manager'));
  }

  public function getFormId(): string { return 'commerce_lms_entitlements_cancel'; }
  public function getQuestion(): string {
    return $this->refundOnly()
      ? (string) $this->t('Request a guarantee refund?')
      : (string) $this->t('Cancel this course subscription?');
  }
  public function getCancelUrl(): Url { return Url::fromRoute('commerce_lms_entitlements.my_subscriptions'); }

  public function buildForm(array $form, FormStateInterface $form_state, $eid = NULL): array {
    $this->entitlement = $this->manager->load((int) $eid);
    if (!$this->entitlement || (int) $this->entitlement['purchaser_uid'] !== (int) $this->currentUser()->id()) {
      throw new AccessDeniedHttpException();
    }
    if (($this->entitlement['source'] ?? 'commerce_paypal') !== 'commerce_paypal'
      || !in_array($this->entitlement['purchase_type'], ['recurring', 'lifetime'], TRUE)) {
      throw new AccessDeniedHttpException();
    }
    $form['eid'] = ['#type' => 'value', '#value' => (int) $eid];
    if ($this->manager->isGuaranteeEligible($this->entitlement)) {
      $form['guarantee'] = ['#type' => 'checkbox', '#title' => $this->t('Use the 40-day guarantee and request an immediate refund'), '#description' => $this->t('Access is removed immediately. Failed refunds remain visible to staff for recovery.')];
      $form['guarantee']['#required'] = $this->refundOnly();
    }
    elseif ($this->refundOnly()) {
      throw new AccessDeniedHttpException();
    }
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $eid = (int) $form_state->getValue('eid');
    try {
      $this->cancellations->cancel($eid, (int) $this->currentUser()->id(), (bool) $form_state->getValue('guarantee'));
      $this->messenger()->addStatus($form_state->getValue('guarantee')
        ? $this->t('Your guarantee refund has been completed.')
        : $this->t('Your subscription has been cancelled.'));
    }
    catch (SubscriptionAlreadyCancelledException) {
      $this->messenger()->addStatus($this->t('This subscription is already cancelled. No further cancellation was sent.'));
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Your request could not be confirmed. Please contact support before trying again.'));
      $this->getLogger('commerce_lms_entitlements')->error('Cancellation for entitlement @eid failed: @message', ['@eid' => $eid, '@message' => $e->getMessage()]);
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /** Refund-only pages must require explicit consent to remove paid access. */
  private function refundOnly(): bool {
    return $this->entitlement && ($this->entitlement['purchase_type'] === 'lifetime' || $this->entitlement['status'] === 'cancelled');
  }

}
