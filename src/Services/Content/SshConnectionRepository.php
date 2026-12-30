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
namespace MuckiFacilityPlugin\Services\Content;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;

use MuckiRestic\Library\Configuration;
use MuckiRestic\Service\SshProbe;

use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionEntity;
use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Exception\InvalidSshConnectionException;
use MuckiFacilityPlugin\Exception\UnresolvableSshKeyException;

/**
 * Validates and writes SSH connections.
 *
 * All connection fields are WriteProtected (system scope), so every write runs scoped and this
 * class is the only write path.
 */
class SshConnectionRepository
{
    public const DEFAULT_PORT = 22;

    protected const ALLOWED_SOURCES = [PasswordSource::ENCRYPTED, PasswordSource::ENV, PasswordSource::FILE];

    protected const MAX_FINGERPRINT_LENGTH = 255;

    protected const MAX_HOST_KEY_LINES = 20;

    /**
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionCollection> $sshConnectionRepository
     */
    public function __construct(
        protected EntityRepository $sshConnectionRepository,
        protected SshKeyResolver $keyResolver,
        protected SshProbe $sshProbe
    )
    {}

    public function getById(string $id): ?SshConnectionEntity
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $connection = Context::createDefaultContext()->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $systemContext) => $this->sshConnectionRepository
                ->search(new Criteria([$id]), $systemContext)
                ->get($id)
        );

        return $connection instanceof SshConnectionEntity ? $connection : null;
    }

    /**
     * Creates or updates a connection. An empty key keeps the stored one. A changed host, port or user
     * requires a re-entered key and a re-confirmed host key: the host key is cleared unless sent again.
     *
     * @param array<string, mixed> $input
     * @return string id of the connection
     *
     * @throws InvalidSshConnectionException
     */
    public function save(array $input, Context $context): string
    {
        $id = $this->extractId($input);
        $stored = $this->getById($id);

        $payload = $this->validateFields($input);
        $payload['id'] = $id;

        $key = self::inputString($input, 'privateKey');
        $source = $this->extractSource($input);
        $targetChanged = $stored !== null && $this->targetChanged($payload, $stored);

        if ($key === '' && $stored !== null) {
            if ($stored->getPrivateKeySource() !== $source->value) {
                throw new InvalidSshConnectionException('Enter the private key when the key source is changed');
            }
            if ($targetChanged) {
                throw new InvalidSshConnectionException(
                    'Enter the private key when host, port or user are changed'
                );
            }
        } else {
            $payload['privateKey'] = $this->prepareStoredKey($key, $source);
            $payload['privateKeySource'] = $source->value;
        }

        $hostKey = $this->extractHostKey($input);
        if ($hostKey !== null) {
            $payload['hostKey'] = $hostKey['lines'];
            $payload['hostKeyFingerprint'] = $hostKey['fingerprint'];
        } elseif ($targetChanged) {
            $payload['hostKey'] = null;
            $payload['hostKeyFingerprint'] = null;
        }

        $context->scope(
            Context::SYSTEM_SCOPE,
            function (Context $systemScopedContext) use ($stored, $payload): void {
                if ($stored === null) {
                    $this->sshConnectionRepository->create([$payload], $systemScopedContext);
                    return;
                }
                $this->sshConnectionRepository->update([$payload], $systemScopedContext);
            }
        );

        return $id;
    }

    /**
     * Builds an unsaved entity from form values (connection test). Fields missing in the input fall back
     * to the stored connection; the stored key and host key are only used while the target is unchanged.
     *
     * @param array<string, mixed> $input
     *
     * @throws InvalidSshConnectionException
     * @throws UnresolvableSshKeyException
     */
    public function buildTransient(array $input, ?SshConnectionEntity $stored): SshConnectionEntity
    {
        if ($stored !== null) {
            $input += [
                'name' => $stored->getName(),
                'host' => $stored->getHost(),
                'port' => $stored->getPort(),
                'username' => $stored->getUsername(),
                'privateKeySource' => $stored->getPrivateKeySource(),
            ];
        }

        $fields = $this->validateFields($input);
        $source = $this->extractSource($input);
        $key = self::inputString($input, 'privateKey');
        $targetChanged = $stored !== null && $this->targetChanged($fields, $stored);

        if ($key === '' && $stored !== null && $stored->getPrivateKeySource() === $source->value) {
            if ($targetChanged) {
                throw new UnresolvableSshKeyException('Enter the private key when host, port or user are changed');
            }
            $storedKey = (string) $stored->getPrivateKey();
        } elseif ($key === '') {
            throw new UnresolvableSshKeyException('SSH private key must not be empty');
        } else {
            $storedKey = $this->keyResolver->prepareForStorage($key, $source);
        }

        $hostKey = $this->extractHostKey($input);
        if ($hostKey === null && $stored !== null && !$targetChanged && $stored->getHostKey() !== null) {
            $hostKey = ['lines' => $stored->getHostKey(), 'fingerprint' => $stored->getHostKeyFingerprint() ?? ''];
        }

        $entity = new SshConnectionEntity();
        $entity->setId($stored?->getId() ?? Uuid::randomHex());
        $entity->setName($fields['name']);
        $entity->setHost($fields['host']);
        $entity->setPort($fields['port']);
        $entity->setUsername($fields['username']);
        $entity->setPrivateKey($storedKey);
        $entity->setPrivateKeySource($source->value);
        $entity->setHostKey($hostKey['lines'] ?? null);
        $entity->setHostKeyFingerprint($hostKey['fingerprint'] ?? null);

        return $entity;
    }

    /**
     * Resolves the (stored or transient) key of a connection to its plain text.
     *
     * @throws UnresolvableSshKeyException
     */
    public function resolvePrivateKey(SshConnectionEntity $connection): string
    {
        $source = PasswordSource::tryFrom($connection->getPrivateKeySource());
        if ($source === null) {
            throw new UnresolvableSshKeyException('Unknown SSH key source');
        }

        return $this->keyResolver->resolve((string) $connection->getPrivateKey(), $source);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws InvalidSshConnectionException
     */
    public function extractId(array $input): string
    {
        $id = trim(self::inputString($input, 'id'));
        if ($id === '') {
            return Uuid::randomHex();
        }
        if (!Uuid::isValid($id)) {
            throw new InvalidSshConnectionException('Invalid SSH connection id');
        }

        return $id;
    }

    /**
     * Reads a request body value as string. Arrays/objects are rejected (400) instead of being cast.
     *
     * @param array<string, mixed> $input
     *
     * @throws InvalidSshConnectionException
     */
    public static function inputString(array $input, string $key): string
    {
        $value = $input[$key] ?? '';
        if (!is_scalar($value)) {
            throw new InvalidSshConnectionException(sprintf('Field "%s" must be a string', $key));
        }

        return (string) $value;
    }

    /**
     * Validates host and port the same way for save, scan and test.
     *
     * @param array<string, mixed> $input
     * @return array{host: string, port: int}
     *
     * @throws InvalidSshConnectionException
     */
    public function validateEndpoint(array $input): array
    {
        $rawHost = self::inputString($input, 'host');
        $host = trim($rawHost);
        if (DatabaseConnectionRepository::containsForbiddenCharacter($rawHost)) {
            throw new InvalidSshConnectionException('Field "host" must not contain line breaks or NUL bytes');
        }
        if ($host === '') {
            throw new InvalidSshConnectionException('Field "host" must not be empty');
        }
        if (strlen($host) > 255 || preg_match(Configuration::SFTP_HOST_PATTERN, $host) !== 1) {
            throw new InvalidSshConnectionException('Field "host" is not a valid host name or address');
        }

        $rawPort = $input['port'] ?? null;
        if ($rawPort === null || $rawPort === '') {
            $port = self::DEFAULT_PORT;
        } elseif (
            (!is_int($rawPort) && !(is_string($rawPort) && preg_match('/^[0-9]{1,5}$/D', trim($rawPort)) === 1))
            || (int) $rawPort < 1
            || (int) $rawPort > 65535
        ) {
            throw new InvalidSshConnectionException('Field "port" must be a number between 1 and 65535');
        } else {
            $port = (int) $rawPort;
        }

        return ['host' => $host, 'port' => $port];
    }

    /**
     * @param array{host: string, port: int, username: string} $fields
     */
    protected function targetChanged(array $fields, SshConnectionEntity $stored): bool
    {
        return $fields['host'] !== $stored->getHost()
            || $fields['port'] !== $stored->getPort()
            || $fields['username'] !== $stored->getUsername();
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, host: string, port: int, username: string}
     *
     * @throws InvalidSshConnectionException
     */
    protected function validateFields(array $input): array
    {
        $rawName = self::inputString($input, 'name');
        $rawUsername = self::inputString($input, 'username');
        foreach (['name' => $rawName, 'username' => $rawUsername] as $field => $raw) {
            // Check the raw value: trim() would strip a trailing NUL byte or line break.
            if (DatabaseConnectionRepository::containsForbiddenCharacter($raw)) {
                throw new InvalidSshConnectionException(
                    sprintf('Field "%s" must not contain line breaks or NUL bytes', $field)
                );
            }
        }
        $name = trim($rawName);
        $username = trim($rawUsername);
        if ($name === '') {
            throw new InvalidSshConnectionException('Field "name" must not be empty');
        }
        if ($username === '') {
            throw new InvalidSshConnectionException('Field "username" must not be empty');
        }
        if (strlen($username) > 128 || preg_match(Configuration::SFTP_USERNAME_PATTERN, $username) !== 1) {
            throw new InvalidSshConnectionException('Field "username" contains invalid characters');
        }

        return ['name' => $name, ...$this->validateEndpoint($input), 'username' => $username];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws InvalidSshConnectionException
     */
    protected function extractSource(array $input): PasswordSource
    {
        $source = PasswordSource::tryFrom(self::inputString($input, 'privateKeySource'));
        if ($source === null || !in_array($source, self::ALLOWED_SOURCES, true)) {
            throw new InvalidSshConnectionException('Key source must be one of: encrypted, env, file');
        }

        return $source;
    }

    /**
     * Confirmed host key lines sent by the administration (one known_hosts line per line).
     *
     * @param array<string, mixed> $input
     * @return array{lines: string, fingerprint: string}|null null when none were sent
     *
     * @throws InvalidSshConnectionException
     */
    protected function extractHostKey(array $input): ?array
    {
        $raw = self::inputString($input, 'hostKey');
        if (trim($raw) === '') {
            return null;
        }
        if (str_contains($raw, "\0") || strlen($raw) > 65536) {
            throw new InvalidSshConnectionException('Host key is invalid');
        }

        $lines = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        if (count($lines) > self::MAX_HOST_KEY_LINES) {
            throw new InvalidSshConnectionException('Too many host key lines');
        }

        $fingerprints = [];
        foreach ($lines as $line) {
            try {
                $fingerprints[] = $this->sshProbe->fingerprint($line);
            } catch (\Throwable) {
                throw new InvalidSshConnectionException('Host key is not a valid known_hosts line');
            }
        }

        $fingerprint = '';
        foreach ($fingerprints as $candidate) {
            $next = $fingerprint === '' ? $candidate : $fingerprint . ', ' . $candidate;
            if (strlen($next) > self::MAX_FINGERPRINT_LENGTH) {
                break;
            }
            $fingerprint = $next;
        }

        return ['lines' => implode("\n", $lines), 'fingerprint' => $fingerprint];
    }

    /**
     * @throws InvalidSshConnectionException
     */
    protected function prepareStoredKey(string $key, PasswordSource $source): string
    {
        if ($key === '') {
            throw new InvalidSshConnectionException('SSH private key must not be empty');
        }

        try {
            return $this->keyResolver->prepareForStorage($key, $source);
        } catch (UnresolvableSshKeyException $e) {
            throw new InvalidSshConnectionException($e->getMessage(), 0, $e);
        }
    }
}
