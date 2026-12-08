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
namespace MuckiFacilityPlugin\tests\Services;

use MuckiFacilityPlugin\Services\BackupRunLogCollector;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

class BackupRunLogCollectorTest extends TestCase
{
    private const ENTRY_PATTERN = '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] (ERROR|CRITICAL): /';

    public function testForwardsEverythingToInnerLogger(): void
    {
        $inner = new class extends AbstractLogger {
            /** @var array<int, array{0: mixed, 1: string, 2: array<mixed>}> */
            public array $records = [];
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $collector = new BackupRunLogCollector($inner);

        $collector->info('outside', ['muwa']);
        $collector->start();
        $collector->error('inside', ['muwa']);

        static::assertSame([['info', 'outside', ['muwa']], ['error', 'inside', ['muwa']]], $inner->records);
    }

    public function testCollectsOnlyErrorsAndAboveWhileStarted(): void
    {
        $collector = new BackupRunLogCollector(new NullLogger());
        $collector->start();
        $collector->info('just info');
        $collector->warning('just a warning');
        $collector->error('backup failed');
        $collector->critical('stats failed');

        $entries = explode("\n\n", $collector->getCollectedErrors());

        static::assertCount(2, $entries);
        static::assertMatchesRegularExpression(self::ENTRY_PATTERN, $entries[0]);
        static::assertStringEndsWith('ERROR: backup failed', $entries[0]);
        static::assertStringEndsWith('CRITICAL: stats failed', $entries[1]);
    }

    public function testNothingIsCollectedOutsideARun(): void
    {
        $collector = new BackupRunLogCollector(new NullLogger());
        $collector->error('before');
        $collector->start();
        $collector->error('during');
        $collector->stop();
        $collector->error('after');

        static::assertStringEndsWith('ERROR: during', $collector->getCollectedErrors());
        static::assertStringNotContainsString('before', $collector->getCollectedErrors());
        static::assertStringNotContainsString('after', $collector->getCollectedErrors());
    }

    public function testStartClearsPreviousRun(): void
    {
        $collector = new BackupRunLogCollector(new NullLogger());
        $collector->start();
        $collector->error('first run');
        $collector->stop();
        $collector->start();
        $collector->error('second run');
        $collector->stop();

        static::assertStringNotContainsString('first run', $collector->getCollectedErrors());
        static::assertStringContainsString('second run', $collector->getCollectedErrors());
    }

    public function testResetStopsAndClears(): void
    {
        $collector = new BackupRunLogCollector(new NullLogger());
        $collector->start();
        $collector->error('run');
        $collector->reset();
        $collector->error('after reset');

        static::assertSame('', $collector->getCollectedErrors());
    }

    public function testSecretsAreMasked(): void
    {
        $collector = new BackupRunLogCollector(new NullLogger());
        $collector->start();
        $collector->error("'restic' 'backup' failed for pw-secret-1");

        $summary = $collector->getCollectedErrors('pw-secret-1', '');

        static::assertStringNotContainsString('pw-secret-1', $summary);
        static::assertStringContainsString('***', $summary);
    }

    public function testInvalidUtf8IsScrubbed(): void
    {
        $collector = new BackupRunLogCollector(new NullLogger());
        $collector->start();
        $collector->error("broken \xC3\x28 output");

        static::assertTrue(mb_check_encoding($collector->getCollectedErrors(), 'UTF-8'));
    }

    public function testLongOutputIsTruncatedWithMarker(): void
    {
        $limited = BackupRunLogCollector::limit(str_repeat('x', 25000));

        static::assertSame(BackupRunLogCollector::MAX_SUMMARY_LENGTH + strlen("\n[truncated]"), mb_strlen($limited));
        static::assertStringEndsWith("\n[truncated]", $limited);
        static::assertSame('short', BackupRunLogCollector::limit('short'));
    }

    public function testMultiLineProcessErrorIsKeptVerbatim(): void
    {
        $message = "The command \"'restic' 'stats' '--json'\" failed.\n\nExit Code: 11(Unknown error)\n\n"
            . "Error Output:\n================\nunable to create lock in backend: repository is already locked exclusively by PID 620\n"
            . 'the `unlock` command can be used to remove stale locks';
        $collector = new BackupRunLogCollector(new NullLogger());
        $collector->start();
        $collector->error($message);

        static::assertStringEndsWith('ERROR: ' . $message, $collector->getCollectedErrors());
    }
}
