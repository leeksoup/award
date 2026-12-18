<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements\Controller;

use Drupal\commerce_lms_entitlements\GuaranteePolicy;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Displays purchaser-scoped and operator entitlement audit tables. */
final class EntitlementController extends ControllerBase {
  public function __construct(
    private Connection $database,
    private DateFormatterInterface $dateFormatter,
    private TimeInterface $time,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('database'), $container->get('date.formatter'), $container->get('datetime.time'));
  }

  public function mine(): array {
    if ((int) $this->currentUser()->id() === 0) {
      return $this->table([], TRUE);
    }
    return $this->table($this->database->select('commerce_lms_entitlement', 'e')->fields('e')->condition('purchaser_uid', $this->currentUser()->id())->orderBy('created', 'DESC')->execute()->fetchAll(), TRUE);
  }

  public function admin(): array {
    return $this->table($this->database->select('commerce_lms_entitlement', 'e')->fields('e')->orderBy('changed', 'DESC')->execute()->fetchAll(), FALSE);
  }

  private function table(array $records, bool $allow_cancel): array {
    $rows = [];
    foreach ($records as $record) {
      $row = [(string) $record->eid, $record->offer_id, $record->source ?? 'commerce_paypal', $record->purchase_type, $record->status, $record->learner_uid ?: $this->t('Invitation pending'), $record->access_through ? $this->dateFormatter->format((int) $record->access_through, 'short') : $this->t('—')];
      if ($allow_cancel) {
        $operations = [];
        $offer = $this->entityTypeManager()->getStorage('commerce_lms_offer')->load($record->offer_id);
        if ($record->purchase_type === 'recurring' && $record->status === 'active' && empty($record->cancellation_requested) && empty($record->guarantee_requested) && $offer?->isVipEnabled()) {
          $pending = $this->database->schema()->tableExists('commerce_lms_plan_change') && (bool) $this->database->select('commerce_lms_plan_change', 'p')->condition('eid', $record->eid)->condition('status', ['approval_pending', 'approved'], 'IN')->countQuery()->execute()->fetchField();
          $operations['tier'] = $pending
            ? ['#markup' => $this->t('VIP change pending')]
            : ['#type' => 'link', '#title' => !empty($record->vip_active) ? $this->t('Remove VIP') : $this->t('Add VIP'), '#url' => Url::fromRoute('commerce_lms_entitlements.change_tier', ['eid' => $record->eid])];
        }
        if (($record->source ?? 'commerce_paypal') === 'commerce_paypal') {
          if ($record->purchase_type === 'recurring' && in_array($record->status, ['active', 'suspended'], TRUE) && empty($record->cancellation_requested) && empty($record->guarantee_requested) && empty($record->refund_id)) {
            $operations['cancel'] = ['#type' => 'link', '#title' => $this->t('Cancel subscription'), '#url' => Url::fromRoute('commerce_lms_entitlements.cancel', ['eid' => $record->eid])];
          }
          elseif ((($record->purchase_type === 'recurring' && $record->status === 'cancelled') || ($record->purchase_type === 'lifetime' && !empty($record->initial_capture_id))) && GuaranteePolicy::isEligible((array) $record, $this->time->getRequestTime())) {
            $operations['refund'] = ['#type' => 'link', '#title' => $this->t('Request guarantee refund'), '#url' => Url::fromRoute('commerce_lms_entitlements.cancel', ['eid' => $record->eid])];
          }
          elseif (!empty($record->cancellation_requested) && in_array($record->status, ['active', 'suspended', 'plan_mismatch'], TRUE) && empty($record->guarantee_requested)) {
            $operations['pending'] = ['#markup' => $this->t('Cancellation awaiting verification')];
          }
        }
        $row[] = ['data' => $operations ?: ['#markup' => '—']];
      }
      $rows[] = $row;
    }
    $header = [$this->t('ID'), $this->t('Offer'), $this->t('Source'), $this->t('Type'), $this->t('Status'), $this->t('Learner'), $this->t('Access through')];
    if ($allow_cancel) { $header[] = $this->t('Operations'); }
    return [
      'table' => [
        '#type' => 'table',
        '#header' => $header,
        '#rows' => $rows,
        '#empty' => $this->t('No entitlement records found.'),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }
}
