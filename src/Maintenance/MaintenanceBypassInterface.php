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

namespace Austral\HttpBundle\Maintenance;

use Symfony\Component\HttpFoundation\Request;

/**
 * Austral Maintenance Bypass Interface.
 *
 * Lets a visitor see the site during the maintenance: admin-bundle lets the users connected to the admin through. The
 * response of a request let through is private and not stored (Cache-Control: private, no-store) and shows a banner.
 * Tagged austral_http.maintenance_bypass (automatic for the classes of the application implementing this interface).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
interface MaintenanceBypassInterface
{
  /**
   * Tag of the bypasses.
   */
  public const string TAG = 'austral_http.maintenance_bypass';

  /**
   * bypasses
   *
   * @param Request $request The main request
   *
   * @return bool True when the visitor of the request sees the site
   */
  public function bypasses(Request $request): bool;
}
