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
 * Structured, definition-free report of the invalid objects skipped by one database dump.
 */
class DumpReport
{
    public const VERSION = 1;

    /**
     * @param array<int, SkippedDatabaseObject> $skippedObjects
     */
    public function __construct(
        protected string $databaseName,
        protected bool $definerCheckAvailable,
        protected array $skippedObjects,
        protected ?string $companionFile
    ) {
    }

    public static function fromInspection(DatabaseInspection $inspection, ?string $companionFile): self
    {
        return new self(
            $inspection->getDatabaseName(),
            $inspection->isDefinerCheckAvailable(),
            $inspection->getSkippedObjects(),
            $companionFile === null ? null : basename($companionFile)
        );
    }

    public function isEmpty(): bool
    {
        return $this->skippedObjects === [];
    }

    /**
     * @return array<int, SkippedDatabaseObject>
     */
    public function getSkippedObjects(): array
    {
        return $this->skippedObjects;
    }

    public function getCompanionFile(): ?string
    {
        return $this->companionFile;
    }

    /**
     * @return array{version: int, databaseName: string, definerCheckAvailable: bool, companionFile: ?string, skippedObjects: array<int, array{type: string, name: string, table: ?string, errorCode: int, reason: string}>}
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'databaseName' => $this->databaseName,
            'definerCheckAvailable' => $this->definerCheckAvailable,
            'companionFile' => $this->companionFile,
            'skippedObjects' => array_map(
                static fn (SkippedDatabaseObject $object): array => $object->toArray(),
                $this->skippedObjects
            ),
        ];
    }
}
