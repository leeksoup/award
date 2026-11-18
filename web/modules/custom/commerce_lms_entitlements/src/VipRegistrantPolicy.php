<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Keeps protected registrations behind the VIP booking workflow.
 */
final class VipRegistrantPolicy {

  /**
   * Exact entity objects currently being written by a trusted module service.
   *
   * @var \SplObjectStorage<\Drupal\Core\Entity\EntityInterface, NULL>
   */
  private \SplObjectStorage $managed;

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private ConfigFactoryInterface $configFactory,
    private AccountProxyInterface $currentUser,
  ) {
    $this->managed = new \SplObjectStorage();
  }

  /**
   * Denies native edits/deletions without granting unrelated entity access.
   */
  public function access(EntityInterface $entity, string $operation, AccountInterface $account): AccessResultInterface {
    $denied = in_array($operation, ['update', 'delete', 'anon-update', 'anon-delete'], TRUE)
      && !$account->hasPermission('administer vip sessions')
      && $this->touchesProtectedSeries($entity);
    // Protection can depend on both the current and persisted event reference.
    // Do not cache a decision while those references or VIP settings change.
    return ($denied ? AccessResult::forbidden('Use the protected VIP booking workflow.') : AccessResult::neutral())
      ->setCacheMaxAge(0);
  }

  /**
   * Enforces the policy even when a caller skips entity access checking.
   */
  public function assertMutationAllowed(EntityInterface $entity): void {
    if ($this->managed->contains($entity) || $this->currentUser->hasPermission('administer vip sessions')) {
      return;
    }
    if ($this->touchesProtectedSeries($entity)) {
      throw new AccessDeniedHttpException('VIP registrations must be changed through the protected booking workflow.');
    }
  }

  /**
   * Saves one registrant after the booking manager has checked its policy.
   */
  public function saveManaged(EntityInterface $entity): void {
    $this->mutateManaged($entity, static fn () => $entity->save());
  }

  /**
   * Deletes one registrant after booking or entitlement checks have passed.
   */
  public function deleteManaged(EntityInterface $entity): void {
    $this->mutateManaged($entity, static fn () => $entity->delete());
  }

  /**
   * Grants a scoped exception for this exact object, including failure cleanup.
   */
  private function mutateManaged(EntityInterface $entity, callable $operation): void {
    if ($entity->getEntityTypeId() !== 'registrant') {
      throw new \InvalidArgumentException('Only registrants support managed VIP mutations.');
    }
    $already_managed = $this->managed->contains($entity);
    $this->managed->attach($entity);
    try {
      $operation();
    }
    finally {
      if (!$already_managed) {
        $this->managed->detach($entity);
      }
    }
  }

  /**
   * Checks both ends of a move, loading the original independently of input.
   */
  private function touchesProtectedSeries(EntityInterface $entity): bool {
    if ($entity->getEntityTypeId() !== 'registrant') {
      return FALSE;
    }
    $series_ids = array_map('intval', $this->configFactory->get('commerce_lms_entitlements.vip')->get('event_series_ids') ?: []);
    if (!$series_ids) {
      return FALSE;
    }
    if ($this->referencesProtectedSeries($entity, $series_ids)) {
      return TRUE;
    }
    if (!$entity->isNew()) {
      $original = $this->entityTypeManager->getStorage('registrant')->loadUnchanged($entity->id());
      return $original && $this->referencesProtectedSeries($original, $series_ids);
    }
    return FALSE;
  }

  /**
   * Checks series registrations and the actual parent of instance references.
   */
  private function referencesProtectedSeries(EntityInterface $entity, array $series_ids): bool {
    if (!$entity instanceof FieldableEntityInterface) {
      throw new \UnexpectedValueException('Registrant entities must provide their event reference fields.');
    }
    $series_id = $entity->hasField('eventseries_id') ? (int) $entity->get('eventseries_id')->target_id : 0;
    if (in_array($series_id, $series_ids, TRUE)) {
      return TRUE;
    }
    $instance_id = $entity->hasField('eventinstance_id') ? (int) $entity->get('eventinstance_id')->target_id : 0;
    if ($instance_id) {
      $instance = $this->entityTypeManager->getStorage('eventinstance')->load($instance_id);
      return $instance && in_array((int) $instance->get('eventseries_id')->target_id, $series_ids, TRUE);
    }
    return FALSE;
  }

}
