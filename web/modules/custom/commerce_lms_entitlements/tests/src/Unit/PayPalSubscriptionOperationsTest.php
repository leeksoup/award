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

}
