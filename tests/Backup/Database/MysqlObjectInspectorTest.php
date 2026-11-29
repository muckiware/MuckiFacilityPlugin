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
namespace MuckiFacilityPlugin\Tests\Backup\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\DriverException;
use MuckiFacilityPlugin\Backup\Database\InspectionOptions;
use MuckiFacilityPlugin\Backup\Database\MysqlObjectInspector;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MysqlObjectInspectorTest extends TestCase
{
    protected const VIEW_DEFINITION = 'CREATE ALGORITHM=UNDEFINED VIEW `frontend` AS select 1';

    /**
     * @return array<int, array{0: string}>
     */
    public static function mariaDbTypes(): array
    {
        return [['SEQUENCE'], ['SYSTEM VERSIONED'], ['BASE TABLE']];
    }

    public function testInvalidViewIsSkippedWithDefinition(): void
    {
        $inspection = $this->inspect($this->connection(1356, [
            't' => 'BASE TABLE', 'frontend' => 'VIEW', 'ok' => 'VIEW',
        ]), true);

        static::assertSame(['t', 'ok'], $inspection->getDumpableTables());
        static::assertCount(1, $inspection->getSkippedObjects());
        $skipped = $inspection->getSkippedObjects()[0];
        static::assertSame(SkippedDatabaseObject::TYPE_VIEW, $skipped->getType());
        static::assertSame('frontend', $skipped->getName());
        static::assertSame(1356, $skipped->getErrorCode());
        static::assertSame(self::VIEW_DEFINITION, $skipped->getDefinition());
        static::assertStringContainsString('boom', $skipped->getReason());
    }

    public function testSkippedViewIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('warning')->with(
            static::stringContains('skipping invalid view'),
            ['view' => 'frontend', 'errorCode' => 1356]
        );

        $this->inspect($this->connection(1356, ['frontend' => 'VIEW']), true, $logger);
    }

    public function testNonDriverExceptionPropagates(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->method('fetchAllAssociative')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, 'SHOW COLUMNS')) {
                throw new \RuntimeException('lost');
            }

            return str_contains($sql, 'information_schema.TABLES')
                ? [['TABLE_NAME' => 'frontend', 'TABLE_TYPE' => 'VIEW']]
                : [];
        });

        $this->expectException(\RuntimeException::class);
        $this->inspect($dbal, true);
    }

    public function testMissingDefinerViewIsSkipped(): void
    {
        $inspection = $this->inspect($this->connection(1449, ['frontend' => 'VIEW']), true);

        static::assertSame([], $inspection->getDumpableTables());
        static::assertSame(1449, $inspection->getSkippedObjects()[0]->getErrorCode());
    }

    public function testPermissionErrorIsNotSkipped(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('warning')->with(
            static::stringContains('view stays in database dump'),
            ['view' => 'frontend', 'errorCode' => 1142]
        );
        $dbal = $this->connection(1142, ['t' => 'BASE TABLE', 'frontend' => 'VIEW']);
        $dbal->expects(static::never())->method('fetchAssociative');

        $inspection = $this->inspect($dbal, true, $logger);

        static::assertSame(['t', 'frontend'], $inspection->getDumpableTables());
        static::assertSame([], $inspection->getSkippedObjects());
    }

    public function testShowCreateViewFailureKeepsSkipWithoutDefinition(): void
    {
        $inspection = $this->inspect($this->connection(1356, ['frontend' => 'VIEW'], true), true);

        static::assertCount(1, $inspection->getSkippedObjects());
        static::assertNull($inspection->getSkippedObjects()[0]->getDefinition());
    }

    public function testSkipDisabledKeepsEveryObject(): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->method('fetchAllAssociative')->willReturnCallback(function (string $sql): array {
            static::assertStringContainsString('information_schema.TABLES', $sql);

            return [['TABLE_NAME' => 'frontend', 'TABLE_TYPE' => 'VIEW']];
        });

        $inspection = $this->inspect($dbal, false);

        static::assertSame(['frontend'], $inspection->getDumpableTables());
        static::assertSame([], $inspection->getSkippedObjects());
        static::assertFalse($inspection->isDefinerCheckAvailable());
    }

    #[DataProvider('mariaDbTypes')]
    public function testNonViewTypesAreAlwaysDumpable(string $type): void
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->method('fetchAllAssociative')->willReturnCallback(function (string $sql) use ($type): array {
            static::assertStringNotContainsString('SHOW COLUMNS', $sql);

            return str_contains($sql, 'information_schema.TABLES') ? [['TABLE_NAME' => 'x', 'TABLE_TYPE' => $type]] : [];
        });

        static::assertSame(['x'], $this->inspect($dbal, true)->getDumpableTables());
    }

    public function testQuoteIdentifierDoublesBackticks(): void
    {
        static::assertSame(
            '`we``ird name$-ä`',
            (new MysqlObjectInspector($this->createMock(LoggerInterface::class)))->quoteIdentifier('we`ird name$-ä')
        );
    }

    public function testTriggerWithMissingDefinerIsSkipped(): void
    {
        $dbal = $this->definerConnection(
            [['root', '%'], ['db', '%']],
            ['triggers' => [
                ['TRIGGER_NAME' => 'trg_ok', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => 'db@%'],
                ['TRIGGER_NAME' => 'trg_orphan', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => 'ghost@%'],
            ]]
        );

        $inspection = $this->inspect($dbal, true);

        static::assertTrue($inspection->isDefinerCheckAvailable());
        static::assertCount(1, $inspection->getSkippedObjects());
        $skipped = $inspection->getSkippedObjects()[0];
        static::assertSame(SkippedDatabaseObject::TYPE_TRIGGER, $skipped->getType());
        static::assertSame('trg_orphan', $skipped->getName());
        static::assertSame('t', $skipped->getTable());
        static::assertSame(1449, $skipped->getErrorCode());
        static::assertSame('definer `ghost`@`%` does not exist', $skipped->getReason());
        static::assertSame('CREATE TRIGGER trg_orphan ...', $skipped->getDefinition());
    }

    public function testRoutinesAndEventsOnlyWithTheirDumpOption(): void
    {
        $objects = [
            'routines' => [
                ['ROUTINE_NAME' => 'p_orphan', 'ROUTINE_TYPE' => 'PROCEDURE', 'DEFINER' => 'ghost@%'],
                ['ROUTINE_NAME' => 'f_orphan', 'ROUTINE_TYPE' => 'FUNCTION', 'DEFINER' => 'ghost@%'],
                ['ROUTINE_NAME' => 'p_ok', 'ROUTINE_TYPE' => 'PROCEDURE', 'DEFINER' => 'db@%'],
            ],
            'events' => [['EVENT_NAME' => 'e_orphan', 'DEFINER' => 'ghost@%']],
        ];
        $inspector = new MysqlObjectInspector($this->createMock(LoggerInterface::class));

        $dbal = $this->definerConnection([['db', '%']], $objects);
        $off = $inspector->inspect($dbal, 'db', new InspectionOptions(true, false, false));
        static::assertSame([], $off->getSkippedObjects());
        static::assertNotContains('information_schema.ROUTINES', $this->queriedTables);
        static::assertNotContains('information_schema.EVENTS', $this->queriedTables);

        $routines = $inspector->inspect(
            $this->definerConnection([['db', '%']], $objects),
            'db',
            new InspectionOptions(true, true, false)
        );
        static::assertSame(
            [
                [SkippedDatabaseObject::TYPE_PROCEDURE, 'p_orphan', 'CREATE PROCEDURE p_orphan ...'],
                [SkippedDatabaseObject::TYPE_FUNCTION, 'f_orphan', 'CREATE FUNCTION f_orphan ...'],
            ],
            array_map(
                static fn(SkippedDatabaseObject $o): array => [$o->getType(), $o->getName(), $o->getDefinition()],
                $routines->getSkippedObjects()
            )
        );

        $events = $inspector->inspect(
            $this->definerConnection([['db', '%']], $objects),
            'db',
            new InspectionOptions(true, false, true)
        );
        static::assertCount(1, $events->getSkippedObjects());
        static::assertSame(SkippedDatabaseObject::TYPE_EVENT, $events->getSkippedObjects()[0]->getType());
        static::assertSame('CREATE EVENT e_orphan ...', $events->getSkippedObjects()[0]->getDefinition());
    }

    public function testUnreadableUserTableDisablesDefinerCheck(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('info')->with(
            static::stringContains('mysql.user'),
            ['errorCode' => 1142]
        );
        $dbal = $this->definerConnection(
            [],
            ['triggers' => [['TRIGGER_NAME' => 'trg', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => 'ghost@%']]],
            1142
        );

        $inspection = $this->inspect($dbal, true, $logger);

        static::assertFalse($inspection->isDefinerCheckAvailable());
        static::assertSame([], $inspection->getSkippedObjects());
        static::assertNotContains('information_schema.TRIGGERS', $this->queriedTables);
    }

    public function testDefinerHostIsSplitAtLastAt(): void
    {
        $dbal = $this->definerConnection(
            [['a@b', '%']],
            ['triggers' => [
                ['TRIGGER_NAME' => 'known', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => 'a@b@%'],
                ['TRIGGER_NAME' => 'unknown', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => 'a@b@example.com'],
            ]]
        );

        $skipped = $this->inspect($dbal, true)->getSkippedObjects();

        static::assertCount(1, $skipped);
        static::assertSame('unknown', $skipped[0]->getName());
        static::assertSame('definer `a@b`@`example.com` does not exist', $skipped[0]->getReason());
    }

    public function testDefinerComparisonIsCaseSensitiveForUserAndInsensitiveForHost(): void
    {
        $dbal = $this->definerConnection(
            [['Db', 'localhost']],
            ['triggers' => [
                ['TRIGGER_NAME' => 'host_case', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => "'Db'@'LOCALHOST'"],
                ['TRIGGER_NAME' => 'user_case', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => 'db@localhost'],
            ]]
        );

        $skipped = $this->inspect($dbal, true)->getSkippedObjects();

        static::assertCount(1, $skipped);
        static::assertSame('user_case', $skipped[0]->getName());
    }

    public function testMissingDefinerSkipIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('warning')->with(
            static::stringContains('skipping trigger'),
            ['type' => 'trigger', 'name' => 'trg', 'errorCode' => 1449]
        );
        $dbal = $this->definerConnection(
            [['db', '%']],
            ['triggers' => [['TRIGGER_NAME' => 'trg', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => 'ghost@%']]]
        );

        $this->inspect($dbal, true, $logger);
    }

    public function testShowCreateFailureKeepsSkipWithoutDefinitionAndLogsNotice(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('notice');
        $dbal = $this->definerConnection(
            [['db', '%']],
            ['triggers' => [['TRIGGER_NAME' => 'trg', 'EVENT_OBJECT_TABLE' => 't', 'DEFINER' => 'ghost@%']]],
            null,
            true
        );

        $skipped = $this->inspect($dbal, true, $logger)->getSkippedObjects();

        static::assertCount(1, $skipped);
        static::assertNull($skipped[0]->getDefinition());
    }

    /**
     * @var array<int, string> information_schema/mysql tables touched by the last definerConnection()
     */
    protected array $queriedTables = [];

    /**
     * @param array<int, array{0: string, 1: string}> $users mysql.user rows (User, Host)
     * @param array<string, array<int, array<string, string>>> $objects triggers|routines|events rows
     */
    protected function definerConnection(
        array $users,
        array $objects,
        ?int $userTableError = null,
        bool $showCreateFails = false
    ): Connection {
        $this->queriedTables = [];
        $dbal = $this->createMock(Connection::class);
        $dbal->method('fetchAllAssociative')->willReturnCallback(
            function (string $sql, array $params = []) use ($users, $objects, $userTableError): array {
                if (str_contains($sql, 'mysql.user')) {
                    $this->queriedTables[] = 'mysql.user';
                    if ($userTableError !== null) {
                        throw $this->driverException($userTableError);
                    }

                    return array_map(static fn(array $u): array => ['User' => $u[0], 'Host' => $u[1]], $users);
                }
                foreach (['TRIGGERS' => 'triggers', 'ROUTINES' => 'routines', 'EVENTS' => 'events'] as $table => $key) {
                    if (str_contains($sql, 'information_schema.' . $table)) {
                        $this->queriedTables[] = 'information_schema.' . $table;
                        static::assertSame(['schema' => 'db'], $params);

                        return $objects[$key] ?? [];
                    }
                }

                return [];
            }
        );
        $dbal->method('fetchAssociative')->willReturnCallback(
            function (string $sql) use ($showCreateFails): array|false {
                if ($showCreateFails) {
                    throw $this->driverException(1142);
                }
                static::assertMatchesRegularExpression('/^SHOW CREATE (TRIGGER|PROCEDURE|FUNCTION|EVENT) `db`\.`(\w+)`$/', $sql);
                preg_match('/^SHOW CREATE (\w+) `db`\.`(\w+)`$/', $sql, $m);
                $columns = [
                    'TRIGGER' => 'SQL Original Statement',
                    'PROCEDURE' => 'Create Procedure',
                    'FUNCTION' => 'Create Function',
                    'EVENT' => 'Create Event',
                ];

                return [$columns[$m[1]] => 'CREATE ' . $m[1] . ' ' . $m[2] . ' ...', 'sql_mode' => ''];
            }
        );

        return $dbal;
    }

    protected function inspect(
        Connection $dbal,
        bool $skip,
        ?LoggerInterface $logger = null
    ): \MuckiFacilityPlugin\Entity\DatabaseInspection {
        $inspector = new MysqlObjectInspector($logger ?? $this->createMock(LoggerInterface::class));

        return $inspector->inspect($dbal, 'db', new InspectionOptions($skip, true, true));
    }

    /**
     * @param array<string, string> $objects name => table type
     */
    protected function connection(int $errorCode, array $objects, bool $showCreateFails = false): Connection
    {
        $dbal = $this->createMock(Connection::class);
        $dbal->method('fetchAllAssociative')->willReturnCallback(
            function (string $sql, array $params = []) use ($errorCode, $objects): array {
                if (str_contains($sql, 'information_schema.TABLES')) {
                    static::assertSame(['schema' => 'db'], $params);
                    $rows = [];
                    foreach ($objects as $name => $type) {
                        $rows[] = ['TABLE_NAME' => $name, 'TABLE_TYPE' => $type];
                    }

                    return $rows;
                }
                if ($sql === 'SHOW COLUMNS FROM `db`.`frontend`') {
                    throw $this->driverException($errorCode);
                }
                if (str_contains($sql, 'SHOW COLUMNS')) {
                    static::assertStringStartsWith('SHOW COLUMNS FROM `db`.', $sql);
                }

                return [];
            }
        );
        $dbal->method('fetchAssociative')->willReturnCallback(
            function (string $sql) use ($showCreateFails, $errorCode): array|false {
                static::assertSame('SHOW CREATE VIEW `db`.`frontend`', $sql);
                if ($showCreateFails) {
                    throw $this->driverException($errorCode);
                }

                return ['View' => 'frontend', 'Create View' => self::VIEW_DEFINITION];
            }
        );

        return $dbal;
    }

    protected function driverException(int $code): DriverException
    {
        $driver = new class ('boom', $code) extends \Exception implements DriverExceptionInterface {
            public function getSQLState(): ?string
            {
                return null;
            }
        };

        return new DriverException($driver, null);
    }
}
