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
namespace MuckiFacilityPlugin\tests\Schedule;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use MuckiRestic\Library\Backup as ResticBackup;
use MuckiFacilityPlugin\Backup\BackupRunnerFactory;
use MuckiFacilityPlugin\Backup\Files\FilesRunner;
use MuckiFacilityPlugin\BackupRun\BackupRunTracker;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\BackupTypes;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Entity\BackupPathEntity;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Schedule\BackupExecution;
use MuckiFacilityPlugin\Schedule\BackupResultEventDispatcher;
use MuckiFacilityPlugin\Services\AdminNotification;
use MuckiFacilityPlugin\Services\Backup;
use MuckiFacilityPlugin\Services\BackupRunLogCollector;
use MuckiFacilityPlugin\Services\CliOutput;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Content\BackupRepositoryChecks;
use MuckiFacilityPlugin\Services\Helper;
use MuckiFacilityPlugin\Services\ManageRepository;
use MuckiFacilityPlugin\Services\RepositoryStats;
use MuckiFacilityPlugin\Services\SettingsInterface;
use MuckiFacilityPlugin\tests\Services\Remote\Support\CreatesLocationConfigurator;
use MuckiFacilityPlugin\tests\Services\Remote\Support\RecordingBackup;

/**
 * Review Focus 1, 2 without sftp-server: a failing SFTP backup whose restic/ssh output contains the private key,
 * the credential file paths and the repository password runs through the real chain
 * FilesRunner -> RepositoryLocationConfigurator -> Services\Backup -> BackupExecution -> BackupRunTracker::finish()
 * and BackupResultEventDispatcher (mail summary). None of these values may reach the stored run error, the mail
 * summary/message or the admin notifications. Only the restic process itself is simulated (a real failing Process).
 * The same guarantee against real restic + sftp-server: tests/Integration/RemoteSftpRepositoryTest.php.
 */
class RemoteFailureMessageSafetyTest extends TestCase
{
    use CreatesLocationConfigurator;

    private const REPOSITORY_ID = '0190a1b2c3d4e5f60718293a4b5c6d70';
    private const REPOSITORY_PASSWORD = 'repo-password-value';

    /**
     * @var list<string>
     */
    private array $storedErrors = [];

    /**
     * @var list<BackupFailedEvent>
     */
    private array $failedEvents = [];

    /**
     * @var list<string>
     */
    private array $notifications = [];

    protected function tearDown(): void
    {
        $this->removeLocationProjectDir();
    }

    public function testRemoteFailureLeaksNeitherKeyNorCredentialPathsIntoRunMailOrNotification(): void
    {
        $client = new RecordingBackup();
        $client->onCall = function (RecordingBackup $client): void {
            $this->failLikeResticWithHostKeyMismatch($client);
        };
        $collector = new BackupRunLogCollector(new NullLogger());
        $backup = $this->createBackupService($collector, $client);

        $execution = new BackupExecution(
            $backup,
            $this->createLockFactory(),
            $this->createNotificationService(),
            $this->createTracker(),
            $this->createResultEventDispatcher(),
            $collector
        );

        try {
            $execution->execute(self::REPOSITORY_ID, 'run-id');
            self::fail('the failed backup must be passed on');
        } catch (\Throwable $e) {
            $this->assertSafe($e->getMessage(), 'exception');
        }

        self::assertCount(1, $client->calls, 'restic was started once');
        self::assertCount(1, $this->storedErrors);
        $this->assertSafe($this->storedErrors[0], 'stored run error');
        self::assertStringContainsString('Host key verification failed', $this->storedErrors[0], 'restic\'s reason must stay visible');

        self::assertCount(1, $this->failedEvents);
        $result = $this->failedEvents[0]->getResult();
        self::assertSame(BackupRunStatus::FAILED, $result->status);
        $this->assertSafe((string) $result->message, 'mail message');
        $this->assertSafe($result->summary, 'mail summary');
        self::assertStringContainsString('Host key verification failed', $result->summary);

        self::assertNotSame([], $this->notifications);
        foreach ($this->notifications as $notification) {
            $this->assertSafe($notification, 'admin notification');
        }
        self::assertSame([], $this->credentialFiles(), 'credential files are removed after the failed call');
    }

    /**
     * stderr of a real failing process, as restic forwards it from ssh ("subprocess ssh: ...")
     */
    private function failLikeResticWithHostKeyMismatch(RecordingBackup $client): void
    {
        $directory = $this->getLocationProjectDir() . '/var/muwa-remote/';
        $process = new Process([
            'sh', '-c',
            'printf "subprocess ssh: debug1: identity file %s, known hosts %s, directory %s\n" "$0" "$1" "$2" >&2;'
            . ' printf "subprocess ssh: %s\n" "$3" >&2;'
            . ' printf "subprocess ssh: wrong password %s\n" "$4" >&2;'
            . ' printf "subprocess ssh: Host key verification failed.\nFatal: unable to open repository\n" >&2; exit 1',
            (string) $client->getSftpPrivateKeyPath(),
            (string) $client->getSftpKnownHostsPath(),
            $directory,
            self::SSH_PRIVATE_KEY,
            self::REPOSITORY_PASSWORD,
        ]);
        $process->run();

        throw new ProcessFailedException($process);
    }

    private function assertSafe(string $text, string $where): void
    {
        self::assertStringNotContainsString('secret-key-material', $text, $where . ' contains the key');
        self::assertStringNotContainsString('PRIVATE KEY', $text, $where . ' contains the key');
        self::assertStringNotContainsString('var/muwa-remote/', $text, $where . ' contains a credential path');
        self::assertStringNotContainsString('muwa-remote', $text, $where . ' contains the credential directory');
        self::assertStringNotContainsString(self::REPOSITORY_PASSWORD, $text, $where . ' contains the repository password');
    }

    private function createSettings(): BackupRepositorySettings
    {
        $path = new BackupPathEntity();
        $path->setBackupPath('/var/www/media');
        $path->setPosition(0);
        $path->setCompress(false);

        $settings = new BackupRepositorySettings();
        $settings->setBackupRepositoryId(self::REPOSITORY_ID);
        $settings->setName('SFTP backup');
        $settings->setActive(true);
        $settings->setBackupType(BackupTypes::NONE_DATABASE->value);
        $settings->setRepositoryPath('/srv/restic/shop');
        $settings->setRepositoryPassword(self::REPOSITORY_PASSWORD);
        $settings->setHostName('shop-host');
        $settings->setExcludePatterns([]);
        $settings->setBackupPaths([$path]);
        $settings->setLocation(RepositoryLocation::SFTP);
        $settings->setSshConnectionId(self::SSH_CONNECTION_ID);
        $settings->setS3ConnectionId(null);
        $settings->setS3Bucket(null);

        return $settings;
    }

    /**
     * Real Services\Backup (createBackup, runFilesBackup, startBackupRunner) with the real FilesRunner; only loading
     * the configuration from the database is replaced.
     */
    private function createBackupService(LoggerInterface $logger, ResticBackup $client): Backup
    {
        $configurator = $this->createLocationConfigurator(self::sshConnection());
        $pluginSettings = $this->createMock(SettingsInterface::class);
        $runnerFactory = $this->createMock(BackupRunnerFactory::class);
        $runnerFactory->method('createBackupRunner')->willReturnCallback(
            fn (BackupRepositorySettings $settings): FilesRunner => new class(
                $logger, $pluginSettings, $settings, $this->createMock(CliOutput::class), $configurator, $client
            ) extends FilesRunner {
                public function __construct($l, $s, $c, $o, $r, private ResticBackup $client)
                {
                    parent::__construct($l, $s, $c, $o, $r);
                }

                protected function createBackupClient(): ResticBackup
                {
                    return $this->client;
                }
            }
        );

        $backup = $this->getMockBuilder(Backup::class)
            ->setConstructorArgs([
                $logger,
                $runnerFactory,
                $this->createMock(BackupRepository::class),
                $this->createMock(BackupRepositoryChecks::class),
                $pluginSettings,
                $this->createMock(Helper::class),
                $this->createMock(ManageRepository::class),
                $this->createMock(CliOutput::class),
                $this->createMock(RepositoryStats::class),
                $this->createMock(EventDispatcherInterface::class),
                $this->createMock(MessageBusInterface::class),
            ])
            ->onlyMethods(['prepareCreateBackup'])
            ->getMock();
        $backup->method('prepareCreateBackup')->willReturnCallback(fn (): BackupRepositorySettings => $this->createSettings());

        return $backup;
    }

    private function createLockFactory(): LockFactory
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        return $lockFactory;
    }

    private function createNotificationService(): AdminNotification
    {
        $service = $this->createMock(AdminNotification::class);
        $service->method('createNotification')->willReturnCallback(function (array $data, Context $context): void {
            $this->notifications[] = (string) $data['message'];
        });

        return $service;
    }

    private function createTracker(): BackupRunTracker
    {
        $tracker = $this->createMock(BackupRunTracker::class);
        $tracker->method('finish')->willReturnCallback(function (string $runId, BackupRunStatus $status, ?string $error = null): void {
            $this->storedErrors[] = (string) $error;
        });

        return $tracker;
    }

    private function createResultEventDispatcher(): BackupResultEventDispatcher
    {
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            if ($event instanceof BackupFailedEvent) {
                $this->failedEvents[] = $event;
            }

            return $event;
        });

        return new BackupResultEventDispatcher($eventDispatcher, $this->createMock(BackupRunTracker::class), new NullLogger());
    }
}
