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
namespace MuckiFacilityPlugin\Entity;

/**
 * Result of inspecting a database before a dump: which tables can be dumped and which invalid
 * objects have to be skipped.
 */
class DatabaseInspection
{
    /**
     * A mysqldump of a table list still contains all routines and events of the database
     * (verified by spike), so they stay removable for every table selection.
     */
    public const ROUTINES_IN_TABLE_DUMPS = true;

    /**
     * @param array<int, string> $dumpableTables
     * @param array<int, SkippedDatabaseObject> $skippedObjects
     */
    public function __construct(
        protected string $databaseName,
        protected array $dumpableTables,
        protected array $skippedObjects,
        protected bool $definerCheckAvailable
    ) {
    }

    public static function empty(string $databaseName): self
    {
        return new self($databaseName, [], [], true);
    }

    public function getDatabaseName(): string
    {
        return $this->databaseName;
    }

    /**
     * @return array<int, string>
     */
    public function getDumpableTables(): array
    {
        return $this->dumpableTables;
    }

    /**
     * @return array<int, SkippedDatabaseObject>
     */
    public function getSkippedObjects(): array
    {
        return $this->skippedObjects;
    }

    public function hasSkippedObjects(): bool
    {
        return $this->skippedObjects !== [];
    }

    public function isDefinerCheckAvailable(): bool
    {
        return $this->definerCheckAvailable;
    }

    /**
     * @return array<int, string>
     */
    public function getIgnoredViews(): array
    {
        $names = [];
        foreach ($this->skippedObjects as $object) {
            if ($object->getType() === SkippedDatabaseObject::TYPE_VIEW) {
                $names[] = $object->getName();
            }
        }

        return $names;
    }

    /**
     * Skipped objects a dump of the given tables would contain ([] = whole database).
     *
     * @param array<int, string> $tables
     * @return array<int, SkippedDatabaseObject>
     */
    public function getRemovableObjects(array $tables): array
    {
        $result = [];
        foreach ($this->skippedObjects as $object) {
            if ($this->isRemovable($object, $tables)) {
                $result[] = $object;
            }
        }

        return $result;
    }

    /**
     * @param array<int, string> $tables
     */
    protected function isRemovable(SkippedDatabaseObject $object, array $tables): bool
    {
        if ($object->getType() === SkippedDatabaseObject::TYPE_VIEW) {
            return false;
        }
        if ($tables === []) {
            return true;
        }
        if ($object->getType() === SkippedDatabaseObject::TYPE_TRIGGER) {
            return $object->getTable() !== null && in_array($object->getTable(), $tables, true);
        }

        return self::ROUTINES_IN_TABLE_DUMPS;
    }
}
