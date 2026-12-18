<?php

declare(strict_types=1);

/**
 * @file
 * Reports read-only ClickBank staging readiness without credential values.
 *
 * Run from the project root:
 * drush --uri=https://staging.suchimyjak.com php:script "$PWD/scripts/clickbank-staging-preflight.php"
 *
 * Does not call provider APIs, read customer records, send mail, create queue
 * items, run updates, or change configuration. Output contains configuration
 * machine IDs and presence indicators, never secret values or exception text.
 */

use Drupal\Core\Site\Settings;

$report = [
  'report' => 'clickbank_staging_preflight',
  'report_version' => 1,
  'expected_host' => 'staging.suchimyjak.com',
  'checks_completed' => FALSE,
];
$print_report = static function (array $report): void {
  echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
};
$safe_id = static function (mixed $value): string {
  return is_string($value) && preg_match('/\A[a-zA-Z0-9_.-]{1,128}\z/', $value)
    ? $value
    : '(empty or non-machine value)';
};

$section = 'bootstrap';
try {
  if (!class_exists(\Drupal::class) || !\Drupal::hasContainer()) {
    $report['error'] = 'Drupal bootstrap required; run with Drush php:script.';
    $print_report($report);
    exit(1);
  }
  $report['drupal_container_present'] = TRUE;
  $report['drupal_version'] = \Drupal::VERSION;
  $report['php_version'] = PHP_VERSION;
  $report['host_matches_expected'] = \Drupal::request()->getHost() === $report['expected_host'];
  if (!$report['host_matches_expected']) {
    $report['error'] = 'Unexpected URI; use --uri=https://staging.suchimyjak.com.';
    $print_report($report);
    exit(1);
  }

  $section = 'modules';
  $modules = \Drupal::moduleHandler();
  foreach (['commerce_lms_entitlements', 'commerce_paypal', 'commerce_paypal_subscriptions', 'lms', 'group'] as $name) {
    $report['modules_enabled'][$name] = $modules->moduleExists($name);
  }

  $section = 'schema';
  $version = \Drupal::keyValue('system.schema')->get('commerce_lms_entitlements');
  $report['entitlements_schema_version'] = is_numeric($version) ? (int) $version : NULL;
  $schema = \Drupal::database()->schema();
  foreach ([
    'commerce_lms_entitlement',
    'commerce_lms_entitlement_membership',
    'commerce_lms_entitlement_invitation',
    'commerce_lms_clickbank_intent',
    'commerce_lms_clickbank_purchase',
    'commerce_lms_clickbank_event',
  ] as $table) {
    $report['tables_present'][$table] = $schema->tableExists($table);
  }
  if ($report['tables_present']['commerce_lms_entitlement']) {
    foreach (['source', 'learner_email', 'cancellation_requested'] as $field) {
      $report['entitlement_fields_present'][$field] = $schema->fieldExists('commerce_lms_entitlement', $field);
    }
  }

  $section = 'clickbank_configuration';
  $factory = \Drupal::configFactory();
  $config = $factory->get('commerce_lms_entitlements.clickbank');
  $report['clickbank_config'] = [
    'enabled' => (bool) $config->get('enabled'),
    'allow_test_transactions' => (bool) $config->get('allow_test_transactions'),
    'vendor_matches_equipcath' => $config->get('vendor') === 'equipcath',
    'sku' => $safe_id($config->get('sku')),
    'offer_id' => $safe_id($config->get('offer_id')),
  ];
  foreach ([
    'ins_secret' => 'commerce_lms_entitlements_clickbank_ins_secret',
    'orders_api_key' => 'commerce_lms_entitlements_clickbank_api_key',
  ] as $label => $setting) {
    $value = Settings::get($setting, '');
    $report['private_setting_present'][$label] = is_string($value) && trim($value) !== '';
    unset($value);
  }
  $report['staging_test_settings_gate'] = (bool) Settings::get('commerce_lms_entitlements_clickbank_allow_test_transactions', FALSE);

  $section = 'offer_configuration';
  $report['offers'] = [];
  foreach ($factory->listAll('commerce_lms_entitlements.offer.') as $name) {
    $offer = $factory->get($name);
    $targets = $offer->get('course_class_map');
    $report['offers'][] = [
      'id' => $safe_id($offer->get('id')),
      'purchase_type' => $safe_id($offer->get('purchase_type')),
      'billing_interval' => $safe_id($offer->get('billing_interval')),
      'variation_id' => (int) $offer->get('variation_id'),
      'course_class_target_count' => is_array($targets) ? count($targets) : NULL,
    ];
  }

  $section = 'deployed_policy';
  $report['isolated_coverage_policy_class_available'] = class_exists(\Drupal\commerce_lms_entitlements\ClickBankCoveragePolicy::class);
  $report['checks_completed'] = TRUE;
  $report['note'] = 'Presence checks only; not provider verification or purchaser-first checkout acceptance.';
  $print_report($report);
}
catch (\Throwable $error) {
  // Exception messages/traces may include database or configuration values.
  $report['failed_section'] = $section;
  $report['error_class'] = $error::class;
  $print_report($report);
  exit(1);
}
