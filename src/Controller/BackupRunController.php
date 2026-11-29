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

use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

use MuckiFacilityPlugin\BackupRun\BackupRunTracker;

#[Route(defaults: ['_routeScope' => ['api']])]
class BackupRunController extends AbstractController
{
    public function __construct(private readonly BackupRunTracker $tracker) {}

    #[Route(
        path: '/api/_action/muwa/backup/runs/status',
        name: 'api.action.muwa.backup.runs.status',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_backup_repository:read']],
        methods: ['GET']
    )]
    public function status(): JsonResponse
    {
        $this->tracker->heal();

        // (object) keeps an empty map a JSON object ({}), never an array ([]).
        return new JsonResponse(['runs' => (object) $this->tracker->statusMap()]);
    }
}
