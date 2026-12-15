<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_lms_entitlements\Unit;

use Drupal\commerce_lms_entitlements\FinancialTransitionLock;
use Drupal\Core\Lock\LockBackendInterface;
use PHPUnit\Framework\TestCase;

/** @group commerce_lms_entitlements */
final class FinancialTransitionLockTest extends TestCase {

  public function testBusyLockNeverRunsOperation(): void {
    $backend = $this->createMock(LockBackendInterface::class);
    $backend->expects(self::once())->method('acquire')->with('commerce_lms_financial:22', 300.0)->willReturn(FALSE);
    $backend->expects(self::never())->method('release');
    $this->expectException(\DomainException::class);
    (new FinancialTransitionLock($backend))->run(22, static function (): void {
      self::fail('A competing request must not contact PayPal.');
    });
  }

  public function testFailureReleasesLock(): void {
    $backend = $this->createMock(LockBackendInterface::class);
    $backend->method('acquire')->willReturn(TRUE);
    $backend->expects(self::once())->method('release')->with('commerce_lms_financial:22');
    $this->expectException(\RuntimeException::class);
    (new FinancialTransitionLock($backend))->run(22, static function (): void {
      throw new \RuntimeException('Remote failure.');
    });
  }

  public function testReentrantTransitionCannotExtendAndBypassLock(): void {
    $backend = $this->createMock(LockBackendInterface::class);
    $backend->expects(self::once())->method('acquire')->willReturn(TRUE);
    $backend->expects(self::once())->method('release');
    $transitions = new FinancialTransitionLock($backend);
    $this->expectException(\DomainException::class);
    $transitions->run(22, fn () => $transitions->run(22, static fn () => self::fail('Reentrant operation must be rejected.')));
  }

}
