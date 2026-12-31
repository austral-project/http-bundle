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
 * Austral Maintenance Language Interface.
 *
 * Gives the language of the page of the maintenance when the address of the request has none: domain-bundle gives the
 * language of the domain of the request. Not asked when the whole site is closed (the database is not read). Tagged
 * austral_http.maintenance_language (automatic for the classes of the application implementing this interface).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
interface MaintenanceLanguageInterface
{
  /**
   * Tag of the languages of the maintenance.
   */
  public const string TAG = 'austral_http.maintenance_language';

  /**
   * getLanguage
   *
   * @param Request $request The main request, before the routing
   *
   * @return string|null The language of the page, null when it is not known
   */
  public function getLanguage(Request $request): ?string;
}
