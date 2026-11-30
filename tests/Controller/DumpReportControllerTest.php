<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\tests\Controller;

use MuckiFacilityPlugin\Controller\DumpReportController;
use MuckiFacilityPlugin\BackupRun\DumpReportReader;
use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class DumpReportControllerTest extends TestCase
{
    public function testControllerRequiresReadPrivilegeAndReturnsReports(): void
    {
        $rows = [[
            'repositoryId' => 'a1',
            'repositoryName' => 'Shop A',
            'runId' => 'b2',
            'status' => 'warning',
            'finishedAt' => '2026-11-29T02:10:00+00:00',
            'report' => ['version' => 1, 'skippedObjects' => []],
            'latestStatus' => 'skipped',
            'latestFinishedAt' => '2026-11-30T02:10:00+00:00',
        ]];
        $reader = $this->createMock(DumpReportReader::class);
        $reader->method('fetchLatest')->willReturn($rows);

        $response = (new DumpReportController($reader))->reports();

        static::assertInstanceOf(JsonResponse::class, $response);
        static::assertSame(['reports' => $rows], json_decode((string) $response->getContent(), true));

        $routes = (new \ReflectionMethod(DumpReportController::class, 'reports'))->getAttributes(Route::class);
        static::assertCount(1, $routes);
        // Raw attribute arguments instead of Route getters (deprecated since symfony/routing 7.4,
        // the replacing public properties do not exist in older versions).
        $route = $routes[0]->getArguments();
        static::assertSame('/api/_action/muwa/backup/dump-reports', $route['path']);
        static::assertSame('api.action.muwa.backup.dump-reports', $route['name']);
        static::assertSame(['GET'], $route['methods']);
        static::assertSame(
            ['muwa_backup_repository:read'],
            $route['defaults'][PlatformRequest::ATTRIBUTE_ACL]
        );
    }
}
