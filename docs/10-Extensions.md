# Extensions

## How Extensions Work

Extensions are discovered automatically from the `extensions/` directory. Each extension is a folder with a `Boot.php` class that extends `core\extension\Boot`. The Boot class can implement any combination of three interfaces:

```
Hook          // intercept requests before and after dispatch
Contributor   // inject tokens and blocks into the layout template
Bootable      // run setup before controller or template lookup
```

Extensions that implement none of these - utility-only extensions like `mail` or `validation` - do not need a `Boot.php` at all. The loader skips any extension folder without one. They are used directly in controllers as static facades or plain classes.

## Directory Structure

An extension lives entirely in its own folder under `extensions/`. The framework requires only `Boot.php`; `Config.php` is optional.

```
extensions/
`--- myext/
    |--- Boot.php      // required - extends core\extension\Boot
    `--- Config.php    // optional - loaded alongside Boot.php
```

A minimal Boot class with all three interfaces:

```php
namespace extensions\myext;

use core\extension\Boot as ExtensionBoot;
use core\extension\Bootable;
use core\extension\Contributor;
use core\extension\Hook;
use core\http\Request;
use core\http\Response;
use core\http\Route;

final class Boot extends ExtensionBoot
    implements Bootable, Hook, Contributor
{
    public function boot(): void { }

    public function before(Request $request, Route $route): ?Response
    {
        return null;
    }

    public function after(Request $request, Route $route, Response $response): void { }

    public function contribute(Route $route): array
    {
        return [];
    }
}
```

## Hook

Implementing `Hook` gives the extension two entry points per request. Hooks run in [priority order](#order).

```
// runs before dispatch - return a Response to short-circuit, null to continue
public function before(Request $request, Route $route): ?Response

// runs after the final response is ready - use to add headers or log
public function after(Request $request, Route $route, Response $response): void
```

**`before()`** - returning a non-null `Response` skips all remaining hooks, the controller, and the layout. The first hook to return a Response wins; subsequent hooks do not run.

Hooks run only for routes backed by a controller or template. A URL that maps to neither returns `404` before `before()` is called, so a hook cannot serve or redirect a nonexistent route.

**`after()`** - always runs on every hook after the response is produced. The `$response` object is mutable - call `->header()`, `->cookie()`, or `->body()` to modify it in place. All hooks see the same instance.

```
// before: block a route for unauthenticated users
public function before(Request $request, Route $route): ?Response
{
    if ($route->pathId() === 'admin/dashboard' && !User::inGroup('admin')) {
        return Response::redirect('/login');
    }
    return null;
}

// after: add a header to every response
public function after(Request $request, Route $route, Response $response): void
{
    $response->header('X-Powered-By', 'Simpra');
}
```

## Contributor

Implementing `Contributor` lets the extension inject tokens and blocks into the layout template after `Layout::compose()` returns. Contributors run in [priority order](#order).

```
public function contribute(Route $route): array
```

The returned array may have up to three keys - all optional:

```php
return [
    'tokens'    => ['HEAD_TITLE' => 'My page'],           // HTML-escaped
    'rawTokens' => ['WIDGET'    => $renderedHtml],         // unescaped
    'blocks'    => ['IsAuthenticated' => User::isAuthenticated()], // bool
];
```

## Bootable

Implementing `Bootable` adds a `boot()` method that runs once after routing produces a valid candidate and before controller or template existence is checked.

```
public function boot(): void
```

Use it for setup needed before controller autoload or hooks, such as initialising facades or listeners. The `error-log` extension attaches its optional database sink; the `events` extension initialises the dispatcher.

Extensions boot in folder-name order. `PRIORITY` orders hooks and contributors only, so a `boot()` that
uses another extension's facade needs a folder name sorting after that extension's: one registering
event listeners must sort after `events`. Work that can wait belongs in a hook's `before()`, which runs
once every extension has booted.

Bootables run for valid route candidates, including candidates that ultimately return `404`. They do
not run when Host validation fails or routing rejects a malformed or over-depth path before producing
a candidate.

## Enabling & Disabling

The shipped project config decides what loads. Most bundled extensions are disabled in `config/*.php`; enable only the ones your app needs:

```
'extensions' => [
    'csrf' => ['enabled' => true],
    'ratelimit' => ['enabled' => true],
],
```

`enabled => false` turns any extension off, and its other settings are then not validated until code calls into it. Every explicit `enabled` is parsed by the shared boolean cast first, even without `fromArray()`; an invalid value throws `RuntimeException` naming the key. Left out or `null`, `enabled` is what the extension's `Config::fromArray()` says; an extension without a `Config.php`, a `Config` class or a `fromArray()` is on.

Whether an extension runs is read on every request, so turning one on or off in the local file takes
effect without deleting `cache/extensions.php`. There is no built-in extension environment toggle;
your local file must read any such variable explicitly. Adding or removing an extension folder still
needs the bundle deleted.

An extension's section must be an array of settings. `'security' => false` reads as no settings at
all, which would leave the extension on, so it throws `RuntimeException` naming
`extensions.security`; switch an extension off with `'enabled' => false`.

### Order

Hooks and contributors run by the `PRIORITY` constant on the extension's `Boot` class: lower runs first, and the default is `0`. Extensions with the same priority run in folder-name order. The first `before()` hook to return a non-null Response wins, so a hook that must see every request runs ahead of hooks that turn requests away:

```php
final class Boot extends ExtensionBoot implements Hook
{
    public const int PRIORITY = -100;
}
```

Declare it exactly so - `public const int`: the base class declares a typed constant, and an untyped or non-public one is a fatal error. The order is applied when the hooks are created, so it holds even with an extensions bundle built before a priority changed.

Among the bundled extensions two set a priority: `ratelimit` (`-100`), so it counts requests that `auth` or `csrf` turn away, and `security` (`100`), so it decides a response's cache headers from its final status and from a session any other bundled hook started. An extension of your own that starts a session or sets a cookie in `after()` needs a priority below `100`, or `security` decides without it.

## Bundled Extensions

| Extension | Interfaces | Purpose |
| --- | --- | --- |
| `auth` | Hook, Contributor | Session-based user authentication and per-route access control. Provides `User` static facade and `{USER_ID}`, `{USER_GROUP}` tokens. |
| `csrf` | Hook | CSRF token validation on every request whose method is not GET, HEAD or OPTIONS. Replaces `{_csrf}` placeholder with the token in HTML responses. |
| `error-log` | Bootable, Hook | Writes unhandled exceptions to the `error_log` database table. Prunes old entries daily. Schema: `tools/schema/error-log.sql`. |
| `events` | Bootable | Initialises a global event dispatcher. Use the `Event` static facade to register listeners (`Event::on()`) and dispatch (`Event::dispatch()`). |
| `flash` | Contributor | Session flash messages for validation errors and old input. Provides `Flash` static facade and the `{HasErrors}` block. |
| `http-client` | Bootable | cURL-based HTTP client with retry logic, TLS verification, egress checks, and response size limits. Used mainly as a utility class (`HttpClient::get()`, `HttpClient::post()`); its `Bootable` boot only emits a startup warning when TLS verification is disabled. |
| `mail` | - | Email sending via SMTP or PHP `mail()`. No hooks - use the `Mail` static facade to compose and send messages from controllers. |
| `oidc-login` | Contributor | Microsoft and Google sign-in through one explicit API, with optional tenant/group/domain restrictions. No database or dependency on local `auth`; application controllers own the callbacks and any local-account registration. See [OIDC Login](18-Extensions-OIDC-Login.md). |
| `profiler` | Hook | Appends a request-timing report as an HTML comment to HTML responses when at least one mark was recorded. Disabled by default - enable only in development. |
| `ratelimit` | Hook | IP-based rate limiting. Returns `429 Too Many Requests` when the configured request count per window is exceeded. |
| `registry` | Hook | Initializes route language before controllers read dynamic key-value settings. Use the `Registry` or `Settings` facade. Schema: `tools/schema/registry.sql`. |
| `security` | Hook | Adds HTTP security headers (CSP, X-Frame-Options, Permissions-Policy, etc.) to every response via `after()`. Configurable per header in `config/security.php`. |
| `seo` | Contributor | Injects per-route title, description, and canonical URL into the layout from the `seo` database table, with config fallbacks. Schema: `tools/schema/seo.sql`. |
| `translation` | Contributor | Loads translation strings from the `translation` database table and injects them as raw tokens into the layout and page templates. Schema: `tools/schema/translation.sql`. |
| `validation` | - | Form validator. No hooks - instantiate `Validator` directly in a controller with the input array; each rule method returns the typed value or `null` and records failures for `ok()`, `errors()` and `values()`. |
