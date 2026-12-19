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

namespace Austral\HttpBundle\Tests\Controller;

use Austral\HttpBundle\Controller\CspReportController;
use Austral\HttpBundle\Tests\Fixtures\TestLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;

/**
 * The violation reports posted by the browser: only the useful fields are logged, cleaned and cut; a body of another
 * type, too large or invalid is refused without log.
 */
final class CspReportControllerTest extends TestCase
{
  private const string CSP_REPORT = '{"csp-report":{"document-uri":"https://www.site.test/page?token=secret#part","referrer":"https://www.site.test/","violated-directive":"script-src-elem","effective-directive":"script-src-elem","original-policy":"default-src \'self\'","disposition":"enforce","blocked-uri":"https://evil.test/x.js?a=1","line-number":12,"column-number":3,"source-file":"https://www.site.test/app.js#L1","status-code":200,"script-sample":"alert(1)"}}';

  private TestLogger $logger;

  protected function setUp(): void
  {
    $this->logger = new TestLogger();
  }

  public function testAReportOfTheReportUriDirectiveIsLogged(): void
  {
    $response = new CspReportController($this->logger)->report(self::request('application/csp-report', self::CSP_REPORT));

    self::assertSame(204, $response->getStatusCode());
    self::assertSame([[
      'level' => LogLevel::WARNING,
      'message' => 'Content Security Policy violation.',
      'context' => [
        'document_uri' => 'https://www.site.test/page',
        'violated_directive' => 'script-src-elem',
        'blocked_uri' => 'https://evil.test/x.js',
        'source_file' => 'https://www.site.test/app.js',
        'line_number' => 12,
        'column_number' => 3,
        'disposition' => 'enforce',
      ],
    ]], $this->logger->records);
  }

  public function testTheParametersOfTheContentTypeAreIgnored(): void
  {
    $response = new CspReportController($this->logger)->report(self::request('Application/CSP-Report; charset=utf-8', self::CSP_REPORT));

    self::assertSame(204, $response->getStatusCode());
    self::assertCount(1, $this->logger->records);
  }

  public function testTheReportsOfTheReportingApiAreLogged(): void
  {
    $body = json_encode([
      ['type' => 'csp-violation', 'url' => 'https://www.site.test/', 'body' => [
        'documentURL' => 'https://www.site.test/page?q=1',
        'effectiveDirective' => 'img-src',
        'blockedURL' => 'https://evil.test/pixel.gif',
        'sourceFile' => 'https://www.site.test/app.js',
        'lineNumber' => 4,
        'columnNumber' => 8,
        'disposition' => 'report',
        'sample' => 'secret',
      ]],
      ['type' => 'deprecation', 'body' => ['id' => 'x', 'message' => 'Not a CSP report.']],
      ['type' => 'csp-violation', 'body' => 'not an object'],
      'not a report',
    ], \JSON_THROW_ON_ERROR);

    $response = new CspReportController($this->logger, LogLevel::ERROR)->report(self::request('application/reports+json', $body));

    self::assertSame(204, $response->getStatusCode());
    self::assertSame([[
      'level' => LogLevel::ERROR,
      'message' => 'Content Security Policy violation.',
      'context' => [
        'document_uri' => 'https://www.site.test/page',
        'violated_directive' => 'img-src',
        'blocked_uri' => 'https://evil.test/pixel.gif',
        'source_file' => 'https://www.site.test/app.js',
        'line_number' => 4,
        'column_number' => 8,
        'disposition' => 'report',
      ],
    ]], $this->logger->records);
  }

  public function testABodyOfTheReportingApiThatIsNotAListIsIgnored(): void
  {
    $response = new CspReportController($this->logger)->report(self::request('application/reports+json', '{"type":"csp-violation","body":{"blockedURL":"inline"}}'));

    self::assertSame(204, $response->getStatusCode());
    self::assertSame([], $this->logger->records);
  }

  public function testTheNumberOfReportsIsLimited(): void
  {
    $reports = array_fill(0, CspReportController::MAX_REPORTS + 5, ['type' => 'csp-violation', 'body' => ['blockedURL' => 'inline']]);

    $response = new CspReportController($this->logger)->report(self::request('application/reports+json', json_encode($reports, \JSON_THROW_ON_ERROR)));

    self::assertSame(204, $response->getStatusCode());
    self::assertCount(CspReportController::MAX_REPORTS, $this->logger->records);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function unsupportedContentTypes(): iterable
  {
    yield 'json' => ['application/json'];
    yield 'form' => ['application/x-www-form-urlencoded'];
    yield 'text' => ['text/plain'];
    yield 'none' => [''];
  }

  #[DataProvider('unsupportedContentTypes')]
  public function testAnotherContentTypeIsRefused(string $contentType): void
  {
    $response = new CspReportController($this->logger)->report(self::request($contentType, self::CSP_REPORT));

    self::assertSame(415, $response->getStatusCode());
    self::assertSame([], $this->logger->records);
  }

  public function testABodyAnnouncedTooLargeIsRefused(): void
  {
    $request = self::request('application/csp-report', self::CSP_REPORT, ['CONTENT_LENGTH' => (string) (CspReportController::MAX_BODY_LENGTH + 1)]);

    $response = new CspReportController($this->logger)->report($request);

    self::assertSame(413, $response->getStatusCode());
    self::assertSame([], $this->logger->records);
  }

  public function testABodyTooLargeWithoutContentLengthIsRefused(): void
  {
    $body = str_pad(self::CSP_REPORT, CspReportController::MAX_BODY_LENGTH + 1);

    $response = new CspReportController($this->logger)->report(self::request('application/csp-report', $body));

    self::assertSame(413, $response->getStatusCode());
    self::assertSame([], $this->logger->records);
  }

  public function testABodyOfTheMaximumLengthIsRead(): void
  {
    $body = str_pad(self::CSP_REPORT, CspReportController::MAX_BODY_LENGTH);

    $response = new CspReportController($this->logger)->report(self::request('application/csp-report', $body));

    self::assertSame(204, $response->getStatusCode());
    self::assertCount(1, $this->logger->records);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function invalidBodies(): iterable
  {
    yield 'not json' => ['not json'];
    yield 'truncated json' => ['{"csp-report":{'];
    yield 'empty body' => [''];
    yield 'string' => ['"report"'];
    yield 'number' => ['42'];
    yield 'null' => ['null'];
    yield 'too deep' => [str_repeat('[', 32).str_repeat(']', 32)];
  }

  #[DataProvider('invalidBodies')]
  public function testAnInvalidBodyIsRefusedWithoutLog(string $body): void
  {
    $response = new CspReportController($this->logger)->report(self::request('application/csp-report', $body));

    self::assertSame(400, $response->getStatusCode());
    self::assertSame([], $this->logger->records);
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function bodiesWithoutReport(): iterable
  {
    yield 'no csp-report' => ['{"report":{"blocked-uri":"inline"}}'];
    yield 'csp-report not an object' => ['{"csp-report":"inline"}'];
    yield 'no useful field' => ['{"csp-report":{"script-sample":"alert(1)","referrer":"https://www.site.test/"}}'];
    yield 'only objects as values' => ['{"csp-report":{"blocked-uri":{"url":"inline"},"line-number":[1]}}'];
  }

  #[DataProvider('bodiesWithoutReport')]
  public function testABodyWithoutReportIsNotLogged(string $body): void
  {
    $response = new CspReportController($this->logger)->report(self::request('application/csp-report', $body));

    self::assertSame(204, $response->getStatusCode());
    self::assertSame([], $this->logger->records);
  }

  public function testTheValuesAreCleanedAndCut(): void
  {
    $body = json_encode(['csp-report' => [
      'blocked-uri' => 'https://evil.test/'.str_repeat('a', 600),
      'violated-directive' => "script-src\n\x07forged",
      'disposition' => str_repeat('é', 600),
    ]], \JSON_THROW_ON_ERROR);

    new CspReportController($this->logger)->report(self::request('application/csp-report', $body));
    $context = $this->logger->records[0]['context'] ?? [];

    self::assertSame(CspReportController::MAX_VALUE_LENGTH, \strlen((string) ($context['blocked_uri'] ?? '')));
    self::assertSame('script-src forged', $context['violated_directive'] ?? null);
    self::assertSame(str_repeat('é', CspReportController::MAX_VALUE_LENGTH), $context['disposition'] ?? null);
  }

  public function testWithoutLoggerTheReportIsAccepted(): void
  {
    $response = new CspReportController()->report(self::request('application/csp-report', self::CSP_REPORT));

    self::assertSame(204, $response->getStatusCode());
  }

  /**
   * @param array<string, string> $server
   */
  private static function request(string $contentType, string $body, array $server = []): Request
  {
    return Request::create('/_austral/csp-report', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType] + $server, $body);
  }
}
