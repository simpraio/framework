# Routing

## Convention Routing

There is no route table. The URL maps directly to a module and controller by convention:

```
/{module}/{controller}/{id?}
```

The router strips trailing slashes, normalizes segments to lowercase, and resolves based on segment count:

```
/                     -> defaultModule / defaultController   (config/app.php)
/docs                 -> defaultModule / docs
/docs/start           -> docs / start
/blog/post/42         -> blog / post,  id = "42"
/a/b/c/d              -> 404  (more than 3 segments after language, unless an alias matches)
```

The default module and controller are set in `config/app.php` under `route.default_module` and `route.default_controller`. Both default to `main` and `info` respectively.

## Segment Rules

Every URL segment is validated before dispatch. Allowed characters are lowercase letters, digits, and hyphens - nothing else - and a hyphen only between two letters or digits: never first, last or doubled. Uppercase is lowercased automatically. Any other segment (a dot, underscore, slash, space, `%`, `..`, or a misplaced hyphen) causes an immediate `404` before any file is touched.

```
/blog/my-post         [ok]  valid
/blog/My-Post         [ok]  normalized to /blog/my-post
/blog/my_post         [x]  underscore not allowed -> 404
/blog/../config       [x]  dot not allowed -> 404
/blog/post%20name     [x]  percent-encoded characters -> 404
/blog/my-post-        [x]  trailing hyphen -> 404
/blog/my--post        [x]  doubled hyphen -> 404
```

The hyphen rule keeps one spelling per controller. Its class name drops the hyphens, so `my-post-` would otherwise reach `MyPost` under a path that no rule keyed on `blog/my-post` covers. For the same reason a controller answers only on the spelling its class declares: `/blog/mypost` does not reach `MyPost`, even where a case-insensitive filesystem would load the file.
A digit has no upper case, so a hyphen before one would leave no trace in the class name: `Report2024`
answers on `/blog/report2024` only, and a controller segment with a hyphen before a digit, such as
`report-2024`, never reaches one: name that controller's template `report2024.html`. Where no such
controller exists, `report-2024` can still be a template-only page.

This whitelist is the primary path-traversal guard. Paths reaching the filesystem (controller class loader, template loader) are constructed from pre-validated segments only.

## Controller Naming

The controller segment is converted to a PascalCase class name: hyphens act as word separators, each word is capitalized, then hyphens are removed.

```
URL segment      Class (in modules/{module}/)
---------------------------------------------
post             Post
my-post          MyPost
about-us         AboutUs
```

The module segment names the namespace with its hyphens turned into underscores, as an extension's folder does: `/my-blog/post` runs `modules\my_blog\Post` from `modules/my-blog/Post.php`.

The template path uses the original hyphenated segment names: `templates/{module}/{controller}.html`. No mapping is applied to the template path.

```
/blog/my-post  ->  modules\blog\MyPost::compose()
               ->  templates/blog/my-post.html
```

## Template-Only Routes

A controller class is not required. If a matching template exists but no controller class does, the template is rendered directly without calling `compose()`. The layout still wraps it.

A template-only page answers only on its own path. With no controller nothing reads an id, so `/docs/start/7` or `/docs/start/anything` is 404 rather than one more address for the same page. Add a controller when a page needs an id.

```
# no modules/docs/Start.php needed - template alone is enough
templates/docs/start.html  ->  renders at /docs/start
```

If a controller exists but returns a `Template` and no matching template file is found, the request returns `404`. Controllers that always return a `Response` (redirects, JSON, file downloads) do not need a template.

Only a concrete class extending `core\Controller` counts as a controller. An abstract base controller or a helper class kept under `modules\` is not one, even when a URL names it, so it is treated like a missing controller: the template is rendered if there is one, and otherwise the request is a `404`.

A route that matches neither a controller nor a template is a `404` raised in `Kernel::run()`, **before** the extension hooks. Whether a page exists is not an access decision, so no extension is asked about it - see [Extensions](10-Extensions.md) for what that means when writing a `before()` hook.

## Language Prefix

When `language.available` is a non-empty list in `config/app.php`, the router checks whether the first URL segment matches one of the available language codes. If it does, that segment is consumed as the language and excluded from module/controller resolution.

```
# language.available = ['en', 'cs', 'de']

/en/blog/post/42    -> language=en, module=blog, controller=post, id=42
/cs/blog/post/42    -> language=cs, module=blog, controller=post, id=42
/blog/post/42       -> language=en (default), module=blog, controller=post, id=42
```

The resolved language is available inside a controller as `$this->route->language`. When `language.available` is empty, no language prefix is consumed and every request uses the configured default language.

## Public URL Aliases

Aliases let you map arbitrary public URLs to internal module/controller pairs. The alias table is checked before convention routing, so an alias overrides the convention path entirely.

Enable the alias system in `config/app.php`:

```
// config/app.php
'route' => [
    'aliases' => [
        'enabled'   => true,
        'cache_ttl' => 3600,  // seconds; 0 never expires, negative is refused
    ],
],
```

Aliases are stored in the `aliases` database table and require a database connection. Apply the schema before enabling:

```
tools/schema/aliases.sql
```

```
# example rows
language  path                    module   controller
en        company/about-us        company  about
cs        spolecnost/o-nas        company  about
de        unternehmen/ueber-uns   company  about
```

The path column uses the same character rules as URL segments: lowercase letters, digits, and hyphens only - with `/` as the segment separator. The public alias URL is joined with the language prefix, `/{language}/{path}`, when `language.available` lists the language and at least one other. Otherwise it is `/{path}`: a site without URL languages could not route the prefix, and on one with a single language it tells nothing apart - unless the page is not in the default language, or its path itself starts with a language code, where leaving the prefix out would name another page.

For reverse lookup - the public alias URL of a route object - use the static helper (for the canonical URL, alias or not, see `Aliases::canonical()` below):

```
Aliases::uri($route);   // returns '/cs/spolecnost/o-nas' or null if no alias
```

An alias maps a page without an id, so a route that carries one - `company/about/42` - has no alias and gets `null`.

Reverse lookup skips an alias that starts with a listed language code when its own language is unlisted: that URL would select another language. It tries another reachable alias, or returns `null`; `canonical()` then uses a convention path.

`Aliases::canonical($route)` always returns a path: the alias when there is one, otherwise the shortest URL the router maps to the route - `/docs` rather than `/main/docs`, `/` for the default controller, `/main/docs/7` for an item. It names the language under the same rule as `uri()`, so `/docs`, `/main/docs` and `/en/docs` share one canonical. A short form that would name another page is not used: where an alias holds `docs` for a different page, `main/docs` is `/main/docs`. Every canonical routes back to its own page. The SEO extension builds every computed canonical from it.

## Security Notes

- **Segment whitelist** - the character whitelist (`a-z 0-9 -`) blocks path traversal, null bytes, encoded slashes, and all other unsafe inputs before any filesystem path is constructed. No sanitization step is needed downstream.
- **Convention depth limit** - without a matching alias, more than 3 segments (after an optional language prefix) returns `404`. Aliases are resolved first and may contain more segments; every segment still passes the whitelist.
- **Host header validation** - when `allowed_hosts` is set in `config/app.php`, the framework returns `400` for requests with a Host header not in the list. Set this in production to prevent host header injection. An empty list disables the check (development default).
- **Template paths** - the view loader validates template names independently. Dots are rejected, making directory traversal sequences like `../` impossible. Underscores are allowed (used for internal templates like `_base` that are never reachable via URL). A controller cannot load a template outside `templates/`.
