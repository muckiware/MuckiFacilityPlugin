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
namespace MuckiFacilityPlugin\Backup\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use MuckiFacilityPlugin\Entity\DatabaseInspection;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;
use Psr\Log\LoggerInterface;

/**
 * Read-only preflight of a database before a dump: finds views that cannot be dumped
 * (missing DEFINER 1449, broken reference 1356) and triggers, routines and events whose DEFINER
 * is not in mysql.user (synthetic 1449). Only SELECT and SHOW statements are used.
 */
class MysqlObjectInspector
{
    public const SKIPPABLE_VIEW_ERRORS = [1356, 1449];

    public const MISSING_DEFINER_ERROR = 1449;

    protected const TABLE_TYPE_VIEW = 'VIEW';

    public function __construct(protected LoggerInterface $logger)
    {
    }

    public function inspect(Connection $dbal, string $databaseName, InspectionOptions $options): DatabaseInspection
    {
        $dumpable = [];
        $skipped = [];

        foreach ($this->fetchTables($dbal, $databaseName) as $table) {
            $name = (string)$table['TABLE_NAME'];
            $isView = strtoupper((string)$table['TABLE_TYPE']) === self::TABLE_TYPE_VIEW;
            $skip = $options->skipInvalidObjects && $isView
                ? $this->checkView($dbal, $databaseName, $name)
                : null;
            if ($skip === null) {
                $dumpable[] = $name;
                continue;
            }
            $skipped[] = $skip;
        }

        // True only if mysql.user was actually read; false when skipping is off or mysql.user is unreadable.
        $definerCheckAvailable = false;
        if ($options->skipInvalidObjects) {
            $definers = $this->fetchDefiners($dbal);
            if ($definers !== null) {
                $definerCheckAvailable = true;
                $skipped = array_merge($skipped, $this->checkDefiners($dbal, $databaseName, $options, $definers));
            }
        }

        return new DatabaseInspection($databaseName, $dumpable, $skipped, $definerCheckAvailable);
    }

    public function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function fetchTables(Connection $dbal, string $databaseName): array
    {
        return $dbal->fetchAllAssociative(
            'SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema ORDER BY TABLE_NAME',
            ['schema' => $databaseName]
        );
    }

    /**
     * Returns the skipped view, or null if the view is dumpable (or failed for a reason that must stay a hard error).
     */
    protected function checkView(Connection $dbal, string $databaseName, string $view): ?SkippedDatabaseObject
    {
        $qualified = $this->quoteIdentifier($databaseName) . '.' . $this->quoteIdentifier($view);

        try {
            $dbal->fetchAllAssociative('SHOW COLUMNS FROM ' . $qualified);
        } catch (DriverException $e) {
            $code = (int)$e->getCode();
            if (!in_array($code, self::SKIPPABLE_VIEW_ERRORS, true)) {
                $this->logger->warning('MuckiFacility: view check failed, view stays in database dump', [
                    'view' => $view,
                    'errorCode' => $code,
                ]);

                return null;
            }
            $this->logger->warning('MuckiFacility: skipping invalid view in database dump', [
                'view' => $view,
                'errorCode' => $code,
            ]);

            return new SkippedDatabaseObject(
                SkippedDatabaseObject::TYPE_VIEW,
                $view,
                $code,
                $e->getMessage(),
                $this->fetchViewDefinition($dbal, $qualified)
            );
        }

        return null;
    }

    protected function fetchViewDefinition(Connection $dbal, string $qualifiedView): ?string
    {
        try {
            $row = $dbal->fetchAssociative('SHOW CREATE VIEW ' . $qualifiedView);
        } catch (DriverException $e) {
            $this->logger->notice('MuckiFacility: view definition could not be read', [
                'errorCode' => (int)$e->getCode(),
            ]);

            return null;
        }
        if ($row === false) {
            return null;
        }
        $values = array_values($row);
        $definition = $row['Create View'] ?? $values[1] ?? null;

        return is_string($definition) ? $definition : null;
    }

    /**
     * @return array<int, string>|null lookup keys of existing accounts, null if mysql.user is not readable
     */
    protected function fetchDefiners(Connection $dbal): ?array
    {
        try {
            $rows = $dbal->fetchAllAssociative('SELECT User, Host FROM mysql.user');
        } catch (DriverException $e) {
            $this->logger->info('MuckiFacility: mysql.user is not readable, definer check is skipped', [
                'errorCode' => (int)$e->getCode(),
            ]);

            return null;
        }
        if ($rows === []) {
            $this->logger->info('MuckiFacility: mysql.user returned no accounts, definer check is skipped');

            return null;
        }

        $keys = [];
        foreach ($rows as $row) {
            $keys[$this->definerKey((string)$row['User'], (string)$row['Host'])] = true;
        }

        return array_keys($keys);
    }

    /**
     * @param array<int, string> $definers
     * @return array<int, SkippedDatabaseObject>
     */
    protected function checkDefiners(
        Connection $dbal,
        string $databaseName,
        InspectionOptions $options,
        array $definers
    ): array {
        $skipped = $this->checkTriggers($dbal, $databaseName, $definers);
        if ($options->includeRoutines) {
            $skipped = array_merge($skipped, $this->checkRoutines($dbal, $databaseName, $definers));
        }
        if ($options->includeEvents) {
            $skipped = array_merge($skipped, $this->checkEvents($dbal, $databaseName, $definers));
        }

        return $skipped;
    }

    /**
     * @param array<int, string> $definers
     * @return array<int, SkippedDatabaseObject>
     */
    protected function checkTriggers(Connection $dbal, string $databaseName, array $definers): array
    {
        $rows = $dbal->fetchAllAssociative(
            'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, DEFINER FROM information_schema.TRIGGERS'
            . ' WHERE TRIGGER_SCHEMA = :schema ORDER BY TRIGGER_NAME',
            ['schema' => $databaseName]
        );
        $skipped = [];
        foreach ($rows as $row) {
            if ($this->definerExists((string)$row['DEFINER'], $definers)) {
                continue;
            }
            $name = (string)$row['TRIGGER_NAME'];
            $skipped[] = $this->skipObject(
                $dbal,
                SkippedDatabaseObject::TYPE_TRIGGER,
                $name,
                (string)$row['DEFINER'],
                'SHOW CREATE TRIGGER ' . $this->qualify($databaseName, $name),
                'SQL Original Statement',
                (string)$row['EVENT_OBJECT_TABLE']
            );
        }

        return $skipped;
    }

    /**
     * @param array<int, string> $definers
     * @return array<int, SkippedDatabaseObject>
     */
    protected function checkRoutines(Connection $dbal, string $databaseName, array $definers): array
    {
        $rows = $dbal->fetchAllAssociative(
            'SELECT ROUTINE_NAME, ROUTINE_TYPE, DEFINER FROM information_schema.ROUTINES'
            . ' WHERE ROUTINE_SCHEMA = :schema ORDER BY ROUTINE_NAME',
            ['schema' => $databaseName]
        );
        $skipped = [];
        foreach ($rows as $row) {
            if ($this->definerExists((string)$row['DEFINER'], $definers)) {
                continue;
            }
            $isFunction = strtoupper((string)$row['ROUTINE_TYPE']) === 'FUNCTION';
            $name = (string)$row['ROUTINE_NAME'];
            $skipped[] = $this->skipObject(
                $dbal,
                $isFunction ? SkippedDatabaseObject::TYPE_FUNCTION : SkippedDatabaseObject::TYPE_PROCEDURE,
                $name,
                (string)$row['DEFINER'],
                ($isFunction ? 'SHOW CREATE FUNCTION ' : 'SHOW CREATE PROCEDURE ') . $this->qualify($databaseName, $name),
                $isFunction ? 'Create Function' : 'Create Procedure'
            );
        }

        return $skipped;
    }

    /**
     * @param array<int, string> $definers
     * @return array<int, SkippedDatabaseObject>
     */
    protected function checkEvents(Connection $dbal, string $databaseName, array $definers): array
    {
        $rows = $dbal->fetchAllAssociative(
            'SELECT EVENT_NAME, DEFINER FROM information_schema.EVENTS WHERE EVENT_SCHEMA = :schema ORDER BY EVENT_NAME',
            ['schema' => $databaseName]
        );
        $skipped = [];
        foreach ($rows as $row) {
            if ($this->definerExists((string)$row['DEFINER'], $definers)) {
                continue;
            }
            $name = (string)$row['EVENT_NAME'];
            $skipped[] = $this->skipObject(
                $dbal,
                SkippedDatabaseObject::TYPE_EVENT,
                $name,
                (string)$row['DEFINER'],
                'SHOW CREATE EVENT ' . $this->qualify($databaseName, $name),
                'Create Event'
            );
        }

        return $skipped;
    }

    protected function qualify(string $databaseName, string $name): string
    {
        return $this->quoteIdentifier($databaseName) . '.' . $this->quoteIdentifier($name);
    }

    protected function skipObject(
        Connection $dbal,
        string $type,
        string $name,
        string $definer,
        string $showCreateSql,
        string $definitionColumn,
        ?string $table = null
    ): SkippedDatabaseObject {
        [$user, $host] = $this->splitDefiner($definer);
        $this->logger->warning('MuckiFacility: skipping ' . $type . ' with missing definer in database dump', [
            'type' => $type,
            'name' => $name,
            'errorCode' => self::MISSING_DEFINER_ERROR,
        ]);

        return new SkippedDatabaseObject(
            $type,
            $name,
            self::MISSING_DEFINER_ERROR,
            sprintf('definer `%s`@`%s` does not exist', $user, $host),
            $this->fetchDefinition($dbal, $showCreateSql, $definitionColumn),
            $table
        );
    }

    /**
     * @param array<int, string> $definers
     */
    protected function definerExists(string $definer, array $definers): bool
    {
        [$user, $host] = $this->splitDefiner($definer);

        return in_array($this->definerKey($user, $host), $definers, true);
    }

    /**
     * Splits at the last '@' (user names may contain '@') and strips surrounding quotes.
     *
     * @return array{0: string, 1: string}
     */
    protected function splitDefiner(string $definer): array
    {
        $at = strrpos($definer, '@');
        if ($at === false) {
            return [$this->stripQuotes($definer), ''];
        }

        return [
            $this->stripQuotes(substr($definer, 0, $at)),
            $this->stripQuotes(substr($definer, $at + 1)),
        ];
    }

    protected function stripQuotes(string $value): string
    {
        if (strlen($value) >= 2 && in_array($value[0], ['`', "'", '"'], true) && $value[0] === substr($value, -1)) {
            return substr($value, 1, -1);
        }

        return $value;
    }

    protected function definerKey(string $user, string $host): string
    {
        return $user . '@' . strtolower($host);
    }

    protected function fetchDefinition(Connection $dbal, string $showCreateSql, string $column): ?string
    {
        try {
            $row = $dbal->fetchAssociative($showCreateSql);
        } catch (DriverException $e) {
            $this->logger->notice('MuckiFacility: object definition could not be read', [
                'errorCode' => (int)$e->getCode(),
            ]);

            return null;
        }
        if ($row === false) {
            return null;
        }
        $definition = $row[$column] ?? null;

        return is_string($definition) ? $definition : null;
    }
}
