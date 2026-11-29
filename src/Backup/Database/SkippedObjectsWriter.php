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

use MuckiFacilityPlugin\Entity\DatabaseInspection;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;

/**
 * Writes the definitions of skipped database objects next to the dump, fully commented out,
 * so the file can never be executed by accident.
 */
class SkippedObjectsWriter
{
    public const SUFFIX = '.skipped-objects.sql';

    public const HINT = 'This file is not meant to be imported. It documents objects that were skipped by the backup.';

    /**
     * @return string|null path of the written file, null if nothing was skipped
     * @throws \RuntimeException if the file cannot be written
     */
    public function write(string $directory, string $baseName, DatabaseInspection $inspection): ?string
    {
        if (!$inspection->hasSkippedObjects()) {
            return null;
        }

        $path = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $baseName . self::SUFFIX;
        $content = $this->buildContent($inspection);

        set_error_handler(static fn (): bool => true);
        try {
            $written = file_put_contents($path, $content, LOCK_EX);
        } finally {
            restore_error_handler();
        }
        if ($written === false) {
            throw new \RuntimeException(sprintf('Could not write skipped objects file "%s".', $path));
        }

        return $path;
    }

    protected function buildContent(DatabaseInspection $inspection): string
    {
        $lines = [
            '-- MuckiFacility: skipped database objects',
            '-- database: ' . $this->flatten($inspection->getDatabaseName()),
            '-- created: ' . (new \DateTimeImmutable())->format(\DATE_ATOM),
            '-- ' . self::HINT,
        ];

        foreach ($inspection->getSkippedObjects() as $object) {
            $lines[] = '';
            array_push($lines, ...$this->objectLines($object));
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array<int, string>
     */
    protected function objectLines(SkippedDatabaseObject $object): array
    {
        $lines = $this->commentLines($object->label());
        $lines = array_merge($lines, $this->commentLines('reason: ' . $object->getReason()));
        $definition = $object->getDefinition();
        if ($definition === null || rtrim($definition, "\r\n") === '') {
            $lines[] = '-- definition not available';

            return $lines;
        }

        return array_merge($lines, $this->commentLines(rtrim($definition, "\r\n")));
    }

    /**
     * @return array<int, string>
     */
    protected function commentLines(string $text): array
    {
        $result = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $result[] = '-- ' . $line;
        }

        return $result;
    }

    /**
     * Single-line form for header values; line breaks would end the comment.
     */
    protected function flatten(string $text): string
    {
        return implode(' ', preg_split('/\r\n|\r|\n/', $text) ?: []);
    }
}
