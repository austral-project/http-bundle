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

use Austral\HttpBundle\Maintenance\Maintenance;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Twig\Environment;

/**
 * Austral Maintenance Listener.
 *
 * During the maintenance (Maintenance::isEnabled()), the main request of a path that is not excepted answers 503 before
 * the routing (kernel.request, priority 35, after the domain of the request): the page of austral_http.maintenance.template,
 * or JSON for a request that asks for it (the API...), with Retry-After, X-Robots-Tag: noindex and no cache. A visitor
 * let through (Maintenance::isBypassed()) sees the site: his responses are private and not stored, and an HTML page
 * gets the banner of the maintenance before </body> (kernel.response, before the nonce of the CSP is set).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class MaintenanceListener
{
  /**
   * Attribute of a request let through during the maintenance.
   */
  public const string ATTRIBUTE_BYPASSED = '_austral_maintenance_bypassed';

  /**
   * MaintenanceListener constructor
   *
   * @param Maintenance $maintenance
   * @param Environment $twig
   * @param int         $retryAfter     austral_http.maintenance.retry_after: seconds, 0 for no Retry-After
   * @param string      $template       austral_http.maintenance.template
   * @param string      $bannerTemplate austral_http.maintenance.banner_template
   */
  public function __construct(
    private readonly Maintenance $maintenance,
    private readonly Environment $twig,
    private readonly int $retryAfter = 3600,
    private readonly string $template = '@AustralHttp/maintenance.html.twig',
    private readonly string $bannerTemplate = '@AustralHttp/maintenance_banner.html.twig',
  ) {
  }

  /**
   * onRequest
   * Listener of kernel.request.
   *
   * @param RequestEvent $event
   *
   * @return void
   */
  public function onRequest(RequestEvent $event): void
  {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || !$this->maintenance->isEnabled($request) || $this->maintenance->isExcepted($request))
    {
      return;
    }
    if ($this->maintenance->isBypassed($request))
    {
      $request->attributes->set(self::ATTRIBUTE_BYPASSED, true);

      return;
    }
    $event->setResponse($this->response($request));
  }

  /**
   * onResponse
   * Listener of kernel.response.
   *
   * @param ResponseEvent $event
   *
   * @return void
   */
  public function onResponse(ResponseEvent $event): void
  {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || true !== $request->attributes->get(self::ATTRIBUTE_BYPASSED))
    {
      return;
    }
    $response = $event->getResponse();
    // The site seen during the maintenance is not given to the visitors by a cache
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    $content = $response->getContent();
    if (!\is_string($content) || $request->isXmlHttpRequest() || !str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'html'))
    {
      return;
    }
    $position = strripos($content, '</body>');
    if (false === $position)
    {
      return;
    }
    $response->setContent(substr_replace($content, $this->twig->render($this->bannerTemplate, ['language' => $request->getLocale()]), $position, 0));
  }

  /**
   * response
   * The answer of the maintenance: JSON when the request asks for it, else the page of the maintenance.
   *
   * @param Request $request
   *
   * @return Response
   */
  public function response(Request $request): Response
  {
    if ('json' === $request->getPreferredFormat(null) || 'json' === $request->getRequestFormat(null))
    {
      $response = new JsonResponse(['status' => Response::HTTP_SERVICE_UNAVAILABLE, 'error' => 'maintenance', 'retryAfter' => $this->retryAfter > 0 ? $this->retryAfter : null], Response::HTTP_SERVICE_UNAVAILABLE);
    }
    else
    {
      $response = new Response($this->twig->render($this->template, ['retry_after' => $this->retryAfter, 'language' => $request->getLocale()]), Response::HTTP_SERVICE_UNAVAILABLE);
    }
    if ($this->retryAfter > 0)
    {
      $response->headers->set('Retry-After', (string) $this->retryAfter);
    }
    $response->headers->set('X-Robots-Tag', 'noindex');
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');

    return $response;
  }
}
