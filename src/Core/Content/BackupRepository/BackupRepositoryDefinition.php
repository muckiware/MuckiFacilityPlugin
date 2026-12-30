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
namespace MuckiFacilityPlugin\Core\Content\BackupRepository;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\AllowEmptyString;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

use MuckiFacilityPlugin\Core\Content\BackupRepository\Checks\BackupRepositoryChecksDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Snapshots\BackupRepositorySnapshotsDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Stats\BackupRepositoryStatsDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Runs\BackupRunDefinition;
use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionDefinition;
use MuckiFacilityPlugin\Core\Content\BackupRepository\Uploads\BackupRepositoryUploadsDefinition;
use MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleDefinition;
use MuckiFacilityPlugin\Core\Content\DatabaseConnection\DatabaseConnectionDefinition;
use MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionDefinition;

class BackupRepositoryDefinition extends EntityDefinition
{
    const ENTITY_NAME = 'muwa_backup_repository';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return BackupRepositoryEntity::class;
    }

    public function getCollectionClass(): string
    {
        return BackupRepositoryCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new idField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
            (new BoolField('active', 'active'))->addFlags(new Inherited()),
            (new StringField('name', 'name'))->addFlags(new Required()),
            (new StringField('type', 'type')),
            (new StringField('hostname', 'hostname'))->addFlags(new ApiAware())->addFlags(new ApiAware()),
            (new StringField('repository_path', 'repositoryPath'))->addFlags(new Required()),
            (new StringField('repository_password', 'repositoryPassword', 512))->removeFlag(ApiAware::class)->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('password_source', 'passwordSource', 16))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('restore_path', 'restorePath')),
            (new StringField('db_dump_path', 'dbDumpPath')),
            // Pre-/post-backup commands run shell code on the worker. Their fields are
            // only writable through BackupRepositoryHooksController (system scope,
            // privilege muwa_backup_repository:execute_commands) — security finding S-02.
            (new StringField('pre_backup_command_type', 'preBackupCommandType'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('pre_backup_command', 'preBackupCommand', 4096))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new LongTextField('pre_backup_command_arguments', 'preBackupCommandArguments'))->addFlags(new AllowEmptyString(), new WriteProtected(Context::SYSTEM_SCOPE)),
            (new BoolField('pre_backup_fail_on_error', 'preBackupFailOnError'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('post_backup_command_type', 'postBackupCommandType'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('post_backup_command', 'postBackupCommand', 4096))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new LongTextField('post_backup_command_arguments', 'postBackupCommandArguments'))->addFlags(new AllowEmptyString(), new WriteProtected(Context::SYSTEM_SCOPE)),
            (new BoolField('post_backup_fail_on_error', 'postBackupFailOnError'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new JsonField('backup_paths', 'backupPaths', [], [])),
            (new JsonField('dismissed_path_suggestions', 'dismissedPathSuggestions', [], [])),
            (new JsonField('exclude_patterns', 'excludePatterns', [], [])),
            (new IntField('forget_daily', 'forgetDaily')),
            (new IntField('forget_weekly', 'forgetWeekly')),
            (new IntField('forget_monthly', 'forgetMonthly')),
            (new IntField('forget_yearly', 'forgetYearly')),
            // percent, null = global setting
            (new IntField('runtime_discrepancy_threshold', 'runtimeDiscrepancyThreshold', 0)),
            (new IntField('storage_discrepancy_threshold', 'storageDiscrepancyThreshold', 0)),
            (new FkField('database_connection_id', 'databaseConnectionId', DatabaseConnectionDefinition::class)),

            (new ManyToOneAssociationField(
                'databaseConnection',
                'database_connection_id',
                DatabaseConnectionDefinition::class,
                'id',
                false
            )),

            // S3 mirror target. Only writable through the dedicated mirror route (system scope):
            // the mirror deletes remotely, so a freely writable bucket/prefix would let anyone with
            // update rights point the stored credentials at a foreign bucket.
            (new FkField('mirror_s3_connection_id', 'mirrorS3ConnectionId', S3ConnectionDefinition::class))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('mirror_s3_bucket', 'mirrorS3Bucket'))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('mirror_s3_prefix', 'mirrorS3Prefix', 1024))
                ->addFlags(new AllowEmptyString(), new WriteProtected(Context::SYSTEM_SCOPE)),

            (new ManyToOneAssociationField(
                'mirrorS3Connection',
                'mirror_s3_connection_id',
                S3ConnectionDefinition::class,
                'id',
                false
            )),

            // Location of the repository itself (local, SSH/SFTP, S3). Written only through the
            // dedicated services (system scope): the connection decides where credentials are sent.
            (new StringField('location_type', 'locationType', 16))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new FkField('ssh_connection_id', 'sshConnectionId', SshConnectionDefinition::class))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new FkField('s3_connection_id', 's3ConnectionId', S3ConnectionDefinition::class))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('s3_bucket', 's3Bucket'))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),

            (new ManyToOneAssociationField(
                'sshConnection',
                'ssh_connection_id',
                SshConnectionDefinition::class,
                'id',
                false
            )),
            (new ManyToOneAssociationField(
                's3Connection',
                's3_connection_id',
                S3ConnectionDefinition::class,
                'id',
                false
            )),

            (new OneToManyAssociationField(
                'uploads',
                BackupRepositoryUploadsDefinition::class,
                'backup_repository_id'
            ))->addFlags(new CascadeDelete()),

            (new OneToManyAssociationField(
                'backupRuns',
                BackupRunDefinition::class,
                'backup_repository_id'
            ))->addFlags(new CascadeDelete()),

            (new OneToManyAssociationField(
                'backupRepositoryChecks',
                BackupRepositoryChecksDefinition::class,
                'backup_repository_id'
            ))->addFlags(new CascadeDelete()),
            (new OneToManyAssociationField(
                'backupRepositorySnapshots',
                BackupRepositorySnapshotsDefinition::class,
                'backup_repository_id'
            ))->addFlags(new CascadeDelete()),
            (new OneToManyAssociationField(
                'backupRepositoryStats',
                BackupRepositoryStatsDefinition::class,
                'backup_repository_id'
            ))->addFlags(new CascadeDelete()),

            new OneToOneAssociationField(
                'schedule', 'id', 'backup_repository_id', BackupScheduleDefinition::class, false
            ),

            new CreatedAtField(),
            new UpdatedAtField()
        ]);
    }
}
