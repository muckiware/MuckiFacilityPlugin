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
namespace MuckiFacilityPlugin\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;
use MuckiFacilityPlugin\Migration\Mail\BackupDiscrepancyMails;
use MuckiFacilityPlugin\Migration\Mail\CreatesMailFlows;

/**
 * Mail templates and INACTIVE flows of the two backup discrepancy events, see CreatesMailFlows.
 */
class Migration1798275600 extends MigrationStep
{
    use CreatesMailFlows;

    public const FLOW_ID_RUNTIME = '5b0c7f3e2a914d6c8e1f4a7b9d2c6e30';
    public const FLOW_ID_STORAGE = 'c41d9e8a6f2b4c70a5d3e7f1082b9c64';
    public const MAIL_TEMPLATE_TYPES = [BackupRuntimeDiscrepancyEvent::EVENT_NAME, BackupStorageDiscrepancyEvent::EVENT_NAME];

    private const FLOWS = [
        BackupRuntimeDiscrepancyEvent::EVENT_NAME => [self::FLOW_ID_RUNTIME, 'Mucki Facility: Backup runtime discrepancy'],
        BackupStorageDiscrepancyEvent::EVENT_NAME => [self::FLOW_ID_STORAGE, 'Mucki Facility: Backup snapshot size discrepancy'],
    ];

    public function getCreationTimestamp(): int
    {
        return 1798275600;
    }

    public function update(Connection $connection): void
    {
        $this->ensureMailFlows($connection, self::FLOWS, BackupDiscrepancyMails::get(...), BackupDiscrepancyMails::SENDER_NAME);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
