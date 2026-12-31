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

namespace Austral\HttpBundle\DependencyInjection;

use Austral\HttpBundle\Maintenance\MaintenanceBypassInterface;
use Austral\HttpBundle\Maintenance\MaintenanceLanguageInterface;
use Austral\HttpBundle\Maintenance\MaintenanceSwitchInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Filesystem\Path;

/**
 * Austral Http Extension.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class AustralHttpExtension extends Extension
{
  /**
   * Paths never in maintenance: the profiler, the error pages of the debug and the assets.
   */
  public const array MAINTENANCE_EXCEPT = ['^/_(profiler|wdt|error)(/|$)', '^/(build|bundles|assets)/'];

  /**
   * {@inheritdoc}
   *
   * @throws \Exception
   * @throws InvalidConfigurationException When the file of the closure is not an absolute path
   */
  public function load(array $configs, ContainerBuilder $container): void
  {
    $configuration = new Configuration();
    $config = $this->processConfiguration($configuration, $configs);

    $defaultConfig = $configuration->getConfigDefault();
    $config = array_replace_recursive($defaultConfig, $config);
    // null and an empty value are not a language
    $config['default_language'] = $config['default_language'] ?: $defaultConfig['default_language'];

    // Read by SecurityHeaders and CspReportController only, through their own parameters, and left out of
    // austral_http. A "%" of a value (an encoded URL in a directive…) is escaped: the configuration is already
    // resolved and must not be resolved a second time.
    $parameterBag = $container->getParameterBag();
    $container->setParameter('austral_http.content_security_policy', $parameterBag->escapeValue($config['content_security_policy'] ?? []));
    $container->setParameter('austral_http.security_headers', $parameterBag->escapeValue($config['security_headers'] ?? []));
    $container->setParameter('austral_http.content_security_policy_report.log_level', $config['content_security_policy_report']['log_level'] ?? LogLevel::WARNING);
    unset($config['content_security_policy'], $config['security_headers'], $config['content_security_policy_report']);
    // The paths of the profiler and of the assets are never in maintenance
    $maintenance = $config['maintenance'];
    $container->setParameter('austral_http.maintenance.enabled', $maintenance['enabled']);
    $container->setParameter('austral_http.maintenance.retry_after', $maintenance['retry_after']);
    $container->setParameter('austral_http.maintenance.except', array_values(array_unique([...self::MAINTENANCE_EXCEPT, ...$maintenance['except']])));
    $container->setParameter('austral_http.maintenance.template', $maintenance['template']);
    $container->setParameter('austral_http.maintenance.banner_template', $maintenance['banner_template']);
    // The value of a parameter or of an environment variable is not known yet: SiteClosure checks it when it is used
    $closedFile = (string) $maintenance['closed_file'];
    $container->resolveEnvPlaceholders($closedFile, null, $envs);
    if (!$envs && !str_contains($closedFile, '%') && !Path::isAbsolute($closedFile))
    {
      throw new InvalidConfigurationException(\sprintf('austral_http.maintenance.closed_file must be an absolute path, got "%s".', $closedFile));
    }
    $container->setParameter('austral_http.maintenance.closed_file', $closedFile);
    unset($config['maintenance']);
    $container->registerForAutoconfiguration(MaintenanceSwitchInterface::class)->addTag(MaintenanceSwitchInterface::TAG);
    $container->registerForAutoconfiguration(MaintenanceBypassInterface::class)->addTag(MaintenanceBypassInterface::TAG);
    $container->registerForAutoconfiguration(MaintenanceLanguageInterface::class)->addTag(MaintenanceLanguageInterface::TAG);
    // The language of the page of the maintenance
    $container->setParameter('austral_http.languages', array_values($config['languages']));
    $container->setParameter('austral_http.default_language', $config['default_language']);

    $container->setParameter('austral_http', $config);

    $loader = new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 2).'/config'));
    $loader->load('parameters.yaml');
    $loader->load('services.yaml');
  }

  /**
   * @return string
   */
  public function getNamespace(): string
  {
    return 'https://austral.dev/schema/dic/austral_http';
  }
}
