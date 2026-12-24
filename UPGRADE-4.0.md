# Upgrade from 3.1 to 4.0

## Requirements

- PHP 8.4 minimum
- Symfony 7.4
- Doctrine ORM 3

## Update the dependencies

```diff
- "austral/http-bundle": "^3.1"
+ "austral/http-bundle": "^4.0"
```

All `austral/*` packages must be upgraded to `^4.0` at the same time.

## Breaking changes

### Services: explicit definitions, private class ids

The services of the bundle are no longer autowired nor autoconfigured: each one is defined with its arguments and tags. As a result, the service ids named after a class are **private**.

| Service | Id | Alias |
|---------|----|-------|
| Configuration | `Austral\HttpBundle\Configuration\HttpConfiguration` | `austral.http.config` (public) |
| Current request helper | `Austral\HttpBundle\Services\HttpRequest` | `austral.http.request` (private) |
| Kernel listener | `Austral\HttpBundle\Listener\HttpListener` | none: `austral.http.listener` is removed |

Before:

```php
$httpRequest = $container->get('austral.http.request');
```

After: inject the service instead.

```yaml
App\Service\MyService:
  arguments:
    $httpRequest: '@austral.http.request'
```

Only `austral.http.config` can still be fetched from the container. Injecting a service is not affected: autowiring `Austral\HttpBundle\Services\HttpRequest` in a constructor of your application keeps working, and so does a reference to an alias in YAML.

> **Warning:** a service of your application that decorates the listener by its 3.1 id (`decorates: austral.http.listener`) makes the container compilation fail. Decorate `Austral\HttpBundle\Listener\HttpListener` instead.

The XML namespace of the bundle configuration changes. In an XML configuration file:

```diff
- xmlns:austral-http="https://austral.app/schema/dic/austral_http"
+ xmlns:austral-http="https://austral.dev/schema/dic/austral_http"
```

### `compression_gzip`: `other` replaced by `default`

`compression_gzip.default` applies to every request. admin-bundle and website-bundle override it for their own requests with the `admin` and `website` keys, and fall back to `default` when their key is not set. The `other` key is no longer used.

```diff
 # config/packages/austral_http.yaml
 austral_http:
     compression_gzip:
         admin: true
         website: true
-        other: true
+        default: true
```

### Configuration `protocol` and `default_language`

Remove `protocol` from `config/packages/austral_http.yaml`: it had no effect, and Symfony now refuses it ("Unrecognized
option").

Without `default_language`, the language of the pages without `_locale` is `framework.default_locale` instead of `en`. Set
`default_language: en` to keep the English.

### Environment of the site

`env.current` is `prod` by default: with it, the `robots.txt` of seo-bundle lets the search engines index the site. Give
another value to every site that is not the production, for example with an environment variable:

```yaml
austral_http:
    env:
        current: '%env(AUSTRAL_HTTP_ENV)%'
```

### Domain management moved to `austral/domain-bundle`

http-bundle no longer handles domains. Everything related to domains is in the new **austral/domain-bundle**, and http-bundle does not depend on it. A project that uses domains must install it:

```bash
composer require austral/domain-bundle:^4.0
```

and register `Austral\DomainBundle\AustralDomainBundle` in `config/bundles.php`.

| 3.1 (`Austral\HttpBundle\…`) | 4.0 (`Austral\DomainBundle\…`) |
|-----|-----|
| `Entity\Domain` | `Entity\Domain` |
| `Entity\Interfaces\DomainInterface` | `Entity\Interfaces\DomainInterface` |
| `Entity\Traits\FilterByDomainTrait` | `Entity\Traits\FilterByDomainTrait` |
| `Annotation\DomainFilter` (annotation) | `Attribute\DomainFilter` (PHP attribute) |
| `Mapping\DomainFilterMapping` | `Mapping\DomainFilterMapping` |
| `Services\DomainsManagement` | `Services\DomainsManagement` |
| `EntityManager\DomainEntityManager` | `EntityManager\DomainEntityManager` |
| `Repository\DomainRepository` | `Repository\DomainRepository` |
| `Command\DomainAttachementMigrateCommand` | `Command\DomainAttachementMigrateCommand` |
| `Admin\DomainAdmin` | `Bridge\Admin\Admin\DomainAdmin` (loaded only when admin-bundle is installed) |

The `austral:domain:migrate` command keeps its name.

#### Domain entity of the application

The entity generated in the application changes namespace. The table keeps its name (`austral_http_domain`): **no data migration is needed**.

```diff
- namespace App\Entity\Austral\HttpBundle;
+ namespace App\Entity\Austral\DomainBundle;

- use Austral\HttpBundle\Entity\Domain as BaseDomain;
+ use Austral\DomainBundle\Entity\Domain as BaseDomain;
```

Move `src/Entity/Austral/HttpBundle/Domain.php` to `src/Entity/Austral/DomainBundle/Domain.php`, and replace the `@ORM` annotations with attributes (see the skeleton of domain-bundle).

#### Updating a project

```bash
grep -rl 'Austral\\HttpBundle\\' src/ config/ | xargs perl -pi -e 's/Austral\\HttpBundle\\Annotation\\DomainFilter/Austral\\DomainBundle\\Attribute\\DomainFilter/g; s/Austral\\HttpBundle\\(Entity\\Domain|Entity\\Interfaces\\DomainInterface|Entity\\Traits\\FilterByDomainTrait|Mapping\\DomainFilterMapping|Services\\DomainsManagement|EntityManager\\DomainEntityManager|Repository\\DomainRepository|Command\\DomainAttachementMigrateCommand)/Austral\\DomainBundle\\$1/g; s/Austral\\HttpBundle\\Admin\\DomainAdmin/Austral\\DomainBundle\\Bridge\\Admin\\Admin\\DomainAdmin/g; s/App\\Entity\\Austral\\HttpBundle\\Domain/App\\Entity\\Austral\\DomainBundle\\Domain/g'
```

The `@DomainFilter(...)` annotations themselves must be rewritten as `#[DomainFilter(...)]` attributes.

### Base classes: `HttpHandler`, `HttpController` and `HttpEventSubscriber`

These abstract classes are extended by the handlers, controllers and subscribers of the upper bundles (admin, website) and of the applications. Their constructors and their methods change.

#### Constructors

| Class | 3.1 | 4.0 |
|-------|-----|-----|
| `HttpHandler` | `RequestStack, EventDispatcherInterface, TokenStorageInterface, ?Debug` | `EventDispatcherInterface, TranslatorInterface, RouterInterface, RequestStack, string $environment, ?Debug` |
| `HttpController` | `?Environment $twig = null`, plus `ContainerAwareTrait` | `RouterInterface, Environment` |
| `HttpEventSubscriber` | `ContainerInterface, ConfigurationInterface, DomainsManagement, Debug` | `ConfigurationInterface, Debug` |

None of these classes receives the service container any more. The subclass is a service of its bundle or of the application, and its definition passes these arguments explicitly, for example for a handler:

```yaml
App\Handler\MyHandler:
  arguments:
    $dispatcher:   '@event_dispatcher'
    $translator:   '@translator'
    $router:       '@router'
    $requestStack: '@request_stack'
    $environment:  '%kernel.environment%'
    $debug:        '@austral.tools.debug'
  tags:
    - { name: kernel.reset, method: reset }
```

A subclass that declares its own constructor must call `parent::__construct()` with the new arguments.

#### A handler keeps no request

A handler is a shared service. It no longer stores the request nor the session: `getRequest()` and `getSession()` read them from the `RequestStack` each time they are called. Replace the 3.1 properties:

```diff
- $this->request->query->get('page');
+ $this->getRequest()?->query->get('page');
- $this->session->set('key', $value);
+ $this->getSession()?->set('key', $value);
```

`HttpHandlerInterface` extends `Symfony\Contracts\Service\ResetInterface`. `HttpHandler::reset()` forgets the template parameters, the handler method and the redirection; a subclass that keeps its own state of a request overrides it and calls `parent::reset()`:

```php
public function reset(): void
{
  parent::reset();
  $this->module = null;
}
```

Tag the service of the handler with `kernel.reset` (see the definition above): Symfony then resets it between two requests of a long-running process (FrankenPHP, RoadRunner, Messenger worker).

#### Main request only

`HttpListener` dispatches the `austral.http.*` events for the main request only. A sub-request (`render(controller())`, error page) no longer replaces the HTTP event, the request nor the language of the main request, even when its route has an `_austral_http_event` attribute. The class given in `_austral_http_event` must implement `HttpEventInterface`.

`HttpEventSubscriber` no longer initialises the domains. A subscriber that needs them injects `Austral\DomainBundle\Services\DomainsManagement` itself (see "Domain management moved to `austral/domain-bundle`").

#### Removed methods

| Class | Removed | Replacement |
|-------|---------|-------------|
| `HttpHandler`, `HttpHandlerInterface` | `setRequest()` (and the 4.0 development `setRequestStack()`) | `RequestStack` given to the constructor, read by `getRequest()` |
| | `$request`, `$session` properties | `getRequest()`, `getSession()` |
| | `setContainer()`, `setDispatcher()` | constructor |
| | `getDomainsManagement()`, `setDomainsManagement()` | inject `DomainsManagement` (domain-bundle) |
| | `getUser()`, `isGranted()` | inject `TokenStorageInterface` / `AuthorizationCheckerInterface` (Symfony Security) |
| | `getUserTabId()`, `setUserTabId()`, `getFormFactory()`, `setFormFactory()`, `getEntityManager()` | none in http-bundle: the handler that needs them declares them |
| `HttpController`, `HttpControllerInterface` | `setContainer()` | none: inject the services through the constructor |
| `HttpController` | `has()`, `get()` (read the service container) | inject the services through the constructor |
| | `setTwig()`, `setTokenStorage()` | constructor |
| | `getUser()`, `getRequest()`, `getSession()`, `getTranslate()`, `forward()`, `createNotFoundException()`, `createAccessDeniedException()` | none in http-bundle: inject the Symfony service you need |
| `HttpEventSubscriber` | `setTwig()` | none |
| `HttpRequest` | `setTokenStorage()` (set the request) | `setRequest()` |

#### Changed signatures

```diff
- public function setRedirectStatus(string $redirectStatus): HttpHandler
+ public function setRedirectStatus(int $redirectStatus): self
- public function getRedirectStatus(): ?int
+ public function getRedirectStatus(): int
```

### Content Security Policy and security headers

#### `austral_csp_nonce()` returns a placeholder

`austral_csp_nonce()` no longer writes the nonce of the request: it writes a placeholder, `austral-csp-` followed by 24 characters derived from `kernel.secret` (`CspNonce::placeholder()`). `SecurityHeadersListener` replaces it by the nonce of the request in the content of the main response, before the compression. A rendering kept in a cache (RenderCache of cache-bundle) keeps the placeholder, and each response gets its own nonce. The templates do not change:

```twig
<style nonce="{{ austral_csp_nonce() }}">…</style>
<script nonce="{{ austral_csp_nonce() }}">…</script>
```

Code that compares the rendered value with the nonce changes:

```diff
- $this->assertSame($cspNonce->get(), $twig->render('…'));
+ $this->assertSame($cspNonce->placeholder(), $twig->render('…'));
```

`CspNonce::get()` still returns the nonce of the request (to write in a header or in a response that is not a main response, see the warnings below).

#### `CspNonce` receives the secret

```diff
- $cspNonce = new CspNonce();
+ $cspNonce = new CspNonce($secret); // the service of the bundle receives %kernel.secret%
```

In a test, pass any non-empty string: `new CspNonce('secret')`. A container built by hand (a test kernel) needs the `kernel.secret` parameter.

`HttpListener` receives a fifth optional argument, `?CspNonce $cspNonce = null`. A service of the application that extends or decorates it passes it to keep the replacement of the placeholder in the content added by the subscribers of `austral.http.response`.

#### New security headers on every response

From this version, every main response gets these headers when it does not already have them:

| Header | Default value |
|--------|---------------|
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=()` |
| `Strict-Transport-Security` | `max-age=31536000` (secure requests only, without `includeSubDomains`) |

A header already set by the application (controller, listener of priority above -10, web server) is never replaced. Set a header to `null` to remove it, or give another value (see the configuration below). The Content Security Policy itself is **disabled by default**: an update blocks nothing until `enabled: true` is set.

#### Configuration

Every key is optional. A context other than `default` takes from `default` every directive, header or flag that it does not set; a directive given in a context replaces the whole list of `default`.

```yaml
# config/packages/austral_http.yaml
austral_http:
    content_security_policy:
        default:
            enabled: true          # default: false
            report_only: true      # Content-Security-Policy-Report-Only instead of Content-Security-Policy
            report: true           # report-uri / report-to / Reporting-Endpoints (needs the route below)
            directives:            # merged with the defaults of the bundle
                default-src: ["'self'"]
                script-src: ["'self'", "'nonce'"]    # 'nonce' becomes 'nonce-<nonce of the request>'
                style-src: ["'self'", "'nonce'"]
                img-src: ["'self'", "data:"]
                frame-ancestors: ["'self'"]
                base-uri: ["'self'"]
                object-src: ["'none'"]
                upgrade-insecure-requests: ~           # directive without value
        admin:                     # set by admin-bundle for the administration
            directives:
                img-src: ["'self'", "data:", "blob:"]
        website:                   # set by website-bundle for the website
            report_only: false
            directives:
                frame-ancestors: false                 # removes the directive of default
    security_headers:
        default:
            X-Frame-Options: SAMEORIGIN
            Permissions-Policy: ~                    # removes a default header
        website:
            Strict-Transport-Security: 'max-age=31536000; includeSubDomains'
    content_security_policy_report:
        log_level: warning         # PSR-3 level, default: warning
```

The context of a request is `default` unless a bundle sets another one with `HttpRequest::setSecurityContext()` after `HttpListener::onRequestInitialise` (admin-bundle sets `admin`, website-bundle sets `website`).

#### Route of the violation reports

To receive the reports (`report: true`), import the route of the bundle:

```yaml
# config/routes/austral_http.yaml
austral_http:
    resource: '@AustralHttpBundle/config/routes.yaml'
```

It adds `austral_http_csp_report` (`POST /_austral/csp-report`). Without it, `report: true` adds nothing to the policy and nothing fails. Each report is logged on the Monolog channel `austral_csp` at `content_security_policy_report.log_level` (`warning` by default). log-bundle records only from `austral_log.level`, `error` by default: at `warning`, the reports are not recorded by log-bundle.

#### Warnings

- **`APP_SECRET` is required** by `austral_csp_nonce()`: with an empty `kernel.secret`, `placeholder()` throws a `\LogicException` (the pages that do not call it are not affected). The placeholder is derived from the secret: a secret committed in the repository makes the placeholder public, and a content written by a user could then get the nonce of the response. Changing the secret changes the placeholder: clear the cache of the renderings (RenderCache) after it.
- **Use `austral_csp_nonce()` in a buffered main response only.** The placeholder is not replaced in a `StreamedResponse`, a `BinaryFileResponse`, an e-mail, a PDF or a console command: it would be sent as is. Use `CspNonce::get()` there if a nonce is needed.
- **ESI fragments** are separate main requests: they get another nonce than the page that includes them, and their inline `<style>` / `<script>` are blocked by the policy of the page.
- **HTTP cache**: a page kept in a public HTTP cache (reverse proxy, CDN) is served with the same nonce to every visitor until it expires.
- **Firewall**: the route `/_austral/csp-report` is posted by the browser without session nor CSRF token. A firewall or an `access_control` rule on `/_austral` must let it through anonymously.
- **Alerts**: the route is anonymous, so anyone can post reports. Leave the Monolog channel `austral_csp` out of the handlers that send alerts (mail, Slack…), e.g. `channels: ['!austral_csp']`.
- **HSTS behind a proxy**: `Strict-Transport-Security` is sent only when the request is secure. Behind a proxy or a load balancer that ends TLS, configure `framework.trusted_proxies` (and `trusted_headers`), otherwise Symfony sees an HTTP request and the header is not sent.
- **Personal data**: the query string and the fragment are removed from the URLs of the reports, but the path is kept and may hold personal data (an e-mail, a name, an id in the URL). The logs of the channel `austral_csp` follow the retention rules of the application (GDPR).
