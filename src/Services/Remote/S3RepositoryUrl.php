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
namespace MuckiFacilityPlugin\Services\Remote;

use MuckiFacilityPlugin\Core\Content\S3Connection\S3ConnectionEntity;
use MuckiFacilityPlugin\Core\S3Providers;
use MuckiFacilityPlugin\Exception\RemoteLocationException;

/**
 * restic address of an S3 repository: `s3:https://s3.<region>.amazonaws.com/<bucket>[/<prefix>]` for AWS,
 * `s3:<endpoint>/<bucket>[/<prefix>]` for every other provider.
 */
class S3RepositoryUrl
{
    /**
     * @throws RemoteLocationException
     */
    public static function build(S3ConnectionEntity $connection, string $bucket, string $prefix): string
    {
        $bucket = trim($bucket);
        if ($bucket === '') {
            throw new RemoteLocationException('S3 bucket must not be empty');
        }

        $url = 's3:' . self::baseUrl($connection) . '/' . $bucket;
        $prefix = self::normalizePrefix($prefix);

        return $prefix === '' ? $url : $url . '/' . $prefix;
    }

    /**
     * The one normalized form of an S3 prefix, shared by the repository URL and the overlap checks: no leading or
     * trailing slash, repeated slashes collapsed; '' is the bucket root.
     */
    public static function normalizePrefix(string $prefix): string
    {
        $segments = array_filter(explode('/', trim($prefix)), static fn (string $segment): bool => $segment !== '');

        return implode('/', $segments);
    }

    /**
     * @throws RemoteLocationException
     */
    protected static function baseUrl(S3ConnectionEntity $connection): string
    {
        $provider = S3Providers::tryFrom($connection->getProvider()) ?? S3Providers::OTHER;
        if ($provider === S3Providers::AWS) {
            $region = trim((string) $connection->getRegion());
            if ($region === '') {
                throw new RemoteLocationException('S3 region must not be empty for AWS');
            }

            return 'https://s3.' . $region . '.amazonaws.com';
        }

        $endpoint = rtrim(trim((string) $connection->getEndpoint()), '/');
        if ($endpoint === '') {
            throw new RemoteLocationException('S3 endpoint must not be empty for this provider');
        }

        return $endpoint;
    }
}
