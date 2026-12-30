<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Core;

use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiRestic\Core\RepositoryLocationTypes;
use PHPUnit\Framework\TestCase;

class RepositoryLocationTest extends TestCase
{
    public function testValues(): void
    {
        self::assertSame('local', RepositoryLocation::LOCAL->value);
        self::assertSame('sftp', RepositoryLocation::SFTP->value);
        self::assertSame('s3', RepositoryLocation::S3->value);
    }

    public function testLibraryTypeMapping(): void
    {
        self::assertSame(RepositoryLocationTypes::LOCAL, RepositoryLocation::LOCAL->toLibraryType());
        self::assertSame(RepositoryLocationTypes::SFTP, RepositoryLocation::SFTP->toLibraryType());
        self::assertSame(RepositoryLocationTypes::AWSS3, RepositoryLocation::S3->toLibraryType());
    }

    public function testIsRemote(): void
    {
        self::assertFalse(RepositoryLocation::LOCAL->isRemote());
        self::assertTrue(RepositoryLocation::SFTP->isRemote());
        self::assertTrue(RepositoryLocation::S3->isRemote());
    }

    public function testSettingsDefaultsAndSetters(): void
    {
        $settings = new \MuckiFacilityPlugin\Entity\BackupRepositorySettings();
        self::assertSame(RepositoryLocation::LOCAL, $settings->getLocation());
        self::assertNull($settings->getSshConnectionId());
        self::assertNull($settings->getS3ConnectionId());
        self::assertNull($settings->getS3Bucket());

        $settings->setLocation(RepositoryLocation::S3);
        $settings->setSshConnectionId('a');
        $settings->setS3ConnectionId('b');
        $settings->setS3Bucket('bucket');
        self::assertSame(RepositoryLocation::S3, $settings->getLocation());
        self::assertSame('a', $settings->getSshConnectionId());
        self::assertSame('b', $settings->getS3ConnectionId());
        self::assertSame('bucket', $settings->getS3Bucket());
    }
}
