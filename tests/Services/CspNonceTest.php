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

namespace Austral\HttpBundle\Tests\Services;

use Austral\HttpBundle\Services\CspNonce;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One nonce per request: the same for every call, a new one after kernel.reset. One placeholder per secret: the same
 * for every request, unknown without the secret, replaced by the nonce in the content of a response.
 */
final class CspNonceTest extends TestCase
{
  private const string SECRET = 'test-secret';

  public function testHasSecret(): void
  {
    $withSecret = new CspNonce(self::SECRET)->hasSecret();
    $withoutSecret = new CspNonce('')->hasSecret();

    self::assertTrue($withSecret);
    self::assertFalse($withoutSecret);
  }

  /**
   * Without secret only the placeholder fails: the nonce itself does not need the secret.
   */
  public function testWithoutSecretTheNonceIsStillCreated(): void
  {
    $nonce = new CspNonce('')->get();

    self::assertSame(CspNonce::LENGTH, \strlen((string) base64_decode($nonce, true)));
  }

  public function testThePlaceholderNeedsTheSecret(): void
  {
    $cspNonce = new CspNonce('');

    $this->expectException(\LogicException::class);

    $cspNonce->placeholder();
  }

  public function testTheNonceIs128BitsInBase64(): void
  {
    $nonce = new CspNonce(self::SECRET)->get();

    self::assertMatchesRegularExpression('#^[A-Za-z0-9+/]+={0,2}$#', $nonce);
    self::assertSame(CspNonce::LENGTH, \strlen((string) base64_decode($nonce, true)));
  }

  public function testTheNonceIsTheSameDuringARequest(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $first = $cspNonce->get();
    $second = $cspNonce->get();

    self::assertSame($first, $second);
  }

  public function testResetGivesANewNonce(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $first = $cspNonce->get();
    $cspNonce->reset();
    $second = $cspNonce->get();

    self::assertNotSame($first, $second);
  }

  public function testTwoRequestsHaveTwoNonces(): void
  {
    self::assertNotSame(new CspNonce(self::SECRET)->get(), new CspNonce(self::SECRET)->get());
  }

  public function testThePlaceholderIsAPrefixAndAHash(): void
  {
    $placeholder = new CspNonce(self::SECRET)->placeholder();

    self::assertMatchesRegularExpression('#^austral-csp-[a-f0-9]{24}$#', $placeholder);
    self::assertStringStartsWith(CspNonce::PLACEHOLDER_PREFIX, $placeholder);
    self::assertSame(\strlen(CspNonce::PLACEHOLDER_PREFIX) + CspNonce::PLACEHOLDER_HASH_LENGTH, \strlen($placeholder));
  }

  public function testThePlaceholderIsTheSameForEveryRequest(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $first = $cspNonce->placeholder();
    $cspNonce->reset();
    $afterReset = $cspNonce->placeholder();
    $otherInstance = new CspNonce(self::SECRET)->placeholder();

    self::assertSame($first, $afterReset);
    self::assertSame($first, $otherInstance);
  }

  public function testThePlaceholderDependsOnTheSecret(): void
  {
    $placeholder = new CspNonce(self::SECRET)->placeholder();
    $otherPlaceholder = new CspNonce('another-secret')->placeholder();

    self::assertNotSame($placeholder, $otherPlaceholder);
  }

  /**
   * The placeholder does not show the secret, nor a plain hash of it that anyone could compute from a leaked secret
   * of another application or from a guessed one.
   */
  public function testThePlaceholderDoesNotShowTheSecret(): void
  {
    $placeholder = new CspNonce(self::SECRET)->placeholder();
    $hash = substr($placeholder, \strlen(CspNonce::PLACEHOLDER_PREFIX));

    self::assertStringNotContainsString(self::SECRET, $placeholder);
    self::assertStringNotContainsString($hash, hash('sha256', self::SECRET));
    self::assertStringNotContainsString($hash, hash('sha256', ''));
  }

  public function testThePlaceholderIsNotTheNonce(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $nonce = $cspNonce->get();
    $placeholder = $cspNonce->placeholder();

    self::assertNotSame($nonce, $placeholder);
    self::assertStringNotContainsString($nonce, $placeholder);
  }

  public function testThePlaceholdersOfAResponseAreReplacedByTheNonce(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $placeholder = $cspNonce->placeholder();
    $response = new Response(\sprintf('<style nonce="%1$s"></style><script nonce="%1$s"></script>', $placeholder));

    $cspNonce->replacePlaceholders($response);
    $nonce = $cspNonce->get();

    self::assertSame(\sprintf('<style nonce="%1$s"></style><script nonce="%1$s"></script>', $nonce), $response->getContent());
  }

  public function testThePlaceholdersAreReplacedWhateverTheContentType(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $placeholder = $cspNonce->placeholder();
    $response = new JsonResponse(['html' => '<script nonce="'.$placeholder.'"></script>']);

    $cspNonce->replacePlaceholders($response);
    $content = (string) $response->getContent();
    $nonce = $cspNonce->get();

    self::assertStringNotContainsString($placeholder, $content);
    self::assertStringContainsString($nonce, $content);
  }

  public function testAContentWithoutPlaceholderIsKept(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $response = new Response('<p>Austral</p>');

    $cspNonce->replacePlaceholders($response);

    self::assertSame('<p>Austral</p>', $response->getContent());
  }

  public function testTheContentOfAStreamedResponseIsNotRead(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $placeholder = $cspNonce->placeholder();
    $response = new StreamedResponse(static function () use ($placeholder): void {
      echo $placeholder;
    });

    $cspNonce->replacePlaceholders($response);
    ob_start();
    $response->sendContent();
    $output = ob_get_clean();

    self::assertSame($placeholder, $output);
  }

  public function testTheContentOfABinaryFileResponseIsNotRead(): void
  {
    $cspNonce = new CspNonce(self::SECRET);
    $placeholder = $cspNonce->placeholder();
    $path = tempnam(sys_get_temp_dir(), 'austral-csp-');
    self::assertIsString($path);
    try
    {
      file_put_contents($path, $placeholder);
      $response = new BinaryFileResponse($path);

      $cspNonce->replacePlaceholders($response);
      $content = file_get_contents($response->getFile()->getPathname());

      self::assertSame($placeholder, $content);
    }
    finally
    {
      unlink($path);
    }
  }

  /**
   * Without secret no placeholder can be rendered: the content is kept and nothing fails.
   */
  public function testWithoutSecretTheContentIsKept(): void
  {
    $placeholder = new CspNonce(self::SECRET)->placeholder();
    $response = new Response('<script nonce="'.$placeholder.'"></script>');

    new CspNonce('')->replacePlaceholders($response);

    self::assertSame('<script nonce="'.$placeholder.'"></script>', $response->getContent());
  }
}
