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

namespace Austral\HttpBundle\Services;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Austral CSP Nonce.
 *
 * Nonce of the Content Security Policy for the current request: one random value, the same for every inline
 * <style> and <script> of the response (and, with the CSP, for the header). It is created on first use and
 * forgotten by kernel.reset, so a new request gets a new nonce.
 *
 * Templates do not write the nonce itself but a placeholder (placeholder()): a fixed key derived from the secret of
 * the application, the same for every request. SecurityHeadersListener replaces it by the nonce of the request in
 * the content of the main response (and HttpListener again after austral.http.response, before the compression). A
 * rendering kept in a cache (RenderCache of cache-bundle…) therefore keeps the placeholder, and each response gets
 * its own nonce. The placeholder cannot be guessed without the secret, so a content written by a user cannot use it
 * to get the nonce of the response. Without secret, only placeholder() fails: the pages that do not use
 * austral_csp_nonce() are not affected.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class CspNonce implements ResetInterface
{
  /**
   * Bytes of randomness of a nonce (128 bits, as recommended by the CSP specification).
   */
  public const int LENGTH = 16;

  /**
   * Prefix of the placeholder written in the templates.
   */
  public const string PLACEHOLDER_PREFIX = 'austral-csp-';

  /**
   * Characters of the hash of the secret added to the prefix of the placeholder (96 bits in hexadecimal).
   */
  public const int PLACEHOLDER_HASH_LENGTH = 24;

  /**
   * @var string|null Nonce of the current request, null until it is used
   */
  private ?string $nonce = null;

  /**
   * @var string|null Placeholder of the nonce, computed on first use (the same for every request)
   */
  private ?string $placeholder = null;

  /**
   * CspNonce constructor
   *
   * @param string $secret Secret of the application (%kernel.secret%), from which the placeholder is derived
   */
  public function __construct(
    private readonly string $secret,
  ) {
  }

  /**
   * hasSecret
   * The secret is set: without it, no placeholder can be rendered nor replaced.
   *
   * @return bool
   */
  public function hasSecret(): bool
  {
    return '' !== $this->secret;
  }

  /**
   * get
   * The nonce of the current request, encoded in base64.
   *
   * @return string
   *
   * @throws \Random\RandomException when no source of randomness is available
   */
  public function get(): string
  {
    return $this->nonce ??= base64_encode(random_bytes(self::LENGTH));
  }

  /**
   * placeholder
   * Key written in the templates instead of the nonce (austral_csp_nonce()), replaced by the nonce of the request in
   * the content of the main response. It is made of the prefix and the first characters of an HMAC-SHA-256 keyed
   * with the secret: only [a-z0-9-], stable between requests, and unknown without the secret.
   *
   * @return string
   *
   * @throws \LogicException when the secret is empty (the placeholder could be guessed)
   */
  public function placeholder(): string
  {
    if (!$this->hasSecret())
    {
      throw new \LogicException('kernel.secret (APP_SECRET) is empty: austral_csp_nonce() needs it.');
    }

    return $this->placeholder ??= self::PLACEHOLDER_PREFIX.substr(hash_hmac('sha256', self::PLACEHOLDER_PREFIX.'placeholder', $this->secret), 0, self::PLACEHOLDER_HASH_LENGTH);
  }

  /**
   * replacePlaceholders
   * Replaces the placeholder by the nonce of the request in the content of a response, whatever its type. A
   * StreamedResponse or a BinaryFileResponse is left unchanged (its content is not in memory), and nothing is done
   * without secret (no placeholder could be rendered).
   *
   * @param Response $response
   *
   * @return void
   *
   * @throws \Random\RandomException when no source of randomness is available
   */
  public function replacePlaceholders(Response $response): void
  {
    if (!$this->hasSecret() || $response instanceof StreamedResponse || $response instanceof BinaryFileResponse)
    {
      return;
    }

    $content = $response->getContent();
    $placeholder = $this->placeholder();
    if (!\is_string($content) || !str_contains($content, $placeholder))
    {
      return;
    }

    $response->setContent(str_replace($placeholder, $this->get(), $content));
  }

  /**
   * reset
   * Forgets the nonce: the next request gets a new one. The placeholder does not change.
   *
   * @return void
   */
  public function reset(): void
  {
    $this->nonce = null;
  }
}
