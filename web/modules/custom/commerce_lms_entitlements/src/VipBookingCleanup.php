<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;

/** Applies the booking access policy after ownership-aware access changes. */
final class VipBookingCleanup implements VipBookingCleanupInterface {

  private array $heldAccessLocks = [];

  public function __construct(
    private Connection $database,
    private EntityTypeManagerInterface $entityTypeManager,
    private EntitlementMembershipManager $memberships,
    private VipGroupAccessChecker $access,
    private VipRegistrantPolicy $registrants,
    private TimeInterface $time,
    private LockBackendInterface $lock,
  ) {}

  public function cleanup(int $uid): void {
    if ($uid <= 0) {
      return;
    }
    $this->withAccessLock($uid, fn () => $this->cleanupLocked($uid));
  }

  public function withAccessLock(int $uid, callable $operation): void {
    if ($uid <= 0 || isset($this->heldAccessLocks[$uid])) {
      $operation();
      return;
    }
    $key = 'commerce_lms_vip_access:' . $uid;
    if (!$this->lock->acquire($key, 300.0)) {
      throw new \RuntimeException('VIP access is being changed. Please retry.');
    }
    $this->heldAccessLocks[$uid] = TRUE;
    try {
      $operation();
    }
    finally {
      unset($this->heldAccessLocks[$uid]);
      $this->lock->release($key);
    }
  }

  private function cleanupLocked(int $uid): void {
    // Remove stale support before trusting surviving Group memberships. This
    // never grants access or makes a financial request, including on retries.
    $query = $this->database->select('commerce_lms_entitlement_membership', 'm');
    $query->innerJoin('commerce_lms_entitlement', 'e', 'e.eid = m.eid');
    $records = $query->fields('e')->condition('m.uid', $uid)
      ->condition('m.active', 1)->distinct()->execute()->fetchAllAssoc('eid', \PDO::FETCH_ASSOC);
    foreach ($records as $record) {
      $paid_through = in_array($record['status'], ['cancelled', 'plan_mismatch'], TRUE)
        && (int) ($record['access_through'] ?? 0) > $this->time->getCurrentTime();
      $cancelled_expired = !empty($record['cancellation_requested'])
        && (int) ($record['access_through'] ?? 0) <= $this->time->getCurrentTime();
      if (!empty($record['guarantee_requested']) || $cancelled_expired || ($record['status'] !== 'active' && !$paid_through)) {
        $this->memberships->revokeBenefit($record);
      }
    }
    if ($this->access->hasAccess($uid, TRUE)) {
      return;
    }
    $bookings = $this->database->select('commerce_lms_vip_booking', 'b')
      ->fields('b')->condition('uid', $uid)->execute()->fetchAll();
    foreach ($bookings as $booking) {
      $key = 'commerce_lms_vip_booking:' . $uid . ':' . $booking->month_key;
      if (!$this->lock->acquire($key, 15.0)) {
        throw new \RuntimeException('A VIP booking is being changed. Cleanup must be retried.');
      }
      try {
        // A booking change or another grant may have completed before the lock.
        if ($this->access->hasAccess($uid, TRUE)) {
          return;
        }
        $current = $this->database->select('commerce_lms_vip_booking', 'b')
          ->fields('b')->condition('uid', $uid)->condition('month_key', $booking->month_key)
          ->execute()->fetchObject();
        if (!$current) {
          continue;
        }
        $registrant = $this->entityTypeManager->getStorage('registrant')->load((int) $current->registrant_id);
        if ($registrant) {
          $this->registrants->deleteManaged($registrant);
        }
        $this->database->delete('commerce_lms_vip_booking')
          ->condition('uid', $uid)->condition('month_key', $current->month_key)
          ->condition('registrant_id', $current->registrant_id)->execute();
      }
      finally {
        $this->lock->release($key);
      }
    }
  }

}
