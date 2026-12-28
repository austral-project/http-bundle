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
 * Austral Maintenance.
 *
 * The maintenance of the site: the global switch (austral_http.maintenance.enabled, an environment variable for a
 * deployment) wins, then the switches of the bundles (MaintenanceSwitchInterface: a domain...). The paths of
 * austral_http.maintenance.except (the admin, the profiler, the assets...) are never in maintenance; the bypasses
 * (MaintenanceBypassInterface: a user connected to the admin...) let a visitor see the site.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class Maintenance
{
  /**
   * Maintenance constructor
   *
   * @param bool                                 $enabled  austral_http.maintenance.enabled
   * @param list<string>                         $except   austral_http.maintenance.except: regular expressions of paths
   * @param iterable<MaintenanceSwitchInterface> $switches Services tagged "austral_http.maintenance_switch"
   * @param iterable<MaintenanceBypassInterface> $bypasses Services tagged "austral_http.maintenance_bypass"
   */
  public function __construct(
    private readonly bool $enabled = false,
    private readonly array $except = [],
    private readonly iterable $switches = [],
    private readonly iterable $bypasses = [],
  ) {
  }

  /**
   * isGlobal
   *
   * @return bool True when the global switch puts every site in maintenance
   */
  public function isGlobal(): bool
  {
    return $this->enabled;
  }

  /**
   * isEnabled
   *
   * @param Request $request
   *
   * @return bool True when the site of the request is in maintenance
   */
  public function isEnabled(Request $request): bool
  {
    if ($this->enabled)
    {
      return true;
    }
    foreach ($this->switches as $switch)
    {
      if ($switch->isEnabled($request))
      {
        return true;
      }
    }

    return false;
  }

  /**
   * isExcepted
   *
   * @param Request $request
   *
   * @return bool True when the path of the request is one of austral_http.maintenance.except
   */
  public function isExcepted(Request $request): bool
  {
    $path = $request->getPathInfo();
    foreach ($this->except as $pattern)
    {
      if (1 === preg_match('{'.$pattern.'}', $path))
      {
        return true;
      }
    }

    return false;
  }

  /**
   * isBypassed
   *
   * @param Request $request
   *
   * @return bool True when a bypass lets the visitor of the request see the site
   */
  public function isBypassed(Request $request): bool
  {
    foreach ($this->bypasses as $bypass)
    {
      if ($bypass->bypasses($request))
      {
        return true;
      }
    }

    return false;
  }
}
