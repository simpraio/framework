<?php

declare(strict_types=1);

namespace core\error;

use core\ErrorHandler;
use core\View;
use core\config\Config;
use core\http\HttpException;
use core\log\NativeLog;
use core\log\Secrets;
use core\tools\Assets;
use core\tools\Format;
use RuntimeException;
use Throwable;

final class Page
{
    /** The tokens error.html always gets; project.error_assets may not reuse their names. */
    public const array TOKENS = ['PROJECT', 'TITLE', 'STATUS', 'ERROR', 'REFERENCE', 'DATE', 'FILE', 'LINE', 'TRACE', 'URL'];

    /** `$assets` versions the files project.error_assets names; without it those tokens are empty. */
    public function __construct(
        private readonly bool $debug,
        private readonly ?View $view,
        private readonly ?Assets $assets = null,
    ) {}

    /**
     * In debug the page shows the message, file and trace as they are, configured secrets included; only
     * text(), for STDERR and error_log, strips them. Intentional for development: project.debug stays off in production.
     * The reference is the one the error's log entry carries, so the page leads to it.
     */
    public function html(Throwable $e, int $status, string $reference): string
    {
        try {
            return $this->template($e, $status, $reference);
        } catch (Throwable) {
            return $this->debug ? $this->fallbackDebug($e) : $this->fallbackProduction($e, $status, $reference);
        }
    }

    public function text(Throwable $e): string
    {
        $lines = $this->debug
            ? [ErrorHandler::describe($e), ...explode("\n", $e->getTraceAsString())]
            : ['Error: ' . $e->getMessage()];

        // One line per frame is kept; the message, which may hold line breaks of its own, is one unit.
        $safe = NativeLog::lines($lines);

        return $safe === null ? Secrets::UNCOLLECTED : implode("\n", $safe);
    }

    private function template(Throwable $e, int $status, string $reference): string
    {
        if ($this->view === null) {
            throw new RuntimeException('View not registered');
        }

        $isBug = $status >= 500;
        $url = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        // A project's own error.html may print these anywhere, so production leaves them empty.
        $exposeDetails = $this->debug;

        return $this->view->load('error')
            ->tokens([
                'PROJECT' => self::projectName(),
                'TITLE' => $this->title($e, $isBug),
                'STATUS' => (string) $status,
                'ERROR' => $this->message($e, $isBug),
                'REFERENCE' => $reference,
                'DATE' => Format::datetime(),
                'FILE' => $exposeDetails ? $e->getFile() : '',
                'LINE' => $exposeDetails ? (string) $e->getLine() : '',
                'TRACE' => $exposeDetails ? $e->getTraceAsString() : '',
                'URL' => $url,
            ] + $this->assetTokens())
            ->blocks([
                'Is403' => $status === 403,
                'Is404' => $status === 404,
                'IsBug' => $isBug,
                // Every other refusal (400, 405, 419, 429, ...): one generic message, so error.html
                // never has to render it beside the named ones and hide it with CSS.
                'IsOther' => !$isBug && !in_array($status, [403, 404], strict: true),
                'IsDebug' => $this->debug && $isBug,
                'IsNotDebug' => !$this->debug && $isBug,
            ])
            ->render();
    }

    private function title(Throwable $e, bool $isBug): string
    {
        if ($isBug) {
            return $this->debug ? $e::class : 'Internal Error';
        }

        if ($this->debug) {
            return $e->getMessage();
        }

        return $e instanceof HttpException ? $e->publicMessage() : 'Error';
    }

    private function message(Throwable $e, bool $isBug): string
    {
        if ($this->debug) {
            return $e->getMessage();
        }

        if ($isBug) {
            return '';
        }

        return $e instanceof HttpException ? $e->publicMessage() : '';
    }

    /**
     * The tokens project.error_assets names, each holding that file's version as a layout gets it, so the
     * page can version its stylesheet links: served right after a deploy, it would otherwise pair the new
     * markup with last release's cached stylesheet. Empty values without `$assets`, and no tokens at all
     * when the failure came before the configuration was loaded.
     *
     * @return array<string, string>
     */
    private function assetTokens(): array
    {
        try {
            $paths = Config::project()->errorAssets;
        } catch (Throwable) {
            return [];
        }

        return $this->assets === null ? array_fill_keys(array_keys($paths), value: '') : array_map($this->assets->version(...), $paths);
    }

    private static function projectName(): string
    {
        try {
            return Config::project()->name;
        } catch (Throwable) {
            return 'App';
        }
    }

    private function fallbackDebug(Throwable $e): string
    {
        $title = Format::escape($e::class, trim: false);
        $msg = Format::escape($e->getMessage(), trim: false);
        $file = Format::escape($e->getFile(), trim: false);
        $trace = Format::escape($e->getTraceAsString(), trim: false);
        $line = (string) $e->getLine();

        return self::fallbackHtml($title, <<<HTML
            <div class="status">Fallback debug error</div>
            <h1>{$title}</h1>
            <p class="msg">{$msg}</p>
            <p class="loc"><code>{$file}:{$line}</code></p>
            <pre>{$trace}</pre>
            HTML, true);
    }

    private function fallbackProduction(Throwable $e, int $status, string $reference): string
    {
        if ($status >= 500) {
            $reference = Format::escape($reference, trim: false);

            return self::fallbackHtml("{$status} - Server Error", <<<HTML
                <h1>Something went wrong</h1>
                <p>The server encountered an error and could not complete your request. Please try again later.</p>
                <p>Reference: <strong>{$reference}</strong></p>
                HTML);
        }

        $title = Format::escape($this->title($e, isBug: false), trim: false);

        return self::fallbackHtml("{$status} - {$title}", <<<HTML
            <h1>{$title}</h1>
            <p>The request could not be completed.</p>
            HTML);
    }

    private static function fallbackHtml(string $title, string $content, bool $debug = false): string
    {
        $cardClass = $debug ? ' class="debug"' : '';
        $project = Format::escape(self::projectName(), trim: false);

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex, nofollow">
            <meta name="color-scheme" content="light dark">
            <title>{$title}</title>
            <link rel="stylesheet" href="/assets/css/error.css">
            </head>
            <body>
            <main{$cardClass}>
            <a class="brand" href="/" aria-label="{$project} home">&gt; {$project}</a>
            {$content}
            </main>
            </body>
            </html>
            HTML;
    }
}
