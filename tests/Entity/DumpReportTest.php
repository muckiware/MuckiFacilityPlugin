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
namespace MuckiFacilityPlugin\tests\Entity;

use MuckiFacilityPlugin\Entity\DatabaseInspection;
use MuckiFacilityPlugin\Entity\DumpReport;
use MuckiFacilityPlugin\Entity\SkippedDatabaseObject;
use PHPUnit\Framework\TestCase;

class DumpReportTest extends TestCase
{
    public function testToArrayNeverContainsDefinitions(): void
    {
        $object = new SkippedDatabaseObject('view', 'frontend', 1356, 'invalid', 'CREATE VIEW secret');
        $report = DumpReport::fromInspection(new DatabaseInspection('db', ['a'], [$object], true), '/x/1_db.skipped-objects.sql');
        $array = $report->toArray();
        static::assertSame(1, $array['version']);
        static::assertSame('db', $array['databaseName']);
        static::assertTrue($array['definerCheckAvailable']);
        static::assertSame('1_db.skipped-objects.sql', $array['companionFile']);
        static::assertSame([['type' => 'view', 'name' => 'frontend', 'table' => null, 'errorCode' => 1356, 'reason' => 'invalid']], $array['skippedObjects']);
        static::assertStringNotContainsString('CREATE VIEW', json_encode($array, JSON_THROW_ON_ERROR));
        static::assertFalse($report->isEmpty());
    }

    public function testRemovableObjectsFollowTables(): void
    {
        $trigger = new SkippedDatabaseObject('trigger', 'trg', 1449, 'x', null, 't1');
        $procedure = new SkippedDatabaseObject('procedure', 'p', 1449, 'x');
        $view = new SkippedDatabaseObject('view', 'v', 1356, 'x');
        $inspection = new DatabaseInspection('db', ['t1', 't2'], [$trigger, $procedure, $view], true);
        static::assertSame([$trigger, $procedure], $inspection->getRemovableObjects([]));
        static::assertSame(['v'], $inspection->getIgnoredViews());
        static::assertSame([$procedure], $inspection->getRemovableObjects(['t2']));
        static::assertSame([$trigger, $procedure], $inspection->getRemovableObjects(['t1']));
        static::assertTrue($inspection->hasSkippedObjects());
    }

    public function testLabels(): void
    {
        static::assertSame('view frontend (1356)', (new SkippedDatabaseObject('view', 'frontend', 1356, 'r'))->label());
        static::assertSame('trigger trg_orphan on t (1449)', (new SkippedDatabaseObject('trigger', 'trg_orphan', 1449, 'r', null, 't'))->label());
    }

    public function testEmptyInspectionGivesEmptyReport(): void
    {
        $inspection = DatabaseInspection::empty('db');
        static::assertFalse($inspection->hasSkippedObjects());
        $report = DumpReport::fromInspection($inspection, null);
        static::assertTrue($report->isEmpty());
        static::assertNull($report->toArray()['companionFile']);
    }
}
