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

use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;

/**
 * Removes the CREATE statements of single triggers, procedures, functions and events from a mysqldump file.
 *
 * mysqldump cannot exclude single objects of these types, so the dump is filtered afterwards. Only statements
 * inside a "DELIMITER ;;" ... "DELIMITER ;" block are inspected, and only the first line of a statement is matched
 * against the CREATE statement head. Everything else is copied byte by byte. The file is rewritten through a
 * temporary file in the same directory and replaced by rename(), so the original stays untouched on any failure.
 */
class DumpObjectFilter
{
    protected const TEMP_FILE_PREFIX = '.muwa-filter-';
    protected const TEMP_FILE_SUFFIX = '.partial';
    protected const BLOCK_START = 'DELIMITER ;;';
    protected const BLOCK_END = 'DELIMITER ;';

    protected const NAME = '`((?:[^`]|``)+)`';
    protected const ACCOUNT_PART = '(?:`(?:[^`]|``)*`|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s@*`\']+)';
    protected const DEFINER = 'DEFINER\s*=\s*(?:' . self::ACCOUNT_PART . '@' . self::ACCOUNT_PART
        . '|CURRENT_USER(?:\s*\(\s*\))?)';

    /**
     * Trigger and event heads: /*!50003 CREATE*\/ /*!50017 DEFINER=`u`@`h`*\/ /*!50003 TRIGGER `name` ...
     */
    protected const VERSIONED_HEAD = '~^/\*M?!\d+\s+CREATE\s*\*/\s*(?:/\*M?!\d+\s+' . self::DEFINER
        . '\s*\*/\s*)?/\*M?!\d+\s+(TRIGGER|EVENT)\s+' . self::NAME . '~';

    /**
     * Routine heads: CREATE DEFINER=`u`@`h` PROCEDURE `name`(
     */
    protected const ROUTINE_HEAD = '~^CREATE\s+(?:' . self::DEFINER . '\s+)?(?:AGGREGATE\s+)?(PROCEDURE|FUNCTION)\s+'
        . self::NAME . '~';

    /**
     * sql_mode statements of mysqldump: /*!50003 SET sql_mode = '...' *\/ ; (or ;; inside a DELIMITER block), also the
     * header line SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='...' and the restore SET sql_mode = @saved_sql_mode.
     */
    protected const SQL_MODE_SET = '~^(?:/\*M?!\d+\s+)?SET\b.*?\bsql_mode\s*=\s*(?:\'([^\']*)\'|@)~i';

    /**
     * Any versioned SET statement line (/*!50003 SET ... *\/), the statements mysqldump writes around CREATE statements.
     */
    protected const VERSIONED_SET = '~^/\*M?!\d+\s+SET\b~i';

    protected const NO_BACKSLASH_ESCAPES = 'NO_BACKSLASH_ESCAPES';

    /**
     * @param array<int, SkippedDatabaseObject> $objects
     * @return array<int, SkippedDatabaseObject> the objects whose statements were removed, each once, in input order
     */
    public function remove(string $dumpFile, array $objects): array
    {
        $wanted = $this->indexObjects($objects);
        if ($wanted === []) {
            return [];
        }

        $tempFile = dirname($dumpFile) . '/' . self::TEMP_FILE_PREFIX . bin2hex(random_bytes(8)) . self::TEMP_FILE_SUFFIX;

        try {
            $removedKeys = $this->rewrite($dumpFile, $tempFile, $wanted);
        } catch (\Throwable $exception) {
            $this->deleteFile($tempFile);
            if ($exception instanceof \RuntimeException) {
                throw $exception;
            }

            throw new \RuntimeException(
                sprintf('Could not filter the dump file %s: %s', $dumpFile, $exception->getMessage()),
                0,
                $exception
            );
        }

        return array_values(array_intersect_key($wanted, $removedKeys));
    }

    /**
     * @param array<int, SkippedDatabaseObject> $objects
     * @return array<string, SkippedDatabaseObject>
     */
    protected function indexObjects(array $objects): array
    {
        $wanted = [];
        foreach ($objects as $object) {
            $type = $object->getType();
            if (!in_array($type, [
                SkippedDatabaseObject::TYPE_TRIGGER,
                SkippedDatabaseObject::TYPE_PROCEDURE,
                SkippedDatabaseObject::TYPE_FUNCTION,
                SkippedDatabaseObject::TYPE_EVENT,
            ], true)) {
                continue;
            }
            $key = $this->key($type, $object->getName());
            $wanted[$key] ??= $object;
        }

        return $wanted;
    }

    /**
     * Writes the filtered dump into $tempFile and replaces $dumpFile with it, if anything was removed.
     * The caller deletes $tempFile on any failure.
     *
     * @param array<string, SkippedDatabaseObject> $wanted
     * @return array<string, true>
     */
    protected function rewrite(string $dumpFile, string $tempFile, array $wanted): array
    {
        $source = $this->openSource($dumpFile);
        try {
            $target = $this->openTarget($tempFile);
            try {
                $removedKeys = $this->filter($source, $target, $wanted);
            } finally {
                $closed = fclose($target);
            }
        } finally {
            fclose($source);
        }

        if (!$closed) {
            throw new \RuntimeException(sprintf('Could not write the filtered dump file %s', $tempFile));
        }
        if ($removedKeys === []) {
            $this->deleteFile($tempFile);

            return [];
        }
        $this->replace($tempFile, $dumpFile);

        return $removedKeys;
    }

    /**
     * Line based state machine. A statement inside a DELIMITER block ends with a line ending in ";;" outside of quotes
     * and comments (DumpStatementScanner). The statement of a wanted object is buffered and dropped once it is
     * complete; an unterminated one, one with an unquoted ";;" in the middle of a line, or one that contains a further
     * statement head (a mis-cut, it would swallow other statements) is written unchanged. The most recent sql_mode
     * statement decides whether backslashes escape inside quotes (NO_BACKSLASH_ESCAPES).
     *
     * @param resource $source
     * @param resource $target
     * @param array<string, SkippedDatabaseObject> $wanted
     * @return array<string, true>
     */
    protected function filter($source, $target, array $wanted): array
    {
        $scanner = new DumpStatementScanner();
        $removedKeys = [];
        $inBlock = false;
        $atStatementStart = false;
        $dropKey = null;
        $buffer = '';
        $backslashEscapes = true;

        while (($line = fgets($source)) !== false) {
            $bare = rtrim($line, "\r\n");
            if (!$inBlock) {
                $backslashEscapes = $this->backslashEscapesAfter($bare, $backslashEscapes);
                $this->write($target, $line);
                $inBlock = $atStatementStart = ($bare === self::BLOCK_START);
                continue;
            }
            if ($bare === self::BLOCK_END) {
                $this->write($target, $buffer . $line);
                $buffer = '';
                $dropKey = null;
                $inBlock = false;
                continue;
            }
            if ($atStatementStart) {
                if (trim($bare) === '') {
                    $this->write($target, $line);
                    continue;
                }
                $scanner->reset();
                $scanner->setBackslashEscapes($backslashEscapes);
                $backslashEscapes = $this->backslashEscapesAfter($bare, $backslashEscapes);
                $dropKey = $this->matchHead($bare, $wanted);
                $atStatementStart = false;
            }
            if ($dropKey === null) {
                $this->write($target, $line);
            } else {
                $buffer .= $line;
            }
            if (!$scanner->scanLine($line)) {
                continue;
            }
            if ($dropKey !== null && ($scanner->hasInnerDelimiter() || $this->spansAnotherStatement($buffer))) {
                $this->write($target, $buffer);
            } elseif ($dropKey !== null) {
                $removedKeys[$dropKey] = true;
            }
            $buffer = '';
            $dropKey = null;
            $atStatementStart = true;
        }

        if (!feof($source)) {
            throw new \RuntimeException('Could not read the dump file completely');
        }
        $this->write($target, $buffer);

        return $removedKeys;
    }

    /**
     * @param array<string, SkippedDatabaseObject> $wanted
     */
    protected function matchHead(string $firstLine, array $wanted): ?string
    {
        if (preg_match(self::VERSIONED_HEAD, $firstLine, $matches) !== 1
            && preg_match(self::ROUTINE_HEAD, $firstLine, $matches) !== 1
        ) {
            return null;
        }

        $key = $this->key(strtolower($matches[1]), str_replace('``', '`', $matches[2]));

        return isset($wanted[$key]) ? $key : null;
    }

    /**
     * Returns the backslash mode after the statement $line: changed by a sql_mode SET statement, else unchanged.
     * Restoring a saved mode (= @saved_sql_mode) returns to the dump default, in which backslashes escape.
     */
    protected function backslashEscapesAfter(string $line, bool $backslashEscapes): bool
    {
        if (preg_match(self::SQL_MODE_SET, $line, $matches) !== 1) {
            return $backslashEscapes;
        }
        $modes = array_map('trim', explode(',', strtoupper($matches[1] ?? '')));

        return !in_array(self::NO_BACKSLASH_ESCAPES, $modes, true);
    }

    /**
     * True if a line after the first one of the buffered statement starts another statement mysqldump writes inside
     * or around a DELIMITER block. The buffered statement was then cut at the wrong ";;" and must not be removed.
     */
    protected function spansAnotherStatement(string $buffer): bool
    {
        $lines = explode("\n", $buffer);
        array_shift($lines);
        foreach ($lines as $line) {
            $line = rtrim($line, "\r");
            if (preg_match(self::VERSIONED_HEAD, $line) === 1
                || preg_match(self::ROUTINE_HEAD, $line) === 1
                || preg_match(self::VERSIONED_SET, $line) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    protected function key(string $type, string $name): string
    {
        return $type . "\0" . $name;
    }

    /**
     * @param resource $target
     */
    protected function write($target, string $data): void
    {
        if ($data === '') {
            return;
        }

        $written = fwrite($target, $data);
        if ($written !== strlen($data)) {
            throw new \RuntimeException('Could not write the filtered dump file');
        }
    }

    /**
     * @return resource
     */
    protected function openSource(string $dumpFile)
    {
        if (!is_file($dumpFile) || !is_readable($dumpFile)) {
            throw new \RuntimeException(sprintf('Dump file %s is not readable', $dumpFile));
        }

        $source = fopen($dumpFile, 'rb');
        if ($source === false) {
            throw new \RuntimeException(sprintf('Dump file %s is not readable', $dumpFile));
        }

        return $source;
    }

    /**
     * @return resource
     */
    protected function openTarget(string $tempFile)
    {
        if (!is_writable(dirname($tempFile))) {
            throw new \RuntimeException(sprintf('Dump directory %s is not writable', dirname($tempFile)));
        }

        $target = fopen($tempFile, 'xb');
        if ($target === false) {
            throw new \RuntimeException(sprintf('Could not create the temporary dump file %s', $tempFile));
        }

        return $target;
    }

    protected function replace(string $tempFile, string $dumpFile): void
    {
        $permissions = fileperms($dumpFile);
        if ($permissions !== false) {
            chmod($tempFile, $permissions & 0777);
        }

        if (!$this->moveFile($tempFile, $dumpFile)) {
            throw new \RuntimeException(sprintf('Could not replace the dump file %s with the filtered version', $dumpFile));
        }
    }

    protected function moveFile(string $from, string $to): bool
    {
        return rename($from, $to);
    }

    /**
     * Best effort, never throws: it runs while another exception is being handled.
     */
    protected function deleteFile(string $file): void
    {
        try {
            if (is_file($file)) {
                unlink($file);
            }
        } catch (\Throwable) {
            // keep the original exception
        }
    }
}
