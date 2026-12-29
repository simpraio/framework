# Templates

## Syntax

Templates are plain HTML files. The framework recognises two special constructs: token placeholders and conditional blocks. Everything else is output verbatim.

```
<!-- token: replaced by the controller -->
<h1>{TITLE}</h1>

<!-- block: shown or hidden by the controller -->
{IsAdmin}
    <a href="/admin">Admin</a>
{-IsAdmin}
```

Token names are case-sensitive. Convention is `UPPER_SNAKE_CASE` for tokens and `PascalCase` for blocks, but neither is enforced. A token or block that is never replaced stays as literal text in the output - it is not removed automatically.

## Tokens

`tokens()` replaces `{KEY}` placeholders with HTML-escaped values. Every value goes through `htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE, UTF-8)`, and any `{` or `}` in the value is encoded as the numeric entity `&#123;` or `&#125;`, which browsers render back as `{` and `}`. This means a user-supplied value can never form a new token or block marker in the output. One call fills all its tokens in a single pass, so a filled value is not searched again for the call's other tokens.

```
$template->tokens([
    'TITLE'   => $post['title'],    // HTML-escaped
    'AUTHOR'  => $post['author'],   // HTML-escaped
    'COUNT'   => (string) $count,    // values must be strings
]);
```

All values must be strings. Pass integers and floats cast to string. Returns `$this` - chainable. An empty array is a no-op.

## Raw Tokens

`rawTokens()` replaces placeholders without any escaping. Use it only for content you produced and control - rendered partials, compiled HTML, or the layout embedding a page body.

Like `tokens()`, it fills all its keys in one pass: a value is never searched for the same call's other keys, so the result does not depend on their order. A marker a value carries is filled by a later call.

```
// layout embedding a page - safe: $template is framework output
->rawTokens(['MAIN' => $template->render()]);

// partial rendered by the controller - safe: you built this
->rawTokens(['CARD' => $cardHtml]);
```

## Conditional Blocks

Blocks wrap a section of template content between `{Name}` and `{-Name}` markers. Calling `blocks()` either keeps the inner content or removes both markers and the content entirely.

```
<!-- template -->
{IsAdmin}
    <a href="/admin/edit/{ID}">Edit</a>
{-IsAdmin}

{HasError}
    <p class="error">{ERROR_MSG}</p>
{-HasError}
```

```
// controller
$template->blocks([
    'IsAdmin'  => User::inGroup('admin'),   // bool
    'HasError' => $error !== null,   // bool expression
]);
```

The accepted values and their effect:

```
true      // show
'show'    // show
'true'    // show
false     // hide
''        // hide
'false'   // hide
'hide'    // hide
```

Any other value - `1`, a `'1'` read from a database, a row count, `null` - throws `InvalidArgumentException` naming the block. Pass a comparison instead: `'HasRows' => $count > 0`.

Blocks work across multiple lines: an opening marker pairs with the first closing marker after it, found by plain string search rather than a regular expression, so a block of any size is hidden or shown whole. Blocks with different names are independent and can be nested. Two blocks with the same name cannot be reliably nested.

## Repeating Rows

`renderRows()` renders the same template fragment once per data row and returns the concatenated HTML string. Use it for table rows, card grids, list items, or any repeating element.

```
<!-- templates/blog/_row.html -->
<li>
    <a href="/blog/post/{ID}">{TITLE}</a>
    <span>{AUTHOR}</span>
    {IsDraft}<em>Draft</em>{-IsDraft}
</li>
```

```
$row = $this->view->load('blog/_row');

$html = $row->renderRows(
    rows: [
        ['ID' => '1', 'TITLE' => 'First post', 'AUTHOR' => 'Jan'],
        ['ID' => '2', 'TITLE' => 'Second post', 'AUTHOR' => 'Jan'],
    ],
    blockRows: [
        ['IsDraft' => false],
        ['IsDraft' => true],
    ],
);

return $template->rawTokens(['ROWS' => $html]);
```

The three arrays are index-aligned: `$rows[1]`, `$rawRows[1]`, and `$blockRows[1]` all apply to the second row. `$rawRows` and `$blockRows` are optional - omit them if not needed. Returns a string, not a `Template`.

## Partials

Load any template as a partial with `$this->view->load()`, populate it, call `render()`, then inject it into the parent template via `rawTokens()`.

Name a partial with a leading `_`, as `shared/_card` below. Every `templates/{module}/{name}.html` whose
segments are valid URL segments is also a page: without the `_`, `/shared/card` would serve the partial on
its own, with its tokens unfilled and every block's content showing. A URL segment cannot contain `_`, so
an underscored template is never reachable (see [Routing](03-Routing.md)).

```
$card = $this->view->load('shared/_card')
    ->tokens([
        'CARD_TITLE' => $item['title'],
        'CARD_BODY'  => $item['body'],
    ])
    ->render();

return $template->rawTokens(['CARD' => $card]);
```

Partials are just templates - same file format, same token and block API, no special registration needed.

## Method Reference

```
// escaped token replacement - use for all user-facing values
->tokens(array<string, string> $tokens): Template

// unescaped replacement - use only for trusted HTML you produced
->rawTokens(array<array-key, string> $tokens): Template

// conditional block visibility
->blocks(array<string, bool|string> $blocks): Template

// render once per row, return concatenated HTML string
->renderRows(
    list<array<string, string>> $rows,
    list<array<string, string>> $rawRows = [],
    list<array<string, bool|string>> $blockRows = [],
): string

// return the rendered content as a string
->render(): string
```

`tokens()`, `rawTokens()`, and `blocks()` return `$this` and execute immediately. Order matters when a
raw replacement introduces markers: insert the fragment before filling its tokens or deciding its
blocks. A later contributor cannot replace a marker an earlier call already consumed.
`renderRows()` and `render()` return strings and terminate the chain.

## Identifiers

`core\tools\Identifier` makes random and ordered identifiers:

| Call | Returns | Description |
| --- | --- | --- |
| `Identifier::code($length = 8, $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ', $prefix = '')` | `string` | `$prefix` followed by `$length` characters drawn with `random_int()` from `$alphabet`, which by default leaves out `0`, `1`, `I`, `L` and `O`. A length of 0 or less returns `$prefix` alone; an empty alphabet throws `InvalidArgumentException('EMPTY_ALPHABET')`. Not a secret by itself unless it is long enough to resist guessing. |
| `Identifier::uuid()` | `string` | A version 7 UUID (time-ordered). Ordered within one process, the clock going back included, but not across processes. |
| `Identifier::fastHash($value)` | `string` | The xxh3 hash of `(string)$value`, for cache keys. Not for anything an attacker controls and could collide on purpose. |

## Formatting Helpers

`core\tools\Format` holds the string and date helpers the framework itself uses for output:

```php
use core\tools\Format;

Format::slug('Žluťoučký kůň!');                 // 'zlutoucky-kun'
Format::datetime(format: 'Y-m-d');              // today, in project.timezone
Format::escape($userInput);                     // HTML-escaped and trimmed
```

| Call | Returns | Description |
| --- | --- | --- |
| `Format::escape($value, $trim = true)` | `string` | Casts to string and escapes it as `tokens()` does: HTML (`ENT_QUOTES`, `ENT_SUBSTITUTE`, UTF-8), and `{` and `}` as `&#123;` and `&#125;`, so the result can go into a page with `rawTokens()` without forming a token or block marker there. Trims surrounding whitespace unless `$trim` is `false`. |
| `Format::template($text, $data = [])` | `string` | Replaces `{KEY}` markers: each key of `$data` is upper-cased, so `['name' => …]` fills `{NAME}` and leaves `{name}` alone. **Values are not escaped** - use it for plain text such as a mail subject, never for HTML; for HTML use `Template::tokens()`. |
| `Format::datetime($timestamp = null, $format = 'Y-m-d H:i:s.u')` | `string` | Formats a Unix timestamp with microseconds - now when `null` - in `project.timezone`. Throws `InvalidArgumentException` for a timestamp that cannot be represented. |
| `Format::slug($text)` | `string` | A lower-case URL segment: tags stripped, letters transliterated to ASCII, and every run of other characters turned into one `-`, with none at either end. Characters without an ASCII equivalent, such as CJK, are dropped, so the result can be empty. |
| `Format::ascii($text)` | `string` | Transliterates to ASCII with iconv. The result depends on the platform's iconv - `café` is `cafe` with glibc and `caf'e` on Windows - and the text comes back unchanged when iconv is missing or fails. Invalid UTF-8 becomes mbstring's substitute character, `?` unless `mbstring.substitute_character` says otherwise. |
| `Format::lowercase($text)` | `string` | UTF-8-aware lower case. |
| `Format::uppercase($text)` | `string` | UTF-8-aware upper case; `ß` becomes `SS`. |
