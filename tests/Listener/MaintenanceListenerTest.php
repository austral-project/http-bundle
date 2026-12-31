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

use Austral\HttpBundle\Listener\MaintenanceListener;
use Austral\HttpBundle\Maintenance\Maintenance;
use Austral\HttpBundle\Maintenance\MaintenanceBypassInterface;
use Austral\HttpBundle\Maintenance\MaintenanceLanguageInterface;
use Austral\HttpBundle\Maintenance\MaintenanceSwitchInterface;
use Austral\HttpBundle\Maintenance\SiteClosure;
use Austral\HttpBundle\Services\CspNonce;
use Austral\HttpBundle\Tests\Fixtures\TestClock;
use Austral\HttpBundle\Tests\Fixtures\TestLogger;
use Austral\HttpBundle\Twig\CspExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * During the maintenance, the visitors get the page of the maintenance (503), the API gets JSON, the visitors let
 * through see the site with a banner and without cache. When the whole site is closed, everybody gets the 503.
 */
#[CoversClass(MaintenanceListener::class)]
final class MaintenanceListenerTest extends TestCase
{
  private string $directory;

  protected function setUp(): void
  {
    $this->directory = sys_get_temp_dir().'/austral-closure-'.bin2hex(random_bytes(8));
    new Filesystem()->mkdir($this->directory);
  }

  protected function tearDown(): void
  {
    new Filesystem()->remove($this->directory);
  }

  public function testWithoutMaintenanceNothingChanges(): void
  {
    $event = $this->request(new Maintenance(false), Request::create('/'));

    self::assertNull($event->getResponse());
  }

  public function testThePageOfTheMaintenance(): void
  {
    $request = Request::create('/about');
    $request->setLocale('fr');
    $event = $this->request(new Maintenance(true), $request);

    $response = $event->getResponse();
    self::assertInstanceOf(Response::class, $response);
    self::assertSame(503, $response->getStatusCode());
    self::assertSame('3600', $response->headers->get('Retry-After'));
    self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    self::assertTrue($response->headers->hasCacheControlDirective('private'));
    self::assertStringContainsString('<html lang="fr">', (string) $response->getContent());
    self::assertStringContainsString('<h1>Site en maintenance</h1>', (string) $response->getContent());
    self::assertStringContainsString('<style nonce="'.$this->nonce()->placeholder().'">', (string) $response->getContent(), 'The nonce of the CSP is set by SecurityHeadersListener.');
  }

  public function testThePageTellsWhenTheSiteIsBack(): void
  {
    $request = Request::create('/');
    $request->setLocale('fr');

    self::assertStringContainsString('Retour prévu dans environ 1 h.', $this->page($request, 3600));
    self::assertStringContainsString('Retour prévu dans environ 15 min.', $this->page($request, 900));
    self::assertStringNotContainsString('class="back-in"', $this->page($request, 0), 'Without Retry-After, no time is promised.');
    self::assertStringContainsString('<a class="reload" href="">Réessayer</a>', $this->page($request, 3600), 'The link reloads the page.');
  }

  public function testTheProjectChangesAPartOfThePage(): void
  {
    $loader = new FilesystemLoader();
    $loader->addPath(__DIR__.'/../Fixtures/templates/bundles/AustralHttpBundle', 'AustralHttp');
    $loader->addPath(\dirname(__DIR__, 2).'/templates', 'AustralHttp');
    $loader->addPath(\dirname(__DIR__, 2).'/templates', '!AustralHttp');
    $content = $this->page(Request::create('/'), 3600, $loader);

    self::assertStringContainsString('<img src="/build/images/austral.svg" alt="Austral">', $content, 'The block brand of the project.');
    self::assertStringContainsString('--maintenance-accent: #0f766e;', $content, 'The colours of the project, after those of the bundle.');
    self::assertStringContainsString('<h1>Site under maintenance</h1>', $content, 'The rest of the page of the bundle.');
  }

  /**
   * The behaviour of the script is checked in a browser.
   */
  public function testThePageReloadsByItself(): void
  {
    $request = Request::create('/');
    $content = $this->page($request, 3600);

    self::assertSame(1, substr_count($content, '<script'));
    self::assertStringContainsString('<script nonce="'.$this->nonce()->placeholder().'">', $content, 'The nonce of the CSP is set by SecurityHeadersListener.');
    self::assertMatchesRegularExpression('{<noscript><meta http-equiv="refresh" content="\d+"></noscript>.*</head>}s', $content, 'Without JavaScript, in <head>: not valid in <body>.');
    self::assertStringContainsString('"'.MaintenanceListener::HEADER_CHECK.'": "check"', $content, 'The header read by the listener.');
    self::assertStringContainsString('This page reloads by itself.', $content);
    self::assertStringNotContainsString('aria-live', $content, 'Nothing is announced again and again.');

    $request->setLocale('fr');
    self::assertStringContainsString('Cette page se recharge toute seule.', $this->page($request, 3600));
  }

  /**
   * Before the routing, so no controller runs: a link that works only once is not used up by the script.
   */
  public function testTheScriptOfThePageIsToldThatTheSiteIsBack(): void
  {
    $bypass = $this->createStub(MaintenanceBypassInterface::class);
    $bypass->method('bypasses')->willReturn(true);
    foreach (['open' => new Maintenance(), 'excepted' => new Maintenance(true, ['^/about']), 'let through' => new Maintenance(true, [], [], [$bypass])] as $case => $maintenance)
    {
      $request = $this->check();
      $response = $this->request($maintenance, $request)->getResponse();

      self::assertInstanceOf(Response::class, $response, $case);
      self::assertSame(204, $response->getStatusCode(), $case);
      self::assertSame('', $response->getContent(), $case);
      self::assertTrue($response->headers->hasCacheControlDirective('private'), $case);
      self::assertTrue($response->headers->hasCacheControlDirective('no-store'), 'Never kept instead of the page.');
      self::assertFalse($response->headers->has('Retry-After'), $case);
      self::assertFalse($request->attributes->has(MaintenanceListener::ATTRIBUTE_BYPASSED), 'No banner.');
    }
  }

  public function testTheScriptOfThePageWaitsDuringTheMaintenanceAndTheClosure(): void
  {
    $closure = $this->closure();
    $closure->close(600);
    $twig = new Environment(new ArrayLoader());
    $maintenance = new RequestEvent($this->createStub(HttpKernelInterface::class), $this->check(), HttpKernelInterface::MAIN_REQUEST);
    new MaintenanceListener(new Maintenance(true), $twig)->onRequest($maintenance);
    $logger = new TestLogger();
    $closed = $this->closedRequest($closure, $this->check(), twig: $twig, logger: $logger);

    foreach ([$maintenance, $closed] as $event)
    {
      $response = $event->getResponse();
      self::assertInstanceOf(Response::class, $response);
      self::assertSame(503, $response->getStatusCode());
      self::assertSame('', $response->getContent(), 'The template is not rendered.');
      self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
    self::assertSame([], $logger->records);
  }

  /**
   * With GET, a cache that ignores no-store could keep the empty answer instead of the page.
   */
  public function testOnlyTheRequestOfTheScriptIsAnswered(): void
  {
    self::assertNull($this->request(new Maintenance(), $this->check('GET'))->getResponse(), 'GET.');
    self::assertNull($this->request(new Maintenance(), $this->check('POST'))->getResponse(), 'POST.');
    self::assertNull($this->request(new Maintenance(), Request::create('/about', 'HEAD'))->getResponse(), 'Without the header.');
    self::assertNull($this->request(new Maintenance(), $this->check(), main: false)->getResponse(), 'Sub-request.');
  }

  public function testTheProjectStopsTheAutomaticReload(): void
  {
    $loader = new FilesystemLoader();
    $loader->addPath(__DIR__.'/../Fixtures/templates/without-script', 'AustralHttp');
    $loader->addPath(\dirname(__DIR__, 2).'/templates', '!AustralHttp');
    $content = $this->page(Request::create('/'), 3600, $loader);

    self::assertStringNotContainsString('<script', $content);
    self::assertStringNotContainsString('http-equiv="refresh"', $content);
    self::assertStringNotContainsString('This page reloads by itself.', $content, 'The page does not promise it.');
    self::assertStringContainsString('<a class="reload" href="">Try again</a>', $content, 'The link stays.');
  }

  public function testTheApiGetsJson(): void
  {
    $request = Request::create('/api/v1/pages');
    $request->headers->set('Accept', 'application/json');
    $response = $this->request(new Maintenance(true), $request)->getResponse();

    self::assertInstanceOf(Response::class, $response);
    self::assertSame(503, $response->getStatusCode());
    self::assertSame(['status' => 503, 'error' => 'maintenance', 'retryAfter' => 3600], json_decode((string) $response->getContent(), true));
  }

  public function testNoRetryAfter(): void
  {
    $response = $this->request(new Maintenance(true), Request::create('/'), 0)->getResponse();

    self::assertInstanceOf(Response::class, $response);
    self::assertFalse($response->headers->has('Retry-After'));
  }

  public function testTheExceptedPathsAndTheSubRequests(): void
  {
    self::assertNull($this->request(new Maintenance(true, ['^/austral-admin']), Request::create('/austral-admin/'))->getResponse());
    self::assertNull($this->request(new Maintenance(true), Request::create('/'), main: false)->getResponse());
  }

  public function testAVisitorLetThroughSeesTheSiteWithABanner(): void
  {
    $bypass = $this->createStub(MaintenanceBypassInterface::class);
    $bypass->method('bypasses')->willReturn(true);
    $maintenance = new Maintenance(true, [], [], [$bypass]);
    $request = Request::create('/about');
    $request->setLocale('en');
    self::assertNull($this->request($maintenance, $request)->getResponse());

    $response = new Response('<html><body><p>About</p></body></html>');
    $response->setPublic();
    $response->setMaxAge(600);
    new MaintenanceListener($maintenance, $this->twig())->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

    self::assertTrue($response->headers->hasCacheControlDirective('private'), 'Not given to the visitors by a cache.');
    self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    self::assertMatchesRegularExpression('{<p>About</p><div class="austral-maintenance-banner" role="status">Site under maintenance: .*</style>\s*</body></html>$}s', (string) $response->getContent());
  }

  public function testTheBannerOnlyInAPage(): void
  {
    $request = Request::create('/file.json');
    $request->attributes->set(MaintenanceListener::ATTRIBUTE_BYPASSED, true);
    $response = new Response('{"body": "</body>"}', 200, ['Content-Type' => 'application/json']);
    new MaintenanceListener(new Maintenance(true), $this->twig())->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

    self::assertSame('{"body": "</body>"}', $response->getContent());
    self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

    $page = new Response('<html><body></body></html>');
    new MaintenanceListener(new Maintenance(true), $this->twig())->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $page));
    self::assertSame('<html><body></body></html>', $page->getContent(), 'A visitor who is not let through: nothing (his request got the page of the maintenance).');
  }

  /**
   * The admin, the API, the profiler and the excepted paths too: neither a switch nor a bypass (they can read the
   * database) is asked.
   */
  public function testAClosedSiteHasNoExceptionNorBypass(): void
  {
    $switch = $this->createMock(MaintenanceSwitchInterface::class);
    $switch->expects(self::never())->method('isEnabled');
    $bypass = $this->createMock(MaintenanceBypassInterface::class);
    $bypass->expects(self::never())->method('bypasses');
    $maintenance = new Maintenance(false, ['^/'], [$switch], [$bypass]);
    $closure = $this->closure();
    $closure->close(600);

    foreach (['/', '/austral-admin/', '/api/v1/pages', '/_profiler', '/healthcheck'] as $path)
    {
      $response = $this->closedRequest($closure, Request::create($path), $maintenance)->getResponse();

      self::assertInstanceOf(Response::class, $response, $path);
      self::assertSame(503, $response->getStatusCode(), $path);
      self::assertSame('600', $response->headers->get('Retry-After'), 'The duration of the closure.');
      self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
      self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
      self::assertStringContainsString('<h1>Site under maintenance</h1>', (string) $response->getContent());
    }
  }

  /**
   * domain-bundle reads the database at the priority 40.
   */
  public function testNothingRunsAfterTheAnswerOfAClosedSite(): void
  {
    $this->closure()->close();
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(KernelEvents::REQUEST, static fn () => self::fail('The database can be read.'), 40);
    $dispatcher->addListener(KernelEvents::REQUEST, $this->closedListener($this->closure())->onRequestClosed(...), 64);
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
    $dispatcher->dispatch($event, KernelEvents::REQUEST);

    self::assertSame(503, $event->getResponse()?->getStatusCode());
  }

  public function testTheApiOfAClosedSiteGetsJson(): void
  {
    $closure = $this->closure();
    $closure->close(600);
    $request = Request::create('/api/v1/pages');
    $request->headers->set('Accept', 'application/json');
    $response = $this->closedRequest($closure, $request)->getResponse();

    self::assertInstanceOf(Response::class, $response);
    self::assertSame(503, $response->getStatusCode());
    self::assertSame('600', $response->headers->get('Retry-After'));
    self::assertSame(['status' => 503, 'error' => 'maintenance', 'retryAfter' => 600], json_decode((string) $response->getContent(), true));
  }

  public function testTheSubRequestsAndAnOpenSiteAreNotClosed(): void
  {
    $closure = $this->closure();
    self::assertNull($this->closedRequest($closure, Request::create('/'))->getResponse(), 'Open.');

    $closure->close();
    self::assertNull($this->closedRequest($closure, Request::create('/'), main: false)->getResponse(), 'Sub-request.');
    self::assertNull($this->closedRequest(null, Request::create('/'))->getResponse(), 'Without closure.');
  }

  /**
   * The template of the project can read the database: a static page, never an error 500.
   */
  public function testTheStaticPageWhenTheTemplateFails(): void
  {
    $closure = $this->closure();
    $closure->close(600);
    $twig = new Environment(new ArrayLoader(['@AustralHttp/maintenance.html.twig' => '{{ settings() }}']));
    $twig->addFunction(new TwigFunction('settings', static fn () => throw new \RuntimeException('Connection refused')));
    $logger = new TestLogger();
    $response = $this->closedRequest($closure, Request::create('/'), twig: $twig, logger: $logger)->getResponse();

    self::assertInstanceOf(Response::class, $response);
    self::assertSame(503, $response->getStatusCode());
    self::assertSame('600', $response->headers->get('Retry-After'));
    self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    self::assertStringContainsString('<h1>Site under maintenance</h1>', (string) $response->getContent());
    self::assertStringContainsString('<meta http-equiv="refresh" content="30">', (string) $response->getContent(), 'Reloads by itself, without script.');
    self::assertStringNotContainsString('<script', (string) $response->getContent());
    self::assertStringNotContainsString('Connection refused', (string) $response->getContent());
    self::assertCount(1, $logger->records);
    self::assertSame('warning', $logger->records[0]['level'], 'log-bundle writes the errors in the database.');
    self::assertInstanceOf(\Throwable::class, $logger->records[0]['context']['exception'] ?? null);

    self::assertSame(503, $this->closedRequest($closure, Request::create('/'), twig: $twig)->getResponse()?->getStatusCode(), 'Without logger.');
  }

  /**
   * The language of the page, among austral_http.languages: the address, the domain, the browser, then the default.
   *
   * @return iterable<string, array{string, string|null, string|null, string}>
   */
  public static function languages(): iterable
  {
    yield 'the address' => ['/en/about', 'fr', 'fr', 'en'];
    yield 'the address, before the domain' => ['/fr/about', 'en', 'en-US', 'fr'];
    yield 'the domain' => ['/about', 'en', 'fr', 'en'];
    yield 'a language of the domain not on the site' => ['/about', 'de', 'en', 'en'];
    yield 'the browser' => ['/about', null, 'de-DE, en-GB;q=0.8', 'en'];
    yield 'the default' => ['/about', null, 'de', 'fr'];
    yield 'no Accept-Language' => ['/about', null, null, 'fr'];
    yield 'a segment that is not a language' => ['/entreprise', null, null, 'fr'];
  }

  #[DataProvider('languages')]
  public function testTheLanguageOfThePage(string $path, ?string $domain, ?string $browser, string $expected): void
  {
    $request = Request::create($path);
    $request->headers->remove('Accept-Language');
    if (null !== $browser)
    {
      $request->headers->set('Accept-Language', $browser);
    }
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    new MaintenanceListener(new Maintenance(true), $this->twig(), languages: ['fr', 'en'], defaultLanguage: 'fr', languageProviders: [$this->languageProvider($domain)])->onRequest($event);

    $response = $event->getResponse();
    self::assertInstanceOf(Response::class, $response);
    self::assertStringContainsString("<html lang=\"{$expected}\">", (string) $response->getContent());
    self::assertSame($expected, $response->headers->get('Content-Language'));
  }

  public function testTheLanguageWithoutTheLanguagesOfTheSite(): void
  {
    $request = Request::create('/en/about');
    $request->setLocale('fr');
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    new MaintenanceListener(new Maintenance(true), $this->twig(), languageProviders: [$this->languageProvider('en')])->onRequest($event);

    self::assertStringContainsString('<html lang="fr">', (string) $event->getResponse()?->getContent(), 'The language of the request.');
  }

  /**
   * The domain is not asked when the site is closed, nor when it fails (the database can be the reason of the
   * maintenance).
   */
  public function testTheDomainIsNotAskedForAClosedSiteNorWhenItFails(): void
  {
    $closure = $this->closure();
    $closure->close(600);
    $failing = new class implements MaintenanceLanguageInterface {
      public function getLanguage(Request $request): ?string
      {
        throw new \RuntimeException('Connection refused');
      }
    };
    $request = Request::create('/about');
    $request->headers->remove('Accept-Language');
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    new MaintenanceListener(new Maintenance(), $this->twig(), siteClosure: $closure, languages: ['fr', 'en'], defaultLanguage: 'fr', languageProviders: [$this->languageProvider('en')])->onRequestClosed($event);
    self::assertStringContainsString('<html lang="fr">', (string) $event->getResponse()?->getContent(), 'The language of the domain is not asked.');

    $logger = new TestLogger();
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/about'), HttpKernelInterface::MAIN_REQUEST);
    new MaintenanceListener(new Maintenance(true), $this->twig(), logger: $logger, languages: ['fr', 'en'], defaultLanguage: 'en', languageProviders: [$failing, $this->languageProvider('fr')])->onRequest($event);
    self::assertStringContainsString('<html lang="fr">', (string) $event->getResponse()?->getContent(), 'The next provider is asked.');
    self::assertSame('info', $logger->records[0]['level'] ?? null);
  }

  /**
   * The static page of a closed site, in French or in English.
   */
  public function testTheStaticPageInTheLanguageOfTheVisitor(): void
  {
    $closure = $this->closure();
    $closure->close(600);
    $twig = new Environment(new ArrayLoader(['@AustralHttp/maintenance.html.twig' => '{{ settings() }}']));
    $twig->addFunction(new TwigFunction('settings', static fn () => throw new \RuntimeException('Connection refused')));
    foreach (['/fr/about' => '<h1>Site en maintenance</h1>', '/en/about' => '<h1>Site under maintenance</h1>', '/de/about' => '<h1>Site under maintenance</h1>'] as $path => $title)
    {
      $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create($path), HttpKernelInterface::MAIN_REQUEST);
      new MaintenanceListener(new Maintenance(), $twig, siteClosure: $closure, languages: ['fr', 'en', 'de'], defaultLanguage: 'fr')->onRequestClosed($event);
      self::assertStringContainsString($title, (string) $event->getResponse()?->getContent(), $path);
    }
  }

  private function languageProvider(?string $language): MaintenanceLanguageInterface
  {
    return new readonly class($language) implements MaintenanceLanguageInterface {
      public function __construct(private ?string $language)
      {
      }

      public function getLanguage(Request $request): ?string
      {
        return $this->language;
      }
    };
  }

  /**
   * The closure has its own listener: the maintenance keeps its exceptions and its Retry-After.
   */
  public function testTheClosureDoesNotChangeTheMaintenance(): void
  {
    $closure = $this->closure();
    $closure->close(600);
    $listener = $this->closedListener($closure, new Maintenance(true, ['^/austral-admin']));
    $excepted = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/austral-admin/'), HttpKernelInterface::MAIN_REQUEST);
    $listener->onRequest($excepted);
    $page = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
    $listener->onRequest($page);

    self::assertNull($excepted->getResponse());
    self::assertSame('3600', $page->getResponse()?->headers->get('Retry-After'));
  }

  private function check(string $method = 'HEAD'): Request
  {
    $request = Request::create('/about', $method);
    $request->headers->set(MaintenanceListener::HEADER_CHECK, 'check');

    return $request;
  }

  private function closure(): SiteClosure
  {
    return new SiteClosure($this->directory.'/closed.json', 3600, new TestClock());
  }

  private function closedListener(?SiteClosure $closure, Maintenance $maintenance = new Maintenance(), ?Environment $twig = null, ?TestLogger $logger = null): MaintenanceListener
  {
    return new MaintenanceListener($maintenance, $twig ?? $this->twig(), siteClosure: $closure, logger: $logger);
  }

  private function closedRequest(?SiteClosure $closure, Request $request, Maintenance $maintenance = new Maintenance(), bool $main = true, ?Environment $twig = null, ?TestLogger $logger = null): RequestEvent
  {
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $main ? HttpKernelInterface::MAIN_REQUEST : HttpKernelInterface::SUB_REQUEST);
    $this->closedListener($closure, $maintenance, $twig, $logger)->onRequestClosed($event);

    return $event;
  }

  private function request(Maintenance $maintenance, Request $request, int $retryAfter = 3600, bool $main = true): RequestEvent
  {
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $main ? HttpKernelInterface::MAIN_REQUEST : HttpKernelInterface::SUB_REQUEST);
    new MaintenanceListener($maintenance, $this->twig(), $retryAfter)->onRequest($event);

    return $event;
  }

  private function nonce(): CspNonce
  {
    return new CspNonce('test-secret');
  }

  private function page(Request $request, int $retryAfter, ?FilesystemLoader $loader = null): string
  {
    $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    new MaintenanceListener(new Maintenance(true), $this->twig($loader), $retryAfter)->onRequest($event);

    return (string) $event->getResponse()?->getContent();
  }

  private function twig(?FilesystemLoader $loader = null): Environment
  {
    if (null === $loader)
    {
      $loader = new FilesystemLoader();
      $loader->addPath(\dirname(__DIR__, 2).'/templates', 'AustralHttp');
    }
    $translator = new Translator('en');
    $translator->addLoader('yaml', new YamlFileLoader());
    foreach (['en', 'fr'] as $language)
    {
      $translator->addResource('yaml', \dirname(__DIR__, 2)."/translations/austral.{$language}.yaml", $language, 'austral');
    }
    $twig = new Environment($loader, ['strict_variables' => true]);
    $twig->addExtension(new CspExtension($this->nonce()));
    $twig->addExtension(new TranslationExtension($translator));

    return $twig;
  }
}
