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
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use Spatie\DbDumper\Exceptions\CannotSetParameter;
use Spatie\DbDumper\Exceptions\CannotStartDump;
use Spatie\DbDumper\Exceptions\DumpFailed;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

use MuckiFacilityPlugin\Core\Database\Database as CoreDatabase;
use MuckiFacilityPlugin\Core\Database\DbIdentifier;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Core\MysqlDumpOption;
use MuckiFacilityPlugin\Entity\DatabaseInspection;
use MuckiFacilityPlugin\Entity\ResolvedDatabaseConnection;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;
use MuckiFacilityPlugin\Exception\DatabaseBackupFailedException;
use MuckiFacilityPlugin\Services\SettingsInterface;

/**
 * Dumper for MySQL / MariaDB based on spatie/db-dumper (mysqldump).
 *
 * Default connection (databaseUrl set): exactly the legacy behaviour — setDatabaseUrl(DATABASE_URL),
 * single transaction, table list from the Shopware system connection.
 * Own connection: host/port/name/user/password are passed one by one; spatie hands the password to
 * mysqldump through a temporary credentials file, so it never shows up in the process arguments.
 * Table list and connection test use a short-lived DBAL connection that is closed afterwards.
 *
 * The dump is written into a hidden partial file and renamed to the target name only after
 * mysqldump succeeded, so a broken run never leaves a half dump that ends up in the backup.
 *
 * Invalid objects found by inspect() are left out by dumpInspected(): views through "ignore-table"
 * lines in the credentials option file (never through the shell), triggers/routines/events by
 * removing their statements from the partial file before the rename. Without skipped objects the
 * mysqldump call and the option file are exactly the ones of dump().
 */
class MysqlDatabaseDumper implements InspectingDatabaseDumperInterface
{
    /**
     * Key in ResolvedDatabaseConnection::getExtra(): list of MysqlDumpOption values. Missing key
     * (connection resolved by another subscriber) = MysqlDumpOption::DEFAULTS.
     */
    public const EXTRA_DUMP_OPTIONS = 'dumpOptions';

    protected const MASK = '***';
    protected const PARTIAL_FILE_PREFIX = '.muwa-dump-';
    protected const PARTIAL_FILE_SUFFIX = '.partial';

    public function __construct(
        protected CoreDatabase $database,
        protected ?SettingsInterface $pluginSettings = null,
        protected ?MysqlObjectInspector $inspector = null,
        protected ?DumpObjectFilter $filter = null
    )
    {}

    /**
     * Read-only preflight. Default connection: Shopware system connection; own connection: a
     * short-lived DBAL connection.
     */
    public function inspect(ResolvedDatabaseConnection $connection): DatabaseInspection
    {
        $options = $this->createInspectionOptions($connection);
        $databaseName = $connection->getDatabaseName();
        if ($connection->getDatabaseUrl() === null) {
            return $this->withConnection(
                $connection,
                'Inspection failed:',
                fn (Connection $dbal): DatabaseInspection => $this->getInspector()->inspect($dbal, $databaseName, $options)
            );
        }

        try {
            return $this->getInspector()->inspect($this->database->getConnection(), $databaseName, $options);
        } catch (\Throwable $e) {
            throw $this->createException('Inspection failed: ' . $e->getMessage(), $connection);
        }
    }

    public function listTables(ResolvedDatabaseConnection $connection): array
    {
        if ($connection->getDatabaseUrl() !== null) {
            return array_values($this->database->getListOfAllTables() ?? []);
        }

        return $this->withConnection(
            $connection,
            'Cannot list tables:',
            static fn (Connection $dbal): array => array_values(array_map('strval', $dbal->fetchFirstColumn('SHOW TABLES')))
        );
    }

    public function testConnection(ResolvedDatabaseConnection $connection): void
    {
        $this->withConnection(
            $connection,
            'Connection failed:',
            static fn (Connection $dbal): mixed => $dbal->executeQuery('SELECT 1')->fetchOne()
        );
    }

    public function dump(ResolvedDatabaseConnection $connection, string $dumpFile, array $tables = []): void
    {
        $this->dumpInspected($connection, $dumpFile, DatabaseInspection::empty($connection->getDatabaseName()), $tables);
    }

    public function dumpInspected(
        ResolvedDatabaseConnection $connection,
        string $dumpFile,
        DatabaseInspection $inspection,
        array $tables = []
    ): void {
        try {
            $this->assertValidIdentifiers($connection, $tables);
            $mysqlDumper = $this->prepareDumper($connection, $inspection, $tables);
            $this->runDump($mysqlDumper, $dumpFile, $inspection, $tables);
        } catch (DatabaseBackupFailedException $e) {
            // mysqldump error output and filter messages may contain the password
            throw $this->createException($e->getMessage(), $connection);
        } catch (ProcessTimedOutException $e) {
            // Symfony stops mysqldump itself (the shell is replaced via exec), the partial file is removed
            throw $this->createException(
                sprintf('Dump failed:mysqldump did not finish within %d seconds', (int) $e->getExceededTimeout()),
                $connection
            );
        } catch (CannotStartDump $e) {
            throw $this->createException('Cannot start dump:' . $e->getMessage(), $connection);
        } catch (DumpFailed $e) {
            throw $this->createException('Dump failed:' . $e->getMessage(), $connection);
        } catch (CannotSetParameter $e) {
            throw $this->createException('Cannot set parameter:' . $e->getMessage(), $connection);
        } catch (\InvalidArgumentException $e) {
            throw $this->createException('Invalid database identifier: ' . $e->getMessage(), $connection);
        } catch (\Throwable $e) {
            // Default connection: anything else keeps propagating unchanged, as before.
            if ($connection->getDatabaseUrl() !== null) {
                throw $e;
            }
            throw $this->createException('Dump failed:' . $e->getMessage(), $connection);
        }
    }

    /**
     * @param array<int, string> $tables
     * @throws DatabaseBackupFailedException when an invalid view can not be excluded safely
     */
    protected function prepareDumper(ResolvedDatabaseConnection $connection, DatabaseInspection $inspection, array $tables): MuwaMySql
    {
        $mysqlDumper = $this->createDumper();
        $this->configureDumper($mysqlDumper, $connection);
        $mysqlDumper->useSingleTransaction();
        $mysqlDumper->setTimeout($this->getTimeout());
        foreach ($this->getDumpOptions($connection) as $option) {
            $mysqlDumper->addExtraOption($option->getArgument());
        }

        if ($tables !== []) {
            $mysqlDumper->includeTables($tables);
        }

        $ignoredViews = $inspection->getIgnoredViews();
        if ($ignoredViews !== []) {
            try {
                $mysqlDumper->setIgnoredObjects($connection->getDatabaseName(), $ignoredViews);
            } catch (\InvalidArgumentException $e) {
                throw new DatabaseBackupFailedException('Dump failed: ' . $e->getMessage());
            }
        }

        return $mysqlDumper;
    }

    protected function createInspectionOptions(ResolvedDatabaseConnection $connection): InspectionOptions
    {
        $dumpOptions = $this->getDumpOptions($connection);

        return new InspectionOptions(
            $this->pluginSettings?->isSkipInvalidObjectsEnabled() ?? true,
            in_array(MysqlDumpOption::ROUTINES, $dumpOptions, true),
            in_array(MysqlDumpOption::EVENTS, $dumpOptions, true)
        );
    }

    /**
     * Without injected services (other plugins creating the dumper) the plugin defaults apply.
     */
    protected function getInspector(): MysqlObjectInspector
    {
        return $this->inspector ??= new MysqlObjectInspector(new NullLogger());
    }

    protected function getFilter(): DumpObjectFilter
    {
        return $this->filter ??= new DumpObjectFilter();
    }

    /**
     * Only allowlisted options: spatie puts extra options unescaped into the shell command line.
     *
     * @return array<int, MysqlDumpOption>
     */
    protected function getDumpOptions(ResolvedDatabaseConnection $connection): array
    {
        $extra = $connection->getExtra();
        if (!array_key_exists(self::EXTRA_DUMP_OPTIONS, $extra) || !is_array($extra[self::EXTRA_DUMP_OPTIONS])) {
            return MysqlDumpOption::DEFAULTS;
        }

        return MysqlDumpOption::fromValues($extra[self::EXTRA_DUMP_OPTIONS]);
    }

    /**
     * Seconds, 0 = no limit. Without settings (other plugins creating the dumper) the default applies.
     */
    protected function getTimeout(): int
    {
        return $this->pluginSettings?->getDbDumpTimeout() ?? PluginDefaults::DB_DUMP_TIMEOUT_MINUTES * 60;
    }

    protected function createDumper(): MuwaMySql
    {
        return MuwaMySql::create();
    }

    /**
     * Replacement for MySql::dumpToFile(). spatie puts the output file into the shell command line
     * and only escapes \ and " in it, so $(...) and backticks of a configured dump path would be
     * executed. The command therefore only gets the generated partial file name (hex, no
     * metacharacters) and runs in the dump directory; the configured path never reaches the shell.
     * Skipped triggers/routines/events are removed from the partial file before the rename.
     *
     * @param array<int, string> $tables
     * @throws DatabaseBackupFailedException when mysqldump fails, a skipped object can not be removed
     *         or the finished dump can not be moved to its target
     */
    protected function runDump(MuwaMySql $mysqlDumper, string $dumpFile, DatabaseInspection $inspection, array $tables): void
    {
        $directory = dirname($dumpFile);
        $partialFileName = self::PARTIAL_FILE_PREFIX . bin2hex(random_bytes(8)) . self::PARTIAL_FILE_SUFFIX;
        $partialFile = $directory . '/' . $partialFileName;
        $credentialsFileHandle = null;

        try {
            $mysqlDumper->guardAgainstIncompleteCredentials();
            $credentialsFileHandle = tmpfile();
            $mysqlDumper->setTempFileHandle($credentialsFileHandle);

            $process = $mysqlDumper->getProcess($partialFileName);
            $process->setWorkingDirectory($directory);
            $process->run();

            $this->assertDumpSucceeded($mysqlDumper, $process, $partialFile);
            $this->removeSkippedObjects($partialFile, $inspection->getRemovableObjects($tables));
            if (!rename($partialFile, $dumpFile)) {
                throw new DatabaseBackupFailedException('Dump failed:Dump file could not be moved to ' . $dumpFile);
            }
        } finally {
            if (is_resource($credentialsFileHandle)) {
                // closing a tmpfile() handle deletes the credentials file right away
                fclose($credentialsFileHandle);
            }
            if (is_file($partialFile)) {
                unlink($partialFile);
            }
        }
    }

    /**
     * A failed mysqldump is reported with its exit code and error output (without [Warning] lines),
     * e.g. "Couldn't execute 'SHOW FIELDS FROM `frontend`' ... (1356)", so the cause is visible.
     *
     * @throws DatabaseBackupFailedException
     */
    protected function assertDumpSucceeded(MuwaMySql $mysqlDumper, Process $process, string $partialFile): void
    {
        if ($process->isSuccessful()) {
            // missing or empty dump file
            $mysqlDumper->checkIfDumpWasSuccessFul($process, $partialFile);
            return;
        }

        $message = 'Dump failed: mysqldump exit code ' . (int) $process->getExitCode();
        $errorLines = array_filter(
            array_map('trim', preg_split('/\R/', $process->getErrorOutput()) ?: []),
            static fn (string $line): bool => $line !== '' && !str_contains($line, '[Warning]')
        );
        if ($errorLines !== []) {
            $message .= ': ' . implode(' ', $errorLines);
        }

        throw new DatabaseBackupFailedException($message);
    }

    /**
     * @param array<int, SkippedDatabaseObject> $objects
     * @throws DatabaseBackupFailedException when the dump file can not be filtered or an object is still in it
     */
    protected function removeSkippedObjects(string $partialFile, array $objects): void
    {
        if ($objects === []) {
            return;
        }

        try {
            $removed = [];
            foreach ($this->getFilter()->remove($partialFile, $objects) as $object) {
                $removed[$object->getType() . "\0" . $object->getName()] = true;
            }
        } catch (\RuntimeException $e) {
            throw new DatabaseBackupFailedException('Dump failed: ' . $e->getMessage());
        }

        foreach ($objects as $object) {
            if (!isset($removed[$object->getType() . "\0" . $object->getName()])) {
                throw new DatabaseBackupFailedException(
                    sprintf('Dump failed: could not remove %s %s from dump', $object->getType(), $object->getName())
                );
            }
        }
    }

    protected function createConnection(ResolvedDatabaseConnection $connection): Connection
    {
        return DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => $connection->getHost(),
            'port' => $connection->getPort(),
            'dbname' => $connection->getDatabaseName(),
            'user' => $connection->getUsername(),
            'password' => $connection->getPassword(),
        ]);
    }

    protected function configureDumper(MuwaMySql $mysqlDumper, ResolvedDatabaseConnection $connection): void
    {
        $databaseUrl = $connection->getDatabaseUrl();
        if ($databaseUrl !== null) {
            $mysqlDumper->setDatabaseUrl($databaseUrl);
            return;
        }

        $mysqlDumper->setHost($connection->getHost());
        if ($connection->getPort() !== null) {
            $mysqlDumper->setPort($connection->getPort());
        }
        $mysqlDumper->setDbName($connection->getDatabaseName());
        $mysqlDumper->setUserName($connection->getUsername());
        $mysqlDumper->setPassword($connection->getPassword());
    }

    /**
     * spatie/db-dumper builds the mysqldump command as a shell string and inserts
     * the database name and the included table names unescaped (security finding
     * S-01). Rejects every value outside the safe identifier charset before it
     * can reach that sink; the database name of the default connection comes from
     * DATABASE_URL and is not user input, table names are validated in both cases.
     *
     * @param array<int, string> $tables
     */
    protected function assertValidIdentifiers(ResolvedDatabaseConnection $connection, array $tables): void
    {
        if ($connection->getDatabaseUrl() === null) {
            DbIdentifier::assertValid((string) $connection->getDatabaseName(), 'Database name');
        }

        foreach ($tables as $table) {
            DbIdentifier::assertValid((string) $table, 'Table name');
        }
    }

    /**
     * @template T
     * @param callable(Connection): T $callback
     * @return T
     * @throws DatabaseBackupFailedException
     */
    protected function withConnection(ResolvedDatabaseConnection $connection, string $prefix, callable $callback): mixed
    {
        $dbal = null;
        try {
            $dbal = $this->createConnection($connection);

            return $callback($dbal);
        } catch (\Throwable $e) {
            throw $this->createException($prefix . ' ' . $e->getMessage(), $connection);
        } finally {
            $dbal?->close();
        }
    }

    /**
     * The original exception is not chained on purpose: its message may contain the password.
     */
    protected function createException(string $message, ResolvedDatabaseConnection $connection): DatabaseBackupFailedException
    {
        return new DatabaseBackupFailedException($this->maskPassword($message, $connection));
    }

    protected function maskPassword(string $message, ResolvedDatabaseConnection $connection): string
    {
        $password = $connection->getPassword();
        if ($password === '') {
            return $message;
        }

        return str_replace(
            array_unique([$password, rawurlencode($password), urlencode($password)]),
            self::MASK,
            $message
        );
    }
}
