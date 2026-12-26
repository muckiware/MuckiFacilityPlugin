<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Administration;

use PHPUnit\Framework\TestCase;

final class BackupSourcePathFieldAdministrationTest extends TestCase
{
    private const MODULE_PATH = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/';
    private const FIELD = 'component/muwa-backup-repository-path-field/';

    public function testOnlyBackupPathFieldsAskForTheReadAccessOfRestic(): void
    {
        foreach (['create' => 0, 'detail' => 1] as $page => $expectedSources) {
            $template = $this->read(sprintf('page/muwa-backup-repository-%1$s/muwa-backup-repository-%1$s.html.twig', $page));
            preg_match_all('#<muwa-backup-repository-path-field.*?/>#s', $template, $fields);

            $sources = array_filter($fields[0], static fn (string $field): bool => preg_match('/\sbackup-source\s/', $field) === 1);
            self::assertCount($expectedSources, $sources, $page);
            foreach ($sources as $source) {
                self::assertStringContainsString('item.backupPath', $source, $page);
            }
        }
    }

    public function testFieldSendsTheFlagAndSelectsFoldersOnlyResticCanRead(): void
    {
        $component = $this->read(self::FIELD . 'index.js');

        self::assertStringContainsString('backupSource: this.backupSource', $component);
        self::assertStringContainsString('directory.backupReadable', $component);
    }

    public function testFieldExplainsFoldersOnlyResticCanRead(): void
    {
        $template = $this->read(self::FIELD . 'muwa-backup-repository-path-field.html.twig');
        self::assertStringContainsString('pathField.backupReadable', $template);
        self::assertStringContainsString('pathField.notBrowsable', $template);

        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read('snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertNotEmpty($snippets['muwa-backup-repository']['pathField']['backupReadable'] ?? null, $locale);
            self::assertNotEmpty($snippets['muwa-backup-repository']['pathField']['notBrowsable'] ?? null, $locale);
        }
    }

    private function read(string $file): string
    {
        return (string) file_get_contents(self::MODULE_PATH . $file);
    }
}
