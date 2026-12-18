<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

/** Evaluates approved recurring coverage rules on normalized verified payments. */
final class ClickBankCoveragePolicy {

  /**
   * Finds the continuous paid interval containing the evaluation time.
   *
   * This is an internal contract, not a ClickBank response parser. A future
   * adapter must independently prove subscription identity, each payment's
   * current verified state, and its service interval before invoking it. Each
   * payment appears once, with any full return already reconciled to that
   * payment. Unknown identity or coverage must go to review, not this method.
   *
   * Cancellation, failed collection, and reinstatement do not create coverage.
   * Intervals are [start, end): no grace is added and a future paid period
   * cannot fill a gap. Membership also requires an explicitly assigned learner.
   * This policy does not apply to lifetime purchases.
   *
   * @param string $subscription_id
   *   The independently established canonical subscription identity.
   * @param array $payments
   *   One normalized row per payment, with subscription_id, payment_id,
   *   verified (TRUE), start/end Unix timestamps, and state: paid,
   *   partially_refunded, refunded, or chargeback. Refund states must describe
   *   verified outcomes, not unconfirmed notification claims.
   * @param int $now
   *   The evaluation time as a Unix timestamp.
   *
   * @return array{has_paid_coverage: bool, access_through: ?int, requires_review: bool}
   *   Billing coverage only, without account or membership side effects.
   */
  public static function evaluate(string $subscription_id, array $payments, int $now): array {
    if (trim($subscription_id) === '' || $now < 0 || !array_is_list($payments)) {
      throw new \DomainException('Invalid ClickBank coverage context.');
    }

    $seen = [];
    $intervals = [];
    $review = FALSE;
    foreach ($payments as $payment) {
      if (!is_array($payment)
        || ($payment['subscription_id'] ?? NULL) !== $subscription_id
        || !is_string($payment['payment_id'] ?? NULL)
        || trim($payment['payment_id']) === ''
        || ($payment['verified'] ?? NULL) !== TRUE
        || !is_int($payment['start'] ?? NULL)
        || !is_int($payment['end'] ?? NULL)
        || $payment['start'] < 0 || $payment['end'] <= $payment['start']
        || !in_array($payment['state'] ?? NULL, ['paid', 'partially_refunded', 'refunded', 'chargeback'], TRUE)) {
        throw new \DomainException('ClickBank payment identity, verification, or coverage requires review.');
      }
      if (isset($seen[$payment['payment_id']])) {
        throw new \DomainException('ClickBank coverage requires one reconciled record per payment.');
      }
      $seen[$payment['payment_id']] = TRUE;
      if (in_array($payment['state'], ['refunded', 'chargeback'], TRUE)) {
        continue;
      }
      $review = $review || $payment['state'] === 'partially_refunded';
      $intervals[] = [$payment['start'], $payment['end']];
    }

    usort($intervals, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $through = NULL;
    foreach ($intervals as [$start, $end]) {
      if ($end <= $now) {
        continue;
      }
      if ($through === NULL) {
        if ($start > $now) {
          break;
        }
        $through = $end;
      }
      elseif ($start <= $through) {
        $through = max($through, $end);
      }
      else {
        break;
      }
    }

    return [
      'has_paid_coverage' => $through !== NULL,
      'access_through' => $through,
      'requires_review' => $review,
    ];
  }

}
