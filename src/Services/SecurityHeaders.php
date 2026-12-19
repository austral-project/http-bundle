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

namespace Austral\HttpBundle\Services;

use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Austral Security Headers.
 *
 * Computes the Content Security Policy and the security headers of a context (default, admin, website…) from the
 * configuration austral_http.content_security_policy and austral_http.security_headers.
 *
 * Merge: the defaults of the bundle, then the default context of the application, then the context of the request.
 * Each directive (or header) set by a layer replaces the one of the previous layer, a list of values replaces the
 * whole list; enabled, report_only and report set to null take the value of the previous layer. A directive set to
 * false, or a header set to null, is removed.
 *
 * The merged configuration of a context depends only on the configuration and is kept; the nonce and the URL of the
 * reports are read for each response.
 *
 * @phpstan-type Policy array{enabled: bool, report_only: bool, report: bool, directives: array<string, list<string>>}
 * @phpstan-type PolicyConfig array{enabled?: bool|null, report_only?: bool|null, report?: bool|null, directives?: array<string, list<string>|false>}
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class SecurityHeaders
{
  /**
   * Context of a request when no bundle sets one, and base of the other contexts.
   */
  public const string DEFAULT_CONTEXT = HttpRequest::DEFAULT_SECURITY_CONTEXT;

  /**
   * Value of a directive replaced by 'nonce-<nonce of the request>'.
   */
  public const string NONCE = "'nonce'";

  /**
   * Route of the violation reports (CspReportController).
   */
  public const string REPORT_ROUTE = 'austral_http_csp_report';

  /**
   * Name of the endpoint of the violation reports (report-to directive, Reporting-Endpoints header).
   */
  public const string REPORT_ENDPOINT = 'csp-endpoint';

  /**
   * Header of an enforced Content Security Policy.
   */
  public const string HEADER_CSP = 'Content-Security-Policy';

  /**
   * Header of a Content Security Policy that only reports the violations (report_only).
   */
  public const string HEADER_CSP_REPORT_ONLY = 'Content-Security-Policy-Report-Only';

  /**
   * Header of the endpoints of the Reporting API (report-to directive).
   */
  public const string HEADER_REPORTING_ENDPOINTS = 'Reporting-Endpoints';

  /**
   * HTTP Strict Transport Security header, only sent on a secure request.
   */
  public const string HEADER_HSTS = 'Strict-Transport-Security';

  /**
   * Content Security Policy of the bundle: disabled, so an update of the bundle blocks nothing.
   *
   * @var Policy
   */
  public const array DEFAULT_POLICY = [
    'enabled' => false,
    'report_only' => false,
    'report' => false,
    'directives' => [
      'default-src' => ["'self'"],
      'script-src' => ["'self'", self::NONCE],
      'style-src' => ["'self'", self::NONCE],
      'img-src' => ["'self'", 'data:'],
      'frame-ancestors' => ["'self'"],
      'base-uri' => ["'self'"],
      'object-src' => ["'none'"],
    ],
  ];

  /**
   * Security headers of the bundle. Strict-Transport-Security is only sent on a secure request (HTTPS).
   *
   * @var array<string, string>
   */
  public const array DEFAULT_HEADERS = [
    'X-Content-Type-Options' => 'nosniff',
    'Referrer-Policy' => 'strict-origin-when-cross-origin',
    'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    self::HEADER_HSTS => 'max-age=31536000',
  ];

  /**
   * @var array<string, Policy> Merged Content Security Policy by context
   */
  private array $policies = [];

  /**
   * @var array<string, array<string, string>> Merged security headers by context
   */
  private array $headers = [];

  /**
   * SecurityHeaders constructor
   *
   * @param CspNonce                                  $cspNonce
   * @param array<string, PolicyConfig>               $contentSecurityPolicy austral_http.content_security_policy
   * @param array<string, array<string, string|null>> $securityHeaders       austral_http.security_headers
   * @param UrlGeneratorInterface|null                $urlGenerator          Generates the URL of the reports
   */
  public function __construct(
    private readonly CspNonce $cspNonce,
    private readonly array $contentSecurityPolicy = [],
    private readonly array $securityHeaders = [],
    private readonly ?UrlGeneratorInterface $urlGenerator = null,
  ) {
  }

  /**
   * getPolicy
   * The Content Security Policy of a context, merged with the default context and the defaults of the bundle.
   *
   * @param string $context
   *
   * @return Policy
   */
  public function getPolicy(string $context): array
  {
    if (!isset($this->policies[$context]))
    {
      $policy = self::mergePolicy(self::DEFAULT_POLICY, $this->contentSecurityPolicy[self::DEFAULT_CONTEXT] ?? []);
      if (self::DEFAULT_CONTEXT !== $context)
      {
        $policy = self::mergePolicy($policy, $this->contentSecurityPolicy[$context] ?? []);
      }
      $this->policies[$context] = $policy;
    }

    return $this->policies[$context];
  }

  /**
   * getContentSecurityPolicyHeaders
   * Headers of the Content Security Policy of a context for the current response: Content-Security-Policy (or
   * Content-Security-Policy-Report-Only) and, when the reports are enabled and the route of the reports exists,
   * Reporting-Endpoints. Empty when the policy is disabled or has no directive.
   *
   * @param string $context
   *
   * @return array<string, string> Header name => value
   */
  public function getContentSecurityPolicyHeaders(string $context): array
  {
    $policy = $this->getPolicy($context);
    if (!$policy['enabled'])
    {
      return [];
    }

    $directives = $policy['directives'];
    $reportUrl = $policy['report'] ? $this->getReportUrl() : null;
    if (null !== $reportUrl)
    {
      $directives['report-uri'] ??= [$reportUrl];
      $directives['report-to'] ??= [self::REPORT_ENDPOINT];
    }

    $value = $this->buildPolicy($directives);
    if ('' === $value)
    {
      return [];
    }

    $headers = [
      $policy['report_only'] ? self::HEADER_CSP_REPORT_ONLY : self::HEADER_CSP => $value,
    ];
    if (null !== $reportUrl)
    {
      $headers[self::HEADER_REPORTING_ENDPOINTS] = \sprintf('%s="%s"', self::REPORT_ENDPOINT, $reportUrl);
    }

    return $headers;
  }

  /**
   * getSecurityHeaders
   * The security headers of a context (other than the Content Security Policy), merged with the default context and
   * the defaults of the bundle. Strict-Transport-Security is left out of a request that is not secure.
   *
   * @param string $context
   * @param bool   $secure  The request is secure (HTTPS)
   *
   * @return array<string, string> Header name => value
   */
  public function getSecurityHeaders(string $context, bool $secure): array
  {
    if (!isset($this->headers[$context]))
    {
      $headers = self::mergeHeaders(self::DEFAULT_HEADERS, $this->securityHeaders[self::DEFAULT_CONTEXT] ?? []);
      if (self::DEFAULT_CONTEXT !== $context)
      {
        $headers = self::mergeHeaders($headers, $this->securityHeaders[$context] ?? []);
      }
      $this->headers[$context] = $headers;
    }

    $headers = $this->headers[$context];
    if (!$secure)
    {
      foreach (array_keys($headers) as $name)
      {
        if (0 === strcasecmp($name, self::HEADER_HSTS))
        {
          unset($headers[$name]);
        }
      }
    }

    return $headers;
  }

  /**
   * buildPolicy
   * Value of the Content Security Policy header: "name value value; name value…", with "'nonce'" replaced by the
   * nonce of the request.
   *
   * @param array<string, list<string>> $directives
   *
   * @return string
   *
   * @throws \Random\RandomException when no source of randomness is available for the nonce
   */
  private function buildPolicy(array $directives): string
  {
    $parts = [];
    foreach ($directives as $name => $values)
    {
      $values = array_map(fn (string $value): string => self::NONCE === $value ? \sprintf("'nonce-%s'", $this->cspNonce->get()) : $value, $values);
      $parts[] = trim($name.' '.implode(' ', $values));
    }

    return implode('; ', $parts);
  }

  /**
   * getReportUrl
   * Absolute URL of the route of the violation reports, or null when there is no router, when the application has
   * not imported the routes of the bundle or when the URL cannot be generated (any exception of the routing).
   *
   * @return string|null
   */
  private function getReportUrl(): ?string
  {
    if (null === $this->urlGenerator)
    {
      return null;
    }
    try
    {
      return $this->urlGenerator->generate(self::REPORT_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
    catch (ExceptionInterface)
    {
      return null;
    }
  }

  /**
   * mergePolicy
   * Applies the configuration of a layer on a policy.
   *
   * @param Policy       $policy
   * @param PolicyConfig $config
   *
   * @return Policy
   */
  private static function mergePolicy(array $policy, array $config): array
  {
    $directives = $policy['directives'];
    foreach ($config['directives'] ?? [] as $name => $values)
    {
      $name = strtolower($name);
      if (false === $values)
      {
        unset($directives[$name]);
        continue;
      }
      $directives[$name] = $values;
    }

    return [
      'enabled' => $config['enabled'] ?? $policy['enabled'],
      'report_only' => $config['report_only'] ?? $policy['report_only'],
      'report' => $config['report'] ?? $policy['report'],
      'directives' => $directives,
    ];
  }

  /**
   * mergeHeaders
   * Applies the headers of a layer: a header replaces the header of the same name (whatever its case), null
   * removes it.
   *
   * @param array<string, string>      $headers
   * @param array<string, string|null> $config
   *
   * @return array<string, string>
   */
  private static function mergeHeaders(array $headers, array $config): array
  {
    foreach ($config as $name => $value)
    {
      foreach (array_keys($headers) as $existingName)
      {
        if (0 === strcasecmp($existingName, $name))
        {
          unset($headers[$existingName]);
        }
      }
      if (null !== $value)
      {
        $headers[$name] = $value;
      }
    }

    return $headers;
  }
}
