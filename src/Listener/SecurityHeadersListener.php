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

namespace Austral\HttpBundle\Listener;

use Austral\HttpBundle\Services\CspNonce;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\HttpBundle\Services\SecurityHeaders;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Austral Security Headers Listener.
 *
 * On the main response (kernel.response, priority -10):
 *  - replaces the placeholder of the CSP nonce (austral_csp_nonce()) by the nonce of the request in the content,
 *    whatever its type, except for a StreamedResponse or a BinaryFileResponse (CspNonce::replacePlaceholders());
 *    HttpListener replaces it again after austral.http.response, for the content added by its subscribers;
 *  - sets the Content Security Policy of the security context of the request (HttpRequest::getSecurityContext()),
 *    unless the response already has a Content-Security-Policy or Content-Security-Policy-Report-Only header;
 *  - sets each security header that the response does not already have.
 *
 * Priority -10: after the listeners of the application (priority 0) that set their own headers, before the profiler
 * and the web debug toolbar (-100 and -128, which add their nonces to the CSP header) and before the compression of
 * HttpListener (-2048, the content must not be compressed yet).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class SecurityHeadersListener
{
  /**
   * SecurityHeadersListener constructor
   *
   * @param SecurityHeaders     $securityHeaders
   * @param CspNonce            $cspNonce
   * @param HttpRequest<object> $httpRequest
   */
  public function __construct(
    private readonly SecurityHeaders $securityHeaders,
    private readonly CspNonce $cspNonce,
    private readonly HttpRequest $httpRequest,
  ) {
  }

  /**
   * onResponse
   * Replaces the placeholder of the nonce and sets the security headers of the main response.
   *
   * @param ResponseEvent $event
   *
   * @return void
   */
  public function onResponse(ResponseEvent $event): void
  {
    if (!$event->isMainRequest())
    {
      return;
    }

    $response = $event->getResponse();
    $this->cspNonce->replacePlaceholders($response);

    $context = $this->httpRequest->getSecurityContext();
    $headers = $response->headers;
    if (!$headers->has(SecurityHeaders::HEADER_CSP) && !$headers->has(SecurityHeaders::HEADER_CSP_REPORT_ONLY))
    {
      foreach ($this->securityHeaders->getContentSecurityPolicyHeaders($context) as $name => $value)
      {
        if (!$headers->has($name))
        {
          $headers->set($name, $value);
        }
      }
    }
    foreach ($this->securityHeaders->getSecurityHeaders($context, $event->getRequest()->isSecure()) as $name => $value)
    {
      if (!$headers->has($name))
      {
        $headers->set($name, $value);
      }
    }
  }
}
