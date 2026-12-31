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

use MuckiRestic\Core\RepositoryLocationTypes;
use MuckiRestic\Entity\Result\ResultEntity;
use MuckiRestic\Library\Backup;

class RecordingBackup extends Backup
{
    use RecordsResticCalls;

    /**
     * @var list<bool>
     */
    public array $overwrites = [];

    public function createRepository(bool $overwrite = false, RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL): ResultEntity
    {
        $this->overwrites[] = $overwrite;

        return $this->record('Init', $repositoryLocationTypes);
    }

    public function createBackup(RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL): ResultEntity
    {
        return $this->record('Backup', $repositoryLocationTypes);
    }

    public function checkBackup(RepositoryLocationTypes $repositoryLocationTypes = RepositoryLocationTypes::LOCAL): ResultEntity
    {
        return $this->record('Check', $repositoryLocationTypes);
    }
}
