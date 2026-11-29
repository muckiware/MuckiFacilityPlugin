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

use PHPUnit\Framework\TestCase;

use MuckiFacilityPlugin\Backup\Database\SkippedObjectsWriter;
use MuckiFacilityPlugin\Entity\DatabaseInspection;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;

class SkippedObjectsWriterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/skipped-objects-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testEveryNonEmptyLineIsAComment(): void
    {
        $inspection = new DatabaseInspection('shop', [], [
            new SkippedDatabaseObject(
                SkippedDatabaseObject::TYPE_VIEW,
                'frontend',
                1356,
                "invalid view\nsecond line",
                "CREATE VIEW frontend AS\r\n\r\n  SELECT 1;\r\n"
            ),
            new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_TRIGGER, 'trg_orphan', 1449, 'no definer', null, 't'),
        ], true);

        $path = (new SkippedObjectsWriter())->write($this->dir, 'dump', $inspection);

        static::assertSame($this->dir . '/dump' . SkippedObjectsWriter::SUFFIX, $path);
        $content = (string) file_get_contents((string) $path);
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            static::assertTrue($line === '' || str_starts_with($line, '-- '), 'Not commented: ' . $line);
        }
        static::assertStringNotContainsString("\r", $content);
        static::assertStringContainsString('-- view frontend (1356)', $content);
        static::assertStringContainsString('-- trigger trg_orphan on t (1449)', $content);
        static::assertStringContainsString("-- reason: invalid view\n-- second line", $content);
        static::assertStringContainsString("-- CREATE VIEW frontend AS\n-- \n--   SELECT 1;\n", $content);
        static::assertStringContainsString('-- definition not available', $content);
        static::assertStringContainsString('-- database: shop', $content);
        static::assertStringContainsString('-- ' . 'This file is not meant to be imported. It documents objects that were skipped by the backup.', $content);
        static::assertMatchesRegularExpression('/^-- created: \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/m', $content);
    }

    public function testNothingIsWrittenWithoutSkippedObjects(): void
    {
        $path = (new SkippedObjectsWriter())->write($this->dir, 'dump', DatabaseInspection::empty('shop'));

        static::assertNull($path);
        static::assertFileDoesNotExist($this->dir . '/dump' . SkippedObjectsWriter::SUFFIX);
    }

    public function testThrowsWhenDirectoryDoesNotExist(): void
    {
        $inspection = new DatabaseInspection('shop', [], [
            new SkippedDatabaseObject(SkippedDatabaseObject::TYPE_VIEW, 'v', 1356, 'x'),
        ], true);

        $this->expectException(\RuntimeException::class);
        (new SkippedObjectsWriter())->write($this->dir . '/missing', 'dump', $inspection);
    }
}
