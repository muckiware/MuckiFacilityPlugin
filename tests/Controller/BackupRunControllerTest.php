<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Controller;

use PHPUnit\Framework\TestCase;

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Controller\BackupRunController;

class BackupRunControllerTest extends TestCase
{
    public function testStatusHealsBeforeReadingMap(): void
    {
        $calls = [];
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('heal')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'heal';
        });
        $tracker->method('statusMap')->willReturnCallback(static function () use (&$calls): array {
            $calls[] = 'statusMap';
            return [];
        });

        (new BackupRunController($tracker))->status();

        self::assertSame(['heal', 'statusMap'], $calls);
    }

    public function testStatusReturnsRunsKeyedByRepository(): void
    {
        $run = [
            'id' => 'run1', 'status' => 'running', 'step' => 'backup', 'stepCurrent' => 1,
            'stepTotal' => 3, 'queuedAt' => 'a', 'startedAt' => 'b', 'finishedAt' => null, 'error' => null,
        ];
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('statusMap')->willReturn(['repo1' => $run]);

        $response = (new BackupRunController($tracker))->status();

        self::assertSame(['runs' => ['repo1' => $run]], json_decode((string) $response->getContent(), true));
    }

    public function testEmptyMapIsJsonObject(): void
    {
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('statusMap')->willReturn([]);

        $response = (new BackupRunController($tracker))->status();

        self::assertSame('{"runs":{}}', $response->getContent());
    }
}
