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

use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;
use MuckiFacilityPlugin\Migration\Mail\BackupNotificationMails;
use MuckiFacilityPlugin\Migration\Mail\CreatesMailFlows;

/**
 * Mail template types, mail templates (every language: de-* German, all others English) and one flow per
 * backup result event. The flows are created INACTIVE: the shop owner switches the notification on in the
 * Flow Builder. Existing rows are never changed, so a flow switched on or a template edited by the user stays
 * as it is. Plain SQL instead of the core CreateMailTemplateTrait, which is not available in every 6.6.
 */
class Migration1796731200 extends MigrationStep
{
    use CreatesMailFlows;

    public const FLOW_ID_SUCCEEDED = '3f3dd9ab7e4d4a18ae65c7dc8a085c61';
    public const FLOW_ID_FAILED = 'f8e0d4d70831464fb33fc6e7584c905a';
    public const MAIL_TEMPLATE_TYPES = [BackupSucceededEvent::EVENT_NAME, BackupFailedEvent::EVENT_NAME];

    private const FLOWS = [
        BackupSucceededEvent::EVENT_NAME => [self::FLOW_ID_SUCCEEDED, 'Mucki Facility: Backup succeeded'],
        BackupFailedEvent::EVENT_NAME => [self::FLOW_ID_FAILED, 'Mucki Facility: Backup failed'],
    ];

    public function getCreationTimestamp(): int
    {
        return 1796731200;
    }

    public function update(Connection $connection): void
    {
        $this->ensureMailFlows($connection, self::FLOWS, BackupNotificationMails::get(...), BackupNotificationMails::SENDER_NAME);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
