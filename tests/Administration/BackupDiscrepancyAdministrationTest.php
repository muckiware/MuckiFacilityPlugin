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
namespace MuckiFacilityPlugin\tests\Administration;

use PHPUnit\Framework\TestCase;

final class BackupDiscrepancyAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/';

    public function testThresholdsOfTheRepositoryCanBeSetAndCleared(): void
    {
        $template = $this->read('page/muwa-backup-repository-detail/muwa-backup-repository-detail.html.twig');

        foreach (['runtimeDiscrepancyThreshold', 'storageDiscrepancyThreshold'] as $property) {
            self::assertSame(1, preg_match('#<sw-number-field[^>]*v-model:value="backupRepository\.' . $property . '"[^>]*/>#s', $template, $field), $property);
            // an empty field means "use the global setting", 0 is a valid threshold
            self::assertStringContainsString('allow-empty', $field[0]);
            self::assertStringContainsString(':min="0"', $field[0]);
        }
    }

    public function testTextsExistInBothLanguages(): void
    {
        $template = $this->read('page/muwa-backup-repository-detail/muwa-backup-repository-detail.html.twig');
        preg_match_all("/muwa-backup-repository\.discrepancy\.(\w+)/", $template, $matches);
        self::assertNotEmpty($matches[1]);
        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read('snippet/' . $locale . '.json'), true, 512, \JSON_THROW_ON_ERROR);
            foreach ($matches[1] as $key) {
                self::assertIsString($snippets['muwa-backup-repository']['discrepancy'][$key] ?? null, $locale . ': ' . $key);
            }
        }
    }

    private function read(string $path): string
    {
        $content = file_get_contents(self::MODULE . $path);
        self::assertIsString($content, $path);

        return $content;
    }
}
