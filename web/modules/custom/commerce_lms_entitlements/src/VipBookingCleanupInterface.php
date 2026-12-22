<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

/** Removes managed bookings only when no VIP membership supports them. */
interface VipBookingCleanupInterface {

  public function cleanup(int $uid): void;

  /** Serializes membership changes and cleanup for the same learner. */
  public function withAccessLock(int $uid, callable $operation): void;

}
