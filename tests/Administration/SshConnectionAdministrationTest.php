<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Administration;

use PHPUnit\Framework\TestCase;

final class SshConnectionAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/';
    private const DETAIL = 'page/muwa-ssh-connection-detail/';

    private function read(string $relativePath): string
    {
        $content = file_get_contents(self::MODULE . $relativePath);
        self::assertIsString($content);

        return $content;
    }

    private function detailTemplate(): string
    {
        return $this->read(self::DETAIL . 'muwa-ssh-connection-detail.html.twig');
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function flattenKeys(array $data, string $prefix = ''): array
    {
        $keys = [];
        foreach ($data as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value)) {
                array_push($keys, ...$this->flattenKeys($value, $path . '.'));
                continue;
            }
            $keys[] = $path;
        }
        sort($keys);

        return $keys;
    }

    public function testComponentsAndRoutesAreRegistered(): void
    {
        $index = $this->read('index.js');

        foreach (['muwa-ssh-connection-list', 'muwa-ssh-connection-detail'] as $page) {
            self::assertStringContainsString(
                "Shopware.Component.register('" . $page . "', () => import('./page/" . $page . "'))",
                $index
            );
        }
        self::assertStringContainsString(
            "Shopware.Component.register('muwa-ssh-connection-select', () => import('./component/muwa-ssh-connection-select'))",
            $index
        );
        self::assertStringContainsString('sshConnectionCreate: {', $index);
        self::assertStringContainsString('sshConnectionDetail: {', $index);
        self::assertStringContainsString("path: 'ssh-connection/create'", $index);
        self::assertStringContainsString("path: 'ssh-connection/detail/:id'", $index);
    }

    public function testListPageHasSshConnectionTab(): void
    {
        $template = $this->read('page/muwa-backup-repository-list/muwa-backup-repository-list.html.twig');

        self::assertStringContainsString('key="sshConnectionList"', $template);
        self::assertStringContainsString("params: { tab: 'sshConnectionList' }", $template);
        self::assertStringContainsString("<muwa-ssh-connection-list\n", $template);
        self::assertStringContainsString("v-if=\"tab === 'sshConnectionList'\"", $template);
        self::assertStringContainsString('muwa.backup.repository.sshConnectionCreate', $template);
        self::assertStringContainsString('muwa-backup-repository.sshConnection.createButton', $template);
    }

    public function testListGuardsDeleteByUsage(): void
    {
        $component = $this->read('page/muwa-ssh-connection-list/index.js');
        $template = $this->read('page/muwa-ssh-connection-list/muwa-ssh-connection-list.html.twig');

        self::assertStringContainsString("create('muwa_ssh_connection')", $component);
        self::assertStringContainsString("Criteria.equals('sshConnectionId', item.id)", $component);
        self::assertStringContainsString('muwa-backup-repository.sshConnection.deleteInUse', $component);
        self::assertStringContainsString("acl.can('muwa_backup_repository.deleter')", $template);
        self::assertStringContainsString('muwa.backup.repository.sshConnectionDetail', $template);
    }

    public function testSelectEmitsModelValueAndFollowsVersionPattern(): void
    {
        $component = $this->read('component/muwa-ssh-connection-select/index.js');
        $template = $this->read('component/muwa-ssh-connection-select/muwa-ssh-connection-select.html.twig');

        self::assertStringContainsString("emits: ['update:modelValue']", $component);
        self::assertStringContainsString('modelValue: {', $component);
        self::assertStringContainsString('disabled: {', $component);
        self::assertStringContainsString('{ id: connection.id, name: label, value: connection.id, label }', $component);
        self::assertSame(1, substr_count($template, 'v-if="isV6700"'));
        self::assertSame(1, substr_count($template, 'v-if="isV6600 && !isV6700"'));
        self::assertStringContainsString('v-model="selectedValue"', $template);
        self::assertStringContainsString('v-model:value="selectedValue"', $template);
        self::assertStringNotContainsString('<option', $template);
    }

    public function testDetailPageUsesActionRoutesAndVersionPattern(): void
    {
        $component = $this->read(self::DETAIL . 'index.js');
        $template = $this->detailTemplate();

        self::assertStringContainsString("'/_action/muwa/ssh-connection/save'", $component);
        self::assertStringContainsString("'/_action/muwa/ssh-connection/scan-host-key'", $component);
        self::assertStringContainsString("'/_action/muwa/ssh-connection/test'", $component);
        self::assertSame(1, substr_count($template, 'v-if="isV6700"'));
        self::assertSame(1, substr_count($template, 'v-if="isV6600 && !isV6700"'));
        self::assertStringNotContainsString('$listeners', $template . $component);
        self::assertStringNotContainsString('slot="', $template);
        self::assertDoesNotMatchRegularExpression('/\$tc\([^()]*,[^()]*,/', $template . $component);
    }

    public function testDetailPageHasNoHelpTextInsideModal(): void
    {
        $template = $this->detailTemplate();

        self::assertSame(1, substr_count($template, '<sw-modal'));
        $start = (int) strpos($template, '<sw-modal');
        $modal = substr($template, $start, (int) strpos($template, '</sw-modal>', $start) - $start);
        self::assertStringContainsString('fingerprint', $modal);
        self::assertStringNotContainsString(':help-text', $modal);
        self::assertStringNotContainsString('<sw-textarea-field', $modal);
    }

    public function testDetailPageTextareaOnlyUsesUpdateModelValue(): void
    {
        $template = $this->detailTemplate();

        self::assertStringContainsString('<sw-textarea-field', $template);
        self::assertStringContainsString('@update:model-value', $template);
        self::assertStringContainsString(':model-value="privateKey"', $template);
        self::assertStringContainsString('@update:value="privateKey = $event"', $template);
        self::assertStringNotContainsString('v-model="privateKey"', $template);
    }

    public function testPrivateKeyIsWriteOnly(): void
    {
        $component = $this->read(self::DETAIL . 'index.js');
        $template = $this->detailTemplate();

        self::assertDoesNotMatchRegularExpression('/(entity|connection)\.privateKey\b(?!Source)/', $component . $template);
        self::assertStringContainsString('privateKey: this.privateKey,', $component);
        self::assertStringContainsString('muwa-backup-repository.sshConnection.keyKeepPlaceholder', $component . $template);

        $watchStart = strpos($component, "'connection.privateKeySource'(");
        self::assertNotFalse($watchStart, 'watcher on connection.privateKeySource missing');
        $watcher = substr($component, $watchStart, (int) strpos($component, '},', $watchStart) - $watchStart);
        self::assertStringContainsString("this.privateKey = '';", $watcher);
    }

    public function testHostKeyConfirmationFlow(): void
    {
        $component = $this->read(self::DETAIL . 'index.js');
        $template = $this->detailTemplate();

        self::assertStringContainsString('onClickScanHostKey', $template);
        self::assertStringContainsString('onConfirmHostKey', $template);
        self::assertStringContainsString('key.fingerprint', $template);
        self::assertStringContainsString('key.type', $template);
        self::assertStringContainsString('response.data?.success', $component);
        self::assertStringContainsString('hostKeyMismatch', $component);
        self::assertStringContainsString('muwa-backup-repository.sshConnection.testMismatchMessage', $component);
        // a changed target invalidates a pending confirmation
        self::assertStringContainsString("'connection.host'", $component);
    }

    public function testAclMapsSshConnectionPrivileges(): void
    {
        $acl = $this->read('acl/index.js');

        foreach (['read', 'update', 'create', 'delete'] as $action) {
            self::assertSame(1, substr_count($acl, "'muwa_ssh_connection:" . $action . "'"));
        }
    }

    public function testSnippetsExistInBothLanguages(): void
    {
        $de = json_decode($this->read('snippet/de-DE.json'), true, 512, JSON_THROW_ON_ERROR);
        $en = json_decode($this->read('snippet/en-GB.json'), true, 512, JSON_THROW_ON_ERROR);
        $deBlock = $de['muwa-backup-repository']['sshConnection'] ?? [];
        $enBlock = $en['muwa-backup-repository']['sshConnection'] ?? [];

        self::assertNotSame([], $deBlock);
        self::assertSame($this->flattenKeys($deBlock), $this->flattenKeys($enBlock));
        foreach ([$deBlock, $enBlock] as $block) {
            array_walk_recursive($block, static fn (mixed $value) => self::assertNotSame('', $value));
            self::assertStringContainsString('{names}', $block['deleteInUse']);
            self::assertStringContainsString('MUWA_SSH_', $block['keySourceHelpText']);
            self::assertStringContainsString('var/secrets', $block['keySourceHelpText']);
        }
    }

    public function testNoUsedSnippetKeyIsMissing(): void
    {
        $de = json_decode($this->read('snippet/de-DE.json'), true, 512, JSON_THROW_ON_ERROR);
        $known = $this->flattenKeys($de['muwa-backup-repository']['sshConnection'] ?? []);
        $sources = $this->read(self::DETAIL . 'index.js') . $this->detailTemplate()
            . $this->read('page/muwa-ssh-connection-list/index.js')
            . $this->read('page/muwa-ssh-connection-list/muwa-ssh-connection-list.html.twig')
            . $this->read('component/muwa-ssh-connection-select/index.js')
            . $this->read('component/muwa-ssh-connection-select/muwa-ssh-connection-select.html.twig')
            . $this->read('page/muwa-backup-repository-list/muwa-backup-repository-list.html.twig');

        preg_match_all('/muwa-backup-repository\.sshConnection\.([A-Za-z0-9_.]+)/', $sources, $matches);
        self::assertNotSame([], $matches[1]);
        foreach (array_unique($matches[1]) as $key) {
            if (str_ends_with($key, '.')) {
                continue; // dynamic key, e.g. keySources.${source}
            }
            self::assertContains($key, $known, 'missing snippet ' . $key);
        }
    }
}
