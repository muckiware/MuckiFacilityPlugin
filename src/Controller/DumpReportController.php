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
namespace MuckiFacilityPlugin\Controller;

use MuckiFacilityPlugin\BackupRun\DumpReportReader;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route(defaults: ['_routeScope' => ['api']])]
class DumpReportController extends AbstractController
{
    public function __construct(protected DumpReportReader $reader)
    {
    }

    #[Route(
        path: '/api/_action/muwa/backup/dump-reports',
        name: 'api.action.muwa.backup.dump-reports',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_backup_repository:read']],
        methods: ['GET']
    )]
    public function reports(): JsonResponse
    {
        return new JsonResponse(['reports' => $this->reader->fetchLatest()]);
    }
}
