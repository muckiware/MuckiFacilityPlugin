<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Doctrine\DBAL\Connection;

use MuckiFacilityPlugin\MuckiFacilityPlugin;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Checks\BackupRepositoryChecksDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Runs\BackupRunDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Snapshots\BackupRepositorySnapshotsDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Stats\BackupRepositoryStatsDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Uploads\BackupRepositoryUploadsDefinition;
use MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionDefinition;
use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionDefinition;
use MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleDefinition;
use MuckiFacilityPlugin\Core\Content\DatabaseConnection\DatabaseConnectionDefinition;
use MuckiFacilityPlugin\Migration\Migration1794744000;
use MuckiFacilityPlugin\Migration\Migration1796731200;
use MuckiFacilityPlugin\Migration\Migration1798275600;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Uninstalling without "keep data" used to leave all four `muwa_*` tables in place, repository
 * passwords included — the branch for that case (`uninstall()` without `keepUserData()`) was
 * empty. Verifies the private `dropPluginTables()` via reflection with a mocked Connection, so it
 * needs no Shopware bootstrap or real database.
 */
class MuckiFacilityPluginUninstallTest extends TestCase
{
    public function testUninstallDropsChildTablesBeforeTheRepositoryTableTheyReference(): void
    {
        $executedStatements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')
            ->willReturnCallback(function (string $sql) use (&$executedStatements): int {
                $executedStatements[] = $sql;
                return 0;
            });

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')
            ->with(Connection::class)
            ->willReturn($connection);

        $plugin = new MuckiFacilityPlugin(true, __DIR__);
        $plugin->setContainer($container);

        $dropPluginTables = new \ReflectionMethod(MuckiFacilityPlugin::class, 'dropPluginTables');
        $dropPluginTables->setAccessible(true);
        $dropPluginTables->invoke($plugin);

        self::assertCount(11, $executedStatements);

        $expectedOrder = [
            Migration1794744000::TABLE,
            BackupScheduleDefinition::ENTITY_NAME,
            BackupRepositoryUploadsDefinition::ENTITY_NAME,
            BackupRepositoryStatsDefinition::ENTITY_NAME,
            BackupRepositorySnapshotsDefinition::ENTITY_NAME,
            BackupRepositoryChecksDefinition::ENTITY_NAME,
            BackupRunDefinition::ENTITY_NAME,
            BackupRepositoryDefinition::ENTITY_NAME,
            DatabaseConnectionDefinition::ENTITY_NAME,
            S3ConnectionDefinition::ENTITY_NAME,
            SshConnectionDefinition::ENTITY_NAME,
        ];

        foreach ($expectedOrder as $index => $tableName) {
            self::assertStringContainsString('DROP TABLE IF EXISTS', $executedStatements[$index]);
            self::assertStringContainsString(
                '`'.$tableName.'`',
                $executedStatements[$index],
                sprintf('Statement %d should target `%s`, ran: %s', $index, $tableName, $executedStatements[$index])
            );
        }

        self::assertStringContainsString(
            '`'.SshConnectionDefinition::ENTITY_NAME.'`',
            $executedStatements[array_key_last($executedStatements)],
            'connection tables must be dropped after muwa_backup_repository (foreign keys)'
        );
    }

    public function testUninstallRemovesFlowsAndMailTemplatesBeforeDroppingTables(): void
    {
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = [$sql, $params];
                return 0;
            });
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(Connection::class)->willReturn($connection);
        $context = $this->createMock(UninstallContext::class);
        $context->method('keepUserData')->willReturn(false);

        $plugin = new MuckiFacilityPlugin(true, __DIR__);
        $plugin->setContainer($container);
        $plugin->uninstall($context);

        self::assertStringContainsString('DELETE FROM `flow`', $statements[0][0]);
        self::assertSame(
            array_map(Uuid::fromHexToBytes(...), [
                Migration1796731200::FLOW_ID_SUCCEEDED,
                Migration1796731200::FLOW_ID_FAILED,
                Migration1798275600::FLOW_ID_RUNTIME,
                Migration1798275600::FLOW_ID_STORAGE,
            ]),
            $statements[0][1]['ids']
        );
        $mailTemplateTypes = [...Migration1796731200::MAIL_TEMPLATE_TYPES, ...Migration1798275600::MAIL_TEMPLATE_TYPES];
        self::assertStringContainsString('`mail_template`', $statements[1][0]);
        self::assertStringContainsString('DELETE', $statements[1][0]);
        self::assertSame($mailTemplateTypes, $statements[1][1]['names']);
        self::assertStringContainsString('DELETE FROM `mail_template_type`', $statements[2][0]);
        self::assertSame($mailTemplateTypes, $statements[2][1]['names']);
        self::assertStringContainsString('DROP TABLE IF EXISTS', $statements[3][0]);
        self::assertCount(14, $statements);
    }

    public function testUninstallWithKeepUserDataLeavesFlowsAndMailTemplates(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(Connection::class)->willReturn($connection);
        $context = $this->createMock(UninstallContext::class);
        $context->method('keepUserData')->willReturn(true);

        $plugin = new MuckiFacilityPlugin(true, __DIR__);
        $plugin->setContainer($container);
        $plugin->uninstall($context);
    }

    public function testDatabaseConnectionTableIsDroppedAfterBackupRepository(): void
    {
        $executedStatements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')
            ->willReturnCallback(function (string $sql) use (&$executedStatements): int {
                $executedStatements[] = $sql;
                return 0;
            });
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(Connection::class)->willReturn($connection);

        $plugin = new MuckiFacilityPlugin(true, __DIR__);
        $plugin->setContainer($container);
        $dropPluginTables = new \ReflectionMethod(MuckiFacilityPlugin::class, 'dropPluginTables');
        $dropPluginTables->setAccessible(true);
        $dropPluginTables->invoke($plugin);

        $find = static function (string $table) use ($executedStatements): int {
            foreach ($executedStatements as $i => $sql) {
                if (str_contains($sql, '`'.$table.'`')) {
                    return $i;
                }
            }
            return -1;
        };

        $repo = $find('muwa_backup_repository');
        $conn = $find('muwa_database_connection');
        self::assertGreaterThanOrEqual(0, $repo);
        self::assertGreaterThan($repo, $conn);
    }

    public function testUploadsAreDroppedBeforeRepositoryAndS3ConnectionAfter(): void
    {
        $dropped = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')
            ->willReturnCallback(function (string $sql) use (&$dropped): int {
                preg_match('/`([^`]+)`/', $sql, $m);
                $dropped[] = $m[1];
                return 0;
            });
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with(Connection::class)->willReturn($connection);

        $plugin = new MuckiFacilityPlugin(true, __DIR__);
        $plugin->setContainer($container);
        $dropPluginTables = new \ReflectionMethod(MuckiFacilityPlugin::class, 'dropPluginTables');
        $dropPluginTables->setAccessible(true);
        $dropPluginTables->invoke($plugin);

        self::assertLessThan(
            array_search('muwa_backup_repository', $dropped, true),
            array_search('muwa_backup_repository_uploads', $dropped, true)
        );
        self::assertLessThan(
            array_search('muwa_backup_repository', $dropped, true),
            array_search('muwa_backup_run', $dropped, true)
        );
        self::assertLessThan(
            array_search('muwa_s3_connection', $dropped, true),
            array_search('muwa_backup_repository', $dropped, true)
        );
        self::assertLessThan(
            array_search('muwa_ssh_connection', $dropped, true),
            array_search('muwa_backup_repository', $dropped, true)
        );
    }
}
