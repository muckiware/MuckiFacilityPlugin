<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Administration;

use PHPUnit\Framework\TestCase;

final class ExcludePatternsAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/';
    private const DETAIL = 'page/muwa-backup-repository-detail/';

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content);

        return $content;
    }

    public function testDetailPageHasExcludePatternsCard(): void
    {
        $template = $this->read(self::MODULE . self::DETAIL . 'muwa-backup-repository-detail.html.twig');

        self::assertStringContainsString('positionIdentifier="muwaBackupRepositoryExcludePatterns"', $template);
        self::assertMatchesRegularExpression('/<sw-textarea-field[^>]*name="excludePatterns"/s', $template);
        // 6.7 textareas only emit update:modelValue, 6.6 emits update:value
        self::assertStringContainsString('@update:model-value="excludePatternsText = $event"', $template);
        self::assertStringContainsString('@update:value="excludePatternsText = $event"', $template);
    }

    public function testTextIsConvertedToAListOnSaveAndValidated(): void
    {
        $script = $this->read(self::MODULE . self::DETAIL . 'index.js');

        self::assertStringContainsString("excludePatternsText: ''", $script);
        self::assertStringContainsString('this.backupRepository.excludePatterns = this.parseExcludePatterns(this.excludePatternsText);', $script);
        self::assertStringContainsString("this.excludePatternsText = Array.isArray(entity.excludePatterns) ? entity.excludePatterns.join('\\n') : '';", $script);
        self::assertStringContainsString("pattern.startsWith('-')", $script);
    }

    public function testValidationToleratesAnEmptyJsonColumn(): void
    {
        $script = $this->read(self::MODULE . self::DETAIL . 'index.js');

        // exclude_patterns = NULL arrives as null; calling find() on it made "start backup" and
        // "restore" fail silently with a TypeError before any request was sent
        self::assertStringNotContainsString('this.backupRepository.excludePatterns.find(', $script);
        self::assertStringContainsString(
            'const excludePatterns = Array.isArray(this.backupRepository.excludePatterns) ? this.backupRepository.excludePatterns : [];',
            $script
        );
    }

    public function testValidationLogsFailuresAndUnexpectedErrors(): void
    {
        $script = $this->read(self::MODULE . self::DETAIL . 'index.js');

        // every failed check is logged with repository id and reason, never the whole entity
        self::assertStringContainsString("this.logValidationFailure('internalNameMissing');", $script);
        self::assertStringContainsString("this.logValidationFailure('excludePatternOptionLike', { pattern: optionLike });", $script);
        self::assertStringContainsString("console.warn('[MuckiFacility] Backup repository validation failed', {", $script);
        // an exception inside the checks is logged and stops the action visibly instead of silently
        self::assertStringContainsString("console.error('[MuckiFacility] Backup repository validation threw an error', {", $script);
        self::assertStringContainsString("this.\$t('muwa-backup-repository.detail.validationErrorMessage')", $script);

        foreach (['de-DE', 'en-GB'] as $locale) {
            $data = json_decode($this->read(self::MODULE . 'snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertNotEmpty($data['muwa-backup-repository']['detail']['validationErrorTitle']);
            self::assertNotEmpty($data['muwa-backup-repository']['detail']['validationErrorMessage']);
        }
    }

    public function testSnippets(): void
    {
        foreach (['de-DE' => 'Ausschlussmuster', 'en-GB' => 'Exclude patterns'] as $locale => $title) {
            $data = json_decode($this->read(self::MODULE . 'snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            $excludes = $data['muwa-backup-repository']['excludePatterns'];
            self::assertSame($title, $excludes['title']);
            self::assertNotEmpty($excludes['description']);
            self::assertNotEmpty($excludes['label']);
            self::assertNotEmpty($excludes['errorOptionLikeTitle']);
            self::assertStringContainsString('{pattern}', $excludes['errorOptionLikeMessage']);
        }
    }
}
