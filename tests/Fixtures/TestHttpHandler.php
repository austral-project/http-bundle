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

namespace Austral\HttpBundle\Tests\Fixtures;

use Austral\HttpBundle\Handler\HttpHandler;

/**
 * Concrete HTTP handler used by the tests.
 *
 * @extends HttpHandler<object>
 */
final class TestHttpHandler extends HttpHandler
{
}
