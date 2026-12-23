<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Unit;

use Drupal\commerce_lms_entitlements\VipBookingManager;
use Drupal\Tests\UnitTestCase;

/** Tests UTC storage parsing across server timezones and daylight saving time. */
final class VipSessionTimeTest extends UnitTestCase {

  /** @dataProvider timeProvider */
  public function testStoredUtcTime(string $server_timezone, string $stored, string $display): void {
    $original_timezone = date_default_timezone_get();
    date_default_timezone_set($server_timezone);
    try {
      $manager = (new \ReflectionClass(VipBookingManager::class))->newInstanceWithoutConstructor();
      $instance = new class($stored) {
        public function __construct(private string $value) {}
        public function get(string $field): object { return (object) ['value' => $this->value]; }
      };
      $timestamp = $manager->startTimestamp($instance);
      self::assertSame(strtotime($stored . 'Z'), $timestamp);
      $local = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('America/Los_Angeles'));
      self::assertSame($display, $local->format('Y-m-d H:i T'));
    }
    finally {
      date_default_timezone_set($original_timezone);
    }
  }

  public static function timeProvider(): array {
    $cases = [];
    foreach (['UTC', 'America/Los_Angeles', 'Asia/Tokyo'] as $timezone) {
      $cases[] = [$timezone, '2026-12-23T16:00:00', '2026-12-23 08:00 PST'];
      $cases[] = [$timezone, '2027-07-23T16:00:00', '2027-07-23 09:00 PDT'];
    }
    return $cases;
  }

}
