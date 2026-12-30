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

use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Symfony\Component\HttpKernel\KernelInterface;

use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Exception\UnresolvableSshKeyException;
use MuckiFacilityPlugin\Services\Crypto\SecretCipher;

/**
 * Resolves the stored private key of an SSH connection to its plain text (OpenSSH/PEM format).
 *
 * | Source      | Content of the column                                   |
 * |-------------|---------------------------------------------------------|
 * | `plain`     | not supported                                           |
 * | `encrypted` | cipher text with prefix `v1:`                           |
 * | `env`       | name of an environment variable, must start `MUWA_SSH_` |
 * | `file`      | path of a file inside `<project dir>/var/secrets`       |
 *
 * Keys with a passphrase are rejected: the key is used non-interactively. The returned key always uses
 * "\n" line breaks and ends with a trailing line break (OpenSSH rejects keys without it).
 */
class SshKeyResolver
{
    public const ENV_PREFIX = 'MUWA_SSH_';
    public const SECRETS_DIRECTORY = '/var/secrets';
    public const MAX_KEY_LENGTH = 16384;

    protected const OPENSSH_MAGIC = "openssh-key-v1\0";

    public function __construct(
        protected SecretCipher $secretCipher,
        protected KernelInterface $kernel
    )
    {}

    /**
     * @throws UnresolvableSshKeyException
     */
    public function resolve(string $storedValue, PasswordSource $source): string
    {
        $key = match ($source) {
            PasswordSource::PLAIN => throw new UnresolvableSshKeyException(
                'Key source "plain" is not supported for SSH connections'
            ),
            PasswordSource::ENCRYPTED => $this->decrypt($storedValue),
            PasswordSource::ENV => $this->readFromEnvironment($storedValue),
            PasswordSource::FILE => $this->readFromFile($storedValue),
        };

        return $this->normalizeAndValidate($key);
    }

    /**
     * Brings an input into the form that is stored for the source. For `env` and `file` the input is the
     * reference; it is only validated (the referenced key must be resolvable and valid).
     *
     * @throws UnresolvableSshKeyException
     */
    public function prepareForStorage(string $input, PasswordSource $source): string
    {
        if ($source === PasswordSource::PLAIN) {
            throw new UnresolvableSshKeyException('Key source "plain" is not supported for SSH connections');
        }
        if (trim($input) === '') {
            throw new UnresolvableSshKeyException('SSH private key must not be empty');
        }

        if ($source === PasswordSource::ENCRYPTED) {
            $key = $this->normalizeAndValidate($input);
            try {
                return $this->secretCipher->encrypt($key);
            } catch (\Exception $e) {
                throw new UnresolvableSshKeyException('SSH private key could not be encrypted', 0, $e);
            }
        }

        $this->resolve($input, $source);

        return $input;
    }

    /**
     * @throws UnresolvableSshKeyException
     */
    public function normalizeAndValidate(string $key): string
    {
        if (strlen($key) > self::MAX_KEY_LENGTH || str_contains($key, "\0")) {
            throw new UnresolvableSshKeyException('SSH private key is invalid');
        }

        $key = trim(str_replace(["\r\n", "\r"], "\n", $key));
        if (!str_starts_with($key, '-----BEGIN') || !str_ends_with($key, 'PRIVATE KEY-----')) {
            throw new UnresolvableSshKeyException(
                'SSH private key must start with "-----BEGIN" and end with "PRIVATE KEY-----"'
            );
        }

        if ($this->isEncrypted($key)) {
            throw new UnresolvableSshKeyException(
                'The SSH private key is protected by a passphrase. Use a key without passphrase'
            );
        }

        return $key . "\n";
    }

    protected function isEncrypted(string $key): bool
    {
        if (str_contains($key, 'Proc-Type: 4,ENCRYPTED') || str_contains($key, 'BEGIN ENCRYPTED PRIVATE KEY')) {
            return true;
        }
        if (!str_starts_with($key, '-----BEGIN OPENSSH PRIVATE KEY-----')) {
            return false;
        }

        $body = preg_replace('/-----(BEGIN|END) OPENSSH PRIVATE KEY-----|\s+/', '', $key);
        $blob = base64_decode((string) $body, true);
        if ($blob === false || !str_starts_with($blob, self::OPENSSH_MAGIC)) {
            // cannot be proven unencrypted: do not accept it
            return true;
        }

        $offset = strlen(self::OPENSSH_MAGIC);
        if (strlen($blob) < $offset + 4) {
            return true;
        }
        /** @var array{1: int} $length */
        $length = unpack('N', substr($blob, $offset, 4));
        $cipherName = substr($blob, $offset + 4, $length[1]);

        return strlen($cipherName) !== $length[1] || $cipherName !== 'none';
    }

    /**
     * @throws UnresolvableSshKeyException
     */
    protected function decrypt(string $storedValue): string
    {
        try {
            return $this->secretCipher->decrypt($storedValue);
        } catch (\Exception $e) {
            throw new UnresolvableSshKeyException('SSH private key could not be decrypted', 0, $e);
        }
    }

    /**
     * @throws UnresolvableSshKeyException
     */
    protected function readFromEnvironment(string $variableName): string
    {
        // D: "$" must not accept a trailing line break
        if (!preg_match('/^' . self::ENV_PREFIX . '[A-Z0-9_]+$/D', $variableName)) {
            throw new UnresolvableSshKeyException(
                'Environment variable for an SSH private key must match ' . self::ENV_PREFIX . '[A-Z0-9_]+'
            );
        }

        $value = (string) EnvironmentHelper::getVariable($variableName, getenv($variableName));
        if (trim($value) === '') {
            throw new UnresolvableSshKeyException('Environment variable ' . $variableName . ' is not set or empty');
        }

        return $value;
    }

    /**
     * @throws UnresolvableSshKeyException
     */
    protected function readFromFile(string $filePath): string
    {
        $projectDir = $this->kernel->getProjectDir();
        $secretsDirectory = realpath($projectDir . self::SECRETS_DIRECTORY);
        // realpath() throws a \ValueError on NUL bytes; treat them like any other invalid path.
        $realPath = $filePath === '' || str_contains($filePath, "\0")
            ? false
            : realpath(str_starts_with($filePath, '/') ? $filePath : $projectDir . '/' . $filePath);

        // One message for "missing" and "outside": no file-existence oracle for administration users.
        if (
            $secretsDirectory === false
            || $realPath === false
            || !is_file($realPath)
            || !str_starts_with($realPath, $secretsDirectory . '/')
        ) {
            throw new UnresolvableSshKeyException(
                'SSH private key file is missing or not inside ' . self::SECRETS_DIRECTORY
            );
        }

        $content = is_readable($realPath) ? file_get_contents($realPath) : false;
        if ($content === false) {
            throw new UnresolvableSshKeyException('SSH private key file could not be read');
        }

        return $content;
    }
}
