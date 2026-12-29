<?php

declare(strict_types=1);

namespace core\config\dto;

use core\config\Cast;
use core\config\Map;

final readonly class Log
{
    /**
     * @var non-empty-list<string>
     */
    private const array LEVELS = ['debug', 'info', 'warning', 'error'];

    /** @param list<string> $redactKeys */
    public function __construct(
        public string $level,
        public bool $rotateDaily,
        public int $retentionDays,
        public array $redactKeys,
        public bool $redactSecrets,
    ) {
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        return new self(
            level: Cast::oneOf($raw['level'] ?? null, 'log.level', self::LEVELS, 'warning'),
            rotateDaily: Cast::bool($raw['rotate_daily'] ?? null, 'log.rotate_daily', true),
            retentionDays: Cast::atLeast($raw['retention_days'] ?? null, 'log.retention_days', minimum: 0, default: 14),
            redactKeys: Map::lowerStringList($raw, 'redact_keys', 'log.redact_keys'),
            redactSecrets: Cast::bool($raw['redact_secrets'] ?? null, 'log.redact_secrets', true),
        );
    }
}
