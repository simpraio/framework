# Session

`core\Session` is a static facade over the session store. The framework starts the session on the first read or write - you do not call `session_start()`. A request that never touches session data sends no session cookie. Session cookie and cache-header behaviour is controlled by `config/session.php`.

## Reading and writing

```php
// Store a value
Session::set('user_id', 42);

// Read a value, with an optional default
$id = Session::get('user_id');
$locale = Session::get('locale', 'en');

// Check existence
if (Session::has('cart')) { ... }

// Remove a key
Session::forget('cart');

// Read and immediately remove (useful for one-time values)
$returnUrl = Session::pull('return_url', '/dashboard');
```

## Regenerating the session ID

Always rotate when the session gains privilege (login, sudo, role escalation):

```php
Session::rotate();               // new ID, old ID invalidated, CSRF token dropped
```

`rotate()` also drops the CSRF token stored under `Session::CSRF_KEY`, so a token issued before the change cannot be used after it. The auth and oidc-login extensions call it on every successful sign-in.

To change the ID without touching anything else:

```php
Session::regenerate();           // regenerate and invalidate the old session ID
Session::regenerate(false);      // regenerate but keep the old session ID valid (rare)
```

## Destroying the session

```php
Session::destroy();   // clear all data and delete the session cookie
```

Use on logout after clearing auth state. The auth extension handles this for you when you call `Auth::logout()`.

A web request may release the session lock early with `session_write_close()`. Reading or changing session data, rotating the ID or destroying that session reopens it first: a logout still deletes the stored session, and a write is kept rather than silently dropped. Reopening after output has been sent throws instead. `isStarted()` and `hasCookie()` remain passive checks and never reopen the session. PHP's failure to start or destroy a session also throws, even when warnings are masked.

A logout whose cookie names a session that no longer exists - garbage-collected, or never issued - sends one cookie, the deletion: the session is opened under the cookie's own ID only to be ended, so PHP issues no new one beside it. Elsewhere, reading such a session starts a new, empty one with a fresh ID, as PHP's strict mode requires: the `csrf` extension refusing a POST, or an `oidc-login` callback finding no flow, does that for a visitor holding a stale cookie.

## Public API

| Call | Returns | Description |
| --- | --- | --- |
| `Session::get($key, $default)` | `mixed` | Return the value for `$key`, or `$default` if absent. |
| `Session::set($key, $value)` | `void` | Store a value under `$key`. |
| `Session::has($key)` | `bool` | Return `true` if `$key` exists in the session. |
| `Session::forget($key)` | `void` | Remove `$key` from the session. |
| `Session::pull($key, $default)` | `mixed` | Return the value for `$key` and remove it. |
| `Session::regenerate($deleteOld)` | `void` | Issue a new session ID. Invalidates the old session record when `$deleteOld` is `true` (default); current session data survives either setting. |
| `Session::rotate()` | `void` | Issue a new session ID, invalidate the old one and drop the CSRF token. Call on sign-in or any other gain in privilege. |
| `Session::destroy()` | `void` | Clear all session data and delete the session. |
| `Session::isStarted()` | `bool` | Report an active session or one this store started and has not destroyed. It remains `true` after `session_write_close()`, without reopening it. |
| `Session::hasCookie()` | `bool` | Report a non-empty incoming session cookie without starting the session. This does not prove that stored session data exists. |

## Configuration

Session cookie settings live in `config/session.php`:

```php
return [
    'session' => [
        'name'      => 'SID',
        'lifetime'  => 0,          // 0 = until browser close; a longer one also raises session.gc_maxlifetime to match; negative is a config error
        'path'      => '/',
        'domain'    => '',
        'secure'    => true,
        'http_only' => true,
        'same_site' => 'Lax',
        'save_path' => '',
        'cache_limiter' => 'nocache',
    ],
];
```

`cache_limiter` accepts `nocache`, `private`, `private_no_expire`, or `''`. The default prevents a
session-backed response from being stored by clients or shared caches. An empty value disables PHP's
automatic headers; use it only when the application sets a safe `Cache-Control` header on every
session-backed response. `public` is deliberately rejected.

A `lifetime` longer than `session.gc_maxlifetime` raises it for this application's own garbage
collection; a longer value the server sets is kept. Data in a shared save path can still be removed
sooner by whoever else collects there - another application with a shorter lifetime, or a cron job
such as Debian's `sessionclean`, which reads `php.ini` - so a lifetime longer than the server's needs a
`save_path` of its own.

**A `save_path` of your own needs its own cleanup.** Debian and Ubuntu turn PHP's collection off
(`session.gc_probability = 0`) because `sessionclean` does it, but that job only visits the path in
`php.ini`. In a path set here, nothing would ever be deleted: files pile up, and an old session ID stays
valid on the server. Turn collection on for this application only, in its own PHP-FPM pool:

```ini
php_admin_value[session.gc_probability] = 1
```

With the usual `session.gc_divisor = 1000`, about one session start in a thousand then cleans up. **Never
set it in `php.ini` or `conf.d`:** PHP may not list Debian's shared session directory, so on every site
still using that one each collection fails, and the framework answers that request with a 500. Check that
`ini_get('session.gc_probability')` is above 0 in a web request; the command line has its own settings.

See [Configuration](02-Configuration.md) and [Security](26-Security.md) for deployment guidance.
