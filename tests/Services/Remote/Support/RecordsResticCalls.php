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
namespace MuckiFacilityPlugin\tests\Services\Remote\Support;

use MuckiRestic\Core\Commands;
use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Entity\Result\ResultEntity;

/**
 * Test double for library clients: records the restic command line and environment of every call instead of
 * starting a process. $onCall runs while recording (e.g. to inspect credential files during the "process").
 */
trait RecordsResticCalls
{
    /**
     * @var list<array{type: RepositoryLocationTypes, command: Commands, args: list<string>, env: array<string, string|null>}>
     */
    public array $calls = [];

    public string $output = '[]';

    /**
     * @var (callable(self): void)|null
     */
    public $onCall = null;

    protected function record(string $baseCommand, RepositoryLocationTypes $type): ResultEntity
    {
        $suffix = match ($type) {
            RepositoryLocationTypes::LOCAL => '',
            RepositoryLocationTypes::SFTP => 'Sftp',
            RepositoryLocationTypes::AWSS3 => 'AmazonS3',
            default => throw new \LogicException('unsupported location type ' . $type->value),
        };
        $command = Commands::from($baseCommand . $suffix);
        $this->calls[] = [
            'type' => $type,
            'command' => $command,
            'args' => $this->getCommandArgumentsByCommand($command),
            'env' => $this->getEnvParametersByCommand($command),
        ];
        if ($this->onCall !== null) {
            ($this->onCall)($this);
        }

        $result = new ResultEntity();
        $result->setOutput($this->output);

        return $result;
    }
}
