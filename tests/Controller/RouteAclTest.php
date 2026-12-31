<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Symfony\Component\Routing\Attribute\Route;

use MuckiFacilityPlugin\Controller\BackupController;
use MuckiFacilityPlugin\Controller\BackupRepositoryHooksController;
use MuckiFacilityPlugin\Controller\BackupRunController;
use MuckiFacilityPlugin\Controller\BackupRepositoryMirrorController;
use MuckiFacilityPlugin\Controller\BatchFileController;
use MuckiFacilityPlugin\Controller\DatabaseConnectionController;
use MuckiFacilityPlugin\Controller\DumpReportController;
use MuckiFacilityPlugin\Controller\FilesystemController;
use MuckiFacilityPlugin\Controller\InitBackupRepositoryController;
use MuckiFacilityPlugin\Controller\ManageController;
use MuckiFacilityPlugin\Controller\ResticController;
use MuckiFacilityPlugin\Controller\S3ConnectionController;
use MuckiFacilityPlugin\Controller\SshConnectionController;
use MuckiFacilityPlugin\Controller\RestoreDirectoryController;
use MuckiFacilityPlugin\Controller\RestoreSnapshotController;
use MuckiFacilityPlugin\Controller\ScheduleController;
use MuckiFacilityPlugin\Controller\TakeoverBackupRepositoryController;

/**
 * Jede API-Route des Plugins muss ein ACL-Recht mitbringen.
 *
 * `_routeScope: api` prueft nur, dass ueberhaupt authentifiziert wurde — ohne `_acl` darf jeder
 * Admin-Account und jede Integration die Route aufrufen, unabhaengig von der Rolle. Der Test
 * liest die Route-Attribute per Reflection und braucht deshalb keinen Shopware-Bootstrap.
 */
class RouteAclTest extends TestCase
{
    /**
     * @return array<string, array{class-string, string, array<int, string>}>
     */
    public static function routeAclProvider(): array
    {
        return [
            'backup process' => [
                BackupController::class,
                'process',
                ['muwa_backup_repository:backup'],
            ],
            'backup run status' => [
                BackupRunController::class,
                'status',
                ['muwa_backup_repository:read'],
            ],
            'dump reports' => [
                DumpReportController::class,
                'reports',
                ['muwa_backup_repository:read'],
            ],
            'backup schedule' => [
                ScheduleController::class,
                'configure',
                ['muwa_backup_repository:update'],
            ],
            'backup schedule preview' => [
                ScheduleController::class,
                'preview',
                ['muwa_backup_repository:read'],
            ],
            'repository init' => [
                InitBackupRepositoryController::class,
                'initRepository',
                ['muwa_backup_repository:create'],
            ],
            'repository takeover' => [
                TakeoverBackupRepositoryController::class,
                'takeover',
                ['muwa_backup_repository:create'],
            ],
            'repository path suggestions' => [
                TakeoverBackupRepositoryController::class,
                'pathSuggestions',
                ['muwa_backup_repository:update'],
            ],
            'restore process' => [
                RestoreSnapshotController::class,
                'process',
                ['muwa_backup_repository:restore'],
            ],
            'restore directory' => [
                RestoreDirectoryController::class,
                'directory',
                ['muwa_backup_repository:restore'],
            ],
            'restore download prepare' => [
                RestoreDirectoryController::class,
                'downloadPrepare',
                ['muwa_backup_repository:restore'],
            ],
            'restore delete' => [
                RestoreDirectoryController::class,
                'delete',
                ['muwa_backup_repository:restore'],
            ],
            'get snapshots' => [
                ManageController::class,
                'getSnapshots',
                ['muwa_backup_repository:read'],
            ],
            'remove snapshots' => [
                ManageController::class,
                'removeSnapshots',
                ['muwa_backup_repository:snapshot_delete'],
            ],
            'repository stats' => [
                ManageController::class,
                'getRepositoryStats',
                ['muwa_backup_repository:read'],
            ],
            'repository unlock' => [
                ManageController::class,
                'unlockRepository',
                ['muwa_backup_repository:update'],
            ],
            'batch file upload' => [
                BatchFileController::class,
                'upload',
                ['muwa_backup_repository:execute_commands'],
            ],
            'backup repository hooks' => [
                BackupRepositoryHooksController::class,
                'update',
                ['muwa_backup_repository:execute_commands'],
            ],
            'backup repository mirror' => [
                BackupRepositoryMirrorController::class,
                'update',
                ['muwa_backup_repository:update'],
            ],
            'filesystem directories' => [
                FilesystemController::class,
                'listDirectories',
                ['muwa_backup_repository:update'],
            ],
            'filesystem files' => [
                FilesystemController::class,
                'listFiles',
                ['muwa_backup_repository:update'],
            ],
            'filesystem check dump path' => [
                FilesystemController::class,
                'checkDumpPath',
                ['muwa_backup_repository:update'],
            ],
            'database connection save' => [
                DatabaseConnectionController::class,
                'save',
                ['muwa_database_connection:update'],
            ],
            'database connection test' => [
                DatabaseConnectionController::class,
                'testConnection',
                ['muwa_database_connection:update'],
            ],
            'S3 connection save' => [
                S3ConnectionController::class,
                'save',
                ['muwa_s3_connection:update'],
            ],
            'S3 connection test' => [
                S3ConnectionController::class,
                'testConnection',
                ['muwa_s3_connection:update'],
            ],
            'SSH connection save' => [
                SshConnectionController::class,
                'save',
                ['muwa_ssh_connection:update'],
            ],
            'SSH connection scan host key' => [
                SshConnectionController::class,
                'scanHostKey',
                ['muwa_ssh_connection:update'],
            ],
            'SSH connection test' => [
                SshConnectionController::class,
                'testConnection',
                ['muwa_ssh_connection:update'],
            ],
            'restic info' => [
                ResticController::class,
                'getInfo',
                ['system_config:read'],
            ],
        ];
    }

    /**
     * Routes that are deliberately reachable without an authenticated admin session. Each one must
     * protect itself otherwise (here: a short-lived single-use token) and is listed explicitly.
     *
     * @return array<string, array{class-string, string}>
     */
    public static function publicTokenRouteProvider(): array
    {
        return [
            'restore download' => [RestoreDirectoryController::class, 'download'],
        ];
    }

    /**
     * @param class-string $controllerClass
     */
    #[DataProvider('publicTokenRouteProvider')]
    public function testPublicRoutesRequireNoAuthButAreExplicitlyListed(
        string $controllerClass,
        string $methodName
    ): void {
        $defaults = $this->getRouteDefaults($controllerClass, $methodName);

        self::assertArrayHasKey('auth_required', $defaults);
        self::assertFalse($defaults['auth_required']);
        self::assertArrayNotHasKey(PlatformRequest::ATTRIBUTE_ACL, $defaults);
    }

    /**
     * @param class-string $controllerClass
     * @param array<int, string> $expectedPrivileges
     */
    #[DataProvider('routeAclProvider')]
    public function testRouteRequiresAclPrivileges(
        string $controllerClass,
        string $methodName,
        array $expectedPrivileges
    ): void {
        $defaults = $this->getRouteDefaults($controllerClass, $methodName);

        self::assertArrayHasKey(
            PlatformRequest::ATTRIBUTE_ACL,
            $defaults,
            sprintf('%s::%s() hat keine ACL-Pruefung', $controllerClass, $methodName)
        );
        self::assertSame($expectedPrivileges, $defaults[PlatformRequest::ATTRIBUTE_ACL]);
    }

    /**
     * Faengt Routes ab, die spaeter ohne ACL dazukommen.
     */
    public function testEveryRouteInControllerNamespaceIsCovered(): void
    {
        $covered = [];
        foreach (self::routeAclProvider() as $case) {
            $covered[] = $case[0] . '::' . $case[1];
        }
        foreach (self::publicTokenRouteProvider() as $case) {
            $covered[] = $case[0] . '::' . $case[1];
        }

        $uncovered = [];
        foreach (glob(__DIR__ . '/../../src/Controller/*.php') ?: [] as $controllerFile) {
            $controllerClass = 'MuckiFacilityPlugin\\Controller\\' . basename($controllerFile, '.php');

            $reflectionClass = new \ReflectionClass($controllerClass);
            foreach ($reflectionClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getAttributes(Route::class) === []) {
                    continue;
                }

                $identifier = $controllerClass . '::' . $method->getName();
                if (!in_array($identifier, $covered, true)) {
                    $uncovered[] = $identifier;
                }
            }
        }

        self::assertSame(
            [],
            $uncovered,
            'Neue Route ohne ACL-Abdeckung in diesem Test: ' . implode(', ', $uncovered)
        );
    }

    /**
     * @param class-string $controllerClass
     * @return array<string, mixed>
     */
    private function getRouteDefaults(string $controllerClass, string $methodName): array
    {
        $reflectionMethod = new \ReflectionMethod($controllerClass, $methodName);
        $routeAttributes = $reflectionMethod->getAttributes(Route::class);

        self::assertCount(
            1,
            $routeAttributes,
            sprintf('%s::%s() hat kein Route-Attribut', $controllerClass, $methodName)
        );

        return $routeAttributes[0]->newInstance()->getDefaults();
    }
}
