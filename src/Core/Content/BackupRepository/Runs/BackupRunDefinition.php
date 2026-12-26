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
namespace MuckiFacilityPlugin\Core\Content\BackupRepository\Runs;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryDefinition;

/**
 * Persistent status of one backup run. Read-only for the generic API: rows are written by the
 * BackupRunTracker via DBAL only.
 */
class BackupRunDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'muwa_backup_run';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return BackupRunEntity::class;
    }

    public function getCollectionClass(): string
    {
        return BackupRunCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        $ro = static fn () => new WriteProtected(Context::SYSTEM_SCOPE);

        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
            (new FkField('backup_repository_id', 'backupRepositoryId', BackupRepositoryDefinition::class))
                ->addFlags(new Required(), new ApiAware(), $ro()),
            (new StringField('status', 'status', 16))->addFlags(new Required(), new ApiAware(), $ro()),
            (new StringField('step', 'step', 32))->addFlags(new ApiAware(), $ro()),
            (new IntField('step_current', 'stepCurrent'))->addFlags(new ApiAware(), $ro()),
            (new IntField('step_total', 'stepTotal'))->addFlags(new ApiAware(), $ro()),
            (new StringField('source', 'source', 16))->addFlags(new Required(), new ApiAware(), $ro()),
            (new StringField('error', 'error', 1024))->addFlags(new ApiAware(), $ro()),
            (new JsonField('dump_report', 'dumpReport'))->addFlags(new ApiAware(), $ro()),
            (new IntField('snapshot_size', 'snapshotSize'))->addFlags(new ApiAware(), $ro()),
            (new DateTimeField('queued_at', 'queuedAt'))->addFlags(new ApiAware(), $ro()),
            (new DateTimeField('started_at', 'startedAt'))->addFlags(new ApiAware(), $ro()),
            (new DateTimeField('finished_at', 'finishedAt'))->addFlags(new ApiAware(), $ro()),

            (new ManyToOneAssociationField(
                'backupRepository',
                'backup_repository_id',
                BackupRepositoryDefinition::class,
                'id',
                false
            )),

            new CreatedAtField(),
            new UpdatedAtField()
        ]);
    }
}
