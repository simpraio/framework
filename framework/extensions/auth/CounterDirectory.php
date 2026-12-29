<?php

declare(strict_types=1);

namespace extensions\auth;

use core\tools\Directory;
use core\tools\Silently;
use RuntimeException;

/**
 * File counters are checked even with APCu enabled. On POSIX, refuse links, group/other-writable
 * directories and foreign owners, so other accounts cannot plant or reset counters. Windows requires
 * deployment-managed ACLs instead. The account's uid is in the name, so sites running under different
 * accounts can share a temp directory.
 */
final class CounterDirectory
{
    /** @var string|null the directory, once checked in this request */
    private static ?string $path = null;

    public static function path(): string
    {
        if (self::$path !== null) {
            return self::$path;
        }
        $euid = DIRECTORY_SEPARATOR === '/' ? self::effectiveUid() : null;
        $dir = sys_get_temp_dir() . '/simpra-auth-rl' . ($euid === null ? '' : "-{$euid}");
        Directory::ensure($dir, 0o700, 'AUTH_RATE_LIMIT_FILE_FAILED');
        if (DIRECTORY_SEPARATOR === '/' && !self::isPrivate($dir, $euid)) {
            throw new RuntimeException("AUTH_RATE_LIMIT_DIRECTORY_NOT_PRIVATE: {$dir}");
        }

        return self::$path = $dir;
    }

    private static function isPrivate(string $dir, ?int $euid): bool
    {
        clearstatcache(true, $dir);
        $mode = Silently::call(static fn(): int|false => fileperms($dir));
        if (is_link($dir) || $mode === false || ($mode & 0o022) !== 0) {
            return false;
        }

        return $euid !== null && Silently::call(static fn(): int|false => fileowner($dir)) === $euid;
    }

    /** ext-posix is optional: without it, the owner of a file this process just created is its user. */
    private static function effectiveUid(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        $probe = Silently::call(static fn() => tmpfile());
        if ($probe === false) {
            return null;
        }
        $stat = fstat($probe);
        fclose($probe);

        return $stat === false ? null : $stat['uid'];
    }
}
