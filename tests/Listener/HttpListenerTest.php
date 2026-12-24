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

namespace Austral\HttpBundle\Tests\Listener;

use Austral\HttpBundle\Configuration\HttpConfiguration;
use Austral\HttpBundle\DependencyInjection\Configuration;
use Austral\HttpBundle\Event\Interfaces\HttpEventInterface;
use Austral\HttpBundle\Listener\HttpListener;
use Austral\HttpBundle\Services\CspNonce;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\HttpBundle\Tests\Fixtures\TestHttpEvent;
use Austral\ToolsBundle\Services\Debug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class HttpListenerTest extends TestCase
{
  /**
   * @var list<string>
   */
  private array $dispatched = [];

  private EventDispatcher $dispatcher;

  /**
   * @var HttpRequest<object>
   */
  private HttpRequest $httpRequest;

  protected function setUp(): void
  {
    $this->dispatched = [];
    $this->dispatcher = new EventDispatcher();
    foreach ([HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST_INITIALISE, HttpEventInterface::EVENT_AUSTRAL_HTTP_RESPONSE] as $eventName)
    {
      $this->dispatcher->addListener($eventName, function () use ($eventName): void {
        $this->dispatched[] = $eventName;
      });
    }
  }

  public function testInitialiseCopiesTheJsonBodyIntoTheRequestParameters(): void
  {
    $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"name":"Austral","tags":["a","b"]}');

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame('Austral', $request->request->get('name'));
    self::assertSame(['a', 'b'], $request->request->all('tags'));
    self::assertSame($request, $this->httpRequest->getRequest());
  }

  public function testInitialiseUsesTheLocaleOfTheRoute(): void
  {
    $request = Request::create('/fr/');
    $request->attributes->set('_locale', 'fr');

    $this->createListener(['default_language' => 'en'])->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame('fr', $this->httpRequest->getLanguage());
    self::assertSame('fr', $request->getLocale());
  }

  public function testInitialiseUsesTheDefaultLanguageWithoutLocale(): void
  {
    $request = Request::create('/');

    $this->createListener(['default_language' => 'en'])->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame('en', $request->getLocale());
  }

  #[DataProvider('compressionProvider')]
  public function testInitialiseReadsTheCompressionFromTheConfiguration(bool $enabled): void
  {
    $this->createListener(['compression_gzip' => ['default' => $enabled]])->onRequestInitialise($this->createRequestEvent(Request::create('/')));

    self::assertSame($enabled, $this->httpRequest->getIsCompressionGzipEnabled());
  }

  /**
   * @return iterable<string, array{bool}>
   */
  public static function compressionProvider(): iterable
  {
    yield 'enabled' => [true];
    yield 'disabled' => [false];
  }

  /**
   * Compression of the configuration, security context set by a subscriber and its choice (null: none), then the
   * compression expected.
   *
   * @return iterable<string, array{array<string, bool|null>, string|null, bool|null, bool}>
   */
  public static function compressionsByContext(): iterable
  {
    yield 'context disabled' => [['default' => true, 'website' => false], 'website', null, false];
    yield 'context enabled' => [['default' => false, 'website' => true], 'website', null, true];
    yield 'context of a project' => [['default' => true, 'my-shop' => false], 'my-shop', null, false];
    yield 'context without key' => [['default' => false, 'admin' => true], 'website', null, false];
    yield 'context with a null key' => [['default' => true, 'website' => null], 'website', null, true];
    yield 'no context' => [['default' => true, 'website' => false], null, null, true];
    yield 'disabled by the subscriber' => [['default' => true, 'website' => true], 'website', false, false];
    yield 'enabled by the subscriber' => [['default' => false, 'website' => false], 'website', true, true];
  }

  /**
   * @param array<string, bool|null> $compression
   * @param string|null              $context
   * @param bool|null                $choice
   * @param bool                     $enabled
   *
   * @return void
   */
  #[DataProvider('compressionsByContext')]
  public function testTheCompressionOfTheSecurityContext(array $compression, ?string $context, ?bool $choice, bool $enabled): void
  {
    $listener = $this->createListener(['compression_gzip' => $compression]);
    $this->dispatcher->addListener(HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST_INITIALISE, function () use ($context, $choice): void {
      if (null !== $context)
      {
        $this->httpRequest->setSecurityContext($context);
      }
      if (null !== $choice)
      {
        $this->httpRequest->setCompressionGzipEnabled($choice);
      }
    });

    $listener->onRequestInitialise($this->createRequestEvent($this->createAustralRequest('gzip')));

    self::assertSame($enabled, $this->httpRequest->getIsCompressionGzipEnabled());
  }

  public function testInitialiseDispatchesTheHttpEventOfTheRoute(): void
  {
    $request = Request::create('/');
    $request->attributes->set('_austral_http_event', TestHttpEvent::class);

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame([HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST_INITIALISE], $this->dispatched);
  }

  public function testInitialiseWithoutHttpEventDispatchesNothing(): void
  {
    $this->createListener()->onRequestInitialise($this->createRequestEvent(Request::create('/')));

    self::assertSame([], $this->dispatched);
  }

  public function testInitialiseIgnoresAClassThatIsNotAnHttpEvent(): void
  {
    $request = Request::create('/');
    $request->attributes->set('_austral_http_event', \stdClass::class);

    $this->createListener()->onRequestInitialise($this->createRequestEvent($request));

    self::assertSame([], $this->dispatched);
  }

  public function testTheHttpEventOfAPreviousRequestIsNotReused(): void
  {
    $listener = $this->createListener(['compression_gzip' => ['default' => true]]);
    $listener->onRequestInitialise($this->createRequestEvent($this->createAustralRequest('gzip')));

    $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT_ENCODING' => 'gzip']);
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new Response('<p>Austral</p>');
    $listener->onResponse($this->createResponseEvent($request, $response));

    self::assertSame([HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST_INITIALISE], $this->dispatched, 'The second request has no HTTP event.');
    self::assertNull($response->headers->get('Content-encoding'));
  }

  public function testTheLanguageOfAPreviousRequestIsNotReused(): void
  {
    $listener = $this->createListener(['default_language' => 'en']);
    $first = Request::create('/fr/');
    $first->attributes->set('_locale', 'fr');
    $listener->onRequestInitialise($this->createRequestEvent($first));

    $second = Request::create('/');
    $listener->onRequestInitialise($this->createRequestEvent($second));

    self::assertSame('en', $second->getLocale());
    self::assertSame($second, $this->httpRequest->getRequest());
  }

  public function testASubRequestDoesNotReplaceTheHttpEventNorTheRequest(): void
  {
    $listener = $this->createListener(['default_language' => 'en']);
    $main = $this->createAustralRequest('gzip');
    $listener->onRequestInitialise($this->createRequestEvent($main));

    $sub = Request::create('/_fragment');
    $sub->attributes->set('_austral_http_event', TestHttpEvent::class);
    $sub->attributes->set('_locale', 'fr');
    $listener->onRequestInitialise($this->createRequestEvent($sub, HttpKernelInterface::SUB_REQUEST));
    $listener->onRequest($this->createRequestEvent($sub, HttpKernelInterface::SUB_REQUEST));

    self::assertSame([HttpEventInterface::EVENT_AUSTRAL_HTTP_REQUEST_INITIALISE], $this->dispatched, 'Only the main request dispatches the HTTP events.');
    self::assertSame($main, $this->httpRequest->getRequest());
    self::assertSame('en', $this->httpRequest->getLanguage());
  }

  public function testResetForgetsTheHttpEventAndTheRequest(): void
  {
    $listener = $this->createListener(['compression_gzip' => ['default' => true]]);
    $request = $this->createAustralRequest('gzip');
    $listener->onRequestInitialise($this->createRequestEvent($request));

    $listener->reset();
    $response = new Response('<p>Austral</p>');
    $listener->onResponse($this->createResponseEvent($request, $response));

    self::assertNotContains(HttpEventInterface::EVENT_AUSTRAL_HTTP_RESPONSE, $this->dispatched);
    self::assertNull($response->headers->get('Content-encoding'));
    self::assertNull($this->httpRequest->getRequest());
  }

  public function testResponseIsCompressedWithGzipWhenTheClientAcceptsIt(): void
  {
    $listener = $this->createListener(['compression_gzip' => ['default' => true]]);
    $request = $this->createAustralRequest('gzip, deflate');
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new Response('<p>Austral</p>');

    $listener->onResponse($this->createResponseEvent($request, $response));

    self::assertSame('gzip', $response->headers->get('Content-encoding'));
    self::assertSame('<p>Austral</p>', gzdecode((string) $response->getContent()));
    self::assertContains(HttpEventInterface::EVENT_AUSTRAL_HTTP_RESPONSE, $this->dispatched);
  }

  public function testResponseIsCompressedWithDeflateWhenGzipIsNotAccepted(): void
  {
    $listener = $this->createListener(['compression_gzip' => ['default' => true]]);
    $request = $this->createAustralRequest('deflate');
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new Response('<p>Austral</p>');

    $listener->onResponse($this->createResponseEvent($request, $response));

    self::assertSame('deflate', $response->headers->get('Content-encoding'));
    self::assertSame('<p>Austral</p>', gzinflate((string) $response->getContent()));
  }

  public function testResponseIsNotCompressedWhenTheCompressionIsDisabled(): void
  {
    $listener = $this->createListener(['compression_gzip' => ['default' => false]]);
    $request = $this->createAustralRequest('gzip');
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new Response('<p>Austral</p>');

    $listener->onResponse($this->createResponseEvent($request, $response));

    self::assertNull($response->headers->get('Content-encoding'));
    self::assertSame('<p>Austral</p>', $response->getContent());
  }

  /**
   * Accept-Encoding of the client, Vary of the response, then the Vary expected.
   *
   * @return iterable<string, array{string, list<string>, list<string>}>
   */
  public static function varyHeaders(): iterable
  {
    yield 'compressed' => ['gzip', [], ['Accept-Encoding']];
    yield 'client without compression' => ['identity', [], ['Accept-Encoding']];
    yield 'other values' => ['gzip', ['Cookie, Accept-Language'], ['Cookie', 'Accept-Language', 'Accept-Encoding']];
    yield 'several headers' => ['gzip', ['Cookie', 'Origin'], ['Cookie', 'Origin', 'Accept-Encoding']];
    yield 'already present, other case' => ['gzip', ['Cookie, accept-encoding'], ['Cookie', 'accept-encoding']];
  }

  /**
   * A shared cache keeps one response by encoding, whatever the first client.
   *
   * @param string       $acceptEncoding
   * @param list<string> $vary
   * @param list<string> $expected
   *
   * @return void
   */
  #[DataProvider('varyHeaders')]
  public function testTheResponseVariesWithTheEncoding(string $acceptEncoding, array $vary, array $expected): void
  {
    $response = new Response('<p>Austral</p>');
    $response->setVary($vary);

    $this->respond($response, $acceptEncoding);

    self::assertSame($expected, $response->getVary());
  }

  /**
   * "*" already varies with everything: it must stay.
   *
   * @return void
   */
  public function testTheVaryOfEverythingIsKept(): void
  {
    $response = new Response('<p>Austral</p>');
    $response->setVary('*');

    $this->respond($response);

    self::assertContains('*', $response->getVary());
  }

  /**
   * @return void
   */
  public function testTheResponseDoesNotVaryWhenTheCompressionIsDisabled(): void
  {
    $response = new Response('<p>Austral</p>');

    $this->respond($response, compression: false);

    self::assertFalse($response->hasVary());
  }

  /**
   * @return void
   */
  public function testAResponseAlreadyEncodedIsNotCompressedAgain(): void
  {
    $response = new Response('encoded', 200, ['Content-Encoding' => 'br', 'Content-Length' => '7']);

    $this->respond($response);

    self::assertSame('br', $response->headers->get('Content-Encoding'));
    self::assertSame('encoded', $response->getContent());
    self::assertSame('7', $response->headers->get('Content-Length'));
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function acceptedEncodings(): iterable
  {
    yield 'gzip' => ['gzip'];
    yield 'deflate' => ['deflate'];
    yield 'none' => ['identity'];
  }

  /**
   * @param string $acceptEncoding
   *
   * @return void
   */
  #[DataProvider('acceptedEncodings')]
  public function testTheLengthIsTheOneOfTheContentSent(string $acceptEncoding): void
  {
    $content = str_repeat('<p>Austral</p>', 20);
    $response = new Response($content, 200, ['Content-Length' => (string) \strlen($content)]);

    $this->respond($response, $acceptEncoding);

    self::assertSame((string) \strlen((string) $response->getContent()), $response->headers->get('Content-Length'));
  }

  /**
   * @return void
   */
  public function testTheLengthIsNotAdded(): void
  {
    $response = new Response('<p>Austral</p>');

    $this->respond($response);

    self::assertFalse($response->headers->has('Content-Length'));
  }

  public function testRedirectResponseIsNotCompressed(): void
  {
    $listener = $this->createListener(['compression_gzip' => ['default' => true]]);
    $request = $this->createAustralRequest('gzip');
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new RedirectResponse('/target');

    $listener->onResponse($this->createResponseEvent($request, $response));

    self::assertNull($response->headers->get('Content-encoding'));
  }

  /**
   * The placeholder of the CSP nonce added by a subscriber of austral.http.response (after SecurityHeadersListener)
   * is replaced by the nonce of the request before the content is compressed.
   */
  public function testThePlaceholderAddedByAResponseSubscriberIsReplacedBeforeTheCompression(): void
  {
    $cspNonce = new CspNonce('test-secret');
    $placeholder = $cspNonce->placeholder();
    $listener = $this->createListener(['compression_gzip' => ['default' => true]], $cspNonce);
    $request = $this->createAustralRequest('gzip');
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new Response('<p>Austral</p>');
    $this->dispatcher->addListener(HttpEventInterface::EVENT_AUSTRAL_HTTP_RESPONSE, static function () use ($response, $placeholder): void {
      $response->setContent($response->getContent().'<script nonce="'.$placeholder.'"></script>');
    });

    $listener->onResponse($this->createResponseEvent($request, $response));
    $nonce = $cspNonce->get();

    self::assertSame('gzip', $response->headers->get('Content-encoding'));
    self::assertSame('<p>Austral</p><script nonce="'.$nonce.'"></script>', gzdecode((string) $response->getContent()));
  }

  public function testThePlaceholderIsReplacedWithoutCompression(): void
  {
    $cspNonce = new CspNonce('test-secret');
    $placeholder = $cspNonce->placeholder();
    $listener = $this->createListener(['compression_gzip' => ['default' => false]], $cspNonce);
    $request = $this->createAustralRequest('gzip');
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new Response('<script nonce="'.$placeholder.'"></script>');

    $listener->onResponse($this->createResponseEvent($request, $response));
    $nonce = $cspNonce->get();

    self::assertSame('<script nonce="'.$nonce.'"></script>', $response->getContent());
  }

  /**
   * HttpListener without CspNonce (created by an application or a test): the response is compressed as before.
   */
  public function testWithoutCspNonceTheResponseIsStillCompressed(): void
  {
    $placeholder = new CspNonce('test-secret')->placeholder();
    $listener = $this->createListener(['compression_gzip' => ['default' => true]]);
    $request = $this->createAustralRequest('gzip');
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new Response('<script nonce="'.$placeholder.'"></script>');

    $listener->onResponse($this->createResponseEvent($request, $response));

    self::assertSame('gzip', $response->headers->get('Content-encoding'));
    self::assertSame('<script nonce="'.$placeholder.'"></script>', gzdecode((string) $response->getContent()));
  }

  public function testWithoutSecretTheResponseIsStillCompressed(): void
  {
    $listener = $this->createListener(['compression_gzip' => ['default' => true]], new CspNonce(''));
    $request = $this->createAustralRequest('gzip');
    $listener->onRequestInitialise($this->createRequestEvent($request));
    $response = new Response('<p>Austral</p>');

    $listener->onResponse($this->createResponseEvent($request, $response));

    self::assertSame('<p>Austral</p>', gzdecode((string) $response->getContent()));
  }

  /**
   * Sends a response through the listener, from the initialisation of the request.
   *
   * @param Response $response
   * @param string   $acceptEncoding
   * @param bool     $compression
   *
   * @return void
   */
  private function respond(Response $response, string $acceptEncoding = 'gzip', bool $compression = true): void
  {
    $listener = $this->createListener(['compression_gzip' => ['default' => $compression]]);
    $request = $this->createAustralRequest($acceptEncoding);
    $listener->onRequestInitialise($this->createRequestEvent($request));

    $listener->onResponse($this->createResponseEvent($request, $response));
  }

  /**
   * @param array<string, mixed> $config
   *
   * @return HttpListener<object>
   */
  private function createListener(array $config = [], ?CspNonce $cspNonce = null): HttpListener
  {
    $configuration = new HttpConfiguration(array_replace_recursive(new Configuration()->getConfigDefault(), $config));
    $this->httpRequest = new HttpRequest($configuration);

    return new HttpListener(
      $this->dispatcher,
      $configuration,
      $this->httpRequest,
      $this->createMock(Debug::class),
      $cspNonce,
    );
  }

  private function createAustralRequest(string $acceptEncoding): Request
  {
    $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT_ENCODING' => $acceptEncoding]);
    $request->attributes->set('_austral_http_event', TestHttpEvent::class);

    return $request;
  }

  private function createRequestEvent(Request $request, int $requestType = HttpKernelInterface::MAIN_REQUEST): RequestEvent
  {
    return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, $requestType);
  }

  private function createResponseEvent(Request $request, Response $response): ResponseEvent
  {
    return new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
  }
}
