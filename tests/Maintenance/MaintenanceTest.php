<?php

/*
 * This file is part of the Austral Http Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\HttpBundle\Tests\Maintenance;

use Austral\HttpBundle\Maintenance\Maintenance;
use Austral\HttpBundle\Maintenance\MaintenanceBypassInterface;
use Austral\HttpBundle\Maintenance\MaintenanceSwitchInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The maintenance: the global switch wins, then the switches of the bundles; the excepted paths and the bypasses.
 */
#[CoversClass(Maintenance::class)]
final class MaintenanceTest extends TestCase
{
  public function testOffByDefault(): void
  {
    $maintenance = new Maintenance();

    self::assertFalse($maintenance->isEnabled(Request::create('/')));
    self::assertFalse($maintenance->isGlobal());
  }

  public function testTheGlobalSwitchWins(): void
  {
    $maintenance = new Maintenance(true, [], [$this->switch(false)]);

    self::assertTrue($maintenance->isEnabled(Request::create('/')));
    self::assertTrue($maintenance->isGlobal());
  }

  public function testTheSwitchesOfTheBundles(): void
  {
    $maintenance = new Maintenance(false, [], [$this->switch(false), new class implements MaintenanceSwitchInterface {
      public function isEnabled(Request $request): bool
      {
        return 'site-b.austral.test' === $request->getHost();
      }
    }]);

    self::assertTrue($maintenance->isEnabled(Request::create('https://site-b.austral.test/')));
    self::assertFalse($maintenance->isEnabled(Request::create('https://www.austral.test/')), 'Another domain.');
    self::assertFalse($maintenance->isGlobal());
  }

  public function testTheExceptedPaths(): void
  {
    $maintenance = new Maintenance(true, ['^/austral-admin', '^/healthcheck$']);

    self::assertTrue($maintenance->isExcepted(Request::create('/austral-admin/login')));
    self::assertTrue($maintenance->isExcepted(Request::create('/healthcheck')));
    self::assertFalse($maintenance->isExcepted(Request::create('/healthcheck/other')));
    self::assertFalse($maintenance->isExcepted(Request::create('/about')));
  }

  public function testTheBypasses(): void
  {
    self::assertFalse(new Maintenance(true)->isBypassed(Request::create('/')));
    self::assertTrue(new Maintenance(true, [], [], [$this->bypass(false), $this->bypass(true)])->isBypassed(Request::create('/')));
  }

  private function switch(bool $enabled): MaintenanceSwitchInterface
  {
    $switch = $this->createStub(MaintenanceSwitchInterface::class);
    $switch->method('isEnabled')->willReturn($enabled);

    return $switch;
  }

  private function bypass(bool $bypasses): MaintenanceBypassInterface
  {
    $bypass = $this->createStub(MaintenanceBypassInterface::class);
    $bypass->method('bypasses')->willReturn($bypasses);

    return $bypass;
  }
}
