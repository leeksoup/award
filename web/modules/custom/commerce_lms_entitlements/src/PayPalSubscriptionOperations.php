<?php

declare(strict_types=1);

namespace Drupal\commerce_lms_entitlements;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;

/**
 * Performs PayPal API operations not exposed by the contributed checkout SDK.
 *
 * Checkout, captures, and webhook signature verification remain with the
 * contributed Commerce gateways. This deliberately small adapter is limited
 * to subscription lifecycle operations needed by the LMS access policy.
 */
final class PayPalSubscriptionOperations {
  public function __construct(private ClientInterface $client) {}

  /**
   * Lists every PayPal catalog product visible to a configured gateway.
   *
   * PayPal limits catalog pages to 20 records. Following the reported page
   * count keeps the administrator picker complete without trusting URLs from
   * the remote response.
   */
  public function listProducts(object $gateway): array {
    return $this->listCollection($gateway, '/v1/catalogs/products', 'products');
  }

  /**
   * Lists every PayPal billing plan visible to a configured gateway.
   *
   * `Prefer: return=representation` requests billing-cycle and pricing data
   * for useful labels. The selected plan is still fetched independently when
   * an offer is validated.
   */
  public function listPlans(object $gateway): array {
    return $this->listCollection($gateway, '/v1/billing/plans', 'plans', [
      'Prefer' => 'return=representation',
    ]);
  }

  /** Fetches authoritative details for one PayPal billing plan. */
  public function fetchPlan(object $gateway, string $plan_id): array {
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $response = $this->request('GET', $base . '/v1/billing/plans/' . rawurlencode($plan_id), [
      'headers' => [
        'Authorization' => 'Bearer ' . $this->accessToken($base, $config),
        'Content-Type' => 'application/json',
        'Prefer' => 'return=representation',
      ],
    ]);
    return json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /** Creates one fixed-price subscription plan with an idempotency key. */
  public function createPlan(object $gateway, array $plan, string $request_id): array {
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $plan = $this->normalizePlanAmounts($plan);
    try {
      $response = $this->request('POST', $base . '/v1/billing/plans', [
        'headers' => [
          'Authorization' => 'Bearer ' . $this->accessToken($base, $config),
          'Content-Type' => 'application/json',
          'PayPal-Request-Id' => $request_id,
          'Prefer' => 'return=representation',
        ],
        'json' => $plan,
      ]);
    }
    catch (RequestException $e) {
      $details = $e->hasResponse() ? trim((string) $e->getResponse()->getBody()) : '';
      throw new \RuntimeException(
        'PayPal rejected the billing plan request' . ($details !== '' ? ': ' . $details : '.'),
        0,
        $e,
      );
    }
    $body = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    if (empty($body['id'])) {
      throw new \RuntimeException('PayPal did not return an ID for the created billing plan.');
    }
    return $body;
  }

  /**
   * Removes insignificant decimal zeroes rejected by PayPal's money schema.
   *
   * Commerce Price numbers use a fixed six-decimal scale, while PayPal checks
   * the number of decimal places against the currency. For example, USD
   * "197.000000" is invalid even though it is numerically equal to "197".
   */
  private function normalizePlanAmounts(array $plan): array {
    foreach ($plan['billing_cycles'] ?? [] as $delta => $cycle) {
      if (isset($cycle['pricing_scheme']['fixed_price']['value'])) {
        $plan['billing_cycles'][$delta]['pricing_scheme']['fixed_price']['value'] = $this->normalizeDecimal(
          (string) $cycle['pricing_scheme']['fixed_price']['value'],
        );
      }
    }
    if (isset($plan['payment_preferences']['setup_fee']['value'])) {
      $plan['payment_preferences']['setup_fee']['value'] = $this->normalizeDecimal(
        (string) $plan['payment_preferences']['setup_fee']['value'],
      );
    }
    return $plan;
  }

  /** Returns a plain decimal without insignificant trailing zeroes. */
  private function normalizeDecimal(string $value): string {
    if (!str_contains($value, '.')) {
      return $value;
    }
    $value = rtrim(rtrim($value, '0'), '.');
    return $value === '' || $value === '-0' ? '0' : $value;
  }

  /**
   * Cancels future billing and fetches the post-cancellation source of truth.
   *
   * The cancel endpoint does not itself provide access-through data, so the
   * follow-up GET is required before EntitlementManager changes local access.
   */
  public function cancel(object $gateway, string $subscription_id): array {
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $token = $this->accessToken($base, $config);
    $response = $this->request('POST', $base . '/v1/billing/subscriptions/' . rawurlencode($subscription_id) . '/cancel', [
      'headers' => ['Authorization' => 'Bearer ' . $token],
      'json' => ['reason' => 'Cancelled by purchaser through Drupal.'],
    ]);
    if ($response->getStatusCode() !== 204) {
      throw new \RuntimeException('PayPal did not accept the subscription cancellation.');
    }
    return $this->fetchSubscription($gateway, $subscription_id);
  }

  /** Fetches subscription detail using the same configured gateway credentials. */
  public function fetchSubscription(object $gateway, string $subscription_id): array {
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $response = $this->request('GET', $base . '/v1/billing/subscriptions/' . rawurlencode($subscription_id), ['headers' => ['Authorization' => 'Bearer ' . $this->accessToken($base, $config)]]);
    return json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Resolves the first paid transaction, including its verified refund API type.
   *
   * Subscription last_payment contains amount/time, not a transaction ID. Read
   * history from creation, never substitute a later renewal for a refunded or
   * unavailable first payment, and refuse incomplete/ambiguous history.
   */
  public function resolveSubscriptionRefundTarget(object $gateway, array $subscription, int $now, ?string $recorded_id = NULL): array {
    $id = (string) ($subscription['id'] ?? '');
    $created = isset($subscription['create_time']) ? strtotime((string) $subscription['create_time']) : FALSE;
    if ($id === '' || !$created || $created > $now) {
      throw new \DomainException('PayPal did not provide a verifiable subscription creation time.');
    }
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $token = $this->accessToken($base, $config);
    $headers = ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'];
    $response = $this->request('GET', $base . '/v1/billing/subscriptions/' . rawurlencode($id) . '/transactions', [
      'headers' => $headers,
      'query' => ['start_time' => gmdate('Y-m-d\TH:i:s\Z', $created), 'end_time' => gmdate('Y-m-d\TH:i:s\Z', $now)],
    ]);
    $body = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    $rows = $body['transactions'] ?? NULL;
    foreach (['total_pages', 'total_items'] as $field) {
      if (isset($body[$field]) && (!is_int($body[$field]) || $body[$field] < 0)) {
        throw new \DomainException('PayPal returned invalid payment history totals.');
      }
    }
    if (!is_array($rows) || !array_is_list($rows)
      || (int) ($body['total_pages'] ?? 1) > 1
      || (isset($body['total_items']) && (int) $body['total_items'] !== count($rows))) {
      throw new \DomainException('The complete PayPal payment history could not be verified. Please contact support.');
    }
    foreach ($body['links'] ?? [] as $link) {
      if (($link['rel'] ?? '') === 'next') {
        throw new \DomainException('The complete PayPal payment history could not be verified. Please contact support.');
      }
    }
    $payments = [];
    foreach ($rows as $row) {
      if (!is_array($row) || empty($row['id']) || empty($row['time']) || !isset($row['status'])) {
        throw new \DomainException('PayPal returned incomplete payment evidence.');
      }
      if (in_array($row['status'], ['FAILED', 'DECLINED'], TRUE)) {
        continue;
      }
      $time = strtotime((string) $row['time']);
      $amount = $row['amount_with_breakdown']['gross_amount'] ?? [];
      if (!$time || $time < $created || $time > $now || !$this->positiveAmount($amount)) {
        throw new \DomainException('PayPal returned unverifiable payment evidence.');
      }
      $row['timestamp'] = $time;
      $payments[] = $row;
    }
    usort($payments, static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);
    $first = $payments[0] ?? NULL;
    if (!$first || $first['status'] !== 'COMPLETED') {
      throw new \DomainException('The original payment is unavailable, pending, or already refunded. Please contact support.');
    }
    if (isset($payments[1]) && $payments[1]['timestamp'] === $first['timestamp']) {
      throw new \DomainException('The original PayPal payment is ambiguous. Please contact support.');
    }
    if ($recorded_id !== NULL && $recorded_id !== '' && $recorded_id !== (string) $first['id']) {
      throw new \DomainException('The recorded payment does not match the first PayPal payment. Please contact support.');
    }
    $payment_id = (string) $first['id'];
    // The ID format does not identify the resource type. Probe read-only
    // capture detail first; only a 404 permits checking the legacy sale API.
    try {
      $response = $this->request('GET', $base . '/v2/payments/captures/' . rawurlencode($payment_id), ['headers' => $headers]);
      $type = 'capture';
    }
    catch (RequestException $e) {
      if ($e->getResponse()?->getStatusCode() !== 404) {
        throw $e;
      }
      $response = $this->request('GET', $base . '/v1/payments/sale/' . rawurlencode($payment_id), ['headers' => $headers]);
      $type = 'sale';
    }
    $payment = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    $actual_amount = $type === 'capture' ? ($payment['amount'] ?? []) : [
      'value' => $payment['amount']['total'] ?? '',
      'currency_code' => $payment['amount']['currency'] ?? '',
    ];
    $expected_amount = $first['amount_with_breakdown']['gross_amount'];
    $completed = $type === 'capture' ? ($payment['status'] ?? '') === 'COMPLETED' : ($payment['state'] ?? '') === 'completed';
    if (($payment['id'] ?? '') !== $payment_id || !$completed || !$this->positiveAmount($actual_amount)
      || $actual_amount['currency_code'] !== $expected_amount['currency_code']
      || $this->normalizeDecimal((string) $actual_amount['value']) !== $this->normalizeDecimal((string) $expected_amount['value'])) {
      throw new \DomainException('PayPal payment details do not match the original subscription payment. Please contact support.');
    }
    return ['id' => $payment_id, 'type' => $type];
  }

  /** Refunds a verified legacy subscription sale, with a stable request ID. */
  public function refundSale(object $gateway, string $sale_id): string {
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $response = $this->request('POST', $base . '/v1/payments/sale/' . rawurlencode($sale_id) . '/refund', [
      'headers' => [
        'Authorization' => 'Bearer ' . $this->accessToken($base, $config),
        'Content-Type' => 'application/json',
        'PayPal-Request-Id' => 'lms-r-' . substr(hash('sha256', 'sale:' . $sale_id), 0, 32),
      ],
      'json' => new \stdClass(),
    ]);
    $body = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    if (empty($body['id']) || ($body['state'] ?? '') !== 'completed'
      || (isset($body['sale_id']) && $body['sale_id'] !== $sale_id)) {
      throw new \RuntimeException('PayPal refund requires verification before it can be marked complete.');
    }
    return (string) $body['id'];
  }

  /** Rejects zero, negative, malformed, or currency-less refund targets. */
  private function positiveAmount(array $amount): bool {
    return is_string($amount['currency_code'] ?? NULL)
      && preg_match('/^[A-Z]{3}$/', $amount['currency_code']) === 1
      && preg_match('/^\d+(?:\.\d+)?$/', (string) ($amount['value'] ?? '')) === 1
      && (float) $amount['value'] > 0;
  }

  /**
   * Starts a plan revision and returns PayPal's buyer approval URL.
   */
  public function revise(object $gateway, string $subscription_id, string $plan_id, string $return_url, string $cancel_url, string $request_id): string {
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $response = $this->request('POST', $base . '/v1/billing/subscriptions/' . rawurlencode($subscription_id) . '/revise', [
      'headers' => [
        'Authorization' => 'Bearer ' . $this->accessToken($base, $config),
        'Content-Type' => 'application/json',
        'PayPal-Request-Id' => $request_id,
      ],
      'json' => [
        'plan_id' => $plan_id,
        'application_context' => [
          'return_url' => $return_url,
          'cancel_url' => $cancel_url,
        ],
      ],
    ]);
    $body = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    foreach ($body['links'] ?? [] as $link) {
      if (($link['rel'] ?? '') === 'approve' && !empty($link['href'])) {
        return (string) $link['href'];
      }
    }
    throw new \RuntimeException('PayPal did not return an approval URL for the plan revision.');
  }

  /**
   * Refunds the initially recorded capture and returns PayPal's immutable ID.
   *
   * Exceptions deliberately propagate to the guarantee form, which records
   * recovery work while retaining the immediate access revocation.
   */
  public function refundCapture(object $gateway, string $capture_id): string {
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $response = $this->request('POST', $base . '/v2/payments/captures/' . rawurlencode($capture_id) . '/refund', [
      'headers' => [
        'Authorization' => 'Bearer ' . $this->accessToken($base, $config),
        'Content-Type' => 'application/json',
        'PayPal-Request-Id' => 'lms-r-' . substr(hash('sha256', $capture_id), 0, 32),
        'Accept' => 'application/json',
      ],
      'json' => new \stdClass(),
    ]);
    $body = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    if (empty($body['id']) || ($body['status'] ?? '') !== 'COMPLETED') {
      throw new \RuntimeException('PayPal refund requires verification before it can be marked complete.');
    }
    return (string) $body['id'];
  }

  /** Bounds each network operation well within the financial lock lease. */
  private function request(string $method, string $url, array $options): ResponseInterface {
    return $this->client->request($method, $url, $options + [
      'connect_timeout' => 5,
      'timeout' => 20,
      'allow_redirects' => FALSE,
      'http_errors' => TRUE,
    ]);
  }

  /** Obtains a short-lived OAuth token without persisting a duplicate secret. */
  private function accessToken(string $base, array $config): string {
    $client_id = (string) ($config['client_id'] ?? '');
    $secret = (string) ($config['client_secret'] ?? $config['secret'] ?? '');
    if ($client_id === '' || $secret === '') {
      throw new \RuntimeException('The PayPal payment gateway is missing API credentials.');
    }
    $response = $this->request('POST', $base . '/v1/oauth2/token', ['auth' => [$client_id, $secret], 'form_params' => ['grant_type' => 'client_credentials']]);
    $body = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    if (empty($body['access_token'])) {
      throw new \RuntimeException('PayPal did not return an access token.');
    }
    return (string) $body['access_token'];
  }

  /** Chooses the PayPal sandbox only when the gateway is not explicitly live. */
  private function baseUrl(array $config): string {
    return ($config['mode'] ?? 'test') === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
  }

  /** Retrieves a complete paginated PayPal collection. */
  private function listCollection(object $gateway, string $path, string $key, array $extra_headers = []): array {
    $config = $gateway->getPluginConfiguration();
    $base = $this->baseUrl($config);
    $token = $this->accessToken($base, $config);
    $items = [];
    $page = 1;
    do {
      $response = $this->request('GET', $base . $path, [
        'headers' => $extra_headers + [
          'Authorization' => 'Bearer ' . $token,
          'Content-Type' => 'application/json',
        ],
        'query' => [
          'page_size' => 20,
          'page' => $page,
          'total_required' => 'true',
        ],
      ]);
      $body = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
      foreach ($body[$key] ?? [] as $item) {
        if (is_array($item)) {
          $items[] = $item;
        }
      }
      $total_pages = max(1, (int) ($body['total_pages'] ?? 1));
      $page++;
    } while ($page <= $total_pages);

    return $items;
  }
}
