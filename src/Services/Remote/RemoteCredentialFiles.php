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

use MuckiFacilityPlugin\Services\SettingsInterface;

/**
 * Short-lived credential files (SSH private key, known_hosts) for remote repository access.
 *
 * Files live in `<project dir>/var/muwa-remote/` (mode 0700), have mode 0600 and random names. They are
 * only ever deleted by release() (files of this instance) and pruneStale() (old files inside the directory;
 * symlinks are never followed or removed).
 */
class RemoteCredentialFiles
{
    public const DIRECTORY = '/var/muwa-remote';
    public const FILE_PREFIX = 'key-';
    public const DEFAULT_MAX_AGE_SECONDS = 86400;
    public const TIMEOUT_GRACE_SECONDS = 3600;

    /**
     * @var list<string>
     */
    protected array $written = [];

    /**
     * Resolved secrets used together with the files of this instance (key, S3 secret), see getSecrets()
     *
     * @var list<string>
     */
    protected array $secrets = [];

    public function __construct(
        protected string $projectDir,
        protected SettingsInterface $settings
    )
    {}

    public function getDirectory(): string
    {
        return rtrim($this->projectDir, '/') . self::DIRECTORY;
    }

    /**
     * @return string path of the new file
     * @throws \RuntimeException
     */
    public function write(string $content): string
    {
        $this->pruneStale($this->getStaleAgeSeconds());
        $directory = $this->ensureDirectory();

        $path = $directory . '/' . self::FILE_PREFIX . bin2hex(random_bytes(16));
        // "x" never follows an existing file or link
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new \RuntimeException('Credential file could not be created');
        }
        $this->written[] = $path;

        try {
            if (!chmod($path, 0600) || fwrite($handle, $content) !== strlen($content)) {
                throw new \RuntimeException('Credential file could not be written');
            }
        } catch (\Throwable $e) {
            fclose($handle);
            $this->release();
            throw $e;
        }
        fclose($handle);

        return $path;
    }

    /**
     * Remembers a resolved secret, so that error messages of the run can be sanitized with getSecrets().
     */
    public function addSecret(#[\SensitiveParameter] string $secret): void
    {
        if ($secret !== '') {
            $this->secrets[] = $secret;
        }
    }

    /**
     * Values to mask in error messages (ErrorSanitizer): paths of the written files, the credential directory and
     * the remembered secrets. Longer values come first, so a path is masked before its directory.
     *
     * @return list<string>
     */
    public function getSecrets(): array
    {
        $values = array_values(array_unique([...$this->written, $this->getDirectory(), ...$this->secrets]));
        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $values;
    }

    /**
     * Deletes all files written by this instance.
     */
    public function release(): void
    {
        $directory = $this->getDirectory();
        foreach ($this->written as $path) {
            if (dirname($path) === $directory && (is_file($path) || is_link($path))) {
                unlink($path);
            }
        }
        $this->written = [];
    }

    /**
     * Deletes files older than $maxAgeSeconds (leftovers of killed runs).
     *
     * @return int number of deleted files
     */
    public function pruneStale(int $maxAgeSeconds): int
    {
        $directory = $this->getDirectory();
        if (is_link($directory) || !is_dir($directory)) {
            return 0;
        }

        $deleted = 0;
        $threshold = time() - $maxAgeSeconds;
        foreach (scandir($directory) ?: [] as $name) {
            if (!str_starts_with($name, self::FILE_PREFIX)) {
                continue;
            }
            $path = $directory . '/' . $name;
            if (is_link($path) || !is_file($path)) {
                continue;
            }
            $modified = filemtime($path);
            if ($modified !== false && $modified < $threshold && unlink($path)) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * resticTimeout + 1 h; 24 h when the timeout is unlimited.
     */
    protected function getStaleAgeSeconds(): int
    {
        $timeout = $this->settings->getResticTimeout();
        if ($timeout === null || $timeout <= 0) {
            return self::DEFAULT_MAX_AGE_SECONDS;
        }

        return (int) $timeout + self::TIMEOUT_GRACE_SECONDS;
    }

    /**
     * @throws \RuntimeException
     */
    protected function ensureDirectory(): string
    {
        $directory = $this->getDirectory();
        if (is_link($directory)) {
            throw new \RuntimeException('Credential directory must not be a symlink');
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Credential directory could not be created');
        }
        if (!chmod($directory, 0700)) {
            throw new \RuntimeException('Credential directory permissions could not be set');
        }

        return $directory;
    }
}
