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

use Austral\HttpBundle\Configuration\HttpConfiguration;
use Austral\HttpBundle\DependencyInjection\AustralHttpExtension;
use Austral\HttpBundle\Listener\HttpListener;
use Austral\HttpBundle\Services\HttpRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ValidateEnvPlaceholdersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class AustralHttpExtensionTest extends TestCase
{
  public function testLoadRegistersTheHttpServices(): void
  {
    $container = $this->load([]);

    self::assertTrue($container->hasDefinition(HttpListener::class));
    self::assertTrue($container->hasDefinition(HttpRequest::class));
    self::assertTrue($container->hasDefinition(HttpConfiguration::class));
    self::assertSame(HttpRequest::class, (string) $container->getAlias('austral.http.request'));
    self::assertSame(HttpConfiguration::class, (string) $container->getAlias('austral.http.config'));
    self::assertFalse($container->has('austral.http.listener'));
  }

  public function testLoadRegistersNoDomainService(): void
  {
    $container = $this->load([]);

    self::assertFalse($container->has('austral.http.domains.management'));
    self::assertFalse($container->has('austral.entity_manager.domain'));
    self::assertFalse($container->hasParameter('austral.entity.domain.class'));
  }

  public function testLoadUsesTheDefaultConfiguration(): void
  {
    $config = $this->load([])->getParameter('austral_http');

    self::assertIsArray($config);
    self::assertArrayNotHasKey('protocol', $config);
    self::assertSame('%kernel.default_locale%', $config['default_language']);
    self::assertSame(['current' => 'prod', 'list' => ['prod']], $config['env']);
    self::assertSame(['default' => true], $config['compression_gzip']);
  }

  public function testLoadMergesTheApplicationConfiguration(): void
  {
    $config = $this->load([[
      'default_language' => 'fr',
      'languages' => ['fr', 'en'],
      'compression_gzip' => ['default' => false, 'admin' => true],
    ]])->getParameter('austral_http');

    self::assertIsArray($config);
    self::assertSame('fr', $config['default_language']);
    self::assertSame(['fr', 'en'], $config['languages']);
    self::assertSame(['default' => false, 'admin' => true], $config['compression_gzip']);
    self::assertSame(['current' => 'prod', 'list' => ['prod']], $config['env'], 'Not set by the application.');
  }

  public function testLoadSetsTheSecurityParametersByDefault(): void
  {
    $container = $this->load([]);
    $contentSecurityPolicy = $container->getParameter('austral_http.content_security_policy');
    $securityHeaders = $container->getParameter('austral_http.security_headers');
    $logLevel = $container->getParameter('austral_http.content_security_policy_report.log_level');

    self::assertSame([], $contentSecurityPolicy);
    self::assertSame([], $securityHeaders);
    self::assertSame('warning', $logLevel);
  }

  /**
   * A "%" of a value is escaped: the configuration is already resolved and must not be read as a parameter. The
   * flags that the application does not set come after the keys that it sets (order of the Config component).
   */
  public function testLoadSetsTheSecurityParametersOfTheApplication(): void
  {
    $container = $this->load([[
      'content_security_policy' => ['admin' => ['enabled' => true, 'directives' => ['img-src' => ["'self'", 'https://cdn.site.test/a%20b%20c']]]],
      'security_headers' => ['admin' => ['X-Frame-Options' => 'DENY']],
      'content_security_policy_report' => ['log_level' => 'error'],
    ]]);
    $contentSecurityPolicy = $container->getParameter('austral_http.content_security_policy');
    $securityHeaders = $container->getParameter('austral_http.security_headers');
    $logLevel = $container->getParameter('austral_http.content_security_policy_report.log_level');

    self::assertSame(
      ['admin' => ['enabled' => true, 'directives' => ['img-src' => ["'self'", 'https://cdn.site.test/a%%20b%%20c']], 'report_only' => null, 'report' => null]],
      $contentSecurityPolicy,
    );
    self::assertSame(['admin' => ['X-Frame-Options' => 'DENY']], $securityHeaders);
    self::assertSame('error', $logLevel);
  }

  /**
   * The security configuration has its own parameters: austral_http (read by HttpConfiguration) does not hold it,
   * so a "%" of a value cannot break the resolution of austral_http.
   */
  public function testTheSecurityConfigurationIsNotInTheBundleParameter(): void
  {
    $config = $this->load([[
      'content_security_policy' => ['default' => ['directives' => ['img-src' => ['https://cdn.site.test/a%20b%20c']]]],
      'security_headers' => ['default' => ['X-Frame-Options' => 'DENY']],
      'content_security_policy_report' => ['log_level' => 'error'],
    ]])->getParameter('austral_http');

    self::assertIsArray($config);
    self::assertArrayNotHasKey('content_security_policy', $config);
    self::assertArrayNotHasKey('security_headers', $config);
    self::assertArrayNotHasKey('content_security_policy_report', $config);
    self::assertSame(['default' => true], $config['compression_gzip'] ?? null);
  }

  public function testLoadSetsTheFileOfTheClosure(): void
  {
    $default = $this->load([])->getParameter('austral_http.maintenance.closed_file');
    $configured = $this->load([['maintenance' => ['closed_file' => '/shared/closed.json']]])->getParameter('austral_http.maintenance.closed_file');

    self::assertSame('%kernel.project_dir%/var/austral-closed.json', $default);
    self::assertSame('/shared/closed.json', $configured);
  }

  public function testTheFileOfTheClosureMustBeAbsolute(): void
  {
    $this->expectException(InvalidConfigurationException::class);
    $this->expectExceptionMessage('austral_http.maintenance.closed_file must be an absolute path, got "var/closed.json".');

    $this->load([['maintenance' => ['closed_file' => 'var/closed.json']]]);
  }

  /**
   * Compiled as in an application: the environment variable is a placeholder when the extension is loaded.
   */
  public function testTheFileOfTheClosureCanBeAnEnvironmentVariable(): void
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.project_dir', '/app');
    $container->setParameter('kernel.default_locale', 'en');
    $container->registerExtension(new AustralHttpExtension());
    $container->loadFromExtension('austral_http', ['maintenance' => ['closed_file' => '%env(AUSTRAL_CLOSED_FILE)%']]);
    new MergeExtensionConfigurationPass()->process($container);
    new ValidateEnvPlaceholdersPass()->process($container);

    $file = $container->resolveEnvPlaceholders($container->getParameter('austral_http.maintenance.closed_file'));
    self::assertSame('%env(AUSTRAL_CLOSED_FILE)%', $file);
  }

  /**
   * @param array<int, array<string, mixed>> $configs
   */
  private function load(array $configs): ContainerBuilder
  {
    $container = new ContainerBuilder();
    new AustralHttpExtension()->load($configs, $container);

    return $container;
  }
}
