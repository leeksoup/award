<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

use Drupal\Core\Lock\LockBackendInterface;

/** Serializes purchaser financial operations for a single entitlement. */
final class FinancialTransitionLock {

  private array $held = [];

  public function __construct(private LockBackendInterface $lock) {}

  /** Executes a transition, releasing its lock even when the operation fails. */
  public function run(int $eid, callable $operation): mixed {
    $name = 'commerce_lms_financial:' . $eid;
    if (isset($this->held[$eid]) || !$this->lock->acquire($name, 300.0)) {
      throw new \DomainException('A subscription change is already being processed. Please try again later.');
    }
    $this->held[$eid] = TRUE;
    try {
      return $operation();
    }
    finally {
      unset($this->held[$eid]);
      $this->lock->release($name);
    }
  }

}
