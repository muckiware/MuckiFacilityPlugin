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
namespace MuckiFacilityPlugin\tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;

use MuckiRestic\Library\CommandLine\SftpRepository;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Controller\InitBackupRepositoryController;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;
use MuckiFacilityPlugin\Exception\RemoteLocationException;
use MuckiFacilityPlugin\Schedule\BackupExecution;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Content\SshConnectionRepository;
use MuckiFacilityPlugin\Services\Crypto\SecretCipher;
use MuckiFacilityPlugin\Services\ManageRepository;
use MuckiFacilityPlugin\Services\Remote\RemoteCredentialFiles;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationValidator;
use MuckiFacilityPlugin\Services\RestoreSnapshot;
use MuckiFacilityPlugin\tests\TestCaseBase\Defaults as TestCaseBaseDefaults;

/**
 * SFTP repositories end to end through the plugin services (init -> backup -> snapshots -> restore -> forget) with
 * the real restic binary shipped with the plugin (no installed restic needed). ssh is replaced by the fake scripts of
 * the library (muckiware/restic, tests/Fixtures), put first in PATH:
 *
 * - Fixtures/sftp/ssh serves the local file system with OpenSSH's sftp-server instead of connecting. It does not
 *   check host keys. The lifecycle test is skipped without sftp-server (Debian/Ubuntu: openssh-sftp-server; in
 *   ddev: `webimage_extra_packages: [openssh-sftp-server]`).
 * - Fixtures/sshprobe/ssh emulates OpenSSH's StrictHostKeyChecking against the `UserKnownHostsFile` restic passes
 *   on: the wrong-host-key run uses it, so it needs no sftp-server.
 *
 * Review Focus 1, 2: the stored run error, the result mail message/summary and the admin notifications contain
 * neither the private key nor a credential path (`var/muwa-remote/`).
 */
class RemoteSftpRepositoryTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const SFTP_SERVER_CANDIDATES = [
        '/usr/lib/openssh/sftp-server',
        '/usr/lib/sftp-server',
        '/usr/libexec/sftp-server',
        '/usr/libexec/openssh/sftp-server',
    ];
    private const SFTP_HOST = 'backup.example.com';
    private const SFTP_PORT = 2222;
    private const SFTP_USER = 'restic-user';
    private const REPOSITORY_PASSWORD = 'sftp-integration-password';
    private const SOURCE_FILE = 'sftp-integration.txt';
    private const SOURCE_CONTENT = 'backed up over SFTP';

    /**
     * Throwaway ed25519 key without passphrase (never used to connect: the fake ssh ignores it)
     */
    private const PRIVATE_KEY = <<<'KEY'
-----BEGIN OPENSSH PRIVATE KEY-----
b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW
QyNTUxOQAAACASKGhIZG+/r1bBe7064scLq5maX2IVslmkgL8I2b4CYwAAAIjXcUUU13FF
FAAAAAtzc2gtZWQyNTUxOQAAACASKGhIZG+/r1bBe7064scLq5maX2IVslmkgL8I2b4CYw
AAAECIFGwffkimlDVLbScB9tPr9p/tMABtE3cYpHutozDsYxIoaEhkb7+vVsF7vTrixwur
mZpfYhWyWaSAvwjZvgJjAAAABHRlc3QB
-----END OPENSSH PRIVATE KEY-----

KEY;
    private const PRIVATE_KEY_BODY_LINE = 'AAAECIFGwffkimlDVLbScB9tPr9p/tMABtE3cYpHutozDsYxIoaEhkb7+vVsF7vTrixwur';

    private Connection $connection;
    private string $projectDir;
    private string $workDir;

    /**
     * @var array<string, string|false>
     */
    private array $originalEnvironment = [];

    /**
     * @var list<BackupFailedEvent|BackupSucceededEvent>
     */
    private array $resultEvents = [];

    protected function setUp(): void
    {
        $this->connection = $this->getContainer()->get(Connection::class);
        $projectDir = $this->getContainer()->getParameter('kernel.project_dir');
        $this->projectDir = is_string($projectDir) ? $projectDir : '';
        $this->workDir = $this->projectDir . '/var/muwa-sftp-test-' . bin2hex(random_bytes(6));
        // key and repository password are stored encrypted like from the administration
        if (trim((string) ($_SERVER[SecretCipher::SECRET_ENV_NAME] ?? $_ENV[SecretCipher::SECRET_ENV_NAME] ?? getenv(SecretCipher::SECRET_ENV_NAME))) === '') {
            $this->setEnvironment(SecretCipher::SECRET_ENV_NAME, bin2hex(random_bytes(32)));
        }

        $dispatcher = $this->getContainer()->get('event_dispatcher');
        foreach ([BackupFailedEvent::EVENT_NAME, BackupSucceededEvent::EVENT_NAME] as $name) {
            $this->addEventListener($dispatcher, $name, function (BackupFailedEvent|BackupSucceededEvent $event): void {
                $this->resultEvents[] = $event;
            });
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
                continue;
            }
            $this->setEnvironment($name, $value);
        }
        $this->originalEnvironment = [];
        $this->removeDirectory($this->workDir);
    }

    public function testSftpRepositoryLifecycle(): void
    {
        $sftpServer = $this->findSftpServer();
        if ($sftpServer === null) {
            self::markTestSkipped('No sftp-server found, install openssh-sftp-server to run the SFTP integration test');
        }
        $this->assertKnownHostsPathReachesSshAsOneArgument();
        $this->useFakeSsh('sftp');
        $this->setEnvironment('FAKE_SSH_SFTP_SERVER', $sftpServer);
        $this->setEnvironment('FAKE_SSH_LOG', $this->workDir . '/ssh-arguments.log');
        $this->createWorkDirectories();
        $this->useBundledRestic();
        $credentialFilesBefore = $this->credentialFiles();

        $sshConnectionId = $this->saveSshConnection($this->readFixture('sftp/known_hosts_ed25519'));
        $repositoryId = $this->initRepository($sshConnectionId);
        self::assertFileExists($this->remoteRepositoryPath() . '/config', 'restic init must create the repository on the "server"');
        $this->assertStrictHostKeyChecking();

        $this->runBackupAndExpectSuccess($repositoryId);
        $this->runBackupAndExpectSuccess($repositoryId);

        $snapshots = $this->readSnapshots($repositoryId);
        self::assertCount(2, $snapshots);
        self::assertSame(2, $this->countStoredSnapshots($repositoryId), 'saveSnapshots() mirrors the remote list');

        $this->restoreSnapshot($repositoryId, (string) $snapshots[0]['id']);

        // forgetDaily = 1: of two snapshots of the same day one is kept
        $this->getContainer()->get(ManageRepository::class)->forgetSnapshots($repositoryId);
        self::assertCount(1, $this->readSnapshots($repositoryId));

        self::assertSame($credentialFilesBefore, $this->credentialFiles(), 'no credential file may be left behind');
    }

    /**
     * Fixtures/sftp/ssh cannot reject a host key, so the wrong-host-key run uses Fixtures/sshprobe/ssh: like OpenSSH
     * with StrictHostKeyChecking=yes it compares the key in the known_hosts file restic passes on with the "server"
     * key and fails with OpenSSH's "REMOTE HOST IDENTIFICATION HAS CHANGED" message. restic itself runs for real.
     */
    public function testRunWithWrongHostKeyFailsWithoutLeakingKeyOrCredentialPaths(): void
    {
        if (!is_file($this->getFixturesDir() . '/sshprobe/ssh')) {
            self::markTestSkipped('ssh fixtures of muckiware/restic not installed (' . $this->getFixturesDir() . ')');
        }
        // guard first: with a split known_hosts option the fake ssh would wait on stdin forever
        $this->assertKnownHostsPathReachesSshAsOneArgument();
        $this->useFakeSsh('sshprobe');
        // the "server" presents another key than the confirmed one
        $this->setEnvironment('FAKE_SSH_SERVER_KEY_FILE', $this->getFixturesDir() . '/sftp/known_hosts_other');
        $this->createWorkDirectories();
        $this->useBundledRestic();
        $credentialFilesBefore = $this->credentialFiles();

        $sshConnectionId = $this->saveSshConnection($this->readFixture('sftp/known_hosts_ed25519'));

        // init is a remote call as well: it fails before anything is stored
        try {
            $this->initRepository($sshConnectionId);
            self::fail('init against a host with a changed key must fail');
        } catch (\Exception $e) {
            self::assertStringContainsString('Host key verification failed', $e->getMessage());
            $this->assertSafe($e->getMessage(), 'init error');
        }

        $repositoryId = $this->storeRepositoryWithoutInit($sshConnectionId);
        $runId = $this->getContainer()->get(BackupRunTracker::class)->create($repositoryId, BackupRunSource::CLI);
        self::assertNotNull($runId);

        try {
            $this->getContainer()->get(BackupExecution::class)->execute($repositoryId, $runId);
            self::fail('a backup against a host with a changed key must fail');
        } catch (RemoteLocationException $e) {
            $this->assertSafe($e->getMessage(), 'run exception');
        }

        $run = $this->fetchRun($runId);
        self::assertSame(BackupRunStatus::FAILED->value, $run['status']);
        self::assertStringContainsString('Host key verification failed', (string) $run['error']);
        $this->assertSafe((string) $run['error'], 'stored run error');

        $result = $this->lastResultEvent()->getResult();
        self::assertSame(BackupRunStatus::FAILED, $result->status);
        self::assertStringContainsString('Host key verification failed', $result->summary);
        $this->assertSafe((string) $result->message, 'mail message');
        $this->assertSafe($result->summary, 'mail summary');

        foreach ($this->fetchNotificationMessages() as $message) {
            $this->assertSafe($message, 'admin notification');
        }

        self::assertSame($credentialFilesBefore, $this->credentialFiles(), 'no credential file may be left behind');
    }

    private function assertSafe(string $text, string $where): void
    {
        self::assertStringNotContainsString('OPENSSH PRIVATE KEY', $text, $where . ' contains the key');
        self::assertStringNotContainsString(self::PRIVATE_KEY_BODY_LINE, $text, $where . ' contains the key');
        self::assertStringNotContainsString('var/muwa-remote/', $text, $where . ' contains a credential path');
        self::assertStringNotContainsString(self::REPOSITORY_PASSWORD, $text, $where . ' contains the repository password');
    }

    /**
     * The real ssh arguments of the last ssh start: the confirmed host key is enforced, the known_hosts file lives
     * in the credential directory and is gone after the call.
     */
    private function assertStrictHostKeyChecking(): void
    {
        $arguments = file($this->workDir . '/ssh-arguments.log', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertContains('StrictHostKeyChecking=yes', $arguments);
        $knownHosts = array_values(array_filter($arguments, static fn (string $argument): bool => str_starts_with($argument, 'UserKnownHostsFile=')));
        self::assertCount(1, $knownHosts);
        $path = substr($knownHosts[0], strlen('UserKnownHostsFile='));
        self::assertStringStartsWith($this->projectDir . RemoteCredentialFiles::DIRECTORY . '/', $path);
        self::assertFileDoesNotExist($path, 'the known_hosts file exists only during the restic call');
    }

    /**
     * Regression guard for muckiware/restic (SftpRepository::createSshArgsOption()): restic splits `sftp.args` like a
     * shell, but a quote also ends the current word. The library before 1.9.0 final passed
     * `UserKnownHostsFile="<path>"`, which reached ssh as two arguments `UserKnownHostsFile=` and `<path>`; OpenSSH
     * aborts with `no argument after keyword "userknownhostsfile"` and the library fake ssh waits on stdin forever.
     */
    private function assertKnownHostsPathReachesSshAsOneArgument(): void
    {
        $knownHostsPath = $this->projectDir . RemoteCredentialFiles::DIRECTORY . '/key-0123456789abcdef';
        $client = \MuckiRestic\Library\Backup::create();
        $client->setSftpKnownHostsPath($knownHostsPath);
        $option = SftpRepository::createSshArgsOption($client);

        // restic reads each --option as one CSV field
        $csv = str_getcsv(substr($option, strlen('--option=')), ',', '"', '');
        $sshArgs = substr((string) ($csv[0] ?? ''), strlen('sftp.args='));

        self::assertContains(
            'UserKnownHostsFile=' . $knownHostsPath,
            self::splitLikeRestic($sshArgs),
            'muckiware/restic passes the known_hosts path so that restic splits it off the ssh option: ' . $sshArgs
        );
    }

    /**
     * Port of restic's SplitShellStrings (internal/backend/shell_split.go): spaces and backslashes outside quotes
     * split, an opening or closing quote splits as well, empty fields are dropped.
     *
     * @return list<string>
     */
    private static function splitLikeRestic(string $value): array
    {
        $fields = [];
        $field = '';
        $quote = null;
        $lastChar = '';
        foreach (mb_str_split($value) as $char) {
            $split = false;
            $quoteToggled = false;
            if ($lastChar !== '\\') {
                if ($quote !== null && $char === $quote) {
                    $quote = null;
                    $split = $quoteToggled = true;
                } elseif ($quote === null && ($char === '"' || $char === "'")) {
                    $quote = $char;
                    $split = $quoteToggled = true;
                }
            }
            if (!$quoteToggled) {
                $lastChar = $char;
                $split = $quote === null && ($char === '\\' || ctype_space($char));
            }
            if ($split) {
                if ($field !== '') {
                    $fields[] = $field;
                }
                $field = '';
                continue;
            }
            $field .= $char;
        }
        if ($field !== '') {
            $fields[] = $field;
        }

        return $fields;
    }

    private function runBackupAndExpectSuccess(string $repositoryId): void
    {
        $runId = $this->getContainer()->get(BackupRunTracker::class)->create($repositoryId, BackupRunSource::CLI);
        self::assertNotNull($runId);

        $this->getContainer()->get(BackupExecution::class)->execute($repositoryId, $runId);

        $run = $this->fetchRun($runId);
        self::assertSame(BackupRunStatus::SUCCEEDED->value, $run['status'], (string) $run['error']);
        $result = $this->lastResultEvent()->getResult();
        self::assertSame(BackupRunStatus::SUCCEEDED, $result->status);
        $this->assertSafe($result->summary, 'mail summary');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readSnapshots(string $repositoryId): array
    {
        $output = $this->getContainer()->get(ManageRepository::class)->getSnapshots($repositoryId);
        $snapshots = json_decode($output, true);
        self::assertIsArray($snapshots, 'restic snapshots must answer with JSON: ' . $output);

        return array_values($snapshots);
    }

    private function restoreSnapshot(string $repositoryId, string $snapshotId): void
    {
        $restoreService = $this->getContainer()->get(RestoreSnapshot::class);
        $settings = $restoreService->prepareRestoreBackup($repositoryId);
        $settings->setSnapshotId($snapshotId);

        $restoreService->restoreSnapshot($settings);

        // restic restores the absolute source path below the target
        $restored = $this->workDir . '/restore' . $this->workDir . '/source/' . self::SOURCE_FILE;
        self::assertFileExists($restored);
        self::assertSame(self::SOURCE_CONTENT, file_get_contents($restored));
    }

    private function saveSshConnection(string $hostKey): string
    {
        return $this->getContainer()->get(SshConnectionRepository::class)->save([
            'id' => Uuid::randomHex(),
            'name' => 'SFTP integration',
            'host' => self::SFTP_HOST,
            'port' => self::SFTP_PORT,
            'username' => self::SFTP_USER,
            'privateKeySource' => 'encrypted',
            'privateKey' => self::PRIVATE_KEY,
            'hostKey' => $hostKey,
        ], Context::createDefaultContext());
    }

    /**
     * Same request as the create page of the administration.
     */
    private function initRepository(string $sshConnectionId): string
    {
        $repositoryId = Uuid::randomHex();
        $response = $this->getContainer()->get(InitBackupRepositoryController::class)
            ->initRepository($this->createRequest($repositoryId, $sshConnectionId), Context::createDefaultContext());
        $body = json_decode((string) $response->getContent(), true);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertIsArray($body);
        self::assertTrue($body['success'] ?? false);

        return $repositoryId;
    }

    /**
     * Stores the repository record the way the create page does, without `restic init` (the host would reject it).
     */
    private function storeRepositoryWithoutInit(string $sshConnectionId): string
    {
        $repositoryId = Uuid::randomHex();
        $request = $this->createRequest($repositoryId, $sshConnectionId);
        $controller = $this->getContainer()->get(InitBackupRepositoryController::class);
        $location = $this->getContainer()->get(RepositoryLocationValidator::class)
            ->validate($repositoryId, $request->all());
        $settings = $controller->createRepositoryInitInputs($request, $location);

        $repositoryService = $this->getContainer()->get(BackupRepository::class);
        $repositoryService->createBackupRepository(
            $settings,
            $repositoryService->prepareStoredPassword(self::REPOSITORY_PASSWORD, PasswordSource::ENCRYPTED),
            PasswordSource::ENCRYPTED
        );

        return $repositoryId;
    }

    private function createRequest(string $repositoryId, string $sshConnectionId): RequestDataBag
    {
        return new RequestDataBag([
            'id' => $repositoryId,
            'active' => true,
            'name' => 'SFTP integration ' . substr($repositoryId, 0, 8),
            'type' => 'noneDatabase',
            'locationType' => 'sftp',
            'sshConnectionId' => $sshConnectionId,
            'repositoryPath' => $this->remoteRepositoryPath(),
            'repositoryPassword' => self::REPOSITORY_PASSWORD,
            'repositoryRepeatPassword' => self::REPOSITORY_PASSWORD,
            'restorePath' => $this->workDir . '/restore',
            'hostname' => 'sftp-integration',
            'forgetDaily' => 1,
            'forgetWeekly' => 0,
            'forgetMonthly' => 0,
            'forgetYearly' => 0,
            'backupPaths' => [[
                'id' => Uuid::randomHex(),
                'backupPath' => $this->workDir . '/source',
                'compress' => false,
                'position' => 0,
                'isDefault' => false,
            ]],
        ]);
    }

    private function remoteRepositoryPath(): string
    {
        // sftp-server resolves paths on the local file system, so the "remote" path is absolute
        return $this->workDir . '/remote/repository';
    }

    private function createWorkDirectories(): void
    {
        foreach (['source', 'remote', 'restore'] as $name) {
            if (!is_dir($this->workDir . '/' . $name)) {
                mkdir($this->workDir . '/' . $name, 0700, true);
            }
        }
        file_put_contents($this->workDir . '/source/' . self::SOURCE_FILE, self::SOURCE_CONTENT);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRun(string $runId): array
    {
        $run = $this->connection->fetchAssociative(
            'SELECT `status`, `error` FROM `muwa_backup_run` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($runId)]
        );
        self::assertIsArray($run);

        return $run;
    }

    /**
     * @return list<string>
     */
    private function fetchNotificationMessages(): array
    {
        /** @var list<string> $messages */
        $messages = $this->connection->fetchFirstColumn(
            'SELECT `message` FROM `notification` WHERE `message` LIKE :source',
            ['source' => '%mucki-facility%']
        );

        return $messages;
    }

    private function countStoredSnapshots(string $repositoryId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `muwa_backup_repository_snapshots` WHERE `backup_repository_id` = :id',
            ['id' => Uuid::fromHexToBytes($repositoryId)]
        );
    }

    private function lastResultEvent(): BackupFailedEvent|BackupSucceededEvent
    {
        self::assertNotSame([], $this->resultEvents, 'the run must dispatch a result event (mail)');

        return $this->resultEvents[array_key_last($this->resultEvents)];
    }

    /**
     * @return list<string>
     */
    private function credentialFiles(): array
    {
        $directory = $this->projectDir . RemoteCredentialFiles::DIRECTORY;
        if (!is_dir($directory)) {
            return [];
        }
        $files = array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
        sort($files);

        return $files;
    }

    private function useFakeSsh(string $fixture): void
    {
        $this->setEnvironment('PATH', $this->getFixturesDir() . '/' . $fixture . PATH_SEPARATOR . (string) getenv('PATH'));
    }

    /**
     * The services call `restic` through PATH. The binary shipped with the plugin is used under that name, so the test
     * depends neither on an installed restic (CI has none) nor on its version.
     */
    private function useBundledRestic(): void
    {
        $binDir = $this->workDir . '/bin';
        mkdir($binDir, 0700);
        self::assertFileExists(TestCaseBaseDefaults::getResticPath());
        symlink(TestCaseBaseDefaults::getResticPath(), $binDir . '/restic');
        $this->setEnvironment('PATH', $binDir . PATH_SEPARATOR . (string) getenv('PATH'));
    }

    /**
     * Located through the loaded library class: muckiware/restic is installed in the vendor directory of the project
     * or in the one of the plugin itself (CI, zip installation).
     */
    private function getFixturesDir(): string
    {
        $classFile = (new \ReflectionClass(SftpRepository::class))->getFileName();
        self::assertIsString($classFile);

        // <library>/src/Library/CommandLine/SftpRepository.php
        return dirname($classFile, 4) . '/tests/Fixtures';
    }

    private function readFixture(string $name): string
    {
        $content = file_get_contents($this->getFixturesDir() . '/' . $name);
        self::assertIsString($content);

        return trim($content);
    }

    private function findSftpServer(): ?string
    {
        foreach (self::SFTP_SERVER_CANDIDATES as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Symfony Process prefers $_ENV/$_SERVER over getenv(), so all three are set.
     */
    private function setEnvironment(string $name, string $value): void
    {
        if (!array_key_exists($name, $this->originalEnvironment)) {
            $this->originalEnvironment[$name] = getenv($name);
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    private function removeDirectory(string $directory): void
    {
        if ($directory === '' || is_link($directory) || !is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir() && !$item->isLink()) {
                chmod($item->getPathname(), 0700);
                rmdir($item->getPathname());
                continue;
            }
            unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
