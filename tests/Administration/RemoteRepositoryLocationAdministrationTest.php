<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Administration;

use PHPUnit\Framework\TestCase;

/**
 * Location choice (local | sftp | s3) on the create page and in the takeover modal, location display in list,
 * dashboard and detail page, mirror section only for local repositories.
 */
final class RemoteRepositoryLocationAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/';

    public function testCreatePageHasLocationChoiceBeforeThePathAndBrowserOnlyForLocal(): void
    {
        $twig = $this->read('page/muwa-backup-repository-create/muwa-backup-repository-create.html.twig');
        $script = $this->read('page/muwa-backup-repository-create/index.js');

        foreach (["'local'", "'sftp'", "'s3'"] as $location) {
            self::assertStringContainsString($location, $script);
        }
        self::assertStringContainsString('locationOptions', $twig);
        $this->assertLocationChoiceComesBeforePathField($twig);
        $this->assertBrowserOnlyForLocal($twig);
        self::assertStringContainsString('muwa-ssh-connection-select', $twig);
        self::assertStringContainsString('muwa-s3-connection-select', $twig);
        self::assertStringContainsString(':allow-none="false"', $twig);
        self::assertStringContainsString(':location-type="backupRepository.locationType"', $twig);
        foreach (['locationType', 'sshConnectionId', 's3ConnectionId', 's3Bucket'] as $field) {
            self::assertStringContainsString($field, $script);
        }
    }

    public function testAddModalHasLocationChoiceBeforeThePathAndBrowserOnlyForLocal(): void
    {
        $twig = $this->read('component/muwa-backup-repository-add-modal/muwa-backup-repository-add-modal.html.twig');
        $script = $this->read('component/muwa-backup-repository-add-modal/index.js');

        $this->assertLocationChoiceComesBeforePathField($twig);
        $this->assertBrowserOnlyForLocal($twig);
        foreach (['locationType', 'sshConnectionId', 's3ConnectionId', 's3Bucket'] as $field) {
            self::assertStringContainsString($field, $script);
        }
        self::assertStringNotContainsString(':help-text="$t(\'muwa-backup-repository.location', $twig);
    }

    public function testPathFieldSendsLocationTypeToTheDumpPathCheck(): void
    {
        $script = $this->read('component/muwa-backup-repository-path-field/index.js');

        self::assertStringContainsString('locationType', $script);
        self::assertMatchesRegularExpression('/locationType:\s*this\.locationType/', $script);
    }

    public function testFormatLocationHelperIsUsedInListAndWidget(): void
    {
        $helper = $this->read('helper/format-location.js');
        self::assertStringContainsString('export default function formatLocation', $helper);
        self::assertStringContainsString('SSH ·', $helper . $this->read('snippet/en-GB.json'));

        foreach (['page/muwa-backup-repository-list/index.js', 'component/muwa-backup-status-dashboard-widget/index.js'] as $file) {
            $script = $this->read($file);
            self::assertStringContainsString("helper/format-location", $script);
            self::assertStringContainsString("addAssociation('sshConnection')", $script);
        }
        self::assertStringContainsString('column-location', $this->read('page/muwa-backup-repository-list/muwa-backup-repository-list.html.twig'));
        self::assertStringContainsString('column-location', $this->read('component/muwa-backup-status-dashboard-widget/muwa-backup-status-dashboard-widget.html.twig'));
    }

    public function testMirrorSectionOfDetailPageIsOnlyShownForLocalRepositories(): void
    {
        $twig = $this->read('page/muwa-backup-repository-detail/muwa-backup-repository-detail.html.twig');

        self::assertMatchesRegularExpression(
            '/positionIdentifier="muwaBackupRepositoryMirror"\s+v-if="[^"]*isLocalRepository[^"]*"/',
            $twig
        );
        self::assertStringContainsString('isLocalRepository', $this->read('page/muwa-backup-repository-detail/index.js'));
        self::assertStringContainsString('location-type="backupRepository.locationType"', str_replace(':location-type', 'location-type', $twig));
    }

    public function testErrorCodeSnippetsExistInBothLanguages(): void
    {
        foreach (['de-DE', 'en-GB'] as $language) {
            $snippets = json_decode($this->read('snippet/' . $language . '.json'), true, 512, JSON_THROW_ON_ERROR);
            $root = $snippets['muwa-backup-repository'];

            self::assertArrayHasKey('MUWA_TAKEOVER_TARGET_OVERLAP', $root['takeover']['errors']);
            self::assertStringContainsString('{repositoryName}', $root['takeover']['errors']['MUWA_TAKEOVER_TARGET_OVERLAP']);
            self::assertArrayHasKey('MUWA_TAKEOVER_INVALID_LOCATION', $root['takeover']['errors'], $language);
            self::assertArrayNotHasKey('MUWA_INVALID_REPOSITORY_LOCATION', $root['takeover']['errors'], $language);
            foreach (['MUWA_INVALID_REPOSITORY_LOCATION', 'MUWA_REMOTE_TARGET_OVERLAP'] as $code) {
                self::assertArrayHasKey($code, $root['create']['errors'], $language);
            }
            self::assertArrayHasKey('MUWA_REMOTE_TARGET_OVERLAP', $root['takeover']['errors'], $language);
            self::assertStringContainsString('{repositoryName}', $root['create']['errors']['MUWA_REMOTE_TARGET_OVERLAP']);
            self::assertArrayHasKey('location', $root);
        }
    }

    public function testLocationSnippetKeysAreIdenticalInBothLanguages(): void
    {
        $keys = static function (string $json): array {
            $flat = [];
            $walk = static function (array $node, string $prefix) use (&$walk, &$flat): void {
                foreach ($node as $key => $value) {
                    is_array($value) ? $walk($value, $prefix . $key . '.') : $flat[] = $prefix . $key;
                }
            };
            $walk(json_decode($json, true, 512, JSON_THROW_ON_ERROR), '');
            sort($flat);

            return $flat;
        };

        self::assertSame($keys($this->read('snippet/de-DE.json')), $keys($this->read('snippet/en-GB.json')));
    }

    public function testS3SelectCanHideTheNoMirroringOption(): void
    {
        $script = $this->read('component/muwa-s3-connection-select/index.js');

        self::assertStringContainsString('allowNone', $script);
    }

    private function assertLocationChoiceComesBeforePathField(string $twig): void
    {
        $choice = strpos($twig, 'locationOptions');
        $path = strpos($twig, 'repositoryPath');
        self::assertNotFalse($choice);
        self::assertNotFalse($path);
        self::assertLessThan($path, $choice);
        // both sw-select-field branches (6.7: v-model, 6.6: v-model:value)
        self::assertStringContainsString('v-model="locationType"', str_replace('backupRepository.locationType', 'locationType', $twig));
        self::assertStringContainsString('v-model:value="locationType"', str_replace('backupRepository.locationType', 'locationType', $twig));
    }

    private function assertBrowserOnlyForLocal(string $twig): void
    {
        self::assertMatchesRegularExpression('/<muwa-backup-repository-path-field[^>]*v-if="[^"]*ocationType === \'local\'"[^>]*repositoryPath|<muwa-backup-repository-path-field\s+v-if="[^"]*ocationType === \'local\'"/s', $twig);
        self::assertMatchesRegularExpression('/<sw-text-field[^>]*v-model:value="(backupRepository\.)?repositoryPath"/s', $twig);
    }

    private function read(string $path): string
    {
        $content = file_get_contents(self::MODULE . $path);
        self::assertIsString($content, $path);

        return $content;
    }
}
