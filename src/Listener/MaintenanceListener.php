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
use Austral\HttpBundle\Maintenance\SiteClosure;
use Psr\Log\LoggerInterface;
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
 * When the whole site is closed (SiteClosure::isClosed()), every main request answers 503 first (kernel.request,
 * priority 64, before anything reads the database), without exception nor bypass: the admin, the API, the profiler...
 *
 * The script of the page asks its own address with HEAD and HEADER_CHECK: 503 while the page is needed, else 204 before
 * the routing, so no controller runs until the page is really loaded again.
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
   * Header of the HEAD request sent by the page of the maintenance to know if the site is back (value: check).
   */
  public const string HEADER_CHECK = 'X-Austral-Maintenance';

  /**
   * Page of a closed site when the template cannot be rendered: static, without Twig nor translation.
   * Without script (the CSP of the project can refuse it): the browser reloads it every 30 seconds.
   */
  private const string CLOSED_PAGE = <<<'HTML'
    <!DOCTYPE html>
    <html lang="en">
      <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <meta http-equiv="refresh" content="30">
        <title>Site under maintenance</title>
      </head>
      <body>
        <h1>Site under maintenance</h1>
        <p>The site is being updated and will be back very soon. This page reloads by itself.</p>
      </body>
    </html>
    HTML;

  /**
   * MaintenanceListener constructor
   *
   * @param Maintenance          $maintenance
   * @param Environment          $twig
   * @param int                  $retryAfter     austral_http.maintenance.retry_after: seconds, 0 for no Retry-After
   * @param string               $template       austral_http.maintenance.template
   * @param string               $bannerTemplate austral_http.maintenance.banner_template
   * @param SiteClosure|null     $siteClosure    The closure of the whole site, never closed when null
   * @param LoggerInterface|null $logger
   */
  public function __construct(
    private readonly Maintenance $maintenance,
    private readonly Environment $twig,
    private readonly int $retryAfter = 3600,
    private readonly string $template = '@AustralHttp/maintenance.html.twig',
    private readonly string $bannerTemplate = '@AustralHttp/maintenance_banner.html.twig',
    private readonly ?SiteClosure $siteClosure = null,
    private readonly ?LoggerInterface $logger = null,
  ) {
  }

  /**
   * onRequestClosed
   * Listener of kernel.request, before the domain of the request: the whole site is closed.
   *
   * @param RequestEvent $event
   *
   * @return void
   */
  public function onRequestClosed(RequestEvent $event): void
  {
    if (!$event->isMainRequest() || null === $this->siteClosure || !$this->siteClosure->isClosed())
    {
      return;
    }
    $retryAfter = $this->siteClosure->getRetryAfter();
    try
    {
      $response = $this->response($event->getRequest(), $retryAfter);
    }
    catch (\Throwable $e)
    {
      // The template of the project can read the database. Not an error: log-bundle writes the errors in the database
      $this->logger?->warning('The page of the closed site cannot be rendered.', ['exception' => $e]);
      $response = $this->unavailable(new Response(self::CLOSED_PAGE), $retryAfter);
    }
    $event->setResponse($response);
  }

  /**
   * onRequest
   * Listener of kernel.request: the page of the maintenance, or 204 when its script asks if the site is back.
   *
   * @param RequestEvent $event
   *
   * @return void
   */
  public function onRequest(RequestEvent $event): void
  {
    $request = $event->getRequest();
    if (!$event->isMainRequest())
    {
      return;
    }
    $inMaintenance = $this->maintenance->isEnabled($request) && !$this->maintenance->isExcepted($request);
    if ($inMaintenance && !$this->maintenance->isBypassed($request))
    {
      $event->setResponse($this->response($request));

      return;
    }
    if ($this->isCheck($request))
    {
      $response = new Response(null, Response::HTTP_NO_CONTENT);
      $response->setPrivate();
      $response->headers->addCacheControlDirective('no-store');
      $event->setResponse($response);

      return;
    }
    if ($inMaintenance)
    {
      $request->attributes->set(self::ATTRIBUTE_BYPASSED, true);
    }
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
   * The answer of the maintenance: nothing for the script of the page, JSON when the request asks for it, else the page
   * of the maintenance.
   *
   * @param Request  $request
   * @param int|null $retryAfter Seconds, austral_http.maintenance.retry_after when null
   *
   * @return Response
   */
  public function response(Request $request, ?int $retryAfter = null): Response
  {
    $retryAfter ??= $this->retryAfter;
    if ($this->isCheck($request))
    {
      $response = new Response();
    }
    elseif ('json' === $request->getPreferredFormat(null) || 'json' === $request->getRequestFormat(null))
    {
      $response = new JsonResponse(['status' => Response::HTTP_SERVICE_UNAVAILABLE, 'error' => 'maintenance', 'retryAfter' => $retryAfter > 0 ? $retryAfter : null]);
    }
    else
    {
      $response = new Response($this->twig->render($this->template, ['retry_after' => $retryAfter, 'language' => $request->getLocale()]));
    }

    return $this->unavailable($response, $retryAfter);
  }

  /**
   * isCheck
   * The script of the page asks if the site is back. HEAD only: with GET, a cache that ignores no-store could keep the
   * empty answer instead of the page.
   *
   * @param Request $request
   *
   * @return bool
   */
  private function isCheck(Request $request): bool
  {
    return $request->isMethod('HEAD') && 'check' === $request->headers->get(self::HEADER_CHECK);
  }

  /**
   * unavailable
   * The status and the headers of an answer of the maintenance.
   *
   * @param Response $response
   * @param int      $retryAfter Seconds, 0 for no Retry-After
   *
   * @return Response
   */
  private function unavailable(Response $response, int $retryAfter): Response
  {
    $response->setStatusCode(Response::HTTP_SERVICE_UNAVAILABLE);
    if ($retryAfter > 0)
    {
      $response->headers->set('Retry-After', (string) $retryAfter);
    }
    $response->headers->set('X-Robots-Tag', 'noindex');
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');

    return $response;
  }
}
