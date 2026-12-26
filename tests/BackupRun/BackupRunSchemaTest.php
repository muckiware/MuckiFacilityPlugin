<?php declare(strict_types=1);
namespace MuckiFacilityPlugin\tests\BackupRun;

use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Runs\BackupRunDefinition;
use MuckiFacilityPlugin\Migration\Migration1795860000;
use MuckiFacilityPlugin\Migration\Migration1795910400;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;

final class BackupRunSchemaTest extends TestCase
{
    public function testMigrationCreatesTableWithCascadeAndIndexes(): void
    {
        $method = new \ReflectionMethod(Migration1795860000::class, 'sql');
        $method->setAccessible(true);
        $sql = $method->invoke(new Migration1795860000());
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `muwa_backup_run`', $sql);
        self::assertStringContainsString('REFERENCES `muwa_backup_repository` (`id`) ON DELETE CASCADE', $sql);
        self::assertStringContainsString('KEY `idx.muwa_backup_run.repository_created` (`backup_repository_id`, `created_at`)', $sql);
        self::assertStringContainsString('KEY `idx.muwa_backup_run.status` (`status`)', $sql);
        self::assertStringContainsString('`error` VARCHAR(1024) NULL', $sql);
    }

    public function testDumpReportMigrationAddsNullableJsonColumnOnlyOnce(): void
    {
        $source = (string) file_get_contents((new \ReflectionClass(Migration1795910400::class))->getFileName());

        self::assertSame(1795910400, (new Migration1795910400())->getCreationTimestamp());
        self::assertStringContainsString("columnExists(\$connection, 'muwa_backup_run', 'dump_report')", $source);
        self::assertStringContainsString('ADD COLUMN `dump_report` JSON NULL AFTER `error`', $source);
    }

    public function testDiscrepancyMigrationAddsNullableColumnsOnlyOnce(): void
    {
        $executed = [];
        foreach ([false, true] as $exists) {
            $migration = new class($exists) extends \MuckiFacilityPlugin\Migration\Migration1798272000 {
                public function __construct(private readonly bool $exists)
                {
                }

                protected function columnExists(\Doctrine\DBAL\Connection $connection, string $table, string $column): bool
                {
                    return $this->exists;
                }
            };
            $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
            $statements = [];
            $connection->method('executeStatement')->willReturnCallback(function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 0;
            });
            $migration->update($connection);
            $executed[] = $statements;
        }

        self::assertSame([
            'ALTER TABLE `muwa_backup_run` ADD COLUMN `snapshot_size` BIGINT NULL',
            'ALTER TABLE `muwa_backup_repository` ADD COLUMN `runtime_discrepancy_threshold` INT NULL',
            'ALTER TABLE `muwa_backup_repository` ADD COLUMN `storage_discrepancy_threshold` INT NULL',
        ], $executed[0]);
        self::assertSame([], $executed[1]);
    }

    public function testRepositoryThresholdsAreOptionalFields(): void
    {
        $fields = $this->fields(new BackupRepositoryDefinition());
        foreach (['runtimeDiscrepancyThreshold', 'storageDiscrepancyThreshold'] as $propertyName) {
            $field = $fields->get($propertyName);
            self::assertNotNull($field, $propertyName);
            self::assertNull($field->getFlag(\Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required::class));
            self::assertNull($field->getFlag(WriteProtected::class));
        }
    }

    public function testWarningIsNotActive(): void
    {
        self::assertFalse(BackupRunStatus::WARNING->isActive());
        self::assertSame('warning', BackupRunStatus::WARNING->value);
    }

    public function testAllFieldsAreWriteProtectedForGenericApi(): void
    {
        $fields = $this->fields(new BackupRunDefinition());

        foreach ([
            'backupRepositoryId', 'status', 'step', 'stepCurrent', 'stepTotal',
            'source', 'error', 'dumpReport', 'snapshotSize', 'queuedAt', 'startedAt', 'finishedAt',
        ] as $propertyName) {
            $field = $fields->get($propertyName);
            self::assertNotNull($field, 'Missing field: ' . $propertyName);
            $flag = $field->getFlag(WriteProtected::class);
            self::assertInstanceOf(WriteProtected::class, $flag, $propertyName . ' must be write protected');
            self::assertTrue($flag->isAllowed(Context::SYSTEM_SCOPE));
            self::assertFalse($flag->isAllowed(Context::CRUD_API_SCOPE));
        }
        self::assertNotNull($fields->get('backupRepository'));
    }

    public function testRepositoryExposesBackupRunsWithCascadeDelete(): void
    {
        $fields = $this->fields(new BackupRepositoryDefinition());
        $field = $fields->get('backupRuns');
        self::assertNotNull($field);
        self::assertInstanceOf(CascadeDelete::class, $field->getFlag(CascadeDelete::class));
    }

    public function testStatusIsActiveOnlyForWaitingAndRunning(): void
    {
        self::assertTrue(BackupRunStatus::WAITING->isActive());
        self::assertTrue(BackupRunStatus::RUNNING->isActive());
        self::assertFalse(BackupRunStatus::SUCCEEDED->isActive());
        self::assertFalse(BackupRunStatus::FAILED->isActive());
        self::assertFalse(BackupRunStatus::SKIPPED->isActive());
        self::assertFalse(BackupRunStatus::ABORTED->isActive());
    }

    private function fields(object $definition): object
    {
        $method = new \ReflectionMethod($definition, 'defineFields');
        $method->setAccessible(true);
        return $method->invoke($definition)->compile(
            new \Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry(
                new \Symfony\Component\DependencyInjection\ContainerBuilder(), [], []
            )
        );
    }
}
