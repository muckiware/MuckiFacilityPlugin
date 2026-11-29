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
namespace MuckiFacilityPlugin\tests\Backup\Database;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Spatie\DbDumper\Exceptions\CannotStartDump;
use Spatie\DbDumper\Exceptions\DumpFailed;
use Symfony\Component\Process\Process;

use MuckiFacilityPlugin\Backup\Database\DumpObjectFilter;
use MuckiFacilityPlugin\Backup\Database\InspectionOptions;
use MuckiFacilityPlugin\Backup\Database\MuwaMySql;
use MuckiFacilityPlugin\Backup\Database\MysqlDatabaseDumper;
use MuckiFacilityPlugin\Backup\Database\MysqlObjectInspector;
use MuckiFacilityPlugin\Core\Database\Database as CoreDatabase;
use MuckiFacilityPlugin\Entity\DatabaseInspection;
use MuckiFacilityPlugin\Entity\ResolvedDatabaseConnection;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;
use MuckiFacilityPlugin\Exception\DatabaseBackupFailedException;
use MuckiFacilityPlugin\Services\SettingsInterface;

class MysqlDatabaseDumperTest extends TestCase
{
    private const DATABASE_URL = 'mysql://root:root@database:3306/shopware';
    private const PASSWORD = 's3cret-Pa55';

    private string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/muwa-dumper-test-' . bin2hex(random_bytes(6));
        mkdir($this->workDir);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->workDir);
    }

    public function testDefaultConnectionDumpUsesDatabaseUrlAndSingleTransaction(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::once())->method('setDatabaseUrl')->with(self::DATABASE_URL);
        $spatieDumper->expects(static::once())->method('useSingleTransaction');
        $spatieDumper->expects(static::once())->method('addExtraOption')->with('--no-tablespaces');
        $spatieDumper->expects(static::never())->method('setHost');
        $spatieDumper->expects(static::never())->method('setPassword');
        $spatieDumper->expects(static::never())->method('includeTables');

        $dumper = $this->createDumperWithSpatie($spatieDumper);
        $dumper->dump($this->createDefaultConnection(), $this->workDir . '/dump.sql');

        static::assertFileExists($this->workDir . '/dump.sql');
    }

    public function testDefaultConnectionDumpIncludesGivenTables(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::once())->method('setDatabaseUrl')->with(self::DATABASE_URL);
        $spatieDumper->expects(static::once())->method('includeTables')->with(['product']);

        $dumper = $this->createDumperWithSpatie($spatieDumper);
        $dumper->dump($this->createDefaultConnection(), $this->workDir . '/product.sql', ['product']);

        static::assertFileExists($this->workDir . '/product.sql');
    }

    public function testOwnConnectionDumpSetsHostPortNameUserPassword(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::never())->method('setDatabaseUrl');
        $spatieDumper->expects(static::once())->method('setHost')->with('db.example.org');
        $spatieDumper->expects(static::once())->method('setPort')->with(3307);
        $spatieDumper->expects(static::once())->method('setDbName')->with('shop');
        $spatieDumper->expects(static::once())->method('setUserName')->with('backup');
        $spatieDumper->expects(static::once())->method('setPassword')->with(self::PASSWORD);
        $spatieDumper->expects(static::once())->method('useSingleTransaction');
        $spatieDumper->expects(static::once())->method('addExtraOption')->with('--no-tablespaces');

        $dumper = $this->createDumperWithSpatie($spatieDumper);
        $dumper->dump($this->createOwnConnection(), $this->workDir . '/shop.sql');

        static::assertFileExists($this->workDir . '/shop.sql');
    }

    public function testDefaultListTablesUsesCoreDatabase(): void
    {
        $coreDatabase = $this->createMock(CoreDatabase::class);
        $coreDatabase->expects(static::once())->method('getListOfAllTables')->willReturn(['product', 'order']);

        $dumper = $this->getMockBuilder(MysqlDatabaseDumper::class)
            ->setConstructorArgs([$coreDatabase])
            ->onlyMethods(['createConnection'])
            ->getMock();
        $dumper->expects(static::never())->method('createConnection');

        static::assertSame(['product', 'order'], $dumper->listTables($this->createDefaultConnection()));
    }

    public function testOwnListTablesUsesShortLivedConnection(): void
    {
        $coreDatabase = $this->createMock(CoreDatabase::class);
        $coreDatabase->expects(static::never())->method('getListOfAllTables');

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->with('SHOW TABLES')->willReturn(['a', 'b']);
        $connection->expects(static::once())->method('close');

        $dumper = $this->createDumperWithConnection($connection, $coreDatabase);

        static::assertSame(['a', 'b'], $dumper->listTables($this->createOwnConnection()));
    }

    public function testConnectionErrorMessageNeverContainsPassword(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('executeQuery')->willThrowException(
            new \RuntimeException('SQLSTATE[HY000] [1045] Access denied for user backup (password ' . self::PASSWORD . ')')
        );
        $connection->method('fetchFirstColumn')->willThrowException(
            new \RuntimeException('Connection refused, password ' . self::PASSWORD)
        );
        $connection->expects(static::atLeastOnce())->method('close');

        $dumper = $this->createDumperWithConnection($connection, $this->createMock(CoreDatabase::class));

        foreach (['testConnection', 'listTables'] as $method) {
            try {
                $dumper->$method($this->createOwnConnection());
                static::fail($method . ' should have thrown');
            } catch (DatabaseBackupFailedException $e) {
                static::assertStringNotContainsString(self::PASSWORD, $e->getMessage());
                static::assertStringContainsString('***', $e->getMessage());
                static::assertNull($e->getPrevious(), 'The original exception may contain the password');
            }
        }
    }

    /**
     * S-01: spatie inserts the database name unescaped into a shell command line —
     * a name with shell metacharacters must never reach the dumper.
     */
    public function testOwnConnectionDumpRejectsShellMetacharactersInDatabaseName(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::never())->method('setDbName');

        $dumper = $this->createDumperWithSpatie($spatieDumper);
        $connection = new ResolvedDatabaseConnection(
            'mysql',
            'db.example.org',
            3307,
            'shop; echo pwn #',
            'backup',
            self::PASSWORD
        );

        try {
            $dumper->dump($connection, '/tmp/shop.sql');
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertStringContainsString('Invalid database identifier', $e->getMessage());
            static::assertStringNotContainsString(self::PASSWORD, $e->getMessage());
        }
    }

    /**
     * S-01: table names land unescaped in the --tables shell argument.
     */
    public function testDumpRejectsShellMetacharactersInTableNames(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::never())->method('includeTables');

        $dumper = $this->createDumperWithSpatie($spatieDumper);

        try {
            $dumper->dump($this->createDefaultConnection(), '/tmp/dump.sql', ['product; touch /tmp/pwn']);
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertStringContainsString('Table name', $e->getMessage());
        }
    }

    public function testDumpFailureIsWrappedWithLegacyPrefixAndMaskedPassword(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->method('checkIfDumpWasSuccessFul')->willThrowException(new DumpFailed('mysqldump said ' . self::PASSWORD));

        $dumper = $this->createDumperWithSpatie($spatieDumper);

        try {
            $dumper->dump($this->createOwnConnection(), $this->workDir . '/shop.sql');
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertStringStartsWith('Dump failed:', $e->getMessage());
            static::assertStringNotContainsString(self::PASSWORD, $e->getMessage());
        }
    }

    public function testCannotStartDumpKeepsLegacyPrefixForDefaultConnection(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->method('guardAgainstIncompleteCredentials')->willThrowException(new CannotStartDump('missing credentials'));

        $dumper = $this->createDumperWithSpatie($spatieDumper);

        $this->expectException(DatabaseBackupFailedException::class);
        $this->expectExceptionMessage('Cannot start dump:missing credentials');

        $dumper->dump($this->createDefaultConnection(), $this->workDir . '/dump.sql');
    }

    public function testConfiguredDumpOptionsReplaceTheDefaults(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $arguments = [];
        $spatieDumper->method('addExtraOption')->willReturnCallback(
            function (string $argument) use (&$arguments, $spatieDumper): MuwaMySql {
                $arguments[] = $argument;
                return $spatieDumper;
            }
        );

        $connection = new ResolvedDatabaseConnection(
            'mysql', 'db.example.org', 3307, 'shop', 'backup', self::PASSWORD,
            [MysqlDatabaseDumper::EXTRA_DUMP_OPTIONS => ['events', 'routines', 'setGtidPurgedOff']]
        );
        $this->createDumperWithSpatie($spatieDumper)->dump($connection, $this->workDir . '/shop.sql');

        static::assertSame(['--routines', '--events', '--set-gtid-purged=OFF'], $arguments);
    }

    public function testEmptyDumpOptionsAddNoExtraOption(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::never())->method('addExtraOption');

        $connection = new ResolvedDatabaseConnection(
            'mysql', 'db.example.org', 3307, 'shop', 'backup', self::PASSWORD,
            [MysqlDatabaseDumper::EXTRA_DUMP_OPTIONS => []]
        );
        $this->createDumperWithSpatie($spatieDumper)->dump($connection, $this->workDir . '/shop.sql');
    }

    /**
     * Rows or third-party subscribers may carry arbitrary values; only allowlisted arguments may
     * reach the shell command line.
     */
    public function testUnknownDumpOptionsNeverReachMysqldump(): void
    {
        $dumpDir = $this->workDir . '/dump';
        mkdir($dumpDir);

        $connection = new ResolvedDatabaseConnection(
            'mysql', 'db.example.org', 3307, 'shop', 'backup', self::PASSWORD,
            [MysqlDatabaseDumper::EXTRA_DUMP_OPTIONS => ['hexBlob', '--routines; touch pwned', 'routines']]
        );
        $dumper = $this->createDumperWithSpatie(MuwaMySql::create()->setDumpBinaryPath($this->createArgumentEchoMysqldump()));
        $dumper->dump($connection, $dumpDir . '/shop.sql');

        $arguments = (string) file_get_contents($dumpDir . '/shop.sql');
        static::assertStringContainsString(' --routines --hex-blob ', ' ' . trim($arguments) . ' ');
        static::assertStringNotContainsString('--no-tablespaces', $arguments);
        static::assertStringNotContainsString('touch', $arguments);
        static::assertSame(['shop.sql'], array_values(array_diff(scandir($dumpDir) ?: [], ['.', '..'])));
    }

    public function testTimeoutComesFromSettingsAndDefaultsWithoutThem(): void
    {
        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('getDbDumpTimeout')->willReturn(60);

        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::once())->method('setTimeout')->with(60);
        $this->createDumperWithSpatie($spatieDumper, $settings)->dump($this->createOwnConnection(), $this->workDir . '/a.sql');

        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::once())->method('setTimeout')->with(240 * 60);
        $this->createDumperWithSpatie($spatieDumper)->dump($this->createOwnConnection(), $this->workDir . '/b.sql');
    }

    /**
     * A hanging mysqldump must not block the global backup lock forever.
     */
    public function testHangingMysqldumpIsStoppedAndCountsAsFailedDump(): void
    {
        $dumpDir = $this->workDir . '/dump';
        mkdir($dumpDir);
        $binDir = $this->workDir . '/bin';
        mkdir($binDir);
        file_put_contents($binDir . '/mysqldump', "#!/bin/sh\necho '-- partial'\nsleep 10\n");
        chmod($binDir . '/mysqldump', 0755);

        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('getDbDumpTimeout')->willReturn(1);
        $dumper = $this->createDumperWithSpatie(MuwaMySql::create()->setDumpBinaryPath($binDir), $settings);

        $start = microtime(true);
        try {
            $dumper->dump($this->createOwnConnection(), $dumpDir . '/shop.sql');
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertSame('Dump failed:mysqldump did not finish within 1 seconds', $e->getMessage());
        }

        static::assertLessThan(5, microtime(true) - $start);
        static::assertSame([], array_values(array_diff(scandir($dumpDir) ?: [], ['.', '..'])));
    }

    public function testFailedDumpRemovesPartialFileAndCreatesNoDumpFile(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->method('checkIfDumpWasSuccessFul')->willThrowException(new DumpFailed('connection lost'));

        $dumper = $this->createDumperWithSpatie($spatieDumper);

        try {
            $dumper->dump($this->createOwnConnection(), $this->workDir . '/shop.sql');
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertStringStartsWith('Dump failed:', $e->getMessage());
        }

        static::assertSame([], $this->listWorkDir());
    }

    public function testShellReceivesOnlyGeneratedPartialFileName(): void
    {
        $spatieDumper = $this->createMock(MuwaMySql::class);
        $spatieDumper->expects(static::once())
            ->method('getProcess')
            ->with(static::matchesRegularExpression('/^\.muwa-dump-[0-9a-f]{16}\.partial$/'))
            ->willReturnCallback(fn (string $file): Process => $this->createWritingProcess($file));

        $dumper = $this->createDumperWithSpatie($spatieDumper);
        $dumper->dump($this->createOwnConnection(), $this->workDir . '/shop.sql');

        static::assertSame(['shop.sql'], $this->listWorkDir());
    }

    /**
     * Regression for the shell injection through the dump path: spatie only escapes \ and " in the
     * output file, $(...) in the configured directory used to be executed by the shell.
     */
    public function testDumpPathWithShellSyntaxIsNeverExecuted(): void
    {
        // the shell runs in the dump directory, an executed touch would create the marker there
        $dumpDir = $this->workDir . '/dump $(touch pwned-a) `touch pwned-b`';
        mkdir($dumpDir);

        $dumper = $this->createDumperWithSpatie(MuwaMySql::create()->setDumpBinaryPath($this->createFakeMysqldump(0)));
        $dumper->dump($this->createOwnConnection(), $dumpDir . '/shop.sql');

        static::assertSame(['shop.sql'], array_values(array_diff(scandir($dumpDir) ?: [], ['.', '..'])));
        static::assertSame("-- fake dump\n", file_get_contents($dumpDir . '/shop.sql'));
    }

    public function testAbortedMysqldumpLeavesNoHalfDump(): void
    {
        $dumpDir = $this->workDir . '/dump';
        mkdir($dumpDir);

        $dumper = $this->createDumperWithSpatie(MuwaMySql::create()->setDumpBinaryPath($this->createFakeMysqldump(2)));

        try {
            $dumper->dump($this->createOwnConnection(), $dumpDir . '/shop.sql');
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertStringStartsWith('Dump failed:', $e->getMessage());
            static::assertStringNotContainsString(self::PASSWORD, $e->getMessage());
        }

        static::assertSame([], array_values(array_diff(scandir($dumpDir) ?: [], ['.', '..'])));
    }

    public function testDumpInspectedPassesIgnoredViewsToOptionFile(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::once())->method('setIgnoredObjects')->with('shopware', ['frontend']);

        $filter = $this->createMock(DumpObjectFilter::class);
        $filter->expects(static::never())->method('remove');

        $inspection = new DatabaseInspection('shopware', ['product'], [
            new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_VIEW, 'frontend', 1356, 'invalid view'),
        ], true);

        $this->createDumperWithSpatie($spatieDumper, null, $filter)
            ->dumpInspected($this->createDefaultConnection(), $this->workDir . '/dump.sql', $inspection);

        static::assertSame(['dump.sql'], $this->listWorkDir());
    }

    public function testDumpWithoutSkippedObjectsNeverTouchesIgnoreListOrFilter(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->expects(static::never())->method('setIgnoredObjects');

        $filter = $this->createMock(DumpObjectFilter::class);
        $filter->expects(static::never())->method('remove');

        $this->createDumperWithSpatie($spatieDumper, null, $filter)
            ->dump($this->createDefaultConnection(), $this->workDir . '/dump.sql');

        static::assertSame("-- dump", file_get_contents($this->workDir . '/dump.sql'));
    }

    public function testInvalidViewNameFailsTheDumpWithoutRunningMysqldump(): void
    {
        $spatieDumper = $this->createSpatieMock();
        $spatieDumper->method('setIgnoredObjects')->willThrowException(
            new \InvalidArgumentException('Name contains characters that are not allowed in a mysqldump option file')
        );
        $spatieDumper->expects(static::never())->method('getProcess');

        $inspection = new DatabaseInspection('shopware', [], [
            new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_VIEW, "bad\nview", 1356, 'invalid view'),
        ], true);

        try {
            $this->createDumperWithSpatie($spatieDumper)
                ->dumpInspected($this->createDefaultConnection(), $this->workDir . '/dump.sql', $inspection);
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertSame(
                'Dump failed: Name contains characters that are not allowed in a mysqldump option file',
                $e->getMessage()
            );
        }
        static::assertSame([], $this->listWorkDir());
    }

    public function testOrphanObjectsAreRemovedAndMissingRemovalFailsTheDump(): void
    {
        $trigger = new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_TRIGGER, 'trg_orphan', 1449, 'missing definer', null, 'product');
        $event = new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_EVENT, 'ev_orphan', 1449, 'missing definer');
        $inspection = new DatabaseInspection('shop', ['product'], [$trigger, $event], true);

        $filter = $this->createMock(DumpObjectFilter::class);
        $filter->expects(static::once())
            ->method('remove')
            ->with(static::matchesRegularExpression('~/\.muwa-dump-[0-9a-f]{16}\.partial$~'), [$trigger, $event])
            ->willReturn([$event]);

        try {
            $this->createDumperWithSpatie($this->createSpatieMock(), null, $filter)
                ->dumpInspected($this->createOwnConnection(), $this->workDir . '/shop.sql', $inspection);
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertSame('Dump failed: could not remove trigger trg_orphan from dump', $e->getMessage());
        }

        static::assertSame([], $this->listWorkDir());
    }

    public function testRemovedOrphanObjectsLeaveTheFilteredDump(): void
    {
        $trigger = new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_TRIGGER, 'trg_orphan', 1449, 'missing definer', null, 'product');
        $inspection = new DatabaseInspection('shop', ['product'], [$trigger], true);

        $filter = $this->createMock(DumpObjectFilter::class);
        $filter->expects(static::once())->method('remove')->willReturn([$trigger]);

        $this->createDumperWithSpatie($this->createSpatieMock(), null, $filter)
            ->dumpInspected($this->createOwnConnection(), $this->workDir . '/shop.sql', $inspection);

        static::assertSame(['shop.sql'], $this->listWorkDir());
    }

    public function testFilterIoErrorFailsTheDumpWithMaskedMessage(): void
    {
        $trigger = new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_TRIGGER, 'trg_orphan', 1449, 'missing definer', null, 'product');
        $inspection = new DatabaseInspection('shop', ['product'], [$trigger], true);

        $filter = $this->createMock(DumpObjectFilter::class);
        $filter->method('remove')->willThrowException(new \RuntimeException('disk full ' . self::PASSWORD));

        try {
            $this->createDumperWithSpatie($this->createSpatieMock(), null, $filter)
                ->dumpInspected($this->createOwnConnection(), $this->workDir . '/shop.sql', $inspection);
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertSame('Dump failed: disk full ***', $e->getMessage());
        }

        static::assertSame([], $this->listWorkDir());
    }

    public function testDumpFailureMessageUsesMysqldumpErrorOutput(): void
    {
        $dumpDir = $this->workDir . '/dump';
        mkdir($dumpDir);
        $error = "mysqldump: Couldn't execute 'SHOW FIELDS FROM `frontend`': View 'shopware.frontend' references invalid table(s) (1356)";

        $dumper = $this->createDumperWithSpatie(
            MuwaMySql::create()->setDumpBinaryPath($this->createFailingMysqldump(2, [
                'mysqldump: [Warning] Using a password on the command line interface can be insecure.',
                '',
                $error,
            ]))
        );

        try {
            $dumper->dump($this->createOwnConnection(), $dumpDir . '/shop.sql');
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertSame('Dump failed: mysqldump exit code 2: ' . $error, $e->getMessage());
        }

        static::assertSame([], array_values(array_diff(scandir($dumpDir) ?: [], ['.', '..'])));
    }

    public function testDumpFailureWithoutErrorOutputNamesOnlyTheExitCode(): void
    {
        $dumpDir = $this->workDir . '/dump';
        mkdir($dumpDir);

        $dumper = $this->createDumperWithSpatie(MuwaMySql::create()->setDumpBinaryPath($this->createFakeMysqldump(3)));

        try {
            $dumper->dump($this->createOwnConnection(), $dumpDir . '/shop.sql');
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertSame('Dump failed: mysqldump exit code 3', $e->getMessage());
        }
    }

    public function testDumpFailureErrorOutputIsMasked(): void
    {
        $dumpDir = $this->workDir . '/dump';
        mkdir($dumpDir);

        $dumper = $this->createDumperWithSpatie(
            MuwaMySql::create()->setDumpBinaryPath($this->createFailingMysqldump(2, ['access denied ' . self::PASSWORD]))
        );

        try {
            $dumper->dump($this->createOwnConnection(), $dumpDir . '/shop.sql');
            static::fail('dump should have thrown');
        } catch (DatabaseBackupFailedException $e) {
            static::assertSame('Dump failed: mysqldump exit code 2: access denied ***', $e->getMessage());
        }
    }

    public function testInspectUsesSystemConnectionForDefaultConnection(): void
    {
        $systemConnection = $this->createMock(Connection::class);
        $coreDatabase = $this->createMock(CoreDatabase::class);
        $coreDatabase->expects(static::once())->method('getConnection')->willReturn($systemConnection);

        $expected = DatabaseInspection::empty('shopware');
        $inspector = $this->createMock(MysqlObjectInspector::class);
        $inspector->expects(static::once())
            ->method('inspect')
            ->with($systemConnection, 'shopware', static::isInstanceOf(InspectionOptions::class))
            ->willReturn($expected);

        $dumper = $this->getMockBuilder(MysqlDatabaseDumper::class)
            ->setConstructorArgs([$coreDatabase, null, $inspector])
            ->onlyMethods(['createConnection'])
            ->getMock();
        $dumper->expects(static::never())->method('createConnection');

        static::assertSame($expected, $dumper->inspect($this->createDefaultConnection()));
    }

    public function testInspectUsesShortLivedConnectionForOwnConnection(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('close');
        $coreDatabase = $this->createMock(CoreDatabase::class);
        $coreDatabase->expects(static::never())->method('getConnection');

        $inspector = $this->createMock(MysqlObjectInspector::class);
        $inspector->expects(static::once())
            ->method('inspect')
            ->with($connection, 'shop')
            ->willReturn(DatabaseInspection::empty('shop'));

        $dumper = $this->getMockBuilder(MysqlDatabaseDumper::class)
            ->setConstructorArgs([$coreDatabase, null, $inspector])
            ->onlyMethods(['createConnection'])
            ->getMock();
        $dumper->method('createConnection')->willReturn($connection);

        $dumper->inspect($this->createOwnConnection());
    }

    public function testInspectionErrorsAreWrappedAndMaskedForBothConnections(): void
    {
        $coreDatabase = $this->createMock(CoreDatabase::class);
        $coreDatabase->method('getConnection')->willReturn($this->createMock(Connection::class));
        $inspector = $this->createMock(MysqlObjectInspector::class);
        $inspector->method('inspect')->willThrowException(new \RuntimeException('denied ' . self::PASSWORD));

        $dumper = $this->getMockBuilder(MysqlDatabaseDumper::class)
            ->setConstructorArgs([$coreDatabase, null, $inspector])
            ->onlyMethods(['createConnection'])
            ->getMock();
        $dumper->method('createConnection')->willReturn($this->createMock(Connection::class));

        $ownConnection = $this->createOwnConnection();
        $defaultConnection = new ResolvedDatabaseConnection(
            'mysql', 'database', 3306, 'shopware', 'root', self::PASSWORD, [],
            'mysql://root:' . self::PASSWORD . '@database:3306/shopware'
        );
        foreach ([$ownConnection, $defaultConnection] as $connection) {
            try {
                $dumper->inspect($connection);
                static::fail('inspect should have thrown');
            } catch (DatabaseBackupFailedException $e) {
                static::assertSame('Inspection failed: denied ***', $e->getMessage());
                static::assertNull($e->getPrevious());
            }
        }
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('inspectionOptionsProvider')]
    public function testInspectionOptionsFollowDumpOptionsAndSetting(
        array $extra,
        ?bool $skipSetting,
        InspectionOptions $expected
    ): void {
        $settings = null;
        if ($skipSetting !== null) {
            $settings = $this->createMock(SettingsInterface::class);
            $settings->method('isSkipInvalidObjectsEnabled')->willReturn($skipSetting);
        }

        $inspector = $this->createMock(MysqlObjectInspector::class);
        $inspector->expects(static::once())
            ->method('inspect')
            ->with(static::anything(), 'shop', static::equalTo($expected))
            ->willReturn(DatabaseInspection::empty('shop'));

        $dumper = $this->getMockBuilder(MysqlDatabaseDumper::class)
            ->setConstructorArgs([$this->createMock(CoreDatabase::class), $settings, $inspector])
            ->onlyMethods(['createConnection'])
            ->getMock();
        $dumper->method('createConnection')->willReturn($this->createMock(Connection::class));

        $dumper->inspect(new ResolvedDatabaseConnection('mysql', 'db.example.org', 3307, 'shop', 'backup', self::PASSWORD, $extra));
    }

    /**
     * @return array<string, array{array<string, mixed>, ?bool, InspectionOptions}>
     */
    public static function inspectionOptionsProvider(): array
    {
        $key = MysqlDatabaseDumper::EXTRA_DUMP_OPTIONS;

        return [
            'defaults, no settings' => [[], null, new InspectionOptions(true, false, false)],
            'routines and events, setting on' => [[$key => ['routines', 'events']], true, new InspectionOptions(true, true, true)],
            'events only, setting off' => [[$key => ['events']], false, new InspectionOptions(false, false, true)],
            'routines only' => [[$key => ['routines', 'noTablespaces']], true, new InspectionOptions(true, true, false)],
        ];
    }

    /**
     * Mock whose process really writes the partial file, so the rename to the target name can run.
     */
    private function createSpatieMock(): MuwaMySql&MockObject
    {
        $spatieDumper = $this->createMock(MuwaMySql::class);
        $spatieDumper->method('getProcess')->willReturnCallback(
            fn (string $file): Process => $this->createWritingProcess($file)
        );

        return $spatieDumper;
    }

    private function createWritingProcess(string $file): Process
    {
        return Process::fromShellCommandline('printf "%s" "-- dump" > ' . escapeshellarg($file));
    }

    /**
     * Fake mysqldump that writes a partial dump and exits with the given code.
     *
     * @return string directory containing the fake binary
     */
    private function createFakeMysqldump(int $exitCode): string
    {
        $binDir = $this->workDir . '/bin';
        if (!is_dir($binDir)) {
            mkdir($binDir);
        }
        file_put_contents($binDir . '/mysqldump', "#!/bin/sh\necho '-- fake dump'\nexit " . $exitCode . "\n");
        chmod($binDir . '/mysqldump', 0755);

        return $binDir;
    }

    /**
     * Fake mysqldump that writes the given lines to stderr (nothing to stdout) and exits with the given code.
     *
     * @param array<int, string> $errorLines
     */
    private function createFailingMysqldump(int $exitCode, array $errorLines): string
    {
        $binDir = $this->workDir . '/bin';
        if (!is_dir($binDir)) {
            mkdir($binDir);
        }
        $script = "#!/bin/sh\n";
        foreach ($errorLines as $line) {
            $script .= 'echo ' . escapeshellarg($line) . " >&2\n";
        }
        file_put_contents($binDir . '/mysqldump', $script . 'exit ' . $exitCode . "\n");
        chmod($binDir . '/mysqldump', 0755);

        return $binDir;
    }

    /**
     * Fake mysqldump that writes its own arguments as dump content.
     */
    private function createArgumentEchoMysqldump(): string
    {
        $binDir = $this->workDir . '/bin';
        if (!is_dir($binDir)) {
            mkdir($binDir);
        }
        file_put_contents($binDir . '/mysqldump', "#!/bin/sh\necho \"$@\"\n");
        chmod($binDir . '/mysqldump', 0755);

        return $binDir;
    }

    /**
     * @return array<int, string>
     */
    private function listWorkDir(): array
    {
        return array_values(array_diff(scandir($this->workDir) ?: [], ['.', '..']));
    }

    private function removeDirectory(string $directory): void
    {
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }

    private function createDumperWithSpatie(
        MuwaMySql $spatieDumper,
        ?SettingsInterface $settings = null,
        ?DumpObjectFilter $filter = null
    ): MysqlDatabaseDumper&MockObject {
        $dumper = $this->getMockBuilder(MysqlDatabaseDumper::class)
            ->setConstructorArgs([$this->createMock(CoreDatabase::class), $settings, null, $filter])
            ->onlyMethods(['createDumper'])
            ->getMock();
        $dumper->method('createDumper')->willReturn($spatieDumper);

        return $dumper;
    }

    private function createDumperWithConnection(Connection $connection, CoreDatabase $coreDatabase): MysqlDatabaseDumper&MockObject
    {
        $dumper = $this->getMockBuilder(MysqlDatabaseDumper::class)
            ->setConstructorArgs([$coreDatabase])
            ->onlyMethods(['createConnection'])
            ->getMock();
        $dumper->method('createConnection')->willReturn($connection);

        return $dumper;
    }

    private function createDefaultConnection(): ResolvedDatabaseConnection
    {
        return new ResolvedDatabaseConnection('mysql', 'database', 3306, 'shopware', 'root', 'root', [], self::DATABASE_URL);
    }

    private function createOwnConnection(): ResolvedDatabaseConnection
    {
        return new ResolvedDatabaseConnection('mysql', 'db.example.org', 3307, 'shop', 'backup', self::PASSWORD);
    }
}
