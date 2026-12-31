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
namespace MuckiFacilityPlugin\Core\Content\SshConnection;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection;

class SshConnectionEntity extends Entity
{
    use EntityIdTrait;

    protected string $name;

    protected string $host;

    protected int $port = 22;

    protected string $username;

    protected ?string $privateKey = null;

    /**
     * @var string one of MuckiFacilityPlugin\Core\PasswordSource (encrypted, env, file)
     */
    protected string $privateKeySource;

    protected ?string $hostKey = null;

    protected ?string $hostKeyFingerprint = null;

    protected ?BackupRepositoryCollection $backupRepositories = null;

    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }

    public function getHost(): string { return $this->host; }
    public function setHost(string $host): void { $this->host = $host; }

    public function getPort(): int { return $this->port; }
    public function setPort(int $port): void { $this->port = $port; }

    public function getUsername(): string { return $this->username; }
    public function setUsername(string $username): void { $this->username = $username; }

    public function getPrivateKey(): ?string { return $this->privateKey; }
    public function setPrivateKey(?string $privateKey): void { $this->privateKey = $privateKey; }

    public function getPrivateKeySource(): string { return $this->privateKeySource; }
    public function setPrivateKeySource(string $privateKeySource): void { $this->privateKeySource = $privateKeySource; }

    public function getHostKey(): ?string { return $this->hostKey; }
    public function setHostKey(?string $hostKey): void { $this->hostKey = $hostKey; }

    public function getHostKeyFingerprint(): ?string { return $this->hostKeyFingerprint; }
    public function setHostKeyFingerprint(?string $hostKeyFingerprint): void
    {
        $this->hostKeyFingerprint = $hostKeyFingerprint;
    }

    public function getBackupRepositories(): ?BackupRepositoryCollection { return $this->backupRepositories; }
    public function setBackupRepositories(?BackupRepositoryCollection $backupRepositories): void
    {
        $this->backupRepositories = $backupRepositories;
    }
}
