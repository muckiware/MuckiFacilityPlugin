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
namespace MuckiFacilityPlugin\Services;

use Symfony\Component\Process\Process;

/**
 * Tells whether the backup can read a directory. restic may have more rights than the web server user
 * (e.g. the file capability CAP_DAC_READ_SEARCH in the MuckiSafe image), so is_readable() is no answer.
 */
class ResticReadAccess
{
    protected const TIMEOUT_SECONDS = 10;

    public function __construct(
        protected ResticBinaryInfo $binaryInfo
    ) {}

    /**
     * Lets restic open the directory as password file: this needs no repository and always fails, with
     * "is a directory" if restic may read it and with "permission denied" if not. Only for directories,
     * the content of a file is never handed to restic.
     */
    public function canRead(string $directory): bool
    {
        $binary = $this->binaryInfo->resolveBinaryPath($this->binaryInfo->getConfiguredBinaryPath());
        if ($binary === null || !is_dir($directory)) {
            return false;
        }

        $process = new Process(
            [$binary, '--no-cache', '--repo=/nonexistent', '--password-file='.$directory, 'cat', 'config'],
            null,
            ['RESTIC_REPOSITORY_FILE' => false, 'RESTIC_PASSWORD_COMMAND' => false, 'RESTIC_PASSWORD' => false],
            null,
            self::TIMEOUT_SECONDS
        );
        try {
            $process->run();
        } catch (\Throwable) {
            return false;
        }

        return preg_match('/: is a directory\s*$/', $process->getErrorOutput()) === 1;
    }
}
