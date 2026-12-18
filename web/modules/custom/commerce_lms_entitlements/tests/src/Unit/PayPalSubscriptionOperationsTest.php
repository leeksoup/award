<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Unit;

use Drupal\commerce_lms_entitlements\PayPalSubscriptionOperations;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/** Tests PayPal plan creation requests. */
final class PayPalSubscriptionOperationsTest extends UnitTestCase {

  public function testCreatePlanUsesGatewayModeAndIdempotencyKey(): void {
    $history = [];
    $mock = new MockHandler([
      new Response(200, [], json_encode(['access_token' => 'token'], JSON_THROW_ON_ERROR)),
      new Response(201, [], json_encode(['id' => 'P-CREATED', 'status' => 'ACTIVE'], JSON_THROW_ON_ERROR)),
    ]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $operations = new PayPalSubscriptionOperations(new Client(['handler' => $stack]));
    $gateway = new class {
      public function getPluginConfiguration(): array {
        return [
          'mode' => 'live',
          'client_id' => 'client',
          'client_secret' => 'secret',
        ];
      }
    };
    $payload = [
      'product_id' => 'PROD-TEST',
      'name' => 'Test plan',
      'billing_cycles' => [
        [
          'pricing_scheme' => [
            'fixed_price' => [
              'value' => '9.700000',
              'currency_code' => 'USD',
            ],
          ],
        ],
        [
          'pricing_scheme' => [
            'fixed_price' => [
              'value' => '197.000000',
              'currency_code' => 'USD',
            ],
          ],
        ],
      ],
      'payment_preferences' => [
        'setup_fee' => [
          'value' => '0.000000',
          'currency_code' => 'USD',
        ],
      ],
    ];

    $result = $operations->createPlan($gateway, $payload, 'cle-request-id');

    self::assertSame('P-CREATED', $result['id']);
    self::assertCount(2, $history);
    self::assertSame('https://api-m.paypal.com/v1/billing/plans', (string) $history[1]['request']->getUri());
    self::assertSame('cle-request-id', $history[1]['request']->getHeaderLine('PayPal-Request-Id'));
    $sent_payload = json_decode((string) $history[1]['request']->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    self::assertSame('9.7', $sent_payload['billing_cycles'][0]['pricing_scheme']['fixed_price']['value']);
    self::assertSame('197', $sent_payload['billing_cycles'][1]['pricing_scheme']['fixed_price']['value']);
    self::assertSame('0', $sent_payload['payment_preferences']['setup_fee']['value']);
  }

  public function testCreatePlanReportsPayPalValidationDetails(): void {
    $mock = new MockHandler([
      new Response(200, [], json_encode(['access_token' => 'token'], JSON_THROW_ON_ERROR)),
      new Response(400, [], json_encode([
        'name' => 'INVALID_REQUEST',
        'details' => [['field' => '/billing_cycles/0', 'issue' => 'Invalid cycle']],
      ], JSON_THROW_ON_ERROR)),
    ]);
    $operations = new PayPalSubscriptionOperations(new Client([
      'handler' => HandlerStack::create($mock),
    ]));
    $gateway = new class {
      public function getPluginConfiguration(): array {
        return [
          'mode' => 'test',
          'client_id' => 'client',
          'client_secret' => 'secret',
        ];
      }
    };

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('"field":' . json_encode('/billing_cycles/0', JSON_THROW_ON_ERROR));
    $operations->createPlan($gateway, ['name' => 'Invalid'], 'cle-request-id');
  }

  /** Recovery uses the same refund key and bounds all network requests. */
  public function testRefundRecoveryUsesStableIdempotencyAndTimeouts(): void {
    $history = [];
    $responses = [];
    for ($i = 0; $i < 2; $i++) {
      $responses[] = new Response(200, [], '{"access_token":"token"}');
      $responses[] = new Response(201, [], '{"id":"REFUND-1","status":"COMPLETED"}');
    }
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    $operations = new PayPalSubscriptionOperations(new Client(['handler' => $stack]));
    $gateway = new class {
      public function getPluginConfiguration(): array {
        return ['mode' => 'test', 'client_id' => 'client', 'client_secret' => 'secret'];
      }
    };
    self::assertSame('REFUND-1', $operations->refundCapture($gateway, 'CAPTURE-1'));
    self::assertSame('REFUND-1', $operations->refundCapture($gateway, 'CAPTURE-1'));
    $key = $history[1]['request']->getHeaderLine('PayPal-Request-Id');
    self::assertNotEmpty($key);
    self::assertLessThanOrEqual(38, strlen($key));
    self::assertSame($key, $history[3]['request']->getHeaderLine('PayPal-Request-Id'));
    foreach ([1, 3] as $index) {
      self::assertSame('application/json', $history[$index]['request']->getHeaderLine('Content-Type'));
      self::assertSame('application/json', $history[$index]['request']->getHeaderLine('Accept'));
      self::assertSame('{}', (string) $history[$index]['request']->getBody());
    }
    foreach ($history as $exchange) {
      self::assertSame(20, $exchange['options']['timeout']);
      self::assertSame(5, $exchange['options']['connect_timeout']);
      self::assertFalse($exchange['options']['allow_redirects']);
    }
  }

  /** A pending or failed refund must remain visible for recovery. */
  public function testPendingRefundIsNotReportedAsCompleted(): void {
    $operations = new PayPalSubscriptionOperations(new Client(['handler' => HandlerStack::create(new MockHandler([
      new Response(200, [], '{"access_token":"token"}'),
      new Response(201, [], '{"id":"REFUND-1","status":"PENDING"}'),
    ]))]));
    $gateway = new class {
      public function getPluginConfiguration(): array {
        return ['mode' => 'test', 'client_id' => 'client', 'client_secret' => 'secret'];
      }
    };
    $this->expectException(\RuntimeException::class);
    $operations->refundCapture($gateway, 'CAPTURE-1');
  }

  /** Unsorted history must resolve the first paid capture, not the last renewal. */
  public function testResolvesFirstSubscriptionCaptureFromHistory(): void {
    $first = $this->transaction('CAPTURE-FIRST', 1_700_000_010);
    $later = $this->transaction('CAPTURE-LATER', 1_700_000_050);
    $failed = $this->transaction('DECLINED-ATTEMPT', 1_700_000_005);
    $failed['status'] = 'DECLINED';
    $history = [];
    $operations = $this->refundOperations([
      ['transactions' => [$later, $failed, $first], 'total_pages' => 1, 'total_items' => 3],
      ['id' => 'CAPTURE-FIRST', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '10.00']],
    ], $history);
    $target = $operations->resolveSubscriptionRefundTarget($this->refundGateway(), $this->refundSubscription(), 1_700_000_100);
    self::assertSame(['id' => 'CAPTURE-FIRST', 'type' => 'capture'], $target);
    self::assertSame('/v1/billing/subscriptions/I-SUB/transactions', $history[1]['request']->getUri()->getPath());
    parse_str($history[1]['request']->getUri()->getQuery(), $query);
    self::assertSame(gmdate('Y-m-d\TH:i:s\Z', 1_700_000_000), $query['start_time']);
    self::assertSame(gmdate('Y-m-d\TH:i:s\Z', 1_700_000_100), $query['end_time']);
    self::assertSame('/v2/payments/captures/CAPTURE-FIRST', $history[2]['request']->getUri()->getPath());
  }

  /** A read-only capture 404 permits verification of a legacy sale resource. */
  public function testResolvesLegacySubscriptionSaleAfterCaptureNotFound(): void {
    $history = [];
    $operations = $this->refundOperations([
      ['transactions' => [$this->transaction('SALE-FIRST', 1_700_000_010)]],
      new Response(404, [], '{"name":"RESOURCE_NOT_FOUND"}'),
      ['id' => 'SALE-FIRST', 'state' => 'completed', 'amount' => ['currency' => 'USD', 'total' => '10.00']],
    ], $history);
    self::assertSame(['id' => 'SALE-FIRST', 'type' => 'sale'], $operations->resolveSubscriptionRefundTarget($this->refundGateway(), $this->refundSubscription(), 1_700_000_100));
    self::assertSame('/v1/payments/sale/SALE-FIRST', $history[3]['request']->getUri()->getPath());
    self::assertSame('GET', $history[2]['request']->getMethod());
    self::assertSame('GET', $history[3]['request']->getMethod());
  }

  /**
   * Authentication/provider errors cannot cause a different refund API attempt.
   *
   * @dataProvider captureProbeErrorProvider
   */
  public function testOnlyCaptureNotFoundPermitsSaleProbe(int $status): void {
    $history = [];
    $operations = $this->refundOperations([
      ['transactions' => [$this->transaction('PAYMENT-FIRST', 1_700_000_010)]],
      new Response($status, [], '{"name":"UPSTREAM_ERROR"}'),
    ], $history);
    try {
      $operations->resolveSubscriptionRefundTarget($this->refundGateway(), $this->refundSubscription(), 1_700_000_100);
      self::fail('The failed capture probe must propagate.');
    }
    catch (\GuzzleHttp\Exception\RequestException) {
      self::assertCount(3, $history);
      self::assertSame('/v2/payments/captures/PAYMENT-FIRST', $history[2]['request']->getUri()->getPath());
    }
  }

  public static function captureProbeErrorProvider(): array {
    return [[401], [403], [500]];
  }

  /**
   * Partial, ambiguous, or already-refunded history cannot select a renewal.
   *
   * @dataProvider invalidRefundHistoryProvider
   */
  public function testRejectsUnverifiableSubscriptionHistory(array $body, ?string $recorded_id = NULL): void {
    $history = [];
    $operations = $this->refundOperations([$body], $history);
    try {
      $operations->resolveSubscriptionRefundTarget($this->refundGateway(), $this->refundSubscription(), 1_700_000_100, $recorded_id);
      self::fail('The refund history must be rejected.');
    }
    catch (\DomainException) {
      self::assertCount(2, $history);
      self::assertSame('GET', $history[1]['request']->getMethod());
    }
  }

  public static function invalidRefundHistoryProvider(): array {
    $first = self::transaction('FIRST', 1_700_000_010);
    $later = self::transaction('RENEWAL', 1_700_000_050);
    return [
      'no payment' => [['transactions' => []]],
      'missing transactions' => [[]],
      'multiple pages' => [['transactions' => [$first], 'total_pages' => 2]],
      'invalid page count' => [['transactions' => [$first], 'total_pages' => 'invalid']],
      'negative total' => [['transactions' => [$first], 'total_items' => -1]],
      'missing rows' => [['transactions' => [$first], 'total_items' => 2]],
      'next link without totals' => [['transactions' => [$first], 'links' => [['rel' => 'next', 'href' => 'https://untrusted.invalid/']]]],
      'refunded original' => [['transactions' => [array_replace($first, ['status' => 'REFUNDED']), $later]]],
      'partially refunded original' => [['transactions' => [array_replace($first, ['status' => 'PARTIALLY_REFUNDED']), $later]]],
      'pending original' => [['transactions' => [array_replace($first, ['status' => 'PENDING']), $later]]],
      'ambiguous first payment' => [['transactions' => [$first, array_replace($first, ['id' => 'TIED'])]]],
      'wrong recorded ID' => [['transactions' => [$first, $later]], 'RENEWAL'],
      'invalid time' => [['transactions' => [array_replace($first, ['time' => 'invalid'])]]],
      'missing ID' => [['transactions' => [array_replace($first, ['id' => ''])]]],
      'zero amount' => [['transactions' => [array_replace_recursive($first, ['amount_with_breakdown' => ['gross_amount' => ['value' => '0.00']]])]]],
      'negative amount' => [['transactions' => [array_replace_recursive($first, ['amount_with_breakdown' => ['gross_amount' => ['value' => '-10.00']]])]]],
    ];
  }

  /**
   * A payment ID must resolve to completed details with the exact gross amount.
   *
   * @dataProvider invalidRefundPaymentProvider
   */
  public function testRejectsMismatchedSubscriptionPayment(array $payment): void {
    $history = [];
    $operations = $this->refundOperations([['transactions' => [$this->transaction('FIRST', 1_700_000_010)]], $payment], $history);
    $this->expectException(\DomainException::class);
    $operations->resolveSubscriptionRefundTarget($this->refundGateway(), $this->refundSubscription(), 1_700_000_100);
  }

  public static function invalidRefundPaymentProvider(): array {
    $payment = ['id' => 'FIRST', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '10.00']];
    return [
      'wrong ID' => [array_replace($payment, ['id' => 'OTHER'])],
      'pending' => [array_replace($payment, ['status' => 'PENDING'])],
      'refunded' => [array_replace($payment, ['status' => 'REFUNDED'])],
      'different amount' => [array_replace_recursive($payment, ['amount' => ['value' => '100.00']])],
      'different currency' => [array_replace_recursive($payment, ['amount' => ['currency_code' => 'EUR']])],
    ];
  }

  /** A missing creation time cannot be replaced by a latest-payment window. */
  public function testRefundLookupRequiresCreationTime(): void {
    $history = [];
    $operations = $this->refundOperations([], $history);
    try {
      $operations->resolveSubscriptionRefundTarget($this->refundGateway(), ['id' => 'I-SUB'], 1_700_000_100);
      self::fail('Creation time is required for the complete history.');
    }
    catch (\DomainException) {
      self::assertSame([], $history);
    }
  }

  /** Sale refund requests use their own endpoint, object body, and stable key. */
  public function testSaleRefundUsesCompletedStateAndStableRequestKey(): void {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
      new Response(200, [], '{"access_token":"token"}'),
      new Response(201, [], '{"id":"REFUND-1","state":"completed","sale_id":"SALE-1"}'),
      new Response(200, [], '{"access_token":"token"}'),
      new Response(200, [], '{"id":"REFUND-1","state":"completed","sale_id":"SALE-1"}'),
    ]));
    $stack->push(Middleware::history($history));
    $operations = new PayPalSubscriptionOperations(new Client(['handler' => $stack]));
    self::assertSame('REFUND-1', $operations->refundSale($this->refundGateway(), 'SALE-1'));
    self::assertSame('REFUND-1', $operations->refundSale($this->refundGateway(), 'SALE-1'));
    self::assertSame('/v1/payments/sale/SALE-1/refund', $history[1]['request']->getUri()->getPath());
    self::assertSame('{}', (string) $history[1]['request']->getBody());
    self::assertSame('application/json', $history[1]['request']->getHeaderLine('Content-Type'));
    self::assertNotEmpty($history[1]['request']->getHeaderLine('PayPal-Request-Id'));
    self::assertSame($history[1]['request']->getHeaderLine('PayPal-Request-Id'), $history[3]['request']->getHeaderLine('PayPal-Request-Id'));
    self::assertSame(20, $history[1]['options']['timeout']);
  }

  /** A pending legacy refund also requires recovery instead of success. */
  public function testPendingSaleRefundRequiresVerification(): void {
    $history = [];
    $operations = $this->refundOperations([['id' => 'REFUND-1', 'state' => 'pending', 'sale_id' => 'SALE-1']], $history);
    $this->expectException(\RuntimeException::class);
    $operations->refundSale($this->refundGateway(), 'SALE-1');
  }

  private static function transaction(string $id, int $time): array {
    return ['id' => $id, 'status' => 'COMPLETED', 'time' => gmdate('c', $time), 'amount_with_breakdown' => ['gross_amount' => ['currency_code' => 'USD', 'value' => '10.00']]];
  }

  private function refundSubscription(): array {
    return ['id' => 'I-SUB', 'create_time' => gmdate('c', 1_700_000_000)];
  }

  private function refundGateway(): object {
    return new class {
      public function getPluginConfiguration(): array {
        return ['mode' => 'test', 'client_id' => 'client', 'client_secret' => 'secret'];
      }
    };
  }

  /** Supplies one OAuth exchange followed by the given API responses. */
  private function refundOperations(array $bodies, array &$history): PayPalSubscriptionOperations {
    $responses = [new Response(200, [], '{"access_token":"token"}')];
    foreach ($bodies as $body) {
      $responses[] = is_array($body) ? new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR)) : $body;
    }
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    return new PayPalSubscriptionOperations(new Client(['handler' => $stack]));
  }

}
