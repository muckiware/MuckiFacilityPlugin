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
