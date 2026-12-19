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
use Austral\HttpBundle\Listener\SecurityHeadersListener;
use Austral\HttpBundle\Services\CspNonce;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\HttpBundle\Services\SecurityHeaders;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * On the main response: the placeholder of the nonce is replaced by the nonce of the request, the Content Security
 * Policy of the context and the security headers are set, and a header already set is never replaced.
 */
final class SecurityHeadersListenerTest extends TestCase
{
  private CspNonce $cspNonce;

  /**
   * @var HttpRequest<object>
   */
  private HttpRequest $httpRequest;

  protected function setUp(): void
  {
    $this->cspNonce = new CspNonce('test-secret');
    $this->httpRequest = new HttpRequest(new HttpConfiguration(new Configuration()->getConfigDefault()));
  }

  public function testThePlaceholderIsReplacedByTheNonceOfTheRequest(): void
  {
    $placeholder = $this->cspNonce->placeholder();
    $response = new Response(\sprintf('<style nonce="%1$s"></style><script nonce="%1$s"></script>', $placeholder));

    $this->createListener()->onResponse($this->createResponseEvent(Request::create('/'), $response));
    $nonce = $this->cspNonce->get();

    self::assertSame(\sprintf('<style nonce="%1$s"></style><script nonce="%1$s"></script>', $nonce), $response->getContent());
  }

  public function testTheNonceOfTheContentIsTheNonceOfTheHeader(): void
  {
    $placeholder = $this->cspNonce->placeholder();
    $response = new Response('<script nonce="'.$placeholder.'"></script>');

    $this->createListener(['default' => ['enabled' => true]])->onResponse($this->createResponseEvent(Request::create('/'), $response));
    $nonce = $this->cspNonce->get();
    $policy = (string) $response->headers->get('Content-Security-Policy');

    self::assertSame('<script nonce="'.$nonce.'"></script>', $response->getContent());
    self::assertStringContainsString(\sprintf("script-src 'self' 'nonce-%s'", $nonce), $policy);
  }

  public function testAStreamedResponseIsNotRead(): void
  {
    $placeholder = $this->cspNonce->placeholder();
    $response = new StreamedResponse(static function () use ($placeholder): void {
      echo $placeholder;
    });

    $this->createListener()->onResponse($this->createResponseEvent(Request::create('/'), $response));
    ob_start();
    $response->sendContent();
    $output = ob_get_clean();

    self::assertSame($placeholder, $output);
    self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
  }

  public function testABinaryFileResponseIsNotRead(): void
  {
    $path = tempnam(sys_get_temp_dir(), 'austral-csp-');
    self::assertIsString($path);
    try
    {
      file_put_contents($path, $this->cspNonce->placeholder());
      $response = new BinaryFileResponse($path);

      $this->createListener()->onResponse($this->createResponseEvent(Request::create('/'), $response));

      self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }
    finally
    {
      unlink($path);
    }
  }

  /**
   * Without kernel.secret the placeholder is not looked for, and the headers are still set.
   */
  public function testWithoutSecretTheHeadersAreStillSet(): void
  {
    $cspNonce = new CspNonce('');
    $response = new Response('<p>Austral</p>');
    $listener = new SecurityHeadersListener(new SecurityHeaders($cspNonce, ['default' => ['enabled' => true]]), $cspNonce, $this->httpRequest);

    $listener->onResponse($this->createResponseEvent(Request::create('/'), $response));
    $nonce = $cspNonce->get();

    self::assertSame('<p>Austral</p>', $response->getContent());
    self::assertStringContainsString(\sprintf("'nonce-%s'", $nonce), (string) $response->headers->get('Content-Security-Policy'));
    self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
  }

  public function testASubRequestIsNotChanged(): void
  {
    $placeholder = $this->cspNonce->placeholder();
    $response = new Response('<script nonce="'.$placeholder.'"></script>');

    $this->createListener(['default' => ['enabled' => true]])->onResponse($this->createResponseEvent(Request::create('/'), $response, HttpKernelInterface::SUB_REQUEST));

    self::assertSame('<script nonce="'.$placeholder.'"></script>', $response->getContent());
    self::assertFalse($response->headers->has('Content-Security-Policy'));
    self::assertFalse($response->headers->has('X-Content-Type-Options'));
  }

  public function testTheContentSecurityPolicyIsSentWhenEnabled(): void
  {
    $response = new Response();

    $this->createListener(['default' => ['enabled' => true]])->onResponse($this->createResponseEvent(Request::create('/'), $response));

    self::assertTrue($response->headers->has('Content-Security-Policy'));
    self::assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
  }

  public function testReportOnlySendsTheReportOnlyHeader(): void
  {
    $response = new Response();

    $this->createListener(['default' => ['enabled' => true, 'report_only' => true]])->onResponse($this->createResponseEvent(Request::create('/'), $response));

    self::assertTrue($response->headers->has('Content-Security-Policy-Report-Only'));
    self::assertFalse($response->headers->has('Content-Security-Policy'));
  }

  public function testADisabledPolicySendsOnlyTheOtherHeaders(): void
  {
    $response = new Response();

    $this->createListener()->onResponse($this->createResponseEvent(Request::create('https://www.site.test/'), $response));

    self::assertFalse($response->headers->has('Content-Security-Policy'));
    self::assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
    self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    self::assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
    self::assertSame('camera=(), microphone=(), geolocation=()', $response->headers->get('Permissions-Policy'));
    self::assertSame('max-age=31536000', $response->headers->get('Strict-Transport-Security'));
  }

  public function testStrictTransportSecurityIsNotSentOverHttp(): void
  {
    $response = new Response();

    $this->createListener()->onResponse($this->createResponseEvent(Request::create('http://www.site.test/'), $response));

    self::assertFalse($response->headers->has('Strict-Transport-Security'));
    self::assertTrue($response->headers->has('X-Content-Type-Options'));
  }

  public function testAContentSecurityPolicyAlreadySetIsKept(): void
  {
    $response = new Response();
    $response->headers->set('Content-Security-Policy', "default-src 'none'");

    $this->createListener(['default' => ['enabled' => true, 'report_only' => true]])->onResponse($this->createResponseEvent(Request::create('/'), $response));

    self::assertSame("default-src 'none'", $response->headers->get('Content-Security-Policy'));
    self::assertFalse($response->headers->has('Content-Security-Policy-Report-Only'));
  }

  public function testAReportOnlyPolicyAlreadySetIsKept(): void
  {
    $response = new Response();
    $response->headers->set('Content-Security-Policy-Report-Only', "default-src 'none'");

    $this->createListener(['default' => ['enabled' => true]])->onResponse($this->createResponseEvent(Request::create('/'), $response));

    self::assertSame("default-src 'none'", $response->headers->get('Content-Security-Policy-Report-Only'));
    self::assertFalse($response->headers->has('Content-Security-Policy'));
  }

  public function testASecurityHeaderAlreadySetIsKept(): void
  {
    $response = new Response();
    $response->headers->set('referrer-policy', 'no-referrer');

    $this->createListener()->onResponse($this->createResponseEvent(Request::create('/'), $response));

    self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
  }

  public function testThePolicyOfTheSecurityContextOfTheRequestIsSent(): void
  {
    $this->httpRequest->setSecurityContext('admin');
    $response = new Response();
    $listener = $this->createListener(
      ['default' => ['enabled' => true], 'admin' => ['directives' => ['default-src' => ["'none'"]]]],
      ['admin' => ['X-Frame-Options' => 'DENY']],
    );

    $listener->onResponse($this->createResponseEvent(Request::create('/'), $response));
    $policy = (string) $response->headers->get('Content-Security-Policy');

    self::assertStringStartsWith("default-src 'none';", $policy);
    self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
  }

  /**
   * @param array<string, array{enabled?: bool|null, report_only?: bool|null, report?: bool|null, directives?: array<string, list<string>|false>}> $contentSecurityPolicy
   * @param array<string, array<string, string|null>>                                                                                              $securityHeaders
   */
  private function createListener(array $contentSecurityPolicy = [], array $securityHeaders = []): SecurityHeadersListener
  {
    return new SecurityHeadersListener(new SecurityHeaders($this->cspNonce, $contentSecurityPolicy, $securityHeaders), $this->cspNonce, $this->httpRequest);
  }

  private function createResponseEvent(Request $request, Response $response, int $requestType = HttpKernelInterface::MAIN_REQUEST): ResponseEvent
  {
    return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $requestType, $response);
  }
}
