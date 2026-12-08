<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2024-2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Entity;

use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;

/**
 * Outcome of one backup run, the data of the Flow Builder events BackupSucceededEvent / BackupFailedEvent.
 * `message` is the short sanitized error, `summary` the restic check output (success) or the collected error log.
 */
final readonly class BackupResult
{
    public function __construct(
        public string $backupRepositoryId,
        public string $backupRepositoryName,
        public BackupRunStatus $status,
        public ?BackupRunSource $source,
        public \DateTimeImmutable $startedAt,
        public \DateTimeImmutable $finishedAt,
        public ?string $message,
        public string $summary = ''
    ) {}
}
