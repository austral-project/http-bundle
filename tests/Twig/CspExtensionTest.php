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

namespace Austral\HttpBundle\Tests\Twig;

use Austral\HttpBundle\Services\CspNonce;
use Austral\HttpBundle\Twig\CspExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;

/**
 * austral_csp_nonce() renders the placeholder of the nonce, replaced by the nonce of the request in the response
 * (SecurityHeadersListener), so a rendering kept in a cache gets the nonce of each response.
 */
final class CspExtensionTest extends TestCase
{
  public function testTheFunctionIsDeclared(): void
  {
    $names = array_map(static fn (TwigFunction $function): string => $function->getName(), new CspExtension(new CspNonce('test-secret'))->getFunctions());

    self::assertSame(['austral_csp_nonce'], $names);
  }

  public function testTheTemplateRendersThePlaceholderOfTheNonce(): void
  {
    $cspNonce = new CspNonce('test-secret');
    $twig = new Environment(new ArrayLoader([
      'page' => '<style nonce="{{ austral_csp_nonce() }}"></style><script nonce="{{ austral_csp_nonce() }}"></script>',
    ]));
    $twig->addExtension(new CspExtension($cspNonce));

    $placeholder = $cspNonce->placeholder();
    $html = $twig->render('page');

    self::assertSame(\sprintf('<style nonce="%1$s"></style><script nonce="%1$s"></script>', $placeholder), $html);
  }

  public function testTheTemplateDoesNotRenderTheNonceOfTheRequest(): void
  {
    $cspNonce = new CspNonce('test-secret');
    $twig = new Environment(new ArrayLoader(['page' => '{{ austral_csp_nonce() }}']));
    $twig->addExtension(new CspExtension($cspNonce));

    $html = $twig->render('page');
    $nonce = $cspNonce->get();

    self::assertStringNotContainsString($nonce, $html);
  }

  /**
   * Without kernel.secret the function fails loudly instead of rendering a placeholder that anyone could guess.
   */
  public function testTheFunctionFailsWithoutSecret(): void
  {
    $twig = new Environment(new ArrayLoader(['page' => '{{ austral_csp_nonce() }}']));
    $twig->addExtension(new CspExtension(new CspNonce('')));

    $this->expectException(RuntimeError::class);

    $twig->render('page');
  }
}
