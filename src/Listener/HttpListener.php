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

use Austral\HttpBundle\Configuration\HttpConfiguration;
use Austral\HttpBundle\Controller\Interfaces\HttpControllerInterface;
use Austral\HttpBundle\Event\Interfaces\HttpEventInterface;
use Austral\HttpBundle\Services\CspNonce;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\ToolsBundle\Services\Debug;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Austral Http Listener.
 *
 * Dispatches the Austral HTTP events (austral.http.*) of the main request when its route has the
 * _austral_http_event attribute. The state of a request (HTTP event, HttpRequest) is reset at the start of each
 * main request and by kernel.reset (long-running process), and a sub-request never replaces the HTTP event of
 * the main request.
 *
 * @template T of object
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class HttpListener implements ResetInterface
{
  /**
   * @var HttpEventInterface<T>|null
   */
  protected ?HttpEventInterface $httpEvent = null;

  /**
   * __construct
   *
   * @param EventDispatcherInterface $eventDispatcher
   * @param HttpConfiguration        $configuration
   * @param HttpRequest<T>           $httpRequest
   * @param Debug                    $debug
   * @param CspNonce|null            $cspNonce        Replaces the placeholder of the nonce in the content added by the
   *                                                  subscribers of austral.http.response
   *
   * @return void
   */
  public function __construct(
    protected EventDispatcherInterface $eventDispatcher,
    protected HttpConfiguration $configuration,
    protected HttpRequest $httpRequest,
    protected Debug $debug,
    protected ?CspNonce $cspNonce = null,
  ) {
  }

  /**
   * onRequestInitialise
   * Resets the state of the previous request, copies a JSON object body in the request parameters and, for the main
   * request only, creates the HTTP event of the route, dispatches austral.http.request.initialise, reads the
   * compression of the security context set by its subscribers and sets the language of the request.
   *
   * @param RequestEvent $event
   *
   * @return void
   */
  public function onRequestInitialise(RequestEvent $event): void
  {
    $this->debug->stopWatchStart('init-request', 'austral.http.listener');

    if ($event->isMainRequest())
    {
      $this->reset();
    }

    /** @var ParameterBag $requestAttributes */
    $requestAttributes = $event->getRequest()->attributes;

    $data = [];
    $headerContentType = $event->getRequest()->headers->get('Content-Type') ?? '';
    if (str_starts_with($headerContentType, 'application/json'))
    {
      $data = json_decode($event->getRequest()->getContent(), true);
    }
    // Only a JSON object is copied: another JSON value (string, number, boolean, null, list) or an invalid JSON body
    // leaves the request unchanged.
    if (\is_array($data) && !array_is_list($data))
    {
      foreach ($data as $key => $values)
      {
        $event->getRequest()->request->set((string) $key, $values);
      }
    }

    if (!$event->isMainRequest())
    {
      $this->debug->stopWatchStop('init-request');

      return;
    }

    $this->httpRequest->setRequest($event->getRequest());
    $compressionByDefault = (bool) $this->configuration->get('compression_gzip.default', true);
    $this->httpRequest->setCompressionGzipEnabled($compressionByDefault);

    $httpEventName = $requestAttributes->get('_austral_http_event');
    if (is_string($httpEventName) && is_a($httpEventName, HttpEventInterface::class, true))
    {
      /** @var HttpEventInterface<T> $httpEvent */
      $httpEvent = new $httpEventName();
      $this->httpEvent = $httpEvent;
      $this->httpEvent->setKernelEvent($event);
      $this->httpEvent->setHttpRequest($this->httpRequest);
      $this->eventDispatcher->dispatch($this->httpEvent, HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST_INITIALISE);

      // compression of the security context, unless a subscriber has changed it
      $compressionOfContext = $this->configuration->get("compression_gzip.{$this->httpRequest->getSecurityContext()}");
      if (null !== $compressionOfContext && $compressionByDefault === $this->httpRequest->getIsCompressionGzipEnabled())
      {
        $this->httpRequest->setCompressionGzipEnabled((bool) $compressionOfContext);
      }
    }

    if ($_locale = $requestAttributes->get('_locale'))
    {
      $this->httpRequest->setLanguage($_locale);
    }

    $event->getRequest()->setLocale($this->httpRequest->getLanguage());
    $event->getRequest()->setDefaultLocale($this->httpRequest->getLanguage());

    $this->debug->stopWatchStop('init-request');
  }

  /**
   * onRequest
   * Dispatches austral.http.request for the main request.
   *
   * @param RequestEvent $event
   *
   * @return void
   */
  public function onRequest(RequestEvent $event): void
  {
    $this->debug->stopWatchStart('request', 'austral.http.listener');
    if ($this->httpEvent && $event->isMainRequest())
    {
      $this->httpRequest->setRequest($event->getRequest());
      $this->httpEvent->setKernelEvent($event);
      $this->eventDispatcher->dispatch($this->httpEvent, $this->httpEvent::EVENT_AUSTRAL_HTTP_REQUEST);
    }
    $this->debug->stopWatchStop('request');
  }

  /**
   * onException
   *
   * @param ExceptionEvent $event
   *
   * @return void
   */
  public function onException(ExceptionEvent $event): void
  {
    $this->debug->stopWatchStart('exception', 'austral.http.listener');
    if ($this->httpEvent && $event->isMainRequest())
    {
      $this->httpEvent->setKernelEvent($event);
      $this->eventDispatcher->dispatch($this->httpEvent, $this->httpEvent::EVENT_AUSTRAL_HTTP_EXCEPTION);
    }
    $this->debug->stopWatchStop('exception');
  }

  /**
   * onController
   *
   * @param ControllerEvent $controllerEvent
   *
   * @return void
   */
  public function onController(ControllerEvent $controllerEvent): void
  {
    $this->debug->stopWatchStart('controller', 'austral.http.listener');
    if ($this->httpEvent && $controllerEvent->isMainRequest())
    {
      $eventController = $controllerEvent->getController();
      $controller = is_array($eventController) ? $this->getHttpController($eventController) : null;
      if ($controller)
      {
        $this->httpEvent->setKernelEvent($controllerEvent);
        $this->eventDispatcher->dispatch($this->httpEvent, $this->httpEvent::EVENT_AUSTRAL_HTTP_CONTROLLER);
        if ($this->httpEvent->getHandler())
        {
          $controller->setHandlerManager($this->httpEvent->getHandler());
          $controller->setTemplateParameters($this->httpEvent->getHandler()->getTemplateParameters());
        }
      }
    }
    $this->debug->stopWatchStop('controller');
  }

  /**
   * onResponse
   * Dispatches austral.http.response for the main request, replaces the placeholder of the CSP nonce in the content
   * added by its subscribers (SecurityHeadersListener, priority -10, has already replaced the rest with the same
   * nonce), then compresses the content when it is enabled and the response has no Content-Encoding yet.
   *
   * @param ResponseEvent $responseEvent
   *
   * @return void
   */
  public function onResponse(ResponseEvent $responseEvent): void
  {
    $this->debug->stopWatchStart('response', 'austral.http.listener');
    if ($this->httpEvent && $responseEvent->isMainRequest())
    {
      $this->httpEvent->setKernelEvent($responseEvent);

      $this->eventDispatcher->dispatch($this->httpEvent, $this->httpEvent::EVENT_AUSTRAL_HTTP_RESPONSE);
      $response = $responseEvent->getResponse();

      if (!$response instanceof RedirectResponse
        && !$response instanceof BinaryFileResponse
        && !$response instanceof StreamedResponse
      ) {
        $this->cspNonce?->replacePlaceholders($response);
        if ($this->httpRequest->getIsCompressionGzipEnabled() && !$response->headers->has('Content-Encoding'))
        {
          $this->compress($responseEvent->getRequest(), $response);
        }
      }
    }
    $this->debug->stopWatchStop('response');
  }

  /**
   * compress
   * Compresses the content for a client that accepts it. The response varies with Accept-Encoding for every client: a
   * shared cache must not give a compressed content to a client that does not accept it.
   *
   * @param Request  $request
   * @param Response $response
   *
   * @return void
   */
  protected function compress(Request $request, Response $response): void
  {
    $vary = $response->getVary();
    if (!\in_array('accept-encoding', array_map('strtolower', $vary), true))
    {
      $response->setVary(implode(', ', [...$vary, 'Accept-Encoding']));
    }

    $content = $response->getContent();
    if (!$content)
    {
      return;
    }
    $encodings = $request->getEncodings();
    if (in_array('gzip', $encodings) && function_exists('gzencode'))
    {
      $content = gzencode($content) ?: '';
      $response->setContent($content);
      $response->headers->set('Content-encoding', 'gzip');
    }
    elseif (in_array('deflate', $encodings) && function_exists('gzdeflate'))
    {
      $content = gzdeflate($content) ?: '';
      $response->setContent($content);
      $response->headers->set('Content-encoding', 'deflate');
    }
    if ($response->headers->has('Content-Encoding') && $response->headers->has('Content-Length'))
    {
      $response->headers->set('Content-Length', (string) \strlen($content));
    }
  }

  /**
   * onFinishRequest
   *
   * @param FinishRequestEvent $finishRequestEvent
   *
   * @return void
   */
  public function onFinishRequest(FinishRequestEvent $finishRequestEvent): void
  {
    $this->debug->stopWatchStart('finish-request', 'austral.http.listener');
    if ($this->httpEvent && $finishRequestEvent->isMainRequest())
    {
      $this->httpEvent->setKernelEvent($finishRequestEvent);
      $this->eventDispatcher->dispatch($this->httpEvent, $this->httpEvent::EVENT_AUSTRAL_HTTP_REQUEST_FINISH);
    }
    $this->debug->stopWatchStop('finish-request');
  }

  /**
   * {@inheritDoc}
   */
  public function reset(): void
  {
    $this->httpEvent = null;
    $this->httpRequest->reset();
  }

  /**
   * getHttpController
   *
   * @param array<int, mixed> $controllers
   *
   * @return HttpControllerInterface<T>|null
   */
  protected function getHttpController(array $controllers): ?HttpControllerInterface
  {
    $controller = $controllers[0];
    if ($controller instanceof HttpControllerInterface)
    {
      return $controller;
    }

    return null;
  }
}
