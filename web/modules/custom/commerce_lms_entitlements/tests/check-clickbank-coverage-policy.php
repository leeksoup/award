<?php

declare(strict_types=1);

/**
 * @file
 * Dependency-free checks of the approved recurring coverage rules.
 *
 * All inputs below are synthetic normalized policy inputs, not provider
 * captures. Run: php web/modules/custom/commerce_lms_entitlements/tests/check-clickbank-coverage-policy.php
 */

use Drupal\commerce_lms_entitlements\ClickBankCoveragePolicy;

require_once dirname(__DIR__) . '/src/ClickBankCoveragePolicy.php';

$payment = static fn(string $id, int $start, int $end, string $state = 'paid'): array => [
  'subscription_id' => 'synthetic-subscription',
  'payment_id' => $id,
  'verified' => TRUE,
  'start' => $start,
  'end' => $end,
  'state' => $state,
];
$cases = [
  'no payment cannot grant coverage' => [[], 150, NULL, FALSE],
  'paid interval starts inclusively' => [[$payment('a', 100, 200)], 100, 200, FALSE],
  'cancellation retains previously paid time' => [[$payment('a', 100, 200)], 150, 200, FALSE],
  'expiry has no grace' => [[$payment('a', 100, 200)], 200, NULL, FALSE],
  'failed collection adds no paid time' => [[$payment('a', 100, 200)], 201, NULL, FALSE],
  'reinstatement alone cannot fill expired coverage' => [[$payment('a', 100, 200)], 250, NULL, FALSE],
  'successful payment restores coverage after gap' => [[$payment('a', 100, 200), $payment('b', 240, 340)], 250, 340, FALSE],
  'future payment cannot grant early access' => [[$payment('b', 240, 340)], 230, NULL, FALSE],
  'future period cannot bridge a gap' => [[$payment('a', 100, 200), $payment('b', 240, 340)], 150, 200, FALSE],
  'contiguous renewal extends paid time once' => [[$payment('b', 200, 300), $payment('a', 100, 200)], 150, 300, FALSE],
  'overlapping payments form continuous coverage' => [[$payment('a', 100, 200), $payment('b', 180, 280)], 150, 280, FALSE],
  'full refund removes affected coverage' => [[$payment('a', 100, 200, 'refunded')], 150, NULL, FALSE],
  'old refund preserves a newer paid period' => [[$payment('a', 100, 200, 'refunded'), $payment('b', 200, 300)], 250, 300, FALSE],
  'chargeback preserves independently paid overlap' => [[$payment('a', 100, 200, 'chargeback'), $payment('b', 120, 220)], 150, 220, FALSE],
  'refund cannot leave reversed future extension' => [[$payment('a', 100, 200), $payment('b', 200, 300, 'refunded')], 150, 200, FALSE],
  'partial refund preserves interval and requests review' => [[$payment('a', 100, 200, 'partially_refunded')], 150, 200, TRUE],
  'partial refund never adds grace' => [[$payment('a', 100, 200, 'partially_refunded')], 200, NULL, TRUE],
];

$checks = 0;
foreach ($cases as $label => [$payments, $now, $through, $review]) {
  $expected = [
    'has_paid_coverage' => $through !== NULL,
    'access_through' => $through,
    'requires_review' => $review,
  ];
  if (ClickBankCoveragePolicy::evaluate('synthetic-subscription', $payments, $now) !== $expected) {
    throw new \RuntimeException('Coverage policy failed: ' . $label);
  }
  $checks++;
}

$valid = $payment('a', 100, 200);
$invalid = [
  'unverified payment' => [array_replace($valid, ['verified' => FALSE])],
  'truthy verification string' => [array_replace($valid, ['verified' => 'true'])],
  'wrong subscription' => [array_replace($valid, ['subscription_id' => 'another-subscription'])],
  'missing payment identity' => [array_diff_key($valid, ['payment_id' => TRUE])],
  'missing coverage boundary' => [array_diff_key($valid, ['end' => TRUE])],
  'inverted interval' => [array_replace($valid, ['end' => 99])],
  'zero-length interval' => [array_replace($valid, ['end' => 100])],
  'unknown payment state' => [array_replace($valid, ['state' => 'scheduled'])],
  'string timestamp' => [array_replace($valid, ['end' => '200'])],
  'duplicate payment' => [$valid, $valid],
  'conflicting payment outcomes' => [$valid, array_replace($valid, ['state' => 'refunded'])],
  'non-list payment collection' => ['a' => $valid],
];
foreach ($invalid as $label => $payments) {
  try {
    ClickBankCoveragePolicy::evaluate('synthetic-subscription', $payments, 150);
  }
  catch (\DomainException) {
    $checks++;
    continue;
  }
  throw new \RuntimeException('Coverage policy accepted invalid evidence: ' . $label);
}

foreach ([['', 150], ['synthetic-subscription', -1]] as [$subscription, $now]) {
  try {
    ClickBankCoveragePolicy::evaluate($subscription, [], $now);
  }
  catch (\DomainException) {
    $checks++;
    continue;
  }
  throw new \RuntimeException('Coverage policy accepted an invalid context.');
}

fwrite(STDOUT, sprintf("Passed %d synthetic coverage policy checks. No provider fixtures or Drupal bootstrap used.\n", $checks));
