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

namespace Austral\HttpBundle\Controller;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Austral CSP Report Controller.
 *
 * Receives the violation reports of the Content Security Policy (route austral_http_csp_report,
 * POST /_austral/csp-report, src/Resources/config/routes.yaml) posted by the browser:
 *  - application/csp-report: {"csp-report": {...}} (report-uri directive);
 *  - application/reports+json: a list of reports of the Reporting API, only the "csp-violation" ones are read
 *    (report-to directive).
 *
 * The body is read up to MAX_BODY_LENGTH bytes (413 beyond), an invalid JSON body is refused (400) without log. Only
 * the useful fields are kept (document, directive, blocked resource, source file, line, column, disposition), without
 * query string nor fragment for the URLs, without control characters, each one cut to MAX_VALUE_LENGTH characters.
 * Each report (MAX_REPORTS at most per request) is written to the logger (channel austral_csp) at the configured
 * level. The answer is 204. The route has no CSRF protection: the browser posts the reports itself.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class CspReportController
{
  /**
   * Content type of a report of the report-uri directive.
   */
  public const string CONTENT_TYPE_CSP_REPORT = 'application/csp-report';

  /**
   * Content type of the reports of the Reporting API (report-to directive).
   */
  public const string CONTENT_TYPE_REPORTS = 'application/reports+json';

  /**
   * Maximum size of the body, in bytes (64 KiB).
   */
  public const int MAX_BODY_LENGTH = 65536;

  /**
   * Maximum number of reports logged for one request.
   */
  public const int MAX_REPORTS = 20;

  /**
   * Maximum length of a value, in characters.
   */
  public const int MAX_VALUE_LENGTH = 512;

  /**
   * Maximum depth of the JSON body.
   */
  private const int MAX_JSON_DEPTH = 16;

  /**
   * Fields kept in the log => keys of the field in a report of report-uri and of the Reporting API.
   */
  private const array FIELDS = [
    'document_uri' => ['document-uri', 'documentURL'],
    'violated_directive' => ['violated-directive', 'effective-directive', 'effectiveDirective'],
    'blocked_uri' => ['blocked-uri', 'blockedURL'],
    'source_file' => ['source-file', 'sourceFile'],
    'line_number' => ['line-number', 'lineNumber'],
    'column_number' => ['column-number', 'columnNumber'],
    'disposition' => ['disposition'],
  ];

  /**
   * Fields that hold a URL: the query string and the fragment are removed.
   */
  private const array URL_FIELDS = ['document_uri', 'blocked_uri', 'source_file'];

  /**
   * CspReportController constructor
   *
   * @param LoggerInterface|null $logger   Logger of the channel austral_csp, null when there is no logger
   * @param string               $logLevel PSR-3 level of the log of a report
   */
  public function __construct(
    private readonly ?LoggerInterface $logger = null,
    private readonly string $logLevel = LogLevel::WARNING,
  ) {
  }

  /**
   * report
   * Logs the violation reports of the body: 204 when the body is read, 415 for another content type, 413 for a body
   * too large, 400 for an invalid JSON body.
   *
   * @param Request $request
   *
   * @return Response
   */
  public function report(Request $request): Response
  {
    $contentType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type', ''))[0]));
    if (self::CONTENT_TYPE_CSP_REPORT !== $contentType && self::CONTENT_TYPE_REPORTS !== $contentType)
    {
      return new Response(null, Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
    }

    $contentLength = $request->headers->get('Content-Length');
    if (null !== $contentLength && (int) $contentLength > self::MAX_BODY_LENGTH)
    {
      return new Response(null, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
    }
    $body = $this->readBody($request);
    if (null === $body)
    {
      return new Response(null, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
    }

    try
    {
      $data = json_decode($body, true, self::MAX_JSON_DEPTH, \JSON_THROW_ON_ERROR);
    }
    catch (\JsonException)
    {
      return new Response(null, Response::HTTP_BAD_REQUEST);
    }
    if (!\is_array($data))
    {
      return new Response(null, Response::HTTP_BAD_REQUEST);
    }

    $reports = self::CONTENT_TYPE_CSP_REPORT === $contentType ? $this->getCspReports($data) : $this->getReportingApiReports($data);
    foreach ($reports as $report)
    {
      $this->logger?->log($this->logLevel, 'Content Security Policy violation.', $report);
    }

    return new Response(null, Response::HTTP_NO_CONTENT);
  }

  /**
   * readBody
   * The body of the request, read up to MAX_BODY_LENGTH + 1 bytes: null when it is longer than MAX_BODY_LENGTH.
   *
   * @param Request $request
   *
   * @return string|null
   */
  private function readBody(Request $request): ?string
  {
    $body = stream_get_contents($request->getContent(true), self::MAX_BODY_LENGTH + 1);
    if (false === $body)
    {
      return '';
    }

    return \strlen($body) > self::MAX_BODY_LENGTH ? null : $body;
  }

  /**
   * getCspReports
   * The report of a body of the report-uri directive: {"csp-report": {...}}.
   *
   * @param array<mixed> $data
   *
   * @return list<array<string, int|string>>
   */
  private function getCspReports(array $data): array
  {
    $report = $data['csp-report'] ?? null;
    if (!\is_array($report))
    {
      return [];
    }
    $fields = $this->extractFields($report);

    return [] === $fields ? [] : [$fields];
  }

  /**
   * getReportingApiReports
   * The "csp-violation" reports of a body of the Reporting API: [{"type": "csp-violation", "body": {...}}, ...], the
   * first MAX_REPORTS ones only (a body of report-uri holds only one report).
   *
   * @param array<mixed> $data
   *
   * @return list<array<string, int|string>>
   */
  private function getReportingApiReports(array $data): array
  {
    if (!array_is_list($data))
    {
      return [];
    }

    $reports = [];
    foreach ($data as $item)
    {
      if (!\is_array($item) || 'csp-violation' !== ($item['type'] ?? null) || !\is_array($item['body'] ?? null))
      {
        continue;
      }
      $fields = $this->extractFields($item['body']);
      if ([] !== $fields)
      {
        $reports[] = $fields;
      }
      if (\count($reports) >= self::MAX_REPORTS)
      {
        break;
      }
    }

    return $reports;
  }

  /**
   * extractFields
   * The useful fields of a report: an integer stays an integer, another scalar becomes a cleaned string, any other
   * value is ignored.
   *
   * @param array<mixed> $report
   *
   * @return array<string, int|string>
   */
  private function extractFields(array $report): array
  {
    $fields = [];
    foreach (self::FIELDS as $field => $keys)
    {
      foreach ($keys as $key)
      {
        $value = $report[$key] ?? null;
        if (\is_int($value))
        {
          $fields[$field] = $value;
          break;
        }
        if (\is_scalar($value))
        {
          $value = (string) $value;
          if (\in_array($field, self::URL_FIELDS, true))
          {
            $value = self::removeQuery($value);
          }
          $fields[$field] = self::clean($value);
          break;
        }
      }
    }

    return $fields;
  }

  /**
   * removeQuery
   * The URL without its query string nor its fragment (they may hold data of the user).
   *
   * @param string $url
   *
   * @return string
   */
  private static function removeQuery(string $url): string
  {
    $length = strcspn($url, '?#');

    return substr($url, 0, $length);
  }

  /**
   * clean
   * The value without control characters, cut to MAX_VALUE_LENGTH characters (bytes when it is not valid UTF-8).
   *
   * @param string $value
   *
   * @return string
   */
  private static function clean(string $value): string
  {
    $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
    if (1 === preg_match('/^.{0,'.self::MAX_VALUE_LENGTH.'}/su', $value, $matches))
    {
      return $matches[0];
    }

    return substr($value, 0, self::MAX_VALUE_LENGTH);
  }
}
