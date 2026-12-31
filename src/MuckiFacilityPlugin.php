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
namespace MuckiFacilityPlugin;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\DeactivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Checks\BackupRepositoryChecksDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Runs\BackupRunDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Snapshots\BackupRepositorySnapshotsDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Stats\BackupRepositoryStatsDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Uploads\BackupRepositoryUploadsDefinition;
use MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionDefinition;
use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionDefinition;
use MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleDefinition;
use MuckiFacilityPlugin\Core\Content\DatabaseConnection\DatabaseConnectionDefinition;
use MuckiFacilityPlugin\Migration\Migration1794744000;
use MuckiFacilityPlugin\Migration\Migration1796731200;
use MuckiFacilityPlugin\Migration\Migration1798275600;

/**
 * Add dependencies from composer
 */
if(file_exists(dirname(__DIR__) . "/vendor/autoload.php")) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}

class MuckiFacilityPlugin extends Plugin
{
    /**
     * @throws \Exception
     */
    public function install(InstallContext $installContext): void
    {
        parent::install($installContext);
    }

    /**
     * @throws \Exception
     */
    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $this->removeMailNotifications();
        $this->dropPluginTables();
    }

    /**
     * Flows and mail templates of the backup result and discrepancy mails (Migration1796731200, Migration1798275600).
     * Sequences and translations go with them (FK cascade); templates before their types, the type FK is SET NULL.
     */
    private function removeMailNotifications(): void
    {
        /** @var Connection $connection */
        $connection = $this->container->get(Connection::class);
        $mailTemplateTypes = [...Migration1796731200::MAIL_TEMPLATE_TYPES, ...Migration1798275600::MAIL_TEMPLATE_TYPES];

        $connection->executeStatement(
            'DELETE FROM `flow` WHERE `id` IN (:ids)',
            ['ids' => array_map(Uuid::fromHexToBytes(...), [
                Migration1796731200::FLOW_ID_SUCCEEDED,
                Migration1796731200::FLOW_ID_FAILED,
                Migration1798275600::FLOW_ID_RUNTIME,
                Migration1798275600::FLOW_ID_STORAGE,
            ])],
            ['ids' => ArrayParameterType::STRING]
        );
        $connection->executeStatement(
            'DELETE `mail_template` FROM `mail_template`
             JOIN `mail_template_type` ON `mail_template_type`.`id` = `mail_template`.`mail_template_type_id`
             WHERE `mail_template_type`.`technical_name` IN (:names)',
            ['names' => $mailTemplateTypes],
            ['names' => ArrayParameterType::STRING]
        );
        $connection->executeStatement(
            'DELETE FROM `mail_template_type` WHERE `technical_name` IN (:names)',
            ['names' => $mailTemplateTypes],
            ['names' => ArrayParameterType::STRING]
        );
    }

    private function dropPluginTables(): void
    {
        /** @var Connection $connection */
        $connection = $this->container->get(Connection::class);

        foreach ([
            Migration1794744000::TABLE,
            BackupScheduleDefinition::ENTITY_NAME,
            BackupRepositoryUploadsDefinition::ENTITY_NAME,
            BackupRepositoryStatsDefinition::ENTITY_NAME,
            BackupRepositorySnapshotsDefinition::ENTITY_NAME,
            BackupRepositoryChecksDefinition::ENTITY_NAME,
            BackupRunDefinition::ENTITY_NAME,
            BackupRepositoryDefinition::ENTITY_NAME,
            DatabaseConnectionDefinition::ENTITY_NAME,
            S3ConnectionDefinition::ENTITY_NAME,
            SshConnectionDefinition::ENTITY_NAME,
        ] as $tableName) {
            $connection->executeStatement('DROP TABLE IF EXISTS `'.$tableName.'`');
        }
    }

    public function activate(ActivateContext $activateContext): void
    {
        // Activate entities, such as a new payment method
        // Or create new entities here, because now your plugin is installed and active for sure
    }

    public function deactivate(DeactivateContext $deactivateContext): void
    {
        // Deactivate entities, such as a new payment method
        // Or remove previously created entities
    }

    public function update(UpdateContext $updateContext): void
    {
        // Update your plugin
    }

    public function postInstall(InstallContext $installContext): void
    {
        //postInstall
    }

    public function postUpdate(UpdateContext $updateContext): void
    {
        //postUpdate
    }
}