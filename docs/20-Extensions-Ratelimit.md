# Rate Limit

## Configuration

Create `config/ratelimit.php` in your project. The example enables one per-IP budget shared by the
application routes that reach this hook.

Requires APCu enabled in the serving PHP SAPI (`apc.enable_cli` too for CLI calls). There is no file
or per-request fallback: without APCu, `Limiter::exceeded()` throws `RuntimeException`, not a 429
response. Its message is `Rate limiting requires APCu. Install the APCu extension or disable rate limiting.`

```php
return [
    'extensions' => [
        'ratelimit' => [
            'enabled' => true,
            'max'     => 60,   // requests allowed per window
            'window'  => 60,   // window size in seconds
        ],
    ],
];
```

`enabled` is `false` when the key is missing, as for `csrf` and `auth`, so the hook counts only when it is set to `true`. `max` and `window` must each be at least `1`: a lower value throws `RuntimeException` naming the key when the configuration is read, since a `window` of `0` keeps a counter that never expires and a `max` below `1` answers `429` to every request.

The `before()` hook applies this budget to requests backed by a controller or template. Missing routes return `404` before route hooks, so they are not counted. It runs ahead of the other bundled hooks (`PRIORITY = -100`, see [Extensions](10-Extensions.md#order)), so a request that `auth` redirects or `csrf` rejects still counts. This is application-level abuse control, not infrastructure-level DoS protection; use your reverse proxy, CDN, WAF, or hosting provider when broader traffic protection is required. When the limit is exceeded, the response is `429 Too Many Requests` with a plain-text body.

## Public API

| Call | Returns | Description |
| --- | --- | --- |
| `Limiter::exceeded($ip, $max, $window, $scope = '')` | `bool` | Increments the fixed-window counter for this address under this policy and returns `true` when the count exceeds `$max`. Uses a hashed key in APCu - the raw IP is never stored. The window resets after `$window` seconds from the first hit, not from each hit. A `$max` or `$window` below 1 throws `InvalidArgumentException` before anything is counted. |

The counter is keyed on the policy as well as the address, so a per-endpoint budget neither spends nor inherits the expiry of the application-wide one. Give each endpoint its own `$scope`: two call sites sharing a scope share a budget, which is the reason to name one. Policies differing only in `$max` or `$window` are already separate without it.

The address is `REMOTE_ADDR`, never a forwarded-for header, so a client cannot claim a different one and spend somebody else's budget. The cost is that a deployment where PHP sees a proxy rather than the client counts every visitor against one address: a single busy client then exhausts the budget for everyone, and the limit never tells individuals apart. Correct the address at the front end - nginx's `real_ip_module`, or the equivalent on your CDN or load balancer - rather than trusting the header here. The `auth` extension's login throttle shares this behaviour and this caveat.

The full address is the key, IPv6 included. An IPv6 client is usually given a whole /64 - 2^64 addresses -
and can switch to a fresh one for every request, so each starts with an unspent budget: over IPv6 the
limit slows an ordinary client but does not stop a determined one. Where that matters, limit at the front
end per /64 (nginx `limit_req` keyed on a prefix map, or your CDN's rate limiting), or serve the
endpoint over IPv4 only.

`Limiter::exceeded()` reads the extension's config, so it needs `ratelimit` enabled: with it off, the
call throws `RuntimeException('RATELIMIT_DISABLED')` rather than counting. Call `Limiter::exceeded()` directly for per-endpoint limits that differ from the application-wide config - for example, stricter limits on login or password-reset endpoints.

## Example

Apply a tighter limit to a sensitive endpoint from within a controller:

```
use extensions\ratelimit\Limiter;

public function compose(Template $template): Template|Response
{
    // 5 password-reset attempts per 10 minutes, counted apart from every other endpoint's
    if (Limiter::exceeded($this->request->ip(), max: 5, window: 600, scope: 'password-reset')) {
        return Response::text('Too Many Requests', 429);
    }

    // ... handle password reset ...
    return $template;
}
```

The configured hook provides the shared browsing budget. Use `Limiter` directly only for endpoints that need a different budget.
