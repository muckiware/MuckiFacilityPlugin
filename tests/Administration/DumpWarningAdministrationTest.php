<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Administration;

use MuckiFacilityPlugin\Services\Backup;
use PHPUnit\Framework\TestCase;

final class DumpWarningAdministrationTest extends TestCase
{
    private const MODULE_PATH = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/';
    private const LIST_JS = 'page/muwa-backup-repository-list/index.js';
    private const LIST_TWIG = 'page/muwa-backup-repository-list/muwa-backup-repository-list.html.twig';
    private const LIST_SCSS = 'page/muwa-backup-repository-list/muwa-backup-repository-list.scss';
    private const WIDGET_JS = 'component/muwa-backup-status-dashboard-widget/index.js';

    public function testWarningPrefixConstantMatchesPhpPrefixInBothFiles(): void
    {
        $prefix = rtrim(Backup::DUMP_INCOMPLETE_PREFIX, ': ');

        foreach ([self::LIST_JS, self::WIDGET_JS] as $file) {
            self::assertStringContainsString(
                "const CHECK_STATUS_WARNING_PREFIX = '" . $prefix . "';",
                $this->read($file),
                $file
            );
        }
    }

    public function testWidgetChecksWarningBeforeErrorPattern(): void
    {
        $widget = $this->read(self::WIDGET_JS);

        $healthy = strpos($widget, 'this.isHealthyCheckStatus(item.checkStatus)');
        $warning = strpos($widget, 'CHECK_STATUS_WARNING_PREFIX)');
        $error = strpos($widget, 'CHECK_STATUS_ERROR_PATTERN.test');

        self::assertIsInt($healthy);
        self::assertIsInt($warning);
        self::assertIsInt($error);
        self::assertTrue($healthy < $warning && $warning < $error);
        self::assertStringContainsString("return 'warning';", substr($widget, $warning, $error - $warning));
    }

    public function testListDefinesWarningCheckAndTemplateUsesItBeforeErrorIcon(): void
    {
        self::assertStringContainsString('isCheckStatusWarning(item) {', $this->read(self::LIST_JS));

        $template = $this->read(self::LIST_TWIG);
        $ok = strpos($template, 'v-if="isCheckStatusOk(item)"');
        $warning = strpos($template, 'v-else-if="isCheckStatusWarning(item)"');
        $error = is_int($warning) ? strpos($template, 'class="is--inactive"', $warning) : false;

        self::assertIsInt($ok);
        self::assertIsInt($warning);
        self::assertIsInt($error);
        self::assertTrue($ok < $warning && $warning < $error);
        self::assertStringContainsString('regular-exclamation-triangle', $template);
        self::assertStringContainsString('.is--warning', $this->read(self::LIST_SCSS));
    }

    public function testWidgetShowsOnlyLabelAndFullCheckStatusInModal(): void
    {
        $widget = $this->read(self::WIDGET_JS);
        $template = $this->read('component/muwa-backup-status-dashboard-widget/muwa-backup-status-dashboard-widget.html.twig');

        // the raw check status text never ends up in the grid cell, only a short label per variant
        self::assertStringNotContainsString('return item.checkStatus;', $widget);
        self::assertStringContainsString('CHECK_STATUS_LABELS[this.checkStatusVariant(item)]', $widget);
        self::assertStringNotContainsString(':title="item.checkStatus', $template);

        // a non-healthy status text is reachable via the "show more" button (modal)
        self::assertStringContainsString('hasCheckStatusDetails(item) {', $widget);
        self::assertStringContainsString('v-if="hasCheckStatusDetails(item)"', $template);
        self::assertStringContainsString(':text="item.checkStatus"', $template);
        self::assertStringContainsString(':show-text="false"', $template);
        self::assertStringContainsString(':max-length="0"', $template);

        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read('snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            foreach (['checkOk', 'checkWarning', 'checkError', 'checkInfo'] as $key) {
                self::assertArrayHasKey($key, $snippets['muwa-backup-repository']['dashboard'], $locale . ' ' . $key);
            }
        }
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(self::MODULE_PATH . $relativePath);
        self::assertIsString($content, $relativePath);

        return $content;
    }
}
