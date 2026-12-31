# Changelog

All notable changes to this bundle are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). All Austral bundles share the same major and minor version.

## [Unreleased]

### Added

- The page of the maintenance and of a closed site is in the language of the visitor, among `austral_http.languages`: the first segment of the address, the language given by `Maintenance\MaintenanceLanguageInterface` (tag `austral_http.maintenance_language`, autoconfigured; not asked for a closed site, an error is logged at the level info), the languages of the browser, then `austral_http.default_language`; header `Content-Language`. Parameters `austral_http.languages` and `austral_http.default_language`. The static page of a closed site exists in French and in English
- Maintenance of the site: configuration `austral_http.maintenance` (`enabled`, global switch, an environment variable; `retry_after`; `except`, paths never in maintenance, added to the profiler and the assets; `template`, `banner_template`). `Maintenance` (alias `austral.http.maintenance`) with the switches (`MaintenanceSwitchInterface`, tag `austral_http.maintenance_switch`) and the bypasses (`MaintenanceBypassInterface`, tag `austral_http.maintenance_bypass`) of the bundles, autoconfigured; the global switch wins. `MaintenanceListener` (`kernel.request` priority 35, `kernel.response`): 503 with `Retry-After`, `X-Robots-Tag: noindex` and no cache, the page `@AustralHttp/maintenance.html.twig` or JSON; a visitor let through sees the site, without cache, with a banner. Translations `maintenance.*` (en/fr). The page has a card with gears, a badge, the time before the return (from `retry_after`), a link to reload and a thank-you line, light and dark, without animation with `prefers-reduced-motion`; its blocks (`title`, `theme` with CSS variables, `style`, `head`, `brand`, `illustration`, `content`, `footer`) let a project change a part of it
- The page of the maintenance and of a closed site reloads by itself when the site is back: block `script` of `@AustralHttp/maintenance.html.twig` (with the nonce of the CSP, an empty block stops it), which asks the address of the page every 5 to 10 seconds while the tab is visible and waits on an error or without answer. `MaintenanceListener` answers this request (`HEAD` with the header `X-Austral-Maintenance: check`, `MaintenanceListener::HEADER_CHECK`) before the routing: 503 without body, or 204 (`private, no-store`) when the visitor can see the site, without running the controller; `<meta http-equiv="refresh">` every 30 seconds without JavaScript and in the static page of a closed site. Translation `maintenance.auto_reload` (en/fr)
- Closure of the whole site, the admin included, while the database is restored or migrated: commands `austral:http:close [--retry-after=SECONDS]` and `austral:http:open`, `SiteClosure` (alias `austral.http.site_closure`), configuration `austral_http.maintenance.closed_file` (`%kernel.project_dir%/var/austral-closed.json` by default, an absolute path, a symbolic link is followed): the site is closed as long as this file exists. `MaintenanceListener::onRequestClosed()` (`kernel.request` priority 64, before the domain of the request) answers 503 to every main request, without exception nor bypass and without reading the database; a static page replaces the page of the maintenance when its template fails, with a warning in the logs (not an error: log-bundle writes the errors in the database). `psr/clock`, `symfony/console` and `symfony/filesystem` are required
- `tests/DependencyInjection/ContainerTest.php`: compiles the container, creates every service, and checks the public alias and the tags of the listener.
- Content Security Policy header: configuration `austral_http.content_security_policy.<context>` (`default`, `admin`, `website` or any other name) with `enabled`, `report_only`, `report` (each `bool` or `null`) and `directives` (directive name => list of values). The policy of a context is merged with the defaults of the bundle, then with the `default` context of the application, then with the context of the request: a directive set by a layer replaces the whole list of the previous layer, `false` removes it, `null` or `[]` gives a directive without value; `enabled`, `report_only` and `report` set to `null` take the value of the previous layer. The value `'nonce'` in a directive is replaced by `'nonce-<nonce of the request>'`. Defaults of the bundle: disabled, `default-src 'self'; script-src 'self' 'nonce'; style-src 'self' 'nonce'; img-src 'self' data:; frame-ancestors 'self'; base-uri 'self'; object-src 'none'`. Directive names and values are validated (no `;`, `,` nor control character in a value).
- Security headers: configuration `austral_http.security_headers.<context>` (header name => value, `null` removes a header), merged header by header in the same way, whatever the case of the name. Defaults of the bundle: `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), microphone=(), geolocation=()` and `Strict-Transport-Security: max-age=31536000` (without `includeSubDomains`, only on a secure request).
- `SecurityHeaders` service: computes the merged policy of a context (`getPolicy()`), its headers (`getContentSecurityPolicyHeaders()`) and the security headers (`getSecurityHeaders()`). The merge depends only on the configuration and is kept by context.
- `SecurityHeadersListener` (`kernel.response`, priority -10, main request only): replaces the placeholder of the nonce in the content, sets `Content-Security-Policy` (or `Content-Security-Policy-Report-Only`) of the security context of the request unless the response already has one of them, and sets each security header that the response does not already have. Priority -10: after the listeners of the application, before the profiler (-100), the web debug toolbar (-128) and the compression (-2048).
- Violation reports: `report: true` on a context adds `report-uri <url>` and `report-to csp-endpoint` to the policy and the header `Reporting-Endpoints: csp-endpoint="<url>"`, with the absolute URL of the route `austral_http_csp_report`. Without this route (not imported) or without router, nothing is added.
- `CspReportController` and the route `austral_http_csp_report` (`POST /_austral/csp-report`), in `@AustralHttpBundle/config/routes.yaml`, to import in the application. It reads `application/csp-report` (`report-uri`) and `application/reports+json` (`report-to`, `csp-violation` reports only, 20 at most per request), answers 415 for another content type, 413 for a body over 64 KiB, 400 for an invalid JSON body (without log) and 204 otherwise. Only the document, the directive, the blocked resource, the source file, the line, the column and the disposition are kept, URLs without query string nor fragment, without control characters, each value cut to 512 characters. Each report is logged on the Monolog channel `austral_csp`.
- Configuration `austral_http.content_security_policy_report.log_level`: PSR-3 level of the log of a report, `warning` by default.
- `HttpRequest::getSecurityContext()` / `setSecurityContext()` and `HttpRequest::DEFAULT_SECURITY_CONTEXT` (`default`): context of the policy and of the security headers of the main request, reset to `default` by `reset()`. admin-bundle sets `admin`, website-bundle sets `website`.
- `CspNonce::placeholder()`, `CspNonce::hasSecret()` and `CspNonce::replacePlaceholders()`.
- `psr/log` (`^3.0`) is required.

### Changed

- **BREAKING** Without `austral_http.default_language` (or with a null or empty value), the language is the default locale of Symfony (`framework.default_locale`) instead of `en`.
- **BREAKING** `austral_http.compression_gzip.<context>` applies to the security context of the request (`website`, `admin`, or a context of the application): `compression_gzip.website` had no effect. A context without key takes `default`.
- **BREAKING** Every PHP file is in strict mode (`declare(strict_types=1)`): a scalar of the wrong type given to a method of the bundle (an `int` for a `string`, a numeric string for an `int`…) throws a `TypeError` instead of being converted
- Sources moved to `src/` (PSR-4 `Austral\HttpBundle\` → `src/`).
- **BREAKING** `HttpHandler` receives its services through the constructor: `EventDispatcherInterface`, `TranslatorInterface`, `RouterInterface`, `RequestStack`, the kernel environment (`string $environment`, read by `isDevEnv()`) and `?Debug`. It no longer receives the service container. The request and the session are read from the `RequestStack` when they are used (`getRequest()`, `getSession()`): a handler no longer keeps the request of a previous call.
- **BREAKING** `HttpHandlerInterface` extends `ResetInterface`: `reset()` forgets the template parameters, the handler method and the redirection. The service of a handler is tagged `kernel.reset`.
- **BREAKING** `HttpController` no longer uses `ContainerAwareTrait` (removed in Symfony 7) nor the service container: the constructor receives the router and Twig.
- **BREAKING** `HttpEventSubscriber` receives `ConfigurationInterface` and `Debug` through its constructor. It no longer receives the service container nor `DomainsManagement`, and no longer initialises the domains when it is built.
- **BREAKING** Services are defined explicitly (no autowiring, no autoconfiguration). Service ids named after a class (`Austral\HttpBundle\…`) are private: use the public `austral.http.config` alias to get the configuration from the container. `austral.http.request` is a private alias, to reference in a service definition (`'@austral.http.request'`). Autowiring a class of the bundle in an application still works.
- **BREAKING** The XML namespace of the bundle configuration is `https://austral.dev/schema/dic/austral_http` (it was `https://austral.app/schema/dic/austral_http`).
- **BREAKING** `HttpHandler::setRedirectStatus()` takes an `int` (it took a `string`); `getRedirectStatus()` returns an `int`.
- http-bundle no longer depends on security-bundle, form-bundle or admin-bundle.
- **BREAKING** `compression_gzip.other` is replaced by `compression_gzip.default`, which applies to every request. The `admin` and `website` keys are read by admin-bundle and website-bundle.
- The dependencies used by the code are declared in `composer.json` (contracts, tools, entity, Symfony components and contracts, Twig, `ext-zlib`).
- `HttpListener` dispatches the Austral HTTP events for the main request only: a sub-request no longer replaces the HTTP event, the request nor the language of the main request.
- **BREAKING** `austral_csp_nonce()` returns the placeholder of the nonce (`CspNonce::placeholder()`: `austral-csp-` followed by 24 characters of an HMAC-SHA-256 of `kernel.secret`), not the nonce itself. The placeholder is replaced by the nonce of the request in the content of the main response (except a `StreamedResponse` or a `BinaryFileResponse`), so a rendering kept in a cache (RenderCache of cache-bundle) gets the nonce of each response. `placeholder()` throws a `\LogicException` when `kernel.secret` is empty.
- **BREAKING** `CspNonce` receives the secret of the application through its constructor (`string $secret`, `%kernel.secret%`).
- `HttpListener` receives an optional fifth argument `?CspNonce $cspNonce = null`: it replaces the placeholder of the nonce again after `austral.http.response`, in the content added by its subscribers, before the compression.
- The security headers (`X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, and `Strict-Transport-Security` on HTTPS) are now sent by default on every main response that does not already have them. The Content Security Policy stays disabled by default.
- The keys `content_security_policy`, `security_headers` and `content_security_policy_report` are not in the `austral_http` parameter: they are given to the services through the parameters `austral_http.content_security_policy`, `austral_http.security_headers` and `austral_http.content_security_policy_report.log_level`.
- Structure recommended by Symfony: `config/` at the root of the package (`AustralHttpBundle::getPath()`).

### Fixed

- Compression: the response has `Vary: Accept-Encoding` (a shared cache could give a compressed page to a client that does not accept it), a response that already has a `Content-Encoding` is not compressed again, and its `Content-Length` is corrected.
- `compression_gzip` is read from the configuration. The compression was always enabled.
- `HttpListener` and `HttpRequest` kept the state of the previous request in a long-running process (FrankenPHP, RoadRunner, Messenger worker): the HTTP event of an admin request could be dispatched for the next website request, with its language and its compression. They are reset at the start of each main request and by `kernel.reset`.
- The `_austral_http_event` attribute must be a class implementing `HttpEventInterface`; another class is ignored.
- `HttpListener`: a JSON body that is not an object (string, number, boolean, `null`, list) sent with `Content-Type: application/json` threw a `TypeError` before the firewall, on every route (HTTP 500 logged as critical, without authentication). Only a JSON object is copied in the request parameters (a numeric key becomes a string key); any other JSON value, or an invalid JSON body, leaves the request unchanged.

### Removed

- **BREAKING** The key `austral_http.protocol`, without effect.
- `config/squelette/austral_http.yaml`: the [Austral recipe](https://github.com/austral-project/recipes) creates the configuration.
- **BREAKING** The domain management moved to the new **austral/domain-bundle**, without alias in http-bundle:
  - the `Domain` entity, `DomainInterface`, `FilterByDomainTrait` and the `App\Entity\Austral\HttpBundle\Domain` skeleton;
  - the `DomainFilter` annotation (now the `Austral\DomainBundle\Attribute\DomainFilter` attribute) and `DomainFilterMapping`;
  - `DomainsManagement`, `DomainEntityManager` and `DomainRepository`;
  - the `austral:domain:migrate` command (`DomainAttachementMigrateCommand`);
  - the `resolve_target_entities` compiler pass of `DomainInterface`;
  - the domain administration screen (`Admin\DomainAdmin`).
- **BREAKING** Methods removed from `HttpHandler` and `HttpHandlerInterface`: `setContainer()`, `setRequest()` and `setRequestStack()` (the request is read from the `RequestStack` given to the constructor, `getRequest()` is kept), `setDispatcher()`, `getEntityManager()`, `getFormFactory()` / `setFormFactory()`, `getUser()`, `isGranted()`, `getUserTabId()` / `setUserTabId()`.
- **BREAKING** Methods removed from `HttpController`: `setTwig()`, `setTokenStorage()`, `getUser()`, `forward()`, `getRequest()`, `getSession()`, `getTranslate()`, `createNotFoundException()`, `createAccessDeniedException()`.
- **BREAKING** `HttpEventSubscriber::setTwig()`.
- **BREAKING** `HttpRequest::setTokenStorage()`, which set the request: use `setRequest()`.
- **BREAKING** `HttpController::setContainer()`, `has()` and `get()`, and `HttpControllerInterface::setContainer()`: a controller receives the services that it uses through its constructor.
- **BREAKING** The `austral.http.listener` alias: the listener is called by the event dispatcher, not fetched from the container. Its service id is `Austral\HttpBundle\Listener\HttpListener`.

## [3.1.2] - 2022-12-16

- Fix deprecated functions for security compatibility from symfony 5.4
- Remove deprecated in compiler doctrine
- Fix Error handler if token is null
- Fix not change domainId if object has one
- Fix init filterDomainId by master default
- Add logo for domain entity
- Add choice to redirect domain with uri

## [3.1.1] - 2022-10-05

- Add a master domain if the domain is virtual
- Add check is redirect domain

## [3.1.0] - 2022-09-17

- Updated bundles version to 3.1 for use the new Entities Interfaces
- Added Domain entity
- Updated HttpListener
- Adding HttpRequest service
- Adding DomainManagement service

## [3.0.0] - 2021-02-10

- Created new repository and new branch in to Github
- Changed the project License to the MIT
- Writing and publish documentation
- Add to Packagist Service for installation with composer

## 2.x and 1.x

These versions were not open source and have no public documentation.

[Unreleased]: https://github.com/austral-project/http-bundle/compare/v3.1.4...4.x
[3.1.2]: https://github.com/austral-project/http-bundle/compare/v3.1.1...v3.1.2
[3.1.1]: https://github.com/austral-project/http-bundle/compare/v3.1.0...v3.1.1
[3.1.0]: https://github.com/austral-project/http-bundle/compare/v3.0.0...v3.1.0
[3.0.0]: https://github.com/austral-project/http-bundle/releases/tag/v3.0.0
