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

use Psr\Log\LogLevel;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Austral Admin Configuration.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class Configuration implements ConfigurationInterface
{
  /**
   * {@inheritdoc}
   */
  public function getConfigTreeBuilder(): TreeBuilder
  {
    $treeBuilder = new TreeBuilder('austral_http');
    $rootNode = $treeBuilder->getRootNode();
    $children = $rootNode->children();

    $children->scalarNode('default_language')
      ->info('Language without _locale; the default locale of Symfony (framework.default_locale) when it is not set.')
    ->end();
    $children->arrayNode('languages')->scalarPrototype()->end();

    $envChildren = $children->arrayNode('env')->children();
    $envChildren->scalarNode('current')->end();
    $envChildren->arrayNode('list')->scalarPrototype()->end();
    $children->arrayNode('compression_gzip')
      ->info('Compression of the responses by security context (default, admin, website…): default applies to a context that is not set.')
      ->normalizeKeys(false)
      ->scalarPrototype()->end()
    ->end();

    $this->addSecurityNodes($children);
    $this->addMaintenanceNodes($children);

    return $treeBuilder;
  }

  /**
   * addMaintenanceNodes
   * The maintenance of the site (Maintenance, MaintenanceListener) and its closure (SiteClosure).
   *
   *   austral_http:
   *     maintenance:
   *       enabled: '%env(bool:default::AUSTRAL_MAINTENANCE)%'
   *       retry_after: 3600
   *       except: [ '^/healthcheck$' ]
   *       closed_file: '%kernel.project_dir%/var/austral-closed.json'
   *
   * @param NodeBuilder $children Children of the root node
   *
   * @return void
   */
  private function addMaintenanceNodes(NodeBuilder $children): void
  {
    $maintenance = $children->arrayNode('maintenance')
      ->addDefaultsIfNotSet()
      ->children();
    $maintenance->booleanNode('enabled')
      ->info('Global switch: every site in maintenance (an environment variable for a deployment); it wins over the switches of the bundles (a domain...).')
      ->defaultFalse()
    ->end();
    $maintenance->integerNode('retry_after')
      ->info('Seconds of the header Retry-After of the answer of the maintenance; 0 for no header.')
      ->min(0)
      ->defaultValue(3600)
    ->end();
    $maintenance->arrayNode('except')
      ->info('Regular expressions of the paths that are never in maintenance, added to those of the bundles (the admin...).')
      ->scalarPrototype()
        ->validate()
          ->ifTrue(static fn (mixed $pattern): bool => !\is_string($pattern) || '' === $pattern)
          ->thenInvalid('Expected a regular expression of a path, got %s.')
        ->end()
      ->end()
    ->end();
    $maintenance->scalarNode('template')
      ->info('Twig template of the page of the maintenance.')
      ->defaultValue('@AustralHttp/maintenance.html.twig')
    ->end();
    $maintenance->scalarNode('banner_template')
      ->info('Twig template of the banner of the pages seen during the maintenance by a visitor let through.')
      ->defaultValue('@AustralHttp/maintenance_banner.html.twig')
    ->end();
    $maintenance->scalarNode('closed_file')
      ->info('Absolute path of the file that closes the whole site, the admin included, as long as it exists (austral:http:close, austral:http:open). When several containers serve the site, its directory must be on a volume that they share.')
      ->cannotBeEmpty()
      ->defaultValue('%kernel.project_dir%/var/austral-closed.json')
    ->end();
  }

  /**
   * addSecurityNodes
   * Content Security Policy, security headers and violation reports. The keys of a context, of the directives and of
   * the headers are kept as written (no "-" to "_" normalisation). The defaults of the bundle are not in the tree: they
   * are merged by SecurityHeaders, directive by directive and header by header, with the default context and then
   * with the context of the request.
   *
   *   austral_http:
   *     content_security_policy:
   *       default:
   *         enabled: true
   *         report_only: false
   *         report: true
   *         directives:
   *           script-src: ["'self'", "'nonce'"]
   *       admin:
   *         directives:
   *           img-src: ["'self'", "data:", "blob:"]
   *     security_headers:
   *       default:
   *         X-Frame-Options: SAMEORIGIN
   *         Permissions-Policy: ~
   *     content_security_policy_report:
   *       log_level: warning
   *
   * @param NodeBuilder $children Children of the root node
   *
   * @return void
   */
  private function addSecurityNodes(NodeBuilder $children): void
  {
    $contextChildren = $children->arrayNode('content_security_policy')
      ->info('Content Security Policy by context (default, admin, website…): a context other than default takes from default every value that it does not set.')
      ->normalizeKeys(false)
      ->useAttributeAsKey('name')
      ->arrayPrototype()
      ->children();
    foreach (['enabled', 'report_only', 'report'] as $name)
    {
      $contextChildren->scalarNode($name)
        ->defaultNull()
        ->validate()
          ->ifTrue(static fn (mixed $value): bool => null !== $value && !\is_bool($value))
          ->thenInvalid('Expected a boolean or null, got %s.')
        ->end()
      ->end();
    }
    $contextChildren->arrayNode('directives')
      ->info('Directive name => list of values ("\'nonce\'" is replaced by the nonce of the request, null or [] for a directive without value); false removes a directive of the default context.')
      ->normalizeKeys(false)
      ->useAttributeAsKey('name')
      ->validate()
        ->ifTrue(static fn (mixed $directives): bool => \is_array($directives) && !self::areNames($directives))
        ->thenInvalid('A directive name starts with a letter and contains only letters, digits and "-": %s.')
      ->end()
      ->variablePrototype()
        ->beforeNormalization()
          ->ifString()
          ->then(static fn (string $value): array => [$value])
        ->end()
        ->beforeNormalization()
          ->ifNull()
          ->then(static fn (): array => [])
        ->end()
        ->validate()
          ->ifTrue(static fn (mixed $value): bool => !self::isDirectiveValue($value))
          ->thenInvalid('Expected false or a list of values without ";", "," nor control character, got %s.')
        ->end()
      ->end()
    ->end();

    $children->arrayNode('security_headers')
      ->info('Security headers by context: header name => value, null removes a header of the default context.')
      ->normalizeKeys(false)
      ->useAttributeAsKey('name')
      ->arrayPrototype()
        ->normalizeKeys(false)
        ->useAttributeAsKey('name')
        ->validate()
          ->ifTrue(static fn (mixed $headers): bool => \is_array($headers) && !self::areNames($headers))
          ->thenInvalid('A header name starts with a letter and contains only letters, digits and "-": %s.')
        ->end()
        ->scalarPrototype()
          ->validate()
            ->ifTrue(static fn (mixed $value): bool => null !== $value && (!\is_string($value) || 1 === preg_match('/[\x00-\x1F\x7F]/', $value)))
            ->thenInvalid('Expected a string without control character or null, got %s.')
          ->end()
        ->end()
      ->end()
    ->end();

    $children->arrayNode('content_security_policy_report')
      ->addDefaultsIfNotSet()
      ->children()
        ->enumNode('log_level')
          ->info('PSR-3 level of the log of a violation report (channel austral_csp).')
          ->values([
            LogLevel::EMERGENCY,
            LogLevel::ALERT,
            LogLevel::CRITICAL,
            LogLevel::ERROR,
            LogLevel::WARNING,
            LogLevel::NOTICE,
            LogLevel::INFO,
            LogLevel::DEBUG,
          ])
          ->defaultValue(LogLevel::WARNING)
        ->end()
      ->end()
    ->end();
  }

  /**
   * isDirectiveValue
   * A directive is false (removed) or a list of non-empty strings without ";", "," nor control character (they would
   * end the directive or the policy, or break the header).
   *
   * @param mixed $value
   *
   * @return bool
   */
  private static function isDirectiveValue(mixed $value): bool
  {
    if (false === $value)
    {
      return true;
    }
    if (!\is_array($value) || !array_is_list($value))
    {
      return false;
    }
    foreach ($value as $item)
    {
      if (!\is_string($item) || '' === trim($item) || 1 === preg_match('/[;,\x00-\x1F\x7F]/', $item))
      {
        return false;
      }
    }

    return true;
  }

  /**
   * areNames
   * Every key is a name of directive or header: a letter, then letters, digits and "-" (never an integer key).
   *
   * @param array<array-key, mixed> $values
   *
   * @return bool
   */
  private static function areNames(array $values): bool
  {
    foreach (array_keys($values) as $name)
    {
      if (!\is_string($name) || 1 !== preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $name))
      {
        return false;
      }
    }

    return true;
  }

  /**
   * @return array<string, mixed>
   */
  public function getConfigDefault(): array
  {
    return [
      'default_language' => '%kernel.default_locale%',
      'languages' => [],
      'env' => [
        'current' => 'prod',
        'list' => [
          'prod',
        ],
      ],
      'compression_gzip' => [
        'default' => true,
      ],
    ];
  }
}
