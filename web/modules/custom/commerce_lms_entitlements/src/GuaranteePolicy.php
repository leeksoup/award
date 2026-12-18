<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

/** Shares the guarantee window between financial checks and purchaser actions. */
final class GuaranteePolicy {

  /** Determines eligibility without changing the purchase or contacting PayPal. */
  public static function isEligible(array $entitlement, int $timestamp): bool {
    if (($entitlement['source'] ?? 'commerce_paypal') !== 'commerce_paypal' || empty($entitlement['activated'])
      || !empty($entitlement['guarantee_requested']) || !empty($entitlement['refund_id'])
      || !in_array($entitlement['status'], ['active', 'suspended', 'cancelled'], TRUE)) {
      return FALSE;
    }
    $activated = (new \DateTimeImmutable('@' . $entitlement['activated']))->setTimezone(new \DateTimeZone('UTC'));
    $now = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC'));
    return $now < $activated->modify('+40 days');
  }

}
