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
namespace MuckiFacilityPlugin\tests\Services\Remote;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionEntity;
use MuckiFacilityPlugin\Exception\RemoteLocationException;
use MuckiFacilityPlugin\Services\Remote\S3RepositoryUrl;

class S3RepositoryUrlTest extends TestCase
{
    private static function connection(string $provider, ?string $endpoint, ?string $region): S3ConnectionEntity
    {
        $connection = new S3ConnectionEntity();
        $connection->setProvider($provider);
        $connection->setEndpoint($endpoint);
        $connection->setRegion($region);

        return $connection;
    }

    /**
     * @return array<string, array{string, ?string, ?string, string, string}>
     */
    public static function urlProvider(): array
    {
        $aws = 's3:https://s3.eu-central-1.amazonaws.com/muwa-bucket';
        $minio = 's3:http://minio:9000/muwa-bucket';

        return [
            'aws empty prefix' => ['aws', null, 'eu-central-1', '', $aws],
            'aws slash prefix' => ['aws', null, 'eu-central-1', '/', $aws],
            'aws slashed prefix' => ['aws', null, 'eu-central-1', '/shop/', $aws . '/shop'],
            'aws nested prefix' => ['aws', null, 'eu-central-1', 'a/b', $aws . '/a/b'],
            'minio empty prefix' => ['minio', 'http://minio:9000/', null, '', $minio],
            'minio slash prefix' => ['minio', 'http://minio:9000/', null, '/', $minio],
            'minio slashed prefix' => ['minio', 'http://minio:9000', null, '/shop/', $minio . '/shop'],
            'minio nested prefix' => ['minio', 'http://minio:9000', null, 'a/b', $minio . '/a/b'],
            'collapsed inner slashes' => ['minio', 'http://minio:9000', null, '//a///b//', $minio . '/a/b'],
            'ceph with region' => ['ceph', 'https://ceph.example.org', 'default', ' shop ', 's3:https://ceph.example.org/muwa-bucket/shop'],
        ];
    }

    #[DataProvider('urlProvider')]
    public function testBuild(string $provider, ?string $endpoint, ?string $region, string $prefix, string $expected): void
    {
        self::assertSame(
            $expected,
            S3RepositoryUrl::build(self::connection($provider, $endpoint, $region), 'muwa-bucket', $prefix)
        );
    }

    public function testAwsIgnoresAStoredEndpoint(): void
    {
        self::assertSame(
            's3:https://s3.us-west-2.amazonaws.com/muwa-bucket',
            S3RepositoryUrl::build(self::connection('aws', 'https://other.example', 'us-west-2'), 'muwa-bucket', '')
        );
    }

    public function testEmptyBucketIsRejected(): void
    {
        $this->expectException(RemoteLocationException::class);
        S3RepositoryUrl::build(self::connection('aws', null, 'eu-central-1'), ' ', '');
    }

    public function testAwsWithoutRegionIsRejected(): void
    {
        $this->expectException(RemoteLocationException::class);
        S3RepositoryUrl::build(self::connection('aws', null, ''), 'muwa-bucket', '');
    }

    public function testOtherProviderWithoutEndpointIsRejected(): void
    {
        $this->expectException(RemoteLocationException::class);
        S3RepositoryUrl::build(self::connection('minio', '  ', null), 'muwa-bucket', '');
    }
}
