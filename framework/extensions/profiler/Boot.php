<?php

declare(strict_types=1);

namespace extensions\profiler;

use core\config\Config as CoreConfig;
use core\extension\Hook;
use core\extension\Boot as ExtensionBoot;
use core\http\HeaderField;
use core\http\Request;
use core\http\Response;
use core\http\Route;

final class Boot extends ExtensionBoot implements Hook
{
    public function before(Request $request, Route $route): ?Response
    {
        // after() does not run when a controller throws, so a failed request's marks end here. Marks this
        // request made before the hook - in index.php, a boot() or an earlier hook - are kept.
        if ($this->config()->enabled) {
            Profiler::dropBefore((float)($_SERVER['REQUEST_TIME_FLOAT'] ?? 0.0));
        }
        return null;
    }

    public function after(Request $request, Route $route, Response $response): void
    {
        if (!$this->config()->enabled) {
            return;
        }

        // The next request in a long-running process would report these marks against its own start.
        try {
            if (HeaderField::mediaType($response->getHeader('Content-Type')) !== 'text/html') {
                return;
            }

            $report = Profiler::report();
            if ($report !== '') {
                $response->body($response->body . $report);
            }
        } finally {
            Profiler::reset();
        }
    }

    private function config(): Config
    {
        return CoreConfig::extensionConfig(Config::NAME, Config::class);
    }
}
