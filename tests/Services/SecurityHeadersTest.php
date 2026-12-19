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
use Austral\HttpBundle\Services\SecurityHeaders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The policy and the headers of a context: defaults of the bundle, then the default context, then the context; a
 * directive (or header) replaces the previous one, false (or null) removes it, null flags are inherited.
 */
final class SecurityHeadersTest extends TestCase
{
  private const string REPORT_URL = 'https://www.site.test/_austral/csp-report';

  public function testThePolicyOfTheBundleIsDisabled(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'));
    $policy = $securityHeaders->getPolicy('default');
    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame(SecurityHeaders::DEFAULT_POLICY, $policy);
    self::assertSame([], $headers);
  }

  public function testTheDirectivesOfTheBundleOnceEnabled(): void
  {
    $cspNonce = new CspNonce('test-secret');
    $securityHeaders = new SecurityHeaders($cspNonce, ['default' => ['enabled' => true]]);
    $nonce = $cspNonce->get();

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame([
      'Content-Security-Policy' => \sprintf("default-src 'self'; script-src 'self' 'nonce-%1\$s'; style-src 'self' 'nonce-%1\$s'; img-src 'self' data:; frame-ancestors 'self'; base-uri 'self'; object-src 'none'", $nonce),
    ], $headers);
  }

  public function testAContextReplacesTheDirectivesThatItSets(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['directives' => ['img-src' => ["'self'", 'blob:']]],
      'admin' => ['directives' => ['script-src' => ["'self'", "'unsafe-eval'"], 'connect-src' => ["'self'", 'wss:']]],
    ]);

    $directives = $securityHeaders->getPolicy('admin')['directives'];

    self::assertSame([
      'default-src' => ["'self'"],
      'script-src' => ["'self'", "'unsafe-eval'"],
      'style-src' => ["'self'", SecurityHeaders::NONCE],
      'img-src' => ["'self'", 'blob:'],
      'frame-ancestors' => ["'self'"],
      'base-uri' => ["'self'"],
      'object-src' => ["'none'"],
      'connect-src' => ["'self'", 'wss:'],
    ], $directives);
  }

  public function testTheDefaultContextDoesNotTakeTheDirectivesOfAnotherContext(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'admin' => ['directives' => ['script-src' => ["'self'", "'unsafe-eval'"]]],
    ]);

    $directives = $securityHeaders->getPolicy('default')['directives'];

    self::assertSame(SecurityHeaders::DEFAULT_POLICY['directives'], $directives);
  }

  public function testFalseRemovesADirective(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['directives' => ['object-src' => false]],
      'admin' => ['directives' => ['frame-ancestors' => false]],
    ]);

    $default = $securityHeaders->getPolicy('default')['directives'];
    $admin = $securityHeaders->getPolicy('admin')['directives'];

    self::assertArrayNotHasKey('object-src', $default);
    self::assertArrayHasKey('frame-ancestors', $default);
    self::assertArrayNotHasKey('object-src', $admin);
    self::assertArrayNotHasKey('frame-ancestors', $admin);
  }

  public function testTheNameOfADirectiveIsLowerCased(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['directives' => ['Img-Src' => ["'none'"]]],
    ]);

    $directives = $securityHeaders->getPolicy('default')['directives'];

    self::assertSame(["'none'"], $directives['img-src'] ?? null);
    self::assertArrayNotHasKey('Img-Src', $directives);
  }

  public function testTheFlagsSetToNullAreInherited(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true, 'report_only' => true, 'report' => true],
      'admin' => ['enabled' => null, 'report_only' => null, 'report' => null],
      'website' => ['enabled' => false, 'report_only' => false],
    ]);

    $admin = $securityHeaders->getPolicy('admin');
    $website = $securityHeaders->getPolicy('website');
    $unknown = $securityHeaders->getPolicy('unknown');

    self::assertSame(['enabled' => true, 'report_only' => true, 'report' => true], array_intersect_key($admin, ['enabled' => 0, 'report_only' => 0, 'report' => 0]));
    self::assertSame(['enabled' => false, 'report_only' => false, 'report' => true], array_intersect_key($website, ['enabled' => 0, 'report_only' => 0, 'report' => 0]));
    self::assertSame(['enabled' => true, 'report_only' => true, 'report' => true], array_intersect_key($unknown, ['enabled' => 0, 'report_only' => 0, 'report' => 0]));
  }

  public function testAContextCanBeDisabledAlone(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true],
      'website' => ['enabled' => false],
    ]);

    $default = $securityHeaders->getContentSecurityPolicyHeaders('default');
    $website = $securityHeaders->getContentSecurityPolicyHeaders('website');

    self::assertArrayHasKey('Content-Security-Policy', $default);
    self::assertSame([], $website);
  }

  public function testTheNonceKeywordIsReplacedByTheNonceOfTheRequest(): void
  {
    $cspNonce = new CspNonce('test-secret');
    $securityHeaders = new SecurityHeaders($cspNonce, [
      'default' => ['enabled' => true, 'directives' => [
        'default-src' => false,
        'script-src' => [SecurityHeaders::NONCE, "'strict-dynamic'"],
        'style-src' => false,
        'img-src' => false,
        'frame-ancestors' => false,
        'base-uri' => false,
        'object-src' => false,
      ]],
    ]);
    $nonce = $cspNonce->get();

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame(['Content-Security-Policy' => \sprintf("script-src 'nonce-%s' 'strict-dynamic'", $nonce)], $headers);
  }

  public function testTheNonceChangesWithTheRequest(): void
  {
    $cspNonce = new CspNonce('test-secret');
    $securityHeaders = new SecurityHeaders($cspNonce, ['default' => ['enabled' => true]]);
    $first = $securityHeaders->getContentSecurityPolicyHeaders('default');
    $cspNonce->reset();
    $nonce = $cspNonce->get();

    $second = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertNotSame($first, $second);
    self::assertStringContainsString(\sprintf("'nonce-%s'", $nonce), $second['Content-Security-Policy'] ?? '');
  }

  public function testADirectiveWithoutValue(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true, 'directives' => ['upgrade-insecure-requests' => []]],
    ]);

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertStringEndsWith("; object-src 'none'; upgrade-insecure-requests", $headers['Content-Security-Policy'] ?? '');
  }

  public function testAPolicyWithoutDirectiveSendsNoHeader(): void
  {
    $directives = array_fill_keys(array_keys(SecurityHeaders::DEFAULT_POLICY['directives']), false);
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true, 'directives' => $directives],
    ]);

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame([], $headers);
  }

  public function testReportOnlySendsTheReportOnlyHeader(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true],
      'admin' => ['report_only' => true],
    ]);

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('admin');

    self::assertSame(['Content-Security-Policy-Report-Only'], array_keys($headers));
  }

  public function testTheReportsAddTheEndpointWhenTheRouteExists(): void
  {
    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->expects(self::once())
      ->method('generate')
      ->with(SecurityHeaders::REPORT_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL)
      ->willReturn(self::REPORT_URL);
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true, 'report' => true, 'directives' => ['script-src' => false, 'style-src' => false]],
    ], [], $urlGenerator);

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame([
      'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; frame-ancestors 'self'; base-uri 'self'; object-src 'none'; report-uri ".self::REPORT_URL.'; report-to csp-endpoint',
      'Reporting-Endpoints' => 'csp-endpoint="'.self::REPORT_URL.'"',
    ], $headers);
  }

  public function testTheReportsAreAlsoSentByAReportOnlyPolicy(): void
  {
    $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
    $urlGenerator->method('generate')->willReturn(self::REPORT_URL);
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true, 'report_only' => true, 'report' => true],
    ], [], $urlGenerator);

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame(['Content-Security-Policy-Report-Only', 'Reporting-Endpoints'], array_keys($headers));
    self::assertStringContainsString('report-uri '.self::REPORT_URL, $headers['Content-Security-Policy-Report-Only'] ?? '');
  }

  /**
   * @return iterable<string, array{\Throwable}>
   */
  public static function routingExceptions(): iterable
  {
    yield 'route not found' => [new RouteNotFoundException('No route.')];
    yield 'missing mandatory parameters' => [new MissingMandatoryParametersException()];
    yield 'invalid parameter' => [new InvalidParameterException('Invalid parameter.')];
  }

  /**
   * The route is missing or cannot be generated (an application route of the same name with parameters…): the
   * reports add nothing and the response is not broken.
   */
  #[DataProvider('routingExceptions')]
  public function testTheReportsAddNothingWhenTheRouteCannotBeGenerated(\Throwable $exception): void
  {
    $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
    $urlGenerator->method('generate')->willThrowException($exception);
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true, 'report' => true],
    ], [], $urlGenerator);

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame(['Content-Security-Policy'], array_keys($headers));
    self::assertStringNotContainsString('report-', $headers['Content-Security-Policy'] ?? '');
  }

  public function testTheReportsAddNothingWithoutRouter(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [
      'default' => ['enabled' => true, 'report' => true],
    ]);

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame(['Content-Security-Policy'], array_keys($headers));
    self::assertStringNotContainsString('report-', $headers['Content-Security-Policy'] ?? '');
  }

  public function testTheRouteIsNotGeneratedWithoutReports(): void
  {
    $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
    $urlGenerator->expects(self::never())->method('generate');
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), ['default' => ['enabled' => true]], [], $urlGenerator);

    $headers = $securityHeaders->getContentSecurityPolicyHeaders('default');

    self::assertSame(['Content-Security-Policy'], array_keys($headers));
  }

  public function testTheSecurityHeadersOfTheBundle(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'));

    $secure = $securityHeaders->getSecurityHeaders('default', true);
    $notSecure = $securityHeaders->getSecurityHeaders('default', false);

    self::assertSame(SecurityHeaders::DEFAULT_HEADERS, $secure);
    self::assertSame([
      'X-Content-Type-Options' => 'nosniff',
      'Referrer-Policy' => 'strict-origin-when-cross-origin',
      'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    ], $notSecure);
  }

  public function testTheSecurityHeadersAreMergedWhateverTheirCase(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [], [
      'default' => ['referrer-policy' => 'no-referrer', 'Permissions-Policy' => null, 'X-Frame-Options' => 'SAMEORIGIN'],
      'admin' => ['x-frame-options' => 'DENY', 'X-Content-Type-Options' => null],
    ]);

    $default = $securityHeaders->getSecurityHeaders('default', true);
    $admin = $securityHeaders->getSecurityHeaders('admin', true);

    self::assertSame([
      'X-Content-Type-Options' => 'nosniff',
      'Strict-Transport-Security' => 'max-age=31536000',
      'referrer-policy' => 'no-referrer',
      'X-Frame-Options' => 'SAMEORIGIN',
    ], $default);
    self::assertSame([
      'Strict-Transport-Security' => 'max-age=31536000',
      'referrer-policy' => 'no-referrer',
      'x-frame-options' => 'DENY',
    ], $admin);
  }

  public function testStrictTransportSecurityIsOnlySentOnASecureRequest(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [], [
      'default' => ['strict-transport-security' => 'max-age=60'],
    ]);

    $secure = $securityHeaders->getSecurityHeaders('default', true);
    $notSecure = $securityHeaders->getSecurityHeaders('default', false);

    self::assertSame('max-age=60', $secure['strict-transport-security'] ?? null);
    self::assertArrayNotHasKey('Strict-Transport-Security', $secure);
    self::assertArrayNotHasKey('strict-transport-security', $notSecure);
  }

  public function testStrictTransportSecurityCanBeRemoved(): void
  {
    $securityHeaders = new SecurityHeaders(new CspNonce('test-secret'), [], [
      'default' => ['Strict-Transport-Security' => null],
    ]);

    $headers = $securityHeaders->getSecurityHeaders('default', true);

    self::assertArrayNotHasKey('Strict-Transport-Security', $headers);
  }
}
