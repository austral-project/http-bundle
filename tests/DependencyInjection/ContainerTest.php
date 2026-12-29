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

use Austral\HttpBundle\Command\CloseCommand;
use Austral\HttpBundle\Command\OpenCommand;
use Austral\HttpBundle\Configuration\HttpConfiguration;
use Austral\HttpBundle\Controller\CspReportController;
use Austral\HttpBundle\DependencyInjection\AustralHttpExtension;
use Austral\HttpBundle\Listener\HttpListener;
use Austral\HttpBundle\Listener\MaintenanceListener;
use Austral\HttpBundle\Listener\SecurityHeadersListener;
use Austral\HttpBundle\Maintenance\Maintenance;
use Austral\HttpBundle\Maintenance\MaintenanceBypassInterface;
use Austral\HttpBundle\Maintenance\MaintenanceSwitchInterface;
use Austral\HttpBundle\Maintenance\SiteClosure;
use Austral\HttpBundle\Services\CspNonce;
use Austral\HttpBundle\Services\HttpRequest;
use Austral\HttpBundle\Services\SecurityHeaders;
use Austral\HttpBundle\Twig\CspExtension;
use Austral\ToolsBundle\Services\Debug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The services are defined explicitly: a missing or misnamed argument only shows up when the container
 * is compiled or the service is created. This test loads the extension, compiles the container and
 * creates every service of the bundle.
 */
final class ContainerTest extends TestCase
{
  /**
   * Public aliases: the supported way to get a service from the container.
   * austral.http.config stays public because some bundles still read it from the container.
   */
  private const array PUBLIC_ALIASES = [
    'austral.http.config',
    'austral.http.csp_nonce',
    'austral.http.maintenance',
    'austral.http.site_closure',
  ];

  /**
   * kernel.secret of the test container, from which the placeholder of the CSP nonce is derived.
   */
  private const string SECRET = 'test-secret';

  private const string DEFAULT_LOCALE = 'fr';

  /**
   * @return iterable<string, array{string, class-string}>
   */
  public static function serviceIds(): iterable
  {
    yield HttpListener::class => [HttpListener::class, HttpListener::class];
    yield HttpRequest::class => [HttpRequest::class, HttpRequest::class];
    yield HttpConfiguration::class => [HttpConfiguration::class, HttpConfiguration::class];
    yield CspNonce::class => [CspNonce::class, CspNonce::class];
    yield CspExtension::class => [CspExtension::class, CspExtension::class];
    yield SecurityHeaders::class => [SecurityHeaders::class, SecurityHeaders::class];
    yield SecurityHeadersListener::class => [SecurityHeadersListener::class, SecurityHeadersListener::class];
    yield CspReportController::class => [CspReportController::class, CspReportController::class];
    yield 'austral.http.request' => ['austral.http.request', HttpRequest::class];
    yield 'austral.http.config' => ['austral.http.config', HttpConfiguration::class];
    yield 'austral.http.csp_nonce' => ['austral.http.csp_nonce', CspNonce::class];
    yield Maintenance::class => [Maintenance::class, Maintenance::class];
    yield MaintenanceListener::class => [MaintenanceListener::class, MaintenanceListener::class];
    yield 'austral.http.maintenance' => ['austral.http.maintenance', Maintenance::class];
    yield SiteClosure::class => [SiteClosure::class, SiteClosure::class];
    yield CloseCommand::class => [CloseCommand::class, CloseCommand::class];
    yield OpenCommand::class => [OpenCommand::class, OpenCommand::class];
    yield 'austral.http.site_closure' => ['austral.http.site_closure', SiteClosure::class];
  }

  /**
   * @param class-string $class
   */
  #[DataProvider('serviceIds')]
  public function testEveryServiceCanBeCreated(string $id, string $class): void
  {
    $container = $this->compiledContainer(publicServices: true);

    self::assertInstanceOf($class, $container->get($id));
  }

  public function testTheBundleDefinesNoOtherService(): void
  {
    $ids = [];
    foreach (self::loadExtension()->getDefinitions() as $id => $definition)
    {
      if (str_starts_with($id, 'Austral\\HttpBundle\\'))
      {
        $ids[] = $id;
      }
    }
    sort($ids);

    self::assertSame([
      CloseCommand::class,
      OpenCommand::class,
      HttpConfiguration::class,
      CspReportController::class,
      HttpListener::class,
      MaintenanceListener::class,
      SecurityHeadersListener::class,
      Maintenance::class,
      SiteClosure::class,
      CspNonce::class,
      HttpRequest::class,
      SecurityHeaders::class,
      CspExtension::class,
    ], $ids);
  }

  public function testOnlyTheAustralAliasesArePublic(): void
  {
    $container = self::loadExtension();

    foreach ($container->getDefinitions() as $id => $definition)
    {
      if (str_starts_with($id, 'Austral\\HttpBundle\\'))
      {
        self::assertFalse($definition->isPublic(), sprintf('The service "%s" must be private.', $id));
      }
    }
    $publicAliases = [];
    foreach ($container->getAliases() as $id => $alias)
    {
      if ($alias->isPublic())
      {
        $publicAliases[] = $id;
      }
    }
    sort($publicAliases);

    self::assertSame(self::PUBLIC_ALIASES, $publicAliases);
  }

  public function testPublicAliasesCanBeFetched(): void
  {
    $container = $this->compiledContainer(publicServices: false);

    foreach (self::PUBLIC_ALIASES as $alias)
    {
      self::assertTrue($container->has($alias), sprintf('The alias "%s" must be public.', $alias));
    }
    self::assertInstanceOf(HttpConfiguration::class, $container->get('austral.http.config'));
    self::assertInstanceOf(CspNonce::class, $container->get('austral.http.csp_nonce'));
    self::assertFalse($container->has('austral.http.request'), 'The alias "austral.http.request" must be private.');
  }

  public function testTheConfigurationReceivesTheBundleParameter(): void
  {
    $configuration = $this->compiledContainer(publicServices: true)->get(HttpConfiguration::class);

    self::assertInstanceOf(HttpConfiguration::class, $configuration);
    self::assertSame('prod', $configuration->get('env.current'));
  }

  /**
   * @return iterable<string, array{array<string, mixed>, string}>
   */
  public static function languages(): iterable
  {
    yield 'not set' => [[], self::DEFAULT_LOCALE];
    yield 'null' => [['default_language' => null], self::DEFAULT_LOCALE];
    yield 'empty' => [['default_language' => ''], self::DEFAULT_LOCALE];
    yield 'set' => [['default_language' => 'de'], 'de'];
  }

  /**
   * The language of the application (framework.default_locale), unless austral_http has its own.
   *
   * @param array<string, mixed> $config
   * @param string               $language
   *
   * @return void
   */
  #[DataProvider('languages')]
  public function testTheDefaultLanguage(array $config, string $language): void
  {
    $container = $this->compiledContainer(publicServices: true, configs: [$config]);
    $configuration = $container->get(HttpConfiguration::class);
    $httpRequest = $container->get(HttpRequest::class);

    self::assertInstanceOf(HttpConfiguration::class, $configuration);
    self::assertSame($language, $configuration->get('default_language'));
    self::assertInstanceOf(HttpRequest::class, $httpRequest);
    self::assertSame($language, $httpRequest->getLanguage());
  }

  public function testTheListenerIsTaggedForEachKernelEvent(): void
  {
    $tags = self::loadExtension()->getDefinition(HttpListener::class)->getTag('kernel.event_listener');

    self::assertSame([
      ['event' => 'kernel.request', 'method' => 'onRequestInitialise', 'priority' => 30],
      ['event' => 'kernel.request', 'method' => 'onRequest'],
      ['event' => 'kernel.controller', 'method' => 'onController'],
      ['event' => 'kernel.response', 'method' => 'onResponse', 'priority' => -2048],
      ['event' => 'kernel.exception', 'method' => 'onException', 'priority' => 2048],
      ['event' => 'kernel.finish_request', 'method' => 'onFinishRequest'],
    ], $tags);
  }

  public function testTheServicesWithTheStateOfARequestAreReset(): void
  {
    $container = self::loadExtension();

    foreach ([HttpListener::class, HttpRequest::class, CspNonce::class] as $id)
    {
      self::assertSame([['method' => 'reset']], $container->getDefinition($id)->getTag('kernel.reset'), sprintf('"%s" must be reset between two requests.', $id));
    }
  }

  public function testTheMaintenanceListenerRunsBeforeTheDomainForAClosedSiteThenBeforeTheRouting(): void
  {
    $definition = self::loadExtension()->getDefinition(MaintenanceListener::class);

    self::assertSame([
      ['event' => 'kernel.request', 'method' => 'onRequestClosed', 'priority' => 64],
      ['event' => 'kernel.request', 'method' => 'onRequest', 'priority' => 35],
      ['event' => 'kernel.response', 'method' => 'onResponse'],
    ], $definition->getTag('kernel.event_listener'));
  }

  public function testTheMaintenanceReceivesItsConfiguration(): void
  {
    $container = self::loadExtension([['maintenance' => ['enabled' => true, 'retry_after' => 60, 'except' => ['^/healthcheck$']]]]);

    self::assertTrue($container->getParameter('austral_http.maintenance.enabled'));
    self::assertSame(60, $container->getParameter('austral_http.maintenance.retry_after'));
    self::assertSame([...AustralHttpExtension::MAINTENANCE_EXCEPT, '^/healthcheck$'], $container->getParameter('austral_http.maintenance.except'), 'The paths of the profiler and of the assets first.');
    self::assertFalse(self::loadExtension()->getParameter('austral_http.maintenance.enabled'), 'Off by default.');
    self::assertArrayNotHasKey('maintenance', (array) self::loadExtension()->getParameter('austral_http'));
    self::assertArrayHasKey(MaintenanceSwitchInterface::class, $container->getAutoconfiguredInstanceof());
    self::assertArrayHasKey(MaintenanceBypassInterface::class, $container->getAutoconfiguredInstanceof());
  }

  public function testTheClosureReceivesItsConfiguration(): void
  {
    $file = sys_get_temp_dir().'/austral-closure-'.bin2hex(random_bytes(8)).'.json';
    $container = $this->compiledContainer(publicServices: true, configs: [['maintenance' => ['retry_after' => 120, 'closed_file' => $file]]]);
    $closure = $container->get('austral.http.site_closure');
    self::assertInstanceOf(SiteClosure::class, $closure);
    self::assertFalse($closure->isClosed());

    file_put_contents($file, '');
    try
    {
      self::assertTrue($closure->isClosed());
      self::assertSame(120, $closure->getRetryAfter());
    }
    finally
    {
      unlink($file);
    }
  }

  public function testTheCommandsOfTheClosure(): void
  {
    $container = $this->compiledContainer(publicServices: true);

    foreach ([CloseCommand::class => 'austral:http:close', OpenCommand::class => 'austral:http:open'] as $id => $name)
    {
      $command = $container->get($id);
      self::assertInstanceOf($id, $command);
      self::assertSame($name, $command->getName());
      self::assertSame([['command' => $name]], $container->getDefinition($id)->getTag('console.command'));
    }
  }

  public function testTheCspExtensionIsATwigExtension(): void
  {
    self::assertTrue(self::loadExtension()->getDefinition(CspExtension::class)->hasTag('twig.extension'));
  }

  /**
   * The security headers listener runs on the main response before the profiler (-100), the web debug toolbar (-128)
   * and the compression of HttpListener (-2048).
   */
  public function testTheSecurityHeadersListenerRunsBeforeTheProfilerAndTheCompression(): void
  {
    $tags = self::loadExtension()->getDefinition(SecurityHeadersListener::class)->getTag('kernel.event_listener');

    self::assertSame([['event' => 'kernel.response', 'method' => 'onResponse', 'priority' => -10]], $tags);
  }

  public function testTheReportControllerIsAControllerWithItsOwnLogChannel(): void
  {
    $definition = self::loadExtension()->getDefinition(CspReportController::class);

    self::assertSame([[]], $definition->getTag('controller.service_arguments'));
    self::assertSame([['channel' => 'austral_csp']], $definition->getTag('monolog.logger'));
  }

  /**
   * The router, the clock and the logger are optional (@? in YAML: IGNORE_ON_INVALID_REFERENCE, null given to the constructor):
   * without them, the reports add nothing and are not logged, and the closure uses the system clock.
   */
  public function testTheRouterTheClockAndTheLoggerAreOptional(): void
  {
    $container = self::loadExtension();
    $closureClock = $container->getDefinition(SiteClosure::class)->getArgument('$clock');
    $closureLogger = $container->getDefinition(MaintenanceListener::class)->getArgument('$logger');
    $router = $container->getDefinition(SecurityHeaders::class)->getArgument('$urlGenerator');
    $logger = $container->getDefinition(CspReportController::class)->getArgument('$logger');

    self::assertInstanceOf(Reference::class, $router);
    self::assertSame('router', (string) $router);
    self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $router->getInvalidBehavior());
    self::assertInstanceOf(Reference::class, $logger);
    self::assertSame('logger', (string) $logger);
    self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $logger->getInvalidBehavior());
    self::assertInstanceOf(Reference::class, $closureClock);
    self::assertSame('clock', (string) $closureClock);
    self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $closureClock->getInvalidBehavior());
    self::assertInstanceOf(Reference::class, $closureLogger);
    self::assertSame('logger', (string) $closureLogger);
    self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $closureLogger->getInvalidBehavior());
  }

  /**
   * HttpListener replaces the placeholder in the content added by the subscribers of austral.http.response, with the
   * same CspNonce (shared service, one nonce per request) as SecurityHeadersListener.
   */
  public function testTheHttpListenerReceivesTheCspNonce(): void
  {
    $container = self::loadExtension();
    $cspNonce = $container->getDefinition(HttpListener::class)->getArgument('$cspNonce');
    $securityCspNonce = $container->getDefinition(SecurityHeadersListener::class)->getArgument('$cspNonce');

    self::assertInstanceOf(Reference::class, $cspNonce);
    self::assertSame(CspNonce::class, (string) $cspNonce);
    self::assertInstanceOf(Reference::class, $securityCspNonce);
    self::assertSame(CspNonce::class, (string) $securityCspNonce);
    self::assertTrue($container->getDefinition(CspNonce::class)->isShared());
  }

  public function testTheCspNonceReceivesTheSecretOfTheKernel(): void
  {
    $cspNonce = $this->compiledContainer(publicServices: true)->get(CspNonce::class);
    $expected = new CspNonce(self::SECRET)->placeholder();

    self::assertInstanceOf(CspNonce::class, $cspNonce);
    self::assertSame($expected, $cspNonce->placeholder());
  }

  /**
   * The configuration reaches SecurityHeaders unchanged: a "%" of a value is not read as a parameter.
   */
  public function testSecurityHeadersReceivesTheConfiguration(): void
  {
    $container = $this->compiledContainer(publicServices: true, configs: [[
      'content_security_policy' => ['default' => ['enabled' => true, 'directives' => ['img-src' => ["'self'", 'https://cdn.site.test/a%20b%20c']]]],
      'security_headers' => ['admin' => ['X-Frame-Options' => 'DENY']],
    ]]);
    $securityHeaders = $container->get(SecurityHeaders::class);

    self::assertInstanceOf(SecurityHeaders::class, $securityHeaders);
    $policy = $securityHeaders->getPolicy('default');
    $headers = $securityHeaders->getSecurityHeaders('admin', false);
    self::assertTrue($policy['enabled']);
    self::assertSame(["'self'", 'https://cdn.site.test/a%20b%20c'], $policy['directives']['img-src'] ?? null);
    self::assertSame('DENY', $headers['X-Frame-Options'] ?? null);
  }

  /**
   * The services that the bundle needs from the application (event dispatcher, tools-bundle, kernel.secret,
   * kernel.default_locale) are added as minimal definitions.
   *
   * @param array<int, array<string, mixed>> $configs
   */
  private static function loadExtension(array $configs = []): ContainerBuilder
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.project_dir', sys_get_temp_dir());
    $container->setParameter('kernel.secret', self::SECRET);
    $container->setParameter('kernel.default_locale', self::DEFAULT_LOCALE);
    $container->setDefinition('event_dispatcher', new Definition(EventDispatcher::class));
    $container->setDefinition('austral.tools.debug', new Definition(Debug::class));
    $container->setDefinition('twig', new Definition(Environment::class, [new Definition(ArrayLoader::class)]));
    new AustralHttpExtension()->load($configs, $container);

    return $container;
  }

  /**
   * @param array<int, array<string, mixed>> $configs
   */
  private function compiledContainer(bool $publicServices, array $configs = []): ContainerBuilder
  {
    $container = self::loadExtension($configs);
    if ($publicServices)
    {
      foreach ($container->getDefinitions() as $id => $definition)
      {
        if (str_starts_with($id, 'Austral\\HttpBundle\\'))
        {
          $definition->setPublic(true);
        }
      }
      $container->getAlias('austral.http.request')->setPublic(true);
    }
    $container->compile();

    return $container;
  }
}
