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
namespace MuckiFacilityPlugin\tests\Integration;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;
use MuckiFacilityPlugin\Migration\Migration1798275600;
use MuckiFacilityPlugin\Schedule\BackupDiscrepancyEventDispatcher;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\MailTemplate\Service\Event\MailSentEvent;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Runs in the database -> discrepancy event -> flow of the migration, switched on -> mail to the admin users.
 */
final class BackupDiscrepancyFlowTest extends TestCase
{
    use IntegrationTestBehaviour;

    private Connection $connection;
    private string $repositoryId;

    /**
     * @var array<int, string>
     */
    private array $events = [];

    /**
     * @var array<int, string>
     */
    private array $mails = [];

    protected function setUp(): void
    {
        $this->connection = $this->getContainer()->get(Connection::class);
        $this->repositoryId = Uuid::randomHex();
        (new Migration1798275600())->update($this->connection);

        $dispatcher = $this->getContainer()->get('event_dispatcher');
        foreach ([BackupRuntimeDiscrepancyEvent::EVENT_NAME, BackupStorageDiscrepancyEvent::EVENT_NAME] as $name) {
            $this->addEventListener($dispatcher, $name, function () use ($name): void {
                $this->events[] = $name;
            });
        }
        $this->addEventListener($dispatcher, MailSentEvent::class, function (MailSentEvent $event): void {
            $this->mails[] = $event->getSubject();
        });
    }

    public function testOwnThresholdAndLastStoredBackupDecideAndOnlyActiveFlowsSendMails(): void
    {
        $this->connection->insert('muwa_backup_repository', [
            'id' => Uuid::fromHexToBytes($this->repositoryId),
            'active' => 1,
            'name' => 'Discrepancy',
            'type' => 'noneDatabase',
            'repository_path' => '/tmp/discrepancy',
            'repository_password' => 'test',
            'backup_paths' => '[]',
            'pre_backup_command_arguments' => '',
            'post_backup_command_arguments' => '',
            'forget_daily' => 7,
            'forget_weekly' => 5,
            'forget_monthly' => 12,
            'forget_yearly' => 35,
            'runtime_discrepancy_threshold' => 200,
            'created_at' => '2026-12-20 10:00:00.000',
        ]);
        $this->insertRun(BackupRunStatus::SUCCEEDED, '2026-12-24', 10, 1_000_000);
        // must not become the baseline
        $this->insertRun(BackupRunStatus::FAILED, '2026-12-25', 1, null);
        $runId = $this->insertRun(BackupRunStatus::SUCCEEDED, '2026-12-26', 25, 100_000);
        $this->activateFlow(Migration1798275600::FLOW_ID_STORAGE);

        $this->getContainer()->get(BackupDiscrepancyEventDispatcher::class)
            ->dispatch($this->repositoryId, 'Discrepancy', BackupRunStatus::SUCCEEDED, $runId);

        // runtime +150 % is below the own threshold of 200 %, size -90 % is above the global 75 %
        self::assertSame([BackupStorageDiscrepancyEvent::EVENT_NAME], $this->events);
        self::assertCount(1, $this->mails);
        self::assertMatchesRegularExpression('/-90[.,]0 %: Discrepancy$/', $this->mails[0]);

        $this->connection->update('muwa_backup_repository', ['runtime_discrepancy_threshold' => 60], ['id' => Uuid::fromHexToBytes($this->repositoryId)]);
        $this->events = [];
        $this->mails = [];
        $this->getContainer()->get(BackupDiscrepancyEventDispatcher::class)
            ->dispatch($this->repositoryId, 'Discrepancy', BackupRunStatus::SUCCEEDED, $runId);

        self::assertSame([BackupRuntimeDiscrepancyEvent::EVENT_NAME, BackupStorageDiscrepancyEvent::EVENT_NAME], $this->events);
        self::assertCount(1, $this->mails, 'the runtime flow is still inactive');
    }

    private function insertRun(BackupRunStatus $status, string $day, int $seconds, ?int $size): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_backup_run', [
            'id' => Uuid::fromHexToBytes($id),
            'backup_repository_id' => Uuid::fromHexToBytes($this->repositoryId),
            'status' => $status->value,
            'source' => 'schedule',
            'started_at' => $day . ' 10:00:00.000',
            'finished_at' => sprintf('%s 10:00:%02d.000', $day, $seconds),
            'snapshot_size' => $size,
            'created_at' => $day . ' 10:00:00.000',
        ]);

        return $id;
    }

    private function activateFlow(string $flowId): void
    {
        // over the DAL: rebuilds the flow payload and invalidates the flow cache like the Flow Builder
        $this->getContainer()->get('flow.repository')->update(
            [['id' => $flowId, 'active' => true]],
            \Shopware\Core\Framework\Context::createDefaultContext()
        );
    }
}
