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
namespace MuckiFacilityPlugin\tests\Services\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\Content\RepositoryPasswordResolver;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationConfigurator;
use MuckiFacilityPlugin\Services\SettingsInterface;

class BackupRepositoryFindByLocationTest extends TestCase
{
    /**
     * @return array<string, array{RepositoryLocation, string, string, bool}>
     */
    public static function pathProvider(): array
    {
        return [
            'sftp trailing slash' => [RepositoryLocation::SFTP, '/srv/shop/', '/srv/shop', true],
            'sftp other folder' => [RepositoryLocation::SFTP, '/srv/shop2', '/srv/shop', false],
            'sftp root' => [RepositoryLocation::SFTP, '/', '/', true],
            's3 slashes' => [RepositoryLocation::S3, '//team//shop/', '/team/shop', true],
            's3 bucket root' => [RepositoryLocation::S3, '/', '', true],
            's3 other prefix' => [RepositoryLocation::S3, '/team/shop-b', '/team/shop', false],
        ];
    }

    #[DataProvider('pathProvider')]
    public function testComparesNormalizedPath(RepositoryLocation $location, string $stored, string $entered, bool $expected): void
    {
        $entity = new BackupRepositoryEntity();
        $entity->setUniqueIdentifier('r1');
        $entity->setId('r1');
        $entity->setRepositoryPath($stored);
        $criteria = null;
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $c) use (&$criteria, $entity): EntitySearchResult {
                $criteria = $c;

                return new EntitySearchResult(
                    $entity->getApiAlias(),
                    1,
                    new BackupRepositoryCollection([$entity]),
                    null,
                    $c,
                    Context::createDefaultContext()
                );
            }
        );
        $service = new BackupRepository(
            $this->createMock(LoggerInterface::class),
            $this->createMock(SettingsInterface::class),
            $repository,
            $this->createMock(RepositoryPasswordResolver::class),
            $this->createMock(RepositoryLocationConfigurator::class)
        );

        $found = $service->findByLocation($location, 'ssh', 's3', 'bucket', $entered);

        static::assertSame($expected, $found !== null);
        static::assertInstanceOf(Criteria::class, $criteria);
        $fields = array_map(static fn ($f): string => $f->getField(), $criteria->getFilters());
        static::assertContains('locationType', $fields);
        static::assertSame($location === RepositoryLocation::S3, in_array('s3Bucket', $fields, true));
        static::assertSame($location === RepositoryLocation::SFTP, in_array('sshConnectionId', $fields, true));
    }

    public function testCreatePersistsLocationFieldsInSystemScope(): void
    {
        $captured = [];
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('create')->willReturnCallback(
            static function (array $data, Context $context) use (&$captured): \Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent {
                $captured = ['data' => $data, 'scope' => $context->getScope()];

                return (new \ReflectionClass(\Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent::class))->newInstanceWithoutConstructor();
            }
        );
        $service = new BackupRepository(
            $this->createMock(LoggerInterface::class),
            $this->createMock(SettingsInterface::class),
            $repository,
            $this->createMock(RepositoryPasswordResolver::class),
            $this->createMock(RepositoryLocationConfigurator::class)
        );
        $settings = new \MuckiFacilityPlugin\Entity\BackupRepositorySettings();
        $settings->setBackupRepositoryId('0190a1b2c3d4e5f60718293a4b5c6d7e');
        $settings->setActive(false);
        $settings->setName('shop');
        $settings->setBackupType('noneDatabase');
        $settings->setRepositoryPath('/team/shop');
        $settings->setRepositoryPassword('pw');
        $settings->setRestorePath('/r');
        $settings->setForgetDaily(0);
        $settings->setForgetWeekly(0);
        $settings->setForgetMonthly(0);
        $settings->setForgetYearly(0);
        $settings->setPreBackupCommandType('none');
        $settings->setPreBackupCommand('');
        $settings->setPreBackupCommandArguments('');
        $settings->setPreBackupFailOnError(true);
        $settings->setPostBackupCommandType('none');
        $settings->setPostBackupCommand('');
        $settings->setPostBackupCommandArguments('');
        $settings->setPostBackupFailOnError(true);
        $settings->setBackupPaths([]);
        $settings->setLocation(RepositoryLocation::S3);
        $settings->setS3ConnectionId('0190a1b2c3d4e5f60718293a4b5c6d7f');
        $settings->setS3Bucket('bucket-b');

        $service->createBackupRepository($settings, 'stored', \MuckiFacilityPlugin\Core\PasswordSource::ENCRYPTED);

        static::assertSame(Context::SYSTEM_SCOPE, $captured['scope']);
        static::assertSame('s3', $captured['data'][0]['locationType']);
        static::assertSame('0190a1b2c3d4e5f60718293a4b5c6d7f', $captured['data'][0]['s3ConnectionId']);
        static::assertSame('bucket-b', $captured['data'][0]['s3Bucket']);
        static::assertNull($captured['data'][0]['sshConnectionId']);
    }
}
