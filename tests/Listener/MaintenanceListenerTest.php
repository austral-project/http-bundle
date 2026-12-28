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
use Austral\HttpBundle\Services\CspNonce;
use Austral\HttpBundle\Twig\CspExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * During the maintenance, the visitors get the page of the maintenance (503), the API gets JSON, the visitors let
 * through see the site with a banner and without cache.
 */
#[CoversClass(MaintenanceListener::class)]
final class MaintenanceListenerTest extends TestCase
{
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
