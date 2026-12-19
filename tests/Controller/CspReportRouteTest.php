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

namespace Austral\HttpBundle\Tests\Controller;

use Austral\HttpBundle\Controller\CspReportController;
use Austral\HttpBundle\Services\SecurityHeaders;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Routing\Loader\YamlFileLoader;

/**
 * The route of the violation reports, imported by the application from the routes of the bundle: POST only, to the
 * report controller, with the name read by SecurityHeaders.
 */
final class CspReportRouteTest extends TestCase
{
  public function testTheRouteOfTheReports(): void
  {
    $loader = new YamlFileLoader(new FileLocator(\dirname(__DIR__, 2).'/src/Resources/config'));
    $route = $loader->load('routes.yaml')->get(SecurityHeaders::REPORT_ROUTE);

    self::assertNotNull($route);
    self::assertSame('/_austral/csp-report', $route->getPath());
    self::assertSame(['POST'], $route->getMethods());
    self::assertSame(CspReportController::class.'::report', $route->getDefault('_controller'));
  }
}
