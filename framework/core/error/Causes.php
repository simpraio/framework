<?php

declare(strict_types=1);

namespace core\error;

use core\ErrorHandler;
use Throwable;

/** What an exception wraps: a wrapper's message is generic by design, and the cause is in the chain. */
final class Causes
{
    /**
     * The log context entry naming the nearest $limit exceptions $e wraps, outermost first; none when it wraps nothing.
     *
     * @return array{previous?: list<string>}
     */
    public static function context(Throwable $e, int $limit): array
    {
        $causes = [];
        for ($cause = $e->getPrevious(); $cause !== null && count($causes) < $limit; $cause = $cause->getPrevious()) {
            $causes[] = ErrorHandler::describe($cause);
        }

        return $causes === [] ? [] : ['previous' => $causes];
    }
}
