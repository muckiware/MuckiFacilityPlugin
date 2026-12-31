<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Core\Content;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryDefinition;
use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionDefinition;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RestrictDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * Guards the protection flags of the SSH connection and the new repository location fields.
 */
class SshConnectionDefinitionTest extends TestCase
{
    public function testEntityName(): void
    {
        self::assertSame('muwa_ssh_connection', SshConnectionDefinition::ENTITY_NAME);
    }

    public function testAllConnectionFieldsAreWriteProtectedToSystemScope(): void
    {
        $fields = $this->fields(SshConnectionDefinition::class);
        foreach (['name', 'host', 'port', 'username', 'privateKey', 'privateKeySource', 'hostKey', 'hostKeyFingerprint', 'customFields'] as $property) {
            $this->assertSystemScopeOnly($this->field($fields, $property), $property);
        }
    }

    public function testPrivateKeyIsNotReadableThroughTheApi(): void
    {
        self::assertFalse($this->field($this->fields(SshConnectionDefinition::class), 'privateKey')->is(ApiAware::class));
    }

    public function testDeletingAUsedConnectionIsRestricted(): void
    {
        self::assertTrue($this->field($this->fields(SshConnectionDefinition::class), 'backupRepositories')->is(RestrictDelete::class));
    }

    public function testRepositoryLocationFieldsAreWriteProtected(): void
    {
        $fields = $this->fields(BackupRepositoryDefinition::class);
        foreach (['locationType', 'sshConnectionId', 's3ConnectionId', 's3Bucket'] as $property) {
            $this->assertSystemScopeOnly($this->field($fields, $property), $property);
        }
        $this->field($fields, 'sshConnection');
        $this->field($fields, 's3Connection');
    }

    public function testS3ConnectionHasRestrictedLocationAssociation(): void
    {
        $fields = $this->fields(\MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionDefinition::class);
        self::assertTrue($this->field($fields, 'locationBackupRepositories')->is(RestrictDelete::class));
    }

    private function assertSystemScopeOnly(Field $field, string $property): void
    {
        $flag = $field->getFlag(WriteProtected::class);
        self::assertInstanceOf(WriteProtected::class, $flag, $property);
        self::assertTrue($flag->isAllowed(Context::SYSTEM_SCOPE), $property);
        self::assertFalse($flag->isAllowed(Context::CRUD_API_SCOPE), $property);
    }

    private function fields(string $definition): FieldCollection
    {
        $method = new \ReflectionMethod($definition, 'defineFields');
        $method->setAccessible(true);

        return $method->invoke(new $definition());
    }

    private function field(FieldCollection $fields, string $propertyName): Field
    {
        /** @var Field $field */
        foreach ($fields as $field) {
            if ($field->getPropertyName() === $propertyName) {
                return $field;
            }
        }
        self::fail('Missing field: ' . $propertyName);
    }
}
