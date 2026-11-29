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

use Spatie\DbDumper\Databases\MySql;

/**
 * MySql dumper that excludes objects (invalid views) through "ignore-table" lines in the
 * [mysqldump] group of the option file, so no object name is ever passed through the shell.
 * Backslashes are escaped (every "\" becomes "\\") because the option file parser interprets
 * escape sequences inside quoted values; characters that cannot be escaped are rejected.
 */
class MuwaMySql extends MySql
{
    /** @var list<string> */
    protected array $ignoredObjectLines = [];

    /**
     * @param list<string> $names
     *
     * @throws \InvalidArgumentException when a name could break the option file line
     */
    public function setIgnoredObjects(string $databaseName, array $names): static
    {
        $lines = [];
        if ($names !== []) {
            $this->assertSafe($databaseName);
        }
        foreach ($names as $name) {
            $this->assertSafe($name);
            $lines[] = 'ignore-table = "' . $this->escape($databaseName) . '.' . $this->escape($name) . '"';
        }
        $this->ignoredObjectLines = $lines;

        return $this;
    }

    public function getContentsOfCredentialsFile(): string
    {
        $contents = parent::getContentsOfCredentialsFile();
        if ($this->ignoredObjectLines === []) {
            return $contents;
        }

        return $contents . PHP_EOL . '[mysqldump]' . PHP_EOL . implode(PHP_EOL, $this->ignoredObjectLines);
    }

    protected function escape(string $value): string
    {
        return str_replace('\\', '\\\\', $value);
    }

    protected function assertSafe(string $value): void
    {
        if (preg_match('/[\r\n\0"]/', $value) === 1) {
            throw new \InvalidArgumentException('Name contains characters that are not allowed in a mysqldump option file');
        }
    }
}
