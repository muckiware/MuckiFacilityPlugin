<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Core\Content\BackupRepository\Runs;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;

class BackupRunEntity extends Entity
{
    use EntityIdTrait;

    protected string $backupRepositoryId;

    /**
     * @var string see BackupRunStatus
     */
    protected string $status;

    /**
     * @var string|null see BackupRunStep
     */
    protected ?string $step = null;
    protected ?int $stepCurrent = null;
    protected ?int $stepTotal = null;

    /**
     * @var string see BackupRunSource
     */
    protected string $source;
    protected ?string $error = null;

    /** @var array<string, mixed>|null */
    protected ?array $dumpReport = null;

    /** @var int|null bytes of all snapshots of the run, null = unknown */
    protected ?int $snapshotSize = null;
    protected ?\DateTimeInterface $queuedAt = null;
    protected ?\DateTimeInterface $startedAt = null;
    protected ?\DateTimeInterface $finishedAt = null;
    protected ?BackupRepositoryEntity $backupRepository = null;

    public function getBackupRepositoryId(): string { return $this->backupRepositoryId; }
    public function setBackupRepositoryId(string $backupRepositoryId): void { $this->backupRepositoryId = $backupRepositoryId; }

    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): void { $this->status = $status; }

    public function getStep(): ?string { return $this->step; }
    public function setStep(?string $step): void { $this->step = $step; }

    public function getStepCurrent(): ?int { return $this->stepCurrent; }
    public function setStepCurrent(?int $stepCurrent): void { $this->stepCurrent = $stepCurrent; }

    public function getStepTotal(): ?int { return $this->stepTotal; }
    public function setStepTotal(?int $stepTotal): void { $this->stepTotal = $stepTotal; }

    public function getSource(): string { return $this->source; }
    public function setSource(string $source): void { $this->source = $source; }

    public function getError(): ?string { return $this->error; }
    public function setError(?string $error): void { $this->error = $error; }

    /** @return array<string, mixed>|null */
    public function getDumpReport(): ?array { return $this->dumpReport; }
    /** @param array<string, mixed>|null $dumpReport */
    public function setDumpReport(?array $dumpReport): void { $this->dumpReport = $dumpReport; }

    public function getSnapshotSize(): ?int { return $this->snapshotSize; }
    public function setSnapshotSize(?int $snapshotSize): void { $this->snapshotSize = $snapshotSize; }

    public function getQueuedAt(): ?\DateTimeInterface { return $this->queuedAt; }
    public function setQueuedAt(?\DateTimeInterface $queuedAt): void { $this->queuedAt = $queuedAt; }

    public function getStartedAt(): ?\DateTimeInterface { return $this->startedAt; }
    public function setStartedAt(?\DateTimeInterface $startedAt): void { $this->startedAt = $startedAt; }

    public function getFinishedAt(): ?\DateTimeInterface { return $this->finishedAt; }
    public function setFinishedAt(?\DateTimeInterface $finishedAt): void { $this->finishedAt = $finishedAt; }

    public function getBackupRepository(): ?BackupRepositoryEntity { return $this->backupRepository; }
    public function setBackupRepository(?BackupRepositoryEntity $backupRepository): void { $this->backupRepository = $backupRepository; }
}
