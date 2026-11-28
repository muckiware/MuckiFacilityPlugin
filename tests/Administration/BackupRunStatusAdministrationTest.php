<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Administration;

use PHPUnit\Framework\TestCase;

final class BackupRunStatusAdministrationTest extends TestCase
{
    private const MODULE_PATH = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/';

    public function testDetailPageShowsAlreadyQueuedMessage(): void
    {
        $component = $this->read('page/muwa-backup-repository-detail/index.js');

        self::assertStringContainsString("'MUWA_BACKUP_ALREADY_QUEUED'", $component);
        self::assertStringContainsString('create.backupAlreadyQueued', $component);

        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read('snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('backupAlreadyQueued', $snippets['muwa-backup-repository']['create'], $locale);
        }
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(self::MODULE_PATH . $relativePath);
        self::assertIsString($content, $relativePath);

        return $content;
    }
}
