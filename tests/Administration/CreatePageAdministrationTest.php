<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Administration;

use PHPUnit\Framework\TestCase;

/**
 * The create page only asks for what is needed to create a repository, everything else is set on the detail page.
 */
final class CreatePageAdministrationTest extends TestCase
{
    private const PAGES = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/page/';

    public function testBackupPathsAndRetentionAreOnlySetOnTheDetailPage(): void
    {
        $create = $this->read('muwa-backup-repository-create/muwa-backup-repository-create.html.twig');
        $detail = $this->read('muwa-backup-repository-detail/muwa-backup-repository-detail.html.twig');

        self::assertSame(1, substr_count($create, '<sw-card '));
        foreach (['muwaBackupRepositoryBackupPaths', 'onAddBackupPath', 'muwaBackupRepositoryForget', 'backupRepository.forgetDaily'] as $needle) {
            self::assertStringNotContainsString($needle, $create);
            self::assertStringContainsString($needle, $detail);
        }
        self::assertStringNotContainsString('onAddBackupPath', $this->read('muwa-backup-repository-create/index.js'));
    }

    /** The init route stores 0 for a missing value, a new repository would then have no retention at all. */
    public function testDefaultRetentionIsStillSentToTheInitRoute(): void
    {
        $script = $this->read('muwa-backup-repository-create/index.js');

        foreach (['forgetDaily = 7', 'forgetWeekly = 5', 'forgetMonthly = 12', 'forgetYearly = 35'] as $default) {
            self::assertStringContainsString('this.backupRepository.' . $default . ';', $script);
        }
    }

    private function read(string $path): string
    {
        $content = file_get_contents(self::PAGES . $path);
        self::assertIsString($content, $path);

        return $content;
    }
}
