<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Controller;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;

use MuckiFacilityPlugin\Controller\InitBackupRepositoryController;
use MuckiFacilityPlugin\Core\Content\DatabaseConnection\DatabaseConnectionEntity;
use MuckiFacilityPlugin\Services\Content\BackupRepository as BackupRepositoryService;
use MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionEntity;
use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionEntity;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Services\Content\DatabaseConnectionRepository;
use MuckiFacilityPlugin\Services\Content\S3ConnectionRepository;
use MuckiFacilityPlugin\Services\Content\SshConnectionRepository;
use MuckiFacilityPlugin\Services\Mirror\MirrorTargetValidator;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationValidator;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiRestic\Entity\Result\ResultEntity;

/**
 * Only the database connection check: a non-existing connection id must fail before
 * `restic init` instead of ending in a foreign key error after the restic repository exists.
 */
class InitBackupRepositoryControllerTest extends TestCase
{
    public function testUnknownDatabaseConnectionIsRejectedBeforeResticInit(): void
    {
        $connectionId = Uuid::randomHex();

        $backupRepositoryService = $this->createMock(BackupRepositoryService::class);
        $backupRepositoryService->expects(static::never())->method('prepareStoredPassword');
        $backupRepositoryService->expects(static::never())->method('initRepository');
        $backupRepositoryService->expects(static::never())->method('createBackupRepository');

        $databaseConnectionRepository = $this->createMock(DatabaseConnectionRepository::class);
        $databaseConnectionRepository->expects(static::once())
            ->method('getById')
            ->with($connectionId)
            ->willReturn(null);

        $controller = $this->controller($backupRepositoryService, $databaseConnectionRepository);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Database connection not found');

        $controller->initRepository($this->input(['databaseConnectionId' => $connectionId]), Context::createDefaultContext());
    }

    public function testExistingDatabaseConnectionPassesTheCheck(): void
    {
        $connectionId = Uuid::randomHex();

        $backupRepositoryService = $this->createMock(BackupRepositoryService::class);
        // stop right after the input checks
        $backupRepositoryService->expects(static::once())
            ->method('prepareStoredPassword')
            ->willThrowException(new \RuntimeException('stop after input checks'));

        $databaseConnectionRepository = $this->createMock(DatabaseConnectionRepository::class);
        $databaseConnectionRepository->method('getById')->willReturn(new DatabaseConnectionEntity());

        $controller = $this->controller($backupRepositoryService, $databaseConnectionRepository);

        $this->expectExceptionMessage('stop after input checks');

        $controller->initRepository($this->input(['databaseConnectionId' => $connectionId]), Context::createDefaultContext());
    }

    public function testDefaultConnectionNeedsNoLookup(): void
    {
        $backupRepositoryService = $this->createMock(BackupRepositoryService::class);
        $backupRepositoryService->method('prepareStoredPassword')
            ->willThrowException(new \RuntimeException('stop after input checks'));

        $databaseConnectionRepository = $this->createMock(DatabaseConnectionRepository::class);
        $databaseConnectionRepository->expects(static::never())->method('getById');

        $controller = $this->controller($backupRepositoryService, $databaseConnectionRepository);

        $this->expectExceptionMessage('stop after input checks');

        $controller->initRepository($this->input(['databaseConnectionId' => null]), Context::createDefaultContext());
    }

    /**
     * S-02: a hook configuration in the init request requires the dedicated privilege.
     */
    public function testHookConfigurationRequiresItsOwnPrivilege(): void
    {
        $backupRepositoryService = $this->createMock(BackupRepositoryService::class);
        $backupRepositoryService->expects(static::never())->method('prepareStoredPassword');

        $databaseConnectionRepository = $this->createMock(DatabaseConnectionRepository::class);

        $controller = $this->controller($backupRepositoryService, $databaseConnectionRepository);

        // AdminApiSource without the privilege: createDefaultContext() is a system context
        // whose isAllowed() is always true and would not exercise the check.
        $source = new \Shopware\Core\Framework\Api\Context\AdminApiSource(Uuid::randomHex());
        $source->setPermissions([]);
        $response = $controller->initRepository($this->input([
            'preBackupCommandType' => 'batch',
            'preBackupCommand' => '/shop/files/private/mucki-facility/batch/nightly.sh',
        ]), new Context($source));

        static::assertSame(403, $response->getStatusCode());
        $errors = json_decode((string) $response->getContent(), true)['errors'];
        static::assertSame('MUWA_MISSING_PRIVILEGE', $errors[0]['code']);
    }

    /**
     * S-02: hook values are validated before anything expensive happens.
     */
    public function testInvalidHookConfigurationIsRejected(): void
    {
        $backupRepositoryService = $this->createMock(BackupRepositoryService::class);
        $backupRepositoryService->expects(static::never())->method('prepareStoredPassword');

        $databaseConnectionRepository = $this->createMock(DatabaseConnectionRepository::class);

        $controller = $this->controller($backupRepositoryService, $databaseConnectionRepository);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid backup command configuration');

        $controller->initRepository($this->input([
            'preBackupCommandType' => 'bash',
        ]), Context::createDefaultContext());
    }

    /**
     * S-02: with the privilege, a hook configuration passes the check (and stops at the
     * mocked next step, as in the existing flow tests).
     */
    public function testHookConfigurationPassesWithPrivilege(): void
    {
        $backupRepositoryService = $this->createMock(BackupRepositoryService::class);
        $backupRepositoryService->method('prepareStoredPassword')
            ->willThrowException(new \RuntimeException('stop after input checks'));

        $databaseConnectionRepository = $this->createMock(DatabaseConnectionRepository::class);

        $controller = $this->controller($backupRepositoryService, $databaseConnectionRepository);

        $this->expectExceptionMessage('stop after input checks');

        $controller->initRepository($this->input([
            'preBackupCommandType' => 'batch',
            'preBackupCommand' => '/shop/files/private/mucki-facility/batch/nightly.sh',
        ]), $this->contextWithExecuteCommandsPrivilege());
    }

    private function controller(
        BackupRepositoryService $service,
        DatabaseConnectionRepository $databaseConnections,
        ?SshConnectionRepository $ssh = null,
        ?S3ConnectionRepository $s3 = null,
        ?MirrorTargetValidator $mirrorValidator = null
    ): InitBackupRepositoryController
    {
        return new InitBackupRepositoryController(
            $service,
            $databaseConnections,
            new RepositoryLocationValidator(
                $ssh ?? $this->createMock(SshConnectionRepository::class),
                $s3 ?? $this->createMock(S3ConnectionRepository::class),
                $mirrorValidator ?? $this->createMock(MirrorTargetValidator::class)
            )
        );
    }

    private function errorOf(\Symfony\Component\HttpFoundation\JsonResponse $response): array
    {
        static::assertSame(400, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true)['errors'][0];
    }

    private function sshWithHostKey(string $hostKey): SshConnectionRepository
    {
        $connection = new SshConnectionEntity();
        $connection->setHostKey($hostKey);
        $ssh = $this->createMock(SshConnectionRepository::class);
        $ssh->method('getById')->willReturn($connection);

        return $ssh;
    }

    private function nothingHappens(): BackupRepositoryService
    {
        $service = $this->createMock(BackupRepositoryService::class);
        $service->expects(static::never())->method('prepareStoredPassword');
        $service->expects(static::never())->method('initRepository');
        $service->expects(static::never())->method('createBackupRepository');

        return $service;
    }

    public function testSftpWithoutConnectionIsRejected(): void
    {
        $response = $this->controller($this->nothingHappens(), $this->createMock(DatabaseConnectionRepository::class))
            ->initRepository($this->input(['locationType' => 'sftp', 'repositoryPath' => '/srv/restic']), Context::createDefaultContext());

        static::assertSame('MUWA_INVALID_REPOSITORY_LOCATION', $this->errorOf($response)['code']);
    }

    public function testSftpWithUnconfirmedHostKeyIsRejected(): void
    {
        $response = $this->controller(
            $this->nothingHappens(),
            $this->createMock(DatabaseConnectionRepository::class),
            $this->sshWithHostKey('  ')
        )->initRepository($this->input([
            'locationType' => 'sftp',
            'sshConnectionId' => Uuid::randomHex(),
            'repositoryPath' => '/srv/restic',
        ]), Context::createDefaultContext());

        $error = $this->errorOf($response);
        static::assertSame('MUWA_INVALID_REPOSITORY_LOCATION', $error['code']);
        static::assertStringContainsString('host key', $error['detail']);
    }

    public function testUnknownLocationTypeIsRejected(): void
    {
        $response = $this->controller($this->nothingHappens(), $this->createMock(DatabaseConnectionRepository::class))
            ->initRepository($this->input(['locationType' => 'ftp']), Context::createDefaultContext());

        static::assertSame('MUWA_INVALID_REPOSITORY_LOCATION', $this->errorOf($response)['code']);
    }

    public function testSftpInitWritesLocationAndSkipsLocalPathChecks(): void
    {
        $sshId = Uuid::randomHex();
        $service = $this->createMock(BackupRepositoryService::class);
        $service->method('prepareStoredPassword')->willReturn('stored');
        $service->expects(static::once())->method('initRepository')->with(static::callback(
            static function (BackupRepositorySettings $s) use ($sshId): bool {
                return $s->getLocation() === RepositoryLocation::SFTP
                    && $s->getSshConnectionId() === $sshId
                    && $s->getS3ConnectionId() === null
                    && $s->getRepositoryPath() === '/srv/restic';
            }
        ))->willReturn(new ResultEntity());
        $service->expects(static::once())->method('createBackupRepository');

        // repository path equals restore path: only a problem for local repositories
        $response = $this->controller($service, $this->createMock(DatabaseConnectionRepository::class), $this->sshWithHostKey('host ssh-ed25519 AAAA'))
            ->initRepository($this->input([
                'locationType' => 'sftp',
                'sshConnectionId' => $sshId,
                'repositoryPath' => '/srv/restic',
                'restorePath' => '/srv/restic',
            ]), Context::createDefaultContext());

        static::assertSame(200, $response->getStatusCode());
    }

    public function testS3InitStoresRootPathWhenPathIsMissing(): void
    {
        $s3Id = Uuid::randomHex();
        $s3 = $this->createMock(S3ConnectionRepository::class);
        $s3->method('getById')->willReturn(new S3ConnectionEntity());
        $mirror = $this->createMock(MirrorTargetValidator::class);
        $mirror->method('findRemoteOverlap')->willReturn(null);

        $service = $this->createMock(BackupRepositoryService::class);
        $service->method('prepareStoredPassword')->willReturn('stored');
        $service->expects(static::once())->method('initRepository')->with(static::callback(
            static function (BackupRepositorySettings $s) use ($s3Id): bool {
                return $s->getLocation() === RepositoryLocation::S3
                    && $s->getS3ConnectionId() === $s3Id
                    && $s->getS3Bucket() === 'muwa-bucket'
                    && $s->getSshConnectionId() === null
                    && $s->getRepositoryPath() === '/';
            }
        ))->willReturn(new ResultEntity());
        $service->expects(static::once())->method('createBackupRepository');

        $response = $this->controller($service, $this->createMock(DatabaseConnectionRepository::class), null, $s3, $mirror)
            ->initRepository($this->input([
                'locationType' => 's3',
                's3ConnectionId' => $s3Id,
                's3Bucket' => 'muwa-bucket',
                'repositoryPath' => null,
            ]), Context::createDefaultContext());

        static::assertSame(200, $response->getStatusCode());
    }

    public function testS3WithInvalidBucketIsRejected(): void
    {
        $s3 = $this->createMock(S3ConnectionRepository::class);
        $s3->method('getById')->willReturn(new S3ConnectionEntity());

        $response = $this->controller($this->nothingHappens(), $this->createMock(DatabaseConnectionRepository::class), null, $s3)
            ->initRepository($this->input([
                'locationType' => 's3',
                's3ConnectionId' => Uuid::randomHex(),
                's3Bucket' => 'Bad_Bucket',
            ]), Context::createDefaultContext());

        static::assertSame('MUWA_INVALID_REPOSITORY_LOCATION', $this->errorOf($response)['code']);
    }

    public function testS3OverlapIsRejectedWithRepositoryName(): void
    {
        $s3 = $this->createMock(S3ConnectionRepository::class);
        $s3->method('getById')->willReturn(new S3ConnectionEntity());
        $mirror = $this->createMock(MirrorTargetValidator::class);
        $mirror->expects(static::once())->method('findRemoteOverlap')
            ->with(static::anything(), static::anything(), 'muwa-bucket', 'shop/db')
            ->willReturn('Other repo');

        $response = $this->controller($this->nothingHappens(), $this->createMock(DatabaseConnectionRepository::class), null, $s3, $mirror)
            ->initRepository($this->input([
                'locationType' => 's3',
                's3ConnectionId' => Uuid::randomHex(),
                's3Bucket' => 'muwa-bucket',
                'repositoryPath' => '//shop//db/',
            ]), Context::createDefaultContext());

        $error = $this->errorOf($response);
        static::assertSame('MUWA_REMOTE_TARGET_OVERLAP', $error['code']);
        static::assertSame('Other repo', $error['meta']['repositoryName']);
    }

    public function testLocalInitIsUnchanged(): void
    {
        $service = $this->createMock(BackupRepositoryService::class);
        $service->method('prepareStoredPassword')->willReturn('stored');
        $service->expects(static::once())->method('initRepository')->with(static::callback(
            static fn (BackupRepositorySettings $s): bool => $s->getLocation() === RepositoryLocation::LOCAL
                && $s->getRepositoryPath() === '/var/backup/repo'
        ))->willReturn(new ResultEntity());
        $service->expects(static::once())->method('createBackupRepository');

        $response = $this->controller($service, $this->createMock(DatabaseConnectionRepository::class))
            ->initRepository($this->input([]), Context::createDefaultContext());

        static::assertSame(200, $response->getStatusCode());
    }

    public function testLocalPathEqualToRestorePathStillFails(): void
    {
        $this->expectExceptionMessage('Repository path and restore path must be different');

        $this->controller($this->nothingHappens(), $this->createMock(DatabaseConnectionRepository::class))
            ->initRepository($this->input(['restorePath' => '/var/backup/repo']), Context::createDefaultContext());
    }

    private function contextWithExecuteCommandsPrivilege(): Context
    {
        $source = new \Shopware\Core\Framework\Api\Context\AdminApiSource(Uuid::randomHex());
        $source->setPermissions(['muwa_backup_repository:execute_commands']);

        return new Context($source);
    }

    /**
     * @param array<string, mixed> $override
     */
    private function input(array $override): RequestDataBag
    {
        return new RequestDataBag(array_merge([
            'id' => Uuid::randomHex(),
            'name' => 'Shop backup',
            'type' => 'completeDatabaseSingleFile',
            'repositoryPath' => '/var/backup/repo',
            'restorePath' => '/var/backup/restore',
            'repositoryPassword' => 'repo-pw',
            'repositoryRepeatPassword' => 'repo-pw',
        ], $override));
    }
}
