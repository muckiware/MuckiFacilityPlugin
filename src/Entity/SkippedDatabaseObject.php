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
 * A database object (view, trigger, procedure, function, event) that was left out of a dump
 * because it is invalid, e.g. its DEFINER does not exist (1449) or it references missing objects (1356).
 *
 * The definition is only kept in memory (for the companion file) and never part of toArray().
 */
class SkippedDatabaseObject
{
    public const TYPE_VIEW = 'view';
    public const TYPE_TRIGGER = 'trigger';
    public const TYPE_PROCEDURE = 'procedure';
    public const TYPE_FUNCTION = 'function';
    public const TYPE_EVENT = 'event';

    public function __construct(
        protected string $type,
        protected string $name,
        protected int $errorCode,
        protected string $reason,
        protected ?string $definition = null,
        protected ?string $table = null
    ) {
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getErrorCode(): int
    {
        return $this->errorCode;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getDefinition(): ?string
    {
        return $this->definition;
    }

    public function getTable(): ?string
    {
        return $this->table;
    }

    /**
     * @return array{type: string, name: string, table: ?string, errorCode: int, reason: string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'name' => $this->name,
            'table' => $this->table,
            'errorCode' => $this->errorCode,
            'reason' => $this->reason,
        ];
    }

    public function label(): string
    {
        $on = $this->table !== null ? ' on ' . $this->table : '';

        return sprintf('%s %s%s (%d)', $this->type, $this->name, $on, $this->errorCode);
    }
}
