# Austral Http

[![Version](https://img.shields.io/packagist/v/austral/http-bundle?label=version)](https://packagist.org/packages/austral/http-bundle)
[![CI](https://github.com/austral-project/http-bundle/actions/workflows/ci.yml/badge.svg?branch=4.x)](https://github.com/austral-project/http-bundle/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/austral/http-bundle/php?version=4.x-dev)](https://packagist.org/packages/austral/http-bundle)
[![Symfony](https://img.shields.io/badge/symfony-7.4-black)](https://symfony.com/releases/7.4)
[![License](https://img.shields.io/github/license/austral-project/http-bundle)](LICENSE)

Base of the HTTP layer of Austral: kernel listener, `HttpEvent` dispatched on each step of a request (initialise, request, controller, response, exception, finish), base classes for controllers, handlers and subscribers, current language and environment, gzip / deflate compression of the responses, Content Security Policy with a nonce, security headers and violation reports.

> This bundle is part of [Austral](https://github.com/austral-project), a modular back office and CMS for Symfony.

## Requirements

- PHP 8.4 or higher
- Symfony 7.4

## Installation

```bash
composer require austral/http-bundle
```

If you do not use Symfony Flex, register the bundle in `config/bundles.php`:

```php
return [
    // ...
    Austral\HttpBundle\AustralHttpBundle::class => ['all' => true],
];
```

## Configuration

```yaml
# config/packages/austral_http.yaml
austral_http:
    default_language: en       # default: framework.default_locale
    languages: [fr, en]
    env:
        current: '%env(AUSTRAL_HTTP_ENV)%'    # default: prod; another value on every site that is not the production
        list: [prod]
    compression_gzip:
        default: true      # gzip / deflate compression of the responses
        # admin: true      # pages of the administration
        # website: true    # pages of the website
```

The compression applies to the routes that have the `_austral_http_event` attribute: the administration, the website, and the ones of the application. The keys are the security contexts of the requests (`HttpRequest::setSecurityContext()`): `admin`, `website`, or a context of the application. A context without key takes `default`. A subscriber can still change it with `HttpRequest::setCompressionGzipEnabled()`. The responses have `Vary: Accept-Encoding`. Set `false` when the web server or a CDN already compresses.

With `env.current: prod`, the default value, the `robots.txt` of seo-bundle lets the search engines index the site: give another value to every other site.

The domains (multi-site) are managed by [austral/domain-bundle](https://github.com/austral-project/domain-bundle), which http-bundle does not depend on.

### Content Security Policy and security headers

The policy and the security headers are configured by context: `default` applies to every request, `admin` and `website` are set by admin-bundle and website-bundle for their own requests (`HttpRequest::setSecurityContext()`), and take from `default` every value that they do not set.

```yaml
# config/packages/austral_http.yaml
austral_http:
    content_security_policy:
        default:
            enabled: true          # default: false (the policy is disabled)
            report_only: true      # send Content-Security-Policy-Report-Only
            report: true           # report the violations (needs the route below)
        # admin:
        #     directives:
        #         img-src: ["'self'", "data:", "blob:"]
    # security_headers:
    #     default:
    #         X-Frame-Options: SAMEORIGIN
    #         Permissions-Policy: ~          # null removes a header
    content_security_policy_report:
        log_level: warning         # PSR-3 level of the log of a report (channel austral_csp)
```

Default directives: `default-src 'self'; script-src 'self' 'nonce'; style-src 'self' 'nonce'; img-src 'self' data:; frame-ancestors 'self'; base-uri 'self'; object-src 'none'`. A directive given in a context replaces the whole list of the previous one, `false` removes it, and `'nonce'` is replaced by the nonce of the request.

Default security headers, sent on every main response that does not already have them: `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), microphone=(), geolocation=()` and, on HTTPS only, `Strict-Transport-Security: max-age=31536000`.

To receive the violation reports, import the route `austral_http_csp_report` (`POST /_austral/csp-report`):

```yaml
# config/routes/austral_http.yaml
austral_http:
    resource: '@AustralHttpBundle/config/routes.yaml'
```

The reports are logged on the Monolog channel `austral_csp`. See [UPGRADE-4.0](UPGRADE-4.0.md) for the full configuration and the warnings (secret, cache, firewall, proxy).

## Usage

A route opts in to the Austral HTTP events with the `_austral_http_event` attribute, set to the class of the event to dispatch (an `HttpEventInterface`). The upper bundles (admin, website) subscribe to these events through `HttpEventSubscriber`.

The events are dispatched for the main request only. The handler of a bundle (`HttpHandler`) is a shared service: it reads the request from the `RequestStack` and is tagged `kernel.reset`, so that nothing of a request is kept for the next one in a long-running process.

### Nonce of the Content Security Policy

Sign an inline `<style>` or `<script>` with `austral_csp_nonce()`:

```twig
<style nonce="{{ austral_csp_nonce() }}">…</style>
<script nonce="{{ austral_csp_nonce() }}">…</script>
```

The function writes a placeholder derived from `APP_SECRET` (required), replaced by the nonce of the request in the content of the main response, so a rendering kept in a cache still gets the nonce of each response. Use it in a buffered main response only (not in a streamed response, an e-mail or a PDF). In PHP, `CspNonce::get()` returns the nonce of the request.

### Maintenance

```yaml
# config/packages/austral_http.yaml
austral_http:
    maintenance:
        enabled: '%env(bool:default::AUSTRAL_MAINTENANCE)%'   # every site, for a deployment (false by default)
        retry_after: 3600                                      # header Retry-After, 0 for none
        except: [ '^/healthcheck$' ]                           # regular expressions of paths never in maintenance
```

During the maintenance, the main request of a path that is not excepted answers **503** before the routing, with
`Retry-After`, `X-Robots-Tag: noindex` and no cache: the page `@AustralHttp/maintenance.html.twig` (override it in
`templates/bundles/AustralHttpBundle/`), or `{"status": 503, "error": "maintenance", "retryAfter": 3600}` for a request
that asks for JSON (`Accept: application/json`). The profiler and the assets (`/_profiler`, `/_wdt`, `/_error`,
`/build/`, `/bundles/`, `/assets/`) are never in maintenance.

- The global switch wins. The bundles add their own switches (`Maintenance\MaintenanceSwitchInterface`, tag
  `austral_http.maintenance_switch`, automatic): with domain-bundle, a domain is put in maintenance from its form.
- A visitor let through by a bypass (`Maintenance\MaintenanceBypassInterface`, tag `austral_http.maintenance_bypass`,
  automatic) sees the site: with admin-bundle, a user connected to the admin. His responses are private and not stored
  (`Cache-Control: private, no-store`), and a page gets the banner `@AustralHttp/maintenance_banner.html.twig` before
  `</body>`.
- `austral.http.maintenance` (`Maintenance`): `isEnabled($request)`, `isGlobal()`, `isExcepted($request)`,
  `isBypassed($request)`.
- The page is in a language of `austral_http.languages`, chosen in this order: the first segment of the address
  (`/en/…`), the language given by the bundles (`Maintenance\MaintenanceLanguageInterface`, tag
  `austral_http.maintenance_language`, automatic: with domain-bundle, the language of the domain), the languages of the
  browser (`Accept-Language`), then `austral_http.default_language`. A closed site does not ask the bundles (the database
  is not read). Without `austral_http.languages`, the page is in the language of the request. The response has
  `Content-Language`.

#### Change the page of the maintenance

The page shows a badge, the title, the text, the time before the return (from `retry_after`, hidden when it is `0`), a
link that reloads the page, a text that says that the page reloads by itself, and a thank-you line. It follows the light
or dark mode of the browser and stops its animations with `prefers-reduced-motion`.

**The texts**: override the keys `maintenance.*` of the domain `austral` in the translations of the project
(`maintenance.badge`, `title`, `text`, `back_in` with `%duration%`, `reload`, `auto_reload`, `thanks`, and `banner` for the
banner).

```yaml
# translations/austral.fr.yaml
maintenance:
    text: "Nous installons une nouvelle version du site, à tout de suite !"
```

**The colours, a logo, a part of the page**: create `templates/bundles/AustralHttpBundle/maintenance.html.twig`,
extend the page of the bundle and change only its blocks. The colours are CSS variables of the block `theme`
(`--maintenance-accent`, `--maintenance-text`, `--maintenance-muted`, `--maintenance-background`,
`--maintenance-card`, `--maintenance-font`).

```twig
{# templates/bundles/AustralHttpBundle/maintenance.html.twig #}
{% extends '@!AustralHttp/maintenance.html.twig' %}

{% block theme %}
  {{ parent() }}
  :root { --maintenance-accent: #0f766e; }
{% endblock %}

{% block brand %}
  <div class="brand"><img src="{{ asset('build/images/logo.svg') }}" alt="My site"></div>
{% endblock %}
```

| Block | Content |
|-------|---------|
| `title` | text of `<title>` |
| `theme` | CSS variables (light and dark) |
| `style` | the rest of the CSS |
| `head` | end of `<head>` (a stylesheet of the project, a favicon) |
| `script` | the automatic reload |
| `brand` | top of the card, empty by default (a logo) |
| `illustration` | the gears |
| `content` | badge, title, text, time before the return, link, text of the automatic reload |
| `footer` | thank-you line |

The page has the variables `language` and `retry_after` (seconds). The CSS of the page is in a `<style>` with the nonce
of the CSP: a `<style>` or `<script>` added in a block needs `nonce="{{ austral_csp_nonce() }}"`. The files of
`/build/`, `/bundles/` and `/assets/` stay available during the maintenance, so the page can use the assets of the
project.

**The automatic reload**: the page asks its own address (`HEAD`) every 5 to 10 seconds, at random so that the visitors
do not all come back at the same second, and reloads when the site is back.

- The request has the header `X-Austral-Maintenance: check`. `MaintenanceListener` answers 503 while the page is needed,
  else 204 before the routing: no controller runs, so a link that works only once is still valid when the page reloads.
- It keeps waiting when there is no answer, or with an error (a container being replaced: 404 or 502 of the proxy). It
  also reloads on any other 2xx or 3xx answer.
- A hidden tab asks nothing, and checks as soon as it is visible again.
- The page is always loaded again with `GET`: the answer to a form does not ask to send the form again, and the data of
  the form is lost.
- Without JavaScript, the page reloads every 30 seconds (`<meta http-equiv="refresh">`), without checking the answer
  first: the visitor can get the error of the proxy.
- **CSP**: the script has the nonce, and its request needs `connect-src 'self'`: the default policy of the bundle allows
  it (`default-src 'self'`). A project that sets `connect-src` keeps `'self'` in it, otherwise the page never reloads.
- **Cache**: the 204 is `private, no-store`, and only `HEAD` gets it. Behind a cache that changes `HEAD` into `GET`
  (`HttpCache` of Symfony, some CDN), the page reloads too, but the controller runs for the check.

To stop it, empty the block: `{% block script %}{% endblock %}`. The text `maintenance.auto_reload` is hidden too. A page
written without `extends` does not have this script.

**The whole page**: write `templates/bundles/AustralHttpBundle/maintenance.html.twig` without `extends`, or give another
template in `austral_http.maintenance.template` (`banner_template` for the banner).

### Close the whole site

The maintenance lets the admin, the excepted paths and the connected administrators through, and can read the database.
While the database is restored or migrated, close the whole site instead: every request that reaches Symfony answers
**503**, the admin, the API and the profiler included, before the bundle reads the database.

```bash
php bin/console austral:http:close --retry-after=600   # seconds, optional (default: maintenance.retry_after)
php bin/console austral:http:open
```

The page of the visitors reloads by itself after `austral:http:open`, within about 10 seconds (see
[the automatic reload](#change-the-page-of-the-maintenance)). The static page sent when the template fails reloads every
30 seconds.

The site does not open by itself when the duration is over. Closing a closed site replaces the duration. A command that
cannot write or remove the file returns an error code, so a deployment stops there; when the migration fails, the site
stays closed:

```bash
set -e
php bin/console austral:http:close --retry-after=600
# stop the workers and the cron here, wait for the end of the running requests
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console austral:http:open
# start the workers and the cron again
```

The site is closed as long as a file exists, whatever it contains. Its path is absolute; the target of a symbolic link is
written and removed, the link stays:

```yaml
# config/packages/austral_http.yaml
austral_http:
    maintenance:
        closed_file: '%kernel.project_dir%/var/austral-closed.json'   # default
```

- **Several containers, or a container replaced during the deployment**: put the file in a volume shared by all of them,
  for example `closed_file: '/shared/austral-closed.json'`. Mount the **directory**, not the file: the file is replaced
  and removed.
- **Rights**: the user of the commands writes in the directory; the user of PHP must be able to read it, otherwise the
  site is seen as open.
- **Docker healthcheck**: a check that goes through Symfony gets 503 too, and the orchestrator can restart or remove the
  container. Accept 503 in the check, or check something else than a page.
- **Not stopped**: the console commands, the Messenger workers and the cron, and the requests already started.
- **Not closed**: the files served by nginx, and the pages kept by an HTTP cache or a CDN in front of the site.
- **API**: a request without `Accept: application/json` gets the HTML page (the format of the route is not known yet).
- **Language**: the default language of the application (`framework.default_locale`), the language of the URL is not
  known yet.
- **Page**: the same as the maintenance, `retry_after` is the time left. The template of the project must not read the
  database: when it fails, a warning is logged and a static page in English is sent, always with 503. A `fingers_crossed`
  handler of Monolog with `action_level: error` (usual in production) does not write this warning.
- **Twig**: an extension or a global variable of the project must not read the database in its constructor, otherwise the
  answer is 500.
- **Invalid request**: an invalid host or method gets 400, Symfony refuses it before the closure.
- **`HttpCache` of Symfony with ESI**: clear this cache when you close the site, it can still serve its pages.

In a service, use `austral.http.site_closure` (`Maintenance\SiteClosure`): `close(?int $retryAfter)`, `open()`,
`isClosed()`, `getRetryAfter()`.

## Documentation

The full documentation is available at https://austral.dev.

## Versions

| Bundle | Symfony | PHP | Branch |
|--------|---------|-----|---------|
| 4.x    | 7.4     | ≥ 8.4 | `4.x` |
| 3.1    | 5.4 / 6.4 | ≥ 8.0 | `3.1` (maintenance) |

See the [CHANGELOG](CHANGELOG.md) and, to upgrade from 3.1, [UPGRADE-4.0](UPGRADE-4.0.md).

## Contributing

Contributions are welcome: see the [contributing guide](https://github.com/austral-project/.github/blob/master/CONTRIBUTING.md). To report a security issue, follow the [security policy](https://github.com/austral-project/.github/blob/master/SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).

## Credits

Created by [Matthieu Beurel](https://www.mbeurel.com). Sponsored by [Yipikai Studio](https://yipikai.studio).

Austral V4 is designed and maintained by Matthieu Beurel. Parts of the code, tests and documentation were written with the assistance of Claude (Anthropic); every change is reviewed by the maintainer.
