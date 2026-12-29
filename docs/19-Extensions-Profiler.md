# Profiler

## Configuration

Create `config/profiler.php` in your project. The profiler is disabled by default.

```php
return [
    'extensions' => [
        'profiler' => [
            'enabled' => false,  // enable only in development
        ],
    ],
];
```

When enabled, the Boot hook's `after()` method appends the timing report as an HTML comment at the end of every `text/html` response in which at least one mark was recorded. The media type is compared case-insensitively, without its parameters. Non-HTML responses are not modified.

Marks end with the request: they are cleared after each response, and at the start of a request any mark older than `$_SERVER['REQUEST_TIME_FLOAT']` is dropped, which is what a request whose controller threw leaves behind in a long-running process. Marks made earlier in the same request, in `public/index.php`, an extension's `boot()` or an earlier hook, are kept.

## Public API

| Call | Returns | Description |
| --- | --- | --- |
| `Profiler::mark($label)` | `void` | Records a named timestamp at the current moment. Labels are free-form strings - use them to describe what just completed. Throws `RuntimeException('PROFILER_DISABLED')` when the profiler is disabled. |
| `Profiler::report()` | `string` | Returns the timing report as an HTML comment string, or `''` when no mark was recorded. Called automatically by the Boot hook - you rarely need this directly. Throws `RuntimeException('PROFILER_DISABLED')` when the profiler is disabled. |

Labels are HTML-encoded so their text cannot terminate the report's comment or emit markup.

The report lists each mark with time elapsed since the start of the request and since the previous mark:

```
<!--
[Profiler]
  auth.check                                    2.341 ms  (+  2.341 ms)
  db.user_query                                 4.872 ms  (+  2.531 ms)
  template.render                               6.104 ms  (+  1.232 ms)
  TOTAL                                         6.104 ms
-->
```

## Example

Place marks around the slow parts of your controller:

```
use extensions\profiler\Profiler;

public function compose(Template $template): Template|Response
{
    Profiler::mark('before db');
    $rows = Db::select('SELECT * FROM `products` WHERE `active` = 1');
    Profiler::mark('after db');

    // ... build template ...

    Profiler::mark('template ready');
    return $template;
}
```

The Boot hook appends the comment automatically - no need to call `report()` yourself.

## Marks in production

A disabled profiler refuses `mark()` rather than ignoring it, so a mark left in a controller
turns every request through it into an error once the profiler is switched off, as it should
be in production. Remove marks before the code ships, or guard a mark you want to keep:

```
use core\config\Config as CoreConfig;
use extensions\profiler\Config as ProfilerConfig;
use extensions\profiler\Profiler;

if (CoreConfig::extensionConfig(ProfilerConfig::NAME, ProfilerConfig::class)->enabled) {
    Profiler::mark('after db');
}
```
