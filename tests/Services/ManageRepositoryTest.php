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
namespace MuckiFacilityPlugin\tests\Services;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use MuckiRestic\Entity\Result\ResultEntity;
use MuckiRestic\Library\Backup;
use MuckiRestic\Library\Backup\Local as LocalBackupClient;
use MuckiRestic\Library\Manage;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Services\Content\BackupFileSnapshotsRepository;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Content\BackupRepositoryChecks;
use MuckiFacilityPlugin\Services\Helper as PluginHelper;
use MuckiFacilityPlugin\Services\ManageRepository;
use MuckiFacilityPlugin\Services\SettingsInterface;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Entity\RemoteTarget;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;
use MuckiFacilityPlugin\tests\Services\Remote\Support\CreatesLocationConfigurator;
use MuckiFacilityPlugin\tests\Services\Remote\Support\RecordingBackup;
use MuckiFacilityPlugin\tests\Services\Remote\Support\RecordingLocalUnlock;
use MuckiFacilityPlugin\tests\Services\Remote\Support\RecordingManage;
use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Library\Backup\AmazonS3 as AmazonS3BackupClient;
use MuckiRestic\Library\Backup\Sftp as SftpBackupClient;

class ManageRepositoryTest extends TestCase
{
    use CreatesLocationConfigurator;

    private LoggerInterface&MockObject $logger;
    private BackupRepository&MockObject $backupRepository;
    private BackupRepositoryChecks&MockObject $checks;
    private PluginHelper&MockObject $helper;
    private SettingsInterface&MockObject $settings;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->backupRepository = $this->createMock(BackupRepository::class);
        $this->checks = $this->createMock(BackupRepositoryChecks::class);
        $this->helper = $this->createMock(PluginHelper::class);
        $this->settings = $this->createMock(SettingsInterface::class);
        $this->settings->method('hasOwnResticBinaryPath')->willReturn(false);
    }

    protected function tearDown(): void
    {
        $this->removeLocationProjectDir();
    }

    public function testSnapshotBytesSumUpTheSnapshotsOfTheRun(): void
    {
        $since = new \DateTimeImmutable('2026-12-26T10:00:00.700+00:00');
        $old = ['id' => 'a', 'time' => '2026-12-25T10:00:00Z', 'summary' => ['total_bytes_processed' => 5000]];
        $database = ['id' => 'b', 'time' => '2026-12-26T11:00:00.9123456+01:00', 'summary' => ['total_bytes_processed' => 100]];
        $files = ['id' => 'c', 'time' => '2026-12-26T10:00:04.123456789Z', 'summary' => ['total_bytes_processed' => 20]];

        static::assertSame(120, ManageRepository::sumSnapshotBytes([$old, $database, $files], $since));
        static::assertNull(ManageRepository::sumSnapshotBytes([$old], $since), 'no snapshot in this run');
        static::assertNull(
            ManageRepository::sumSnapshotBytes([$database, ['id' => 'd', 'time' => '2026-12-26T10:00:05Z']], $since),
            'restic before 0.17 stores no size'
        );
        static::assertNull(ManageRepository::sumSnapshotBytes(null, $since));
    }

    private function service(
        ?Manage $manage,
        ?Backup $backup = null,
        ?LocalBackupClient $unlock = null,
        ?RepositoryLocationConfigurator $configurator = null,
        ?\Closure $manageFactory = null
    ): ManageRepository
    {
        return new class(
            $this->logger,
            $this->backupRepository,
            $this->createMock(BackupFileSnapshotsRepository::class),
            $this->checks,
            $this->settings,
            $this->helper,
            $this->createMock(EventDispatcherInterface::class),
            $configurator ?? $this->createLocationConfigurator(),
            $manage,
            $backup,
            $unlock,
            $manageFactory
        ) extends ManageRepository {
            public function __construct(
                LoggerInterface $logger,
                BackupRepository $backupRepository,
                BackupFileSnapshotsRepository $snapshots,
                BackupRepositoryChecks $checks,
                SettingsInterface $settings,
                PluginHelper $helper,
                EventDispatcherInterface $dispatcher,
                RepositoryLocationConfigurator $configurator,
                private readonly ?Manage $manage,
                private readonly ?Backup $backup,
                private readonly ?LocalBackupClient $unlock,
                private readonly ?\Closure $manageFactory
            ) {
                parent::__construct($logger, $backupRepository, $snapshots, $checks, $settings, $helper, $dispatcher, $configurator);
            }

            protected function createManageClient(): Manage
            {
                if ($this->manageFactory !== null) {
                    return ($this->manageFactory)();
                }

                return $this->manage ?? throw new \LogicException('no manage client expected');
            }

            protected function createBackupClient(): Backup
            {
                return $this->backup ?? throw new \LogicException('no backup client expected');
            }

            protected function createUnlockClient(RepositoryLocation $location): LocalBackupClient
            {
                return $this->unlock ?? throw new \LogicException('no unlock client expected');
            }

            public function unlockClientFor(RepositoryLocation $location): object
            {
                return parent::createUnlockClient($location);
            }
        };
    }

    private function resultWith(string $output): ResultEntity
    {
        $result = new ResultEntity();
        $result->setOutput($output);

        return $result;
    }

    public function testReadSnapshotsUsesNoLockAndDecodes(): void
    {
        $manage = $this->createMock(Manage::class);
        $manage->expects($this->once())->method('setNoLock')->with(true);
        $manage->expects($this->once())->method('setJsonOutput')->with(true);
        $manage->expects($this->once())->method('setRepositoryPath')->with('/srv/repo');
        $manage->expects($this->once())->method('setRepositoryPassword')->with('pw');
        $manage->method('getSnapshots')->willReturn($this->resultWith('[{"id":"a"}]'));

        $this->assertSame(
            [['id' => 'a']],
            $this->service($manage)->readSnapshots('/srv/repo', 'pw')
        );
    }

    public function testReadSnapshotsRethrowsProcessFailure(): void
    {
        $manage = $this->createMock(Manage::class);
        $manage->method('getSnapshots')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->never())->method('error');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');
        $this->service($manage)->readSnapshots('/srv/repo', 'pw');
    }

    #[DataProvider('nonListProvider')]
    public function testReadSnapshotsRejectsNonList(string $output): void
    {
        $manage = $this->createMock(Manage::class);
        $manage->method('getSnapshots')->willReturn($this->resultWith($output));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('restic snapshots returned no valid JSON list');
        $this->service($manage)->readSnapshots('/srv/repo', 'secret-pw');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonListProvider(): array
    {
        return ['null' => ['null'], 'object' => ['{"a":1}'], 'garbage' => ['not json']];
    }

    public function testCheckRepositoryStructureSkipsReadDataAndSavesStatus(): void
    {
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath('/srv/repo');
        $entity->setRepositoryPassword('pw');
        $this->backupRepository->method('getBackupRepositoryById')->with('id1')->willReturn($entity);

        $backup = $this->createMock(Backup::class);
        $backup->expects($this->once())->method('setCheckReadData')->with(false);
        $backup->expects($this->once())->method('setRepositoryPath')->with('/srv/repo');
        $backup->expects($this->once())->method('setRepositoryPassword')->with('pw');
        $backup->method('checkBackup')->willReturn($this->resultWith('check output'));

        $this->helper->method('getCheckResults')->with('check output')
            ->willReturn(['using temporary cache', 'no errors were found']);
        $this->checks->expects($this->once())->method('saveNewCheck')->with('id1', 'no errors were found');

        $this->assertSame('no errors were found', $this->service(null, $backup)->checkRepositoryStructure('id1'));
    }

    public function testCheckRepositoryStructureThrowsForUnknownRepository(): void
    {
        $this->backupRepository->method('getBackupRepositoryById')->willReturn(null);
        $this->checks->expects($this->never())->method('saveNewCheck');

        $this->expectException(\RuntimeException::class);
        $this->service(null, null)->checkRepositoryStructure('missing');
    }

    public function testUnlockRepositoryRunsUnlockWithRepositoryCredentials(): void
    {
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath('/srv/repo');
        $entity->setRepositoryPassword('pw');
        $this->backupRepository->method('getBackupRepositoryById')->with('id1')->willReturn($entity);

        $unlock = $this->createMock(LocalBackupClient::class);
        $unlock->expects($this->once())->method('setRepositoryPath')->with('/srv/repo');
        $unlock->expects($this->once())->method('setRepositoryPassword')->with('pw');
        $unlock->expects($this->once())->method('runUnlockCommand');

        $this->service(null, null, $unlock)->unlockRepository('id1');
    }

    public function testUnlockRepositoryThrowsForUnknownRepository(): void
    {
        $this->backupRepository->method('getBackupRepositoryById')->willReturn(null);

        $this->expectException(\RuntimeException::class);
        $this->service(null, null, null)->unlockRepository('missing');
    }

    public function testUnlockRepositoryRethrowsProcessFailure(): void
    {
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath('/srv/repo');
        $entity->setRepositoryPassword('pw');
        $this->backupRepository->method('getBackupRepositoryById')->willReturn($entity);

        $unlock = $this->createMock(LocalBackupClient::class);
        $unlock->method('runUnlockCommand')->willThrowException(new \RuntimeException('locked'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('locked');
        $this->service(null, null, $unlock)->unlockRepository('id1');
    }

    private function localEntity(): BackupRepositoryEntity
    {
        @mkdir('/tmp/muwa-cmdline-repo');
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath('/tmp/muwa-cmdline-repo');
        $entity->setRepositoryPassword('pw');
        $entity->setForgetDaily(7);
        $entity->setForgetWeekly(4);
        $entity->setForgetMonthly(12);
        $entity->setForgetYearly(2);

        return $entity;
    }

    /**
     * Review Focus 5: command lines of existing local repositories stay byte-identical. The literals were captured
     * from the clients before the location configurator existed.
     */
    public function testLocalCommandLineUnchanged(): void
    {
        $this->backupRepository->method('getBackupRepositoryById')->willReturn($this->localEntity());
        $this->helper->method('getCheckResults')->willReturn(['no errors were found']);
        $clients = [];
        $backup = new RecordingBackup();
        $unlock = new RecordingLocalUnlock();
        $service = $this->service(null, $backup, $unlock, null, static function () use (&$clients): Manage {
            return $clients[] = new RecordingManage();
        });

        $service->getSnapshots('id');
        $service->removeSnapshotById('id', 'abc123');
        $service->cleanupRepository('id');
        $service->forgetSnapshots('id');
        $service->getRepositoryStatsById('id');
        $service->checkRepositoryStructure('id');
        $service->unlockRepository('id');
        $service->readSnapshots('/tmp/muwa-cmdline-repo', 'pw');

        $repo = '/tmp/muwa-cmdline-repo';
        $passwordOnly = ['RESTIC_PASSWORD' => 'pw'];
        $passwordAndRepo = ['RESTIC_PASSWORD' => 'pw', 'RESTIC_REPOSITORY' => $repo];
        $expected = [
            [['restic', '--repo=' . $repo, 'snapshots', '--json'], $passwordOnly],
            [['restic', 'forget', '--repo=' . $repo, '--', 'abc123'], $passwordOnly],
            [['restic', 'prune'], $passwordAndRepo],
            [['restic', 'forget', '--repo=' . $repo, '--prune', '--json', '--keep-daily=7', '--keep-weekly=4', '--keep-monthly=12', '--keep-yearly=2'], $passwordOnly],
            [['restic', 'stats', '--json'], $passwordAndRepo],
            [['restic', '--repo=' . $repo, 'snapshots', '--no-lock', '--json'], $passwordOnly],
        ];
        static::assertCount(count($expected), $clients);
        foreach ($expected as $index => [$args, $env]) {
            static::assertCount(1, $clients[$index]->calls);
            static::assertSame(RepositoryLocationTypes::LOCAL, $clients[$index]->calls[0]['type']);
            static::assertSame($args, $clients[$index]->calls[0]['args'], 'manage call ' . $index);
            static::assertSame($env, $clients[$index]->calls[0]['env'], 'manage call ' . $index);
        }
        static::assertSame([['restic', 'check']], array_column($backup->calls, 'args'));
        static::assertSame([$passwordAndRepo], array_column($backup->calls, 'env'));
        static::assertSame(RepositoryLocationTypes::LOCAL, $backup->calls[0]['type']);
        static::assertSame([['restic', 'unlock']], array_column($unlock->calls, 'args'));
        static::assertSame([$passwordAndRepo], array_column($unlock->calls, 'env'));
    }

    public function testReadSnapshotsWithRemoteTargetRunsAgainstTheSftpLocation(): void
    {
        $clients = [];
        $service = $this->service(
            null,
            null,
            null,
            $this->createLocationConfigurator(self::sshConnection()),
            static function () use (&$clients): Manage {
                return $clients[] = new RecordingManage();
            }
        );

        $service->readSnapshots('/srv/restic', 'pw', new RemoteTarget(RepositoryLocation::SFTP, self::SSH_CONNECTION_ID));

        static::assertCount(1, $clients);
        static::assertSame(RepositoryLocationTypes::SFTP, $clients[0]->calls[0]['type']);
        static::assertContains('snapshots', $clients[0]->calls[0]['args']);
        static::assertContains('--no-lock', $clients[0]->calls[0]['args']);
        static::assertSame([], $this->credentialFiles());
    }

    public function testReadSnapshotsRemoteFailureIsSanitized(): void
    {
        $manage = $this->createMock(Manage::class);
        $manage->method('getSnapshots')->willThrowException(new \RuntimeException('ssh failed with S3cr3t-Pw-XYZ'));

        try {
            $this->service($manage, null, null, $this->createLocationConfigurator(self::sshConnection()))
                ->readSnapshots('/srv/restic', 'S3cr3t-Pw-XYZ', new RemoteTarget(RepositoryLocation::SFTP, self::SSH_CONNECTION_ID));
            static::fail('expected exception');
        } catch (\MuckiFacilityPlugin\Exception\RemoteLocationException $e) {
            static::assertStringNotContainsString('S3cr3t-Pw-XYZ', $e->getMessage());
            static::assertStringContainsString('ssh failed', $e->getMessage());
            static::assertNull($e->getPrevious());
        }
    }

    public function testUnlockClientMatchesTheLocation(): void
    {
        $service = $this->service(null);

        static::assertInstanceOf(LocalBackupClient::class, $service->unlockClientFor(RepositoryLocation::LOCAL));
        static::assertInstanceOf(SftpBackupClient::class, $service->unlockClientFor(RepositoryLocation::SFTP));
        static::assertInstanceOf(AmazonS3BackupClient::class, $service->unlockClientFor(RepositoryLocation::S3));
    }

    private function sftpEntity(): BackupRepositoryEntity
    {
        $entity = new BackupRepositoryEntity();
        $entity->setRepositoryPath('/srv/restic');
        $entity->setRepositoryPassword('pw');
        $entity->setLocationType('sftp');
        $entity->setSshConnectionId(self::SSH_CONNECTION_ID);
        $entity->setForgetDaily(7);
        $entity->setForgetWeekly(0);
        $entity->setForgetMonthly(0);
        $entity->setForgetYearly(0);

        return $entity;
    }

    public function testSftpRepositoryRunsEveryCallAgainstTheSftpLocation(): void
    {
        $this->backupRepository->method('getBackupRepositoryById')->willReturn($this->sftpEntity());
        $this->helper->method('getCheckResults')->willReturn(['no errors were found']);
        $clients = [];
        $backup = new RecordingBackup();
        $service = $this->service(
            null,
            $backup,
            null,
            $this->createLocationConfigurator(self::sshConnection()),
            static function () use (&$clients): Manage {
                return $clients[] = new RecordingManage();
            }
        );

        $service->getSnapshots('id');
        $service->removeSnapshotById('id', 'abc123');
        $service->cleanupRepository('id');
        $service->forgetSnapshots('id');
        $service->checkRepositoryStructure('id');
        $service->readRepositorySnapshots($this->sftpEntity());

        static::assertCount(5, $clients);
        foreach ($clients as $client) {
            static::assertSame(RepositoryLocationTypes::SFTP, $client->calls[0]['type']);
            static::assertStringContainsString(
                'sftp://restic@backup.example.org:2222//srv/restic',
                implode(' ', [...$client->calls[0]['args'], ...array_values($client->calls[0]['env'])])
            );
        }
        static::assertSame(RepositoryLocationTypes::SFTP, $backup->calls[0]['type']);
        static::assertSame([], $this->credentialFiles());
    }

    public function testRemoteErrorsAreLoggedWithoutCredentialPaths(): void
    {
        $this->backupRepository->method('getBackupRepositoryById')->willReturn($this->sftpEntity());
        $manage = new RecordingManage();
        $manage->onCall = static function (RecordingManage $client): void {
            throw new \RuntimeException('ssh failed with key ' . $client->getSftpPrivateKeyPath());
        };
        $logged = [];
        $this->logger->method('error')->willReturnCallback(static function (string $message) use (&$logged): void {
            $logged[] = $message;
        });

        $output = $this->service($manage, null, null, $this->createLocationConfigurator(self::sshConnection()))->getSnapshots('id');

        static::assertSame('', $output);
        static::assertCount(1, $logged);
        static::assertStringContainsString('ssh failed', $logged[0]);
        static::assertStringNotContainsString('muwa-remote', $logged[0]);
        static::assertSame([], $this->credentialFiles());
    }

    public function testUnlockUsesTheLocationOfTheRepository(): void
    {
        $this->backupRepository->method('getBackupRepositoryById')->willReturn($this->sftpEntity());
        $configurator = $this->createLocationConfigurator(self::sshConnection());
        $locations = [];
        $service = new class(
            $this->logger,
            $this->backupRepository,
            $this->createMock(BackupFileSnapshotsRepository::class),
            $this->checks,
            $this->settings,
            $this->helper,
            $this->createMock(EventDispatcherInterface::class),
            $configurator,
            $locations
        ) extends ManageRepository {
            /** @param list<RepositoryLocation> $locations */
            public function __construct($a, $b, $c, $d, $e, $f, $g, $h, private array &$locations)
            {
                parent::__construct($a, $b, $c, $d, $e, $f, $g, $h);
            }

            protected function createUnlockClient(RepositoryLocation $location): LocalBackupClient
            {
                $this->locations[] = $location;

                return new class extends LocalBackupClient {
                    public function runUnlockCommand(): void
                    {
                    }
                };
            }
        };

        $service->unlockRepository('id');

        static::assertSame([RepositoryLocation::SFTP], $locations);
    }

    public function testStatsOfSftpRepositoryDoNotRequireALocalFolder(): void
    {
        $this->backupRepository->method('getBackupRepositoryById')->willReturn($this->sftpEntity());
        $manage = new RecordingManage();
        $manage->output = '{"total_size": 1234}';

        $service = $this->service($manage, null, null, $this->createLocationConfigurator(self::sshConnection()));

        static::assertSame('{"total_size": 1234}', $service->getRepositoryStatsById('id'));
        static::assertSame(RepositoryLocationTypes::SFTP, $manage->calls[0]['type']);
    }

    public function testRawDataSizeUsesRawDataModeOverSftp(): void
    {
        $this->backupRepository->method('getBackupRepositoryById')->willReturn($this->sftpEntity());
        $manage = new RecordingManage();
        $manage->output = '{"total_size": 1234, "total_file_count": 3}';

        $service = $this->service($manage, null, null, $this->createLocationConfigurator(self::sshConnection()));

        static::assertSame(1234, $service->getRepositoryRawDataSizeById('id'));
        static::assertSame(RepositoryLocationTypes::SFTP, $manage->calls[0]['type']);
        static::assertSame(\MuckiRestic\Core\StatsModes::RAW_DATA, $manage->getStatsMode());
        static::assertSame([], $this->credentialFiles());
    }
}
