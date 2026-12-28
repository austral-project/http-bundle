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
 * Austral Maintenance Switch Interface.
 *
 * Puts the site of a request in maintenance, in addition to the global switch (austral_http.maintenance.enabled, which
 * wins): domain-bundle puts a domain in maintenance from its form. Tagged austral_http.maintenance_switch (automatic for
 * the classes of the application implementing this interface).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
interface MaintenanceSwitchInterface
{
  /**
   * Tag of the switches.
   */
  public const string TAG = 'austral_http.maintenance_switch';

  /**
   * isEnabled
   *
   * @param Request $request The main request
   *
   * @return bool True when the site of the request is in maintenance
   */
  public function isEnabled(Request $request): bool;
}
