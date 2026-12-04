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
namespace MuckiFacilityPlugin\Controller;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Response;

use MuckiFacilityPlugin\MessageQueue\Message\UpdateRepositoryStatsMessage;
use MuckiFacilityPlugin\Core\Defaults as PluginDefaults;
use MuckiFacilityPlugin\Services\ManageRepository as ManageService;

#[Route(defaults: ['_routeScope' => ['api']])]
class ManageController extends AbstractController
{
    /**
     * @internal
     */
    public function __construct(
        protected LoggerInterface $logger,
        protected ManageService $manageService,
        protected MessageBusInterface $bus,
    )
    {}

    /**
     * @throws ExceptionInterface
     */
    #[Route(
        path: '/api/_action/muwa/manage/snapshots',
        name: 'api.action.muwa.manage.snapshots',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_backup_repository:read']],
        methods: ['POST']
    )]
    public function getSnapshots(RequestDataBag $requestDataBag, Context $context): Response
    {
        $snapshots = array();
        $backupRepositoryId = $requestDataBag->get('id');
        if(Uuid::isValid($backupRepositoryId)) {
            $snapshots = json_decode($this->manageService->getSnapshots($backupRepositoryId));
        }

        return new JsonResponse($snapshots);
    }

    #[Route(
        path: '/api/_action/muwa/remove/snapshots',
        name: 'api.action.muwa.remove.snapshots',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_backup_repository:snapshot_delete']],
        methods: ['POST']
    )]
    public function removeSnapshots(RequestDataBag $requestDataBag, Context $context): Response
    {
        $backupRepositoryId = $requestDataBag->get('backupRepositoryId');
        $removedSnapshot = $this->removeSnapshotsByIds(
            $this->getSnapshotIds($requestDataBag),
            $backupRepositoryId
        );

        if (is_string($backupRepositoryId) && Uuid::isValid($backupRepositoryId)) {
            $this->bus->dispatch(new UpdateRepositoryStatsMessage($backupRepositoryId));
        }

        return new JsonResponse($removedSnapshot);
    }

    /**
     * @throws ExceptionInterface
     */
    #[Route(
        path: '/api/_action/muwa/repository/stats/{backupRepositoryId}',
        name: 'api.action.muwa.repository.stats',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_backup_repository:read']],
        methods: ['GET']
    )]
    public function getRepositoryStats(string $backupRepositoryId, Context $context): Response
    {
        $repositoryStats = array();
        if(Uuid::isValid($backupRepositoryId)) {
            $repositoryStats = $this->manageService->generateStatsOutputs(
                json_decode($this->manageService->getRepositoryStatsById($backupRepositoryId), true),
                $backupRepositoryId
            );
        }

        return new JsonResponse($repositoryStats);
    }

    #[Route(
        path: '/api/_action/muwa/repository/unlock/{backupRepositoryId}',
        name: 'api.action.muwa.repository.unlock',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_backup_repository:update']],
        methods: ['POST']
    )]
    public function unlockRepository(string $backupRepositoryId, Context $context): Response
    {
        if (!Uuid::isValid($backupRepositoryId)) {
            return new JsonResponse(['success' => false], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->manageService->unlockRepository($backupRepositoryId);
        } catch (\Throwable $exception) {
            // restic output stays in the log, the response carries no process details
            $this->logger->error($exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);

            return new JsonResponse(['success' => false], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['success' => true]);
    }

    /**
     * @param array<int, array{snapshotId: string}> $snapshotsByIds
     * @return array<int, string> ids of the removed snapshots
     */
    protected function removeSnapshotsByIds(array $snapshotsByIds, string $backupRepositoryId): array
    {
        $removedSnapshot = array();
        foreach ($snapshotsByIds as $selectedSnapshot) {

            $this->manageService->removeSnapshotById($backupRepositoryId, $selectedSnapshot['snapshotId']);
            $this->manageService->saveSnapshots($backupRepositoryId);
            $this->manageService->cleanupRepository($backupRepositoryId);
            $removedSnapshot[] = $selectedSnapshot['snapshotId'];
        }

        return $removedSnapshot;
    }

    /**
     * @return array<int, array{snapshotId: string}>
     */
    protected function getSnapshotIds(RequestDataBag $requestDataBag): array
    {
        $backupRepositoryId = $requestDataBag->get('backupRepositoryId');
        if(is_string($backupRepositoryId) && Uuid::isValid($backupRepositoryId)) {
            return $requestDataBag->get('selectedSnapshots')->all();
        }

        return [];
    }
}
