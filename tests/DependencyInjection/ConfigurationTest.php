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

namespace Austral\HttpBundle\Tests\DependencyInjection;

use Austral\HttpBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * The security nodes: keys kept as written, values checked so that a value cannot end a directive or a header.
 */
final class ConfigurationTest extends TestCase
{
  public function testTheSecurityNodesAreEmptyByDefault(): void
  {
    $config = self::process([]);

    self::assertSame([], $config['content_security_policy'] ?? null);
    self::assertSame([], $config['security_headers'] ?? null);
    self::assertSame(['log_level' => 'warning'], $config['content_security_policy_report'] ?? null);
  }

  public function testAContextGetsNullFlagsAndNoDirective(): void
  {
    $config = self::process(['content_security_policy' => ['admin' => []]]);

    self::assertSame(['admin' => ['enabled' => null, 'report_only' => null, 'report' => null, 'directives' => []]], $config['content_security_policy'] ?? null);
  }

  public function testTheKeysAreKeptAsWritten(): void
  {
    $config = self::process([
      'content_security_policy' => [
        'my-context' => ['enabled' => true, 'report_only' => false, 'report' => true, 'directives' => ['script-src' => ["'self'", "'nonce'"], 'Img-Src' => ["'self'"]]],
      ],
      'security_headers' => [
        'my-context' => ['X-Frame-Options' => 'DENY', 'Permissions-Policy' => null],
      ],
    ]);

    self::assertSame([
      'my-context' => ['enabled' => true, 'report_only' => false, 'report' => true, 'directives' => ['script-src' => ["'self'", "'nonce'"], 'Img-Src' => ["'self'"]]],
    ], $config['content_security_policy'] ?? null);
    self::assertSame(['my-context' => ['X-Frame-Options' => 'DENY', 'Permissions-Policy' => null]], $config['security_headers'] ?? null);
  }

  public function testADirectiveValueIsNormalisedToAList(): void
  {
    $config = self::process([
      'content_security_policy' => [
        'default' => ['directives' => ['default-src' => "'self'", 'upgrade-insecure-requests' => null, 'object-src' => false, 'img-src' => []]],
      ],
    ]);

    self::assertSame(
      ['default-src' => ["'self'"], 'upgrade-insecure-requests' => [], 'object-src' => false, 'img-src' => []],
      $config['content_security_policy']['default']['directives'] ?? null,
    );
  }

  public function testTheLogLevelOfTheReportsCanBeSet(): void
  {
    $config = self::process(['content_security_policy_report' => ['log_level' => 'error']]);

    self::assertSame(['log_level' => 'error'], $config['content_security_policy_report'] ?? null);
  }

  /**
   * A context of a project can have a dash.
   *
   * @return void
   */
  public function testTheContextsOfTheCompressionAreKeptAsWritten(): void
  {
    $config = self::process(['compression_gzip' => ['default' => true, 'my-shop' => false]]);

    self::assertSame(['default' => true, 'my-shop' => false], $config['compression_gzip'] ?? null);
  }

  public function testTheFileOfTheClosure(): void
  {
    $default = self::process([]);
    $configured = self::process(['maintenance' => ['closed_file' => '/shared/closed.json']]);

    self::assertSame('%kernel.project_dir%/var/austral-closed.json', $default['maintenance']['closed_file'] ?? null);
    self::assertSame('/shared/closed.json', $configured['maintenance']['closed_file'] ?? null);
  }

  /**
   * @return void
   */
  public function testTheProtocolIsNoLongerAKey(): void
  {
    $this->expectException(InvalidConfigurationException::class);
    $this->expectExceptionMessage('Unrecognized option "protocol" under "austral_http"');

    self::process(['protocol' => 'https']);
  }

  /**
   * @return iterable<string, array{array<string, mixed>}>
   */
  public static function invalidConfigurations(): iterable
  {
    yield 'enabled not a boolean' => [['content_security_policy' => ['default' => ['enabled' => 'yes']]]];
    yield 'report_only not a boolean' => [['content_security_policy' => ['default' => ['report_only' => 1]]]];
    yield 'report not a boolean' => [['content_security_policy' => ['default' => ['report' => 'true']]]];
    yield 'directive name with a space' => [['content_security_policy' => ['default' => ['directives' => ['script src' => ["'self'"]]]]]];
    yield 'directive name with an underscore' => [['content_security_policy' => ['default' => ['directives' => ['script_src' => ["'self'"]]]]]];
    yield 'directive value with a semicolon' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => ["'self'; object-src *"]]]]]];
    yield 'directive value with a comma' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => ["'self',*"]]]]]];
    yield 'directive name starting with a digit' => [['content_security_policy' => ['default' => ['directives' => ['1script-src' => ["'self'"]]]]]];
    yield 'directive name starting with a dash' => [['content_security_policy' => ['default' => ['directives' => ['-script-src' => ["'self'"]]]]]];
    yield 'directive value with a line break' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => ["'self'\nX-Injected: 1"]]]]]];
    yield 'directive value with a tab' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => ["'self'\t*"]]]]]];
    yield 'directive value with a null byte' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => ["'self'\0"]]]]]];
    yield 'directive value with DEL' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => ["'self'\x7F"]]]]]];
    yield 'empty directive value' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => [' ']]]]]];
    yield 'directive value not a string' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => [42]]]]]];
    yield 'directive values not a list' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => ['a' => "'self'"]]]]]];
    yield 'directive set to true' => [['content_security_policy' => ['default' => ['directives' => ['script-src' => true]]]]];
    yield 'header name with a colon' => [['security_headers' => ['default' => ['X-Frame-Options:' => 'DENY']]]];
    yield 'header name starting with a digit' => [['security_headers' => ['default' => ['1X-Frame-Options' => 'DENY']]]];
    yield 'header value with a line break' => [['security_headers' => ['default' => ['X-Frame-Options' => "DENY\r\nSet-Cookie: a=b"]]]];
    yield 'header value with a null byte' => [['security_headers' => ['default' => ['X-Frame-Options' => "DENY\0"]]]];
    yield 'header value with a control character' => [['security_headers' => ['default' => ['X-Frame-Options' => "DENY\x1B"]]]];
    yield 'header value not a string' => [['security_headers' => ['default' => ['X-Frame-Options' => 42]]]];
    yield 'empty file of the closure' => [['maintenance' => ['closed_file' => '']]];
    yield 'null file of the closure' => [['maintenance' => ['closed_file' => null]]];
    yield 'unknown log level' => [['content_security_policy_report' => ['log_level' => 'loud']]];
  }

  /**
   * @param array<string, mixed> $config
   */
  #[DataProvider('invalidConfigurations')]
  public function testAnInvalidConfigurationIsRefused(array $config): void
  {
    $this->expectException(InvalidConfigurationException::class);

    self::process($config);
  }

  /**
   * @param array<string, mixed> $config
   *
   * @return array<string, mixed>
   */
  private static function process(array $config): array
  {
    return new Processor()->processConfiguration(new Configuration(), [$config]);
  }
}
