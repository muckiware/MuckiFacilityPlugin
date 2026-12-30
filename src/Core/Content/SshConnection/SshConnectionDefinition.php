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
namespace MuckiFacilityPlugin\Core\Content\SshConnection;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CustomFields;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RestrictDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\LongTextField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryDefinition;

class SshConnectionDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'muwa_ssh_connection';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return SshConnectionEntity::class;
    }

    public function getCollectionClass(): string
    {
        return SshConnectionCollection::class;
    }

    /**
     * Every field is WriteProtected (system scope): writes only run through a dedicated service
     * that validates the input. A generic DAL write could otherwise re-target a connection
     * (host, username, host key) and send the stored private key to another server.
     */
    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new Required(), new PrimaryKey()),
            (new StringField('name', 'name'))->addFlags(new Required(), new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('host', 'host'))->addFlags(new Required(), new WriteProtected(Context::SYSTEM_SCOPE)),
            (new IntField('port', 'port', 1, 65535))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('username', 'username', 64))->addFlags(new Required(), new WriteProtected(Context::SYSTEM_SCOPE)),
            (new LongTextField('private_key', 'privateKey'))
                ->removeFlag(ApiAware::class)
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('private_key_source', 'privateKeySource', 16))
                ->addFlags(new Required(), new WriteProtected(Context::SYSTEM_SCOPE)),
            (new LongTextField('host_key', 'hostKey'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('host_key_fingerprint', 'hostKeyFingerprint'))
                ->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new CustomFields())->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),

            (new OneToManyAssociationField(
                'backupRepositories',
                BackupRepositoryDefinition::class,
                'ssh_connection_id'
            ))->addFlags(new RestrictDelete()),

            new CreatedAtField(),
            new UpdatedAtField()
        ]);
    }
}
