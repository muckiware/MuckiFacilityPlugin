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

    public function testListDefinesUnsortableRunStatusColumnAfterActive(): void
    {
        $component = $this->read('page/muwa-backup-repository-list/index.js');

        $active = strpos($component, "property: 'active'");
        $runStatus = strpos($component, "property: 'backupRunStatus'");
        $checkStatus = strpos($component, "property: 'checkStatus'");

        self::assertIsInt($active);
        self::assertIsInt($runStatus);
        self::assertIsInt($checkStatus);
        self::assertTrue($active < $runStatus && $runStatus < $checkStatus);
        self::assertMatchesRegularExpression(
            "/property: 'backupRunStatus',.*?sortable: false/s",
            substr($component, $runStatus, $checkStatus - $runStatus)
        );
        self::assertStringContainsString("'muwa-backup-repository.list.column-backup-run-status'", $component);
    }

    public function testWarningRunStatusHasVariantAndSnippets(): void
    {
        self::assertStringContainsString("warning: 'warning'", $this->read('page/muwa-backup-repository-list/index.js'));

        $expected = ['de-DE' => 'Mit Warnung', 'en-GB' => 'Completed with warnings'];
        foreach ($expected as $locale => $label) {
            $snippets = json_decode($this->read('snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($label, $snippets['muwa-backup-repository']['run']['status']['warning'], $locale);
            self::assertStringContainsString('{warning}', $snippets['muwa-backup-repository']['notification']['backupDumpIncomplete']);
        }
    }

    public function testPollingUsesStatusEndpointAndAdaptiveInterval(): void
    {
        $component = $this->read('page/muwa-backup-repository-list/index.js');

        self::assertStringContainsString('/_action/muwa/backup/runs/status', $component);
        self::assertStringContainsString('RUN_POLL_ACTIVE_MS = 5000', $component);
        self::assertStringContainsString('RUN_POLL_IDLE_MS = 30000', $component);
        self::assertStringContainsString("ACTIVE_RUN_STATUSES = ['waiting', 'running']", $component);
        self::assertStringContainsString('document.hidden', $component);
        self::assertStringContainsString('visibilitychange', $component);
        self::assertStringContainsString('beforeUnmount', $component);
    }

    public function testPollingDoesNotReloadEntityListOnEveryTick(): void
    {
        $component = $this->read('page/muwa-backup-repository-list/index.js');

        $start = strpos($component, 'loadRunStatus() {');
        self::assertIsInt($start);
        $end = strpos($component, 'applyRunStatus(runs) {', $start);
        self::assertIsInt($end);
        self::assertStringNotContainsString('this.getList()', substr($component, $start, $end - $start));

        // the transition handler reloads the list
        $apply = strpos($component, 'applyRunStatus(runs) {');
        self::assertIsInt($apply);
        self::assertStringContainsString('this.getList()', substr($component, $apply, 1200));
    }

    public function testTemplateUsesSwLabelPillAndStepLine(): void
    {
        $template = $this->read('page/muwa-backup-repository-list/muwa-backup-repository-list.html.twig');

        self::assertStringContainsString('#column-backupRunStatus="{ item }"', $template);
        self::assertStringContainsString('<sw-label', $template);
        self::assertStringContainsString('getRunVariant(', $template);
        self::assertStringContainsString('formatRunStep(', $template);
    }

    public function testRunSnippetsExistInBothLanguages(): void
    {
        $statuses = ['waiting', 'running', 'succeeded', 'failed', 'skipped', 'aborted'];
        $steps = ['queued', 'waiting_for_lock', 'pre_command', 'db_dump', 'db_upload', 'files', 'check', 'snapshots', 'post_command'];

        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read('snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            $module = $snippets['muwa-backup-repository'];

            self::assertArrayHasKey('column-backup-run-status', $module['list'], $locale);
            foreach ($statuses as $status) {
                self::assertArrayHasKey($status, $module['run']['status'], $locale . ' ' . $status);
            }
            foreach ($steps as $step) {
                self::assertArrayHasKey($step, $module['run']['step'], $locale . ' ' . $step);
            }
            self::assertStringContainsString('{current}', $module['run']['step']['files'], $locale);
            self::assertStringContainsString('{total}', $module['run']['step']['files'], $locale);
        }
    }

    public function testStepSnippetUsesTInsteadOfTc(): void
    {
        $component = $this->read('page/muwa-backup-repository-list/index.js');

        self::assertStringContainsString("this.\$t('muwa-backup-repository.run.step.files'", $component);
        self::assertStringNotContainsString("\$tc('muwa-backup-repository.run.", $component);
    }

    public function testStepLineOnlyForActiveRunsAndErrorModalForFinishedRuns(): void
    {
        $template = $this->read('page/muwa-backup-repository-list/muwa-backup-repository-list.html.twig');
        $component = $this->read('page/muwa-backup-repository-list/index.js');

        self::assertStringContainsString('v-if="isRunActive(getRun(item)) && getRun(item).step"', $template);
        self::assertStringNotContainsString("status === 'failed'", $template);
        self::assertStringContainsString('isRunActive(run) {', $component);

        // the error message of a finished run is only reachable via the "show more" button (modal)
        $start = strpos($template, '<muwa-long-text');
        self::assertIsInt($start);
        $end = strpos($template, '</muwa-long-text>', $start);
        self::assertIsInt($end);
        $longText = substr($template, $start, $end - $start);
        self::assertStringContainsString('v-if="!isRunActive(getRun(item)) && getRun(item).error"', $longText);
        self::assertStringContainsString(':text="getRun(item).error"', $longText);
        self::assertStringContainsString(':show-text="false"', $longText);
        self::assertStringContainsString(':max-length="0"', $longText);
        self::assertStringNotContainsString('{{ getRun(item).error }}', $template);
    }

    public function testFinishedAtIsShownInModalOnlyNotInGridCell(): void
    {
        $template = $this->read('page/muwa-backup-repository-list/muwa-backup-repository-list.html.twig');
        $longTextTemplate = $this->read('component/muwa-long-text/muwa-long-text.html.twig');

        self::assertStringContainsString('#modal-before', $template);
        self::assertStringContainsString("'muwa-backup-repository.run.finishedAt'", $template);
        self::assertStringNotContainsString('muwa-backup-repository-list__run-date', $template);
        self::assertStringContainsString('<slot name="modal-before"></slot>', $longTextTemplate);

        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read('snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertStringContainsString('{date}', $snippets['muwa-backup-repository']['run']['finishedAt'], $locale);
        }
    }

    public function testFilesStepDecidesOnTotalAndPassesZeroCurrent(): void
    {
        $component = $this->read('page/muwa-backup-repository-list/index.js');

        self::assertStringContainsString("run.step === 'files' && run.stepTotal)", $component);
        self::assertStringNotContainsString('run.stepCurrent && run.stepTotal', $component);
        self::assertStringContainsString('current: run.stepCurrent ?? 0', $component);
    }

    public function testGetListRespectsListingSortingAndPaging(): void
    {
        $component = $this->read('page/muwa-backup-repository-list/index.js');

        $start = strpos($component, 'getList() {');
        self::assertIsInt($start);
        $body = substr($component, $start, 1500);
        self::assertStringContainsString('criteria.setPage(this.page)', $body);
        self::assertStringContainsString('criteria.setLimit(this.limit)', $body);
        self::assertStringContainsString("Criteria.sort(this.sortBy || 'createdAt', this.sortBy ? this.sortDirection : 'DESC')", $body);
        self::assertStringContainsString("addAssociation('backupRepositoryChecks')", $body);
        self::assertStringContainsString("addAssociation('schedule')", $body);
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(self::MODULE_PATH . $relativePath);
        self::assertIsString($content, $relativePath);

        return $content;
    }
}
