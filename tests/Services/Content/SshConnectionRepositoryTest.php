<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Services\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpKernel\KernelInterface;

use MuckiRestic\Service\SshProbe;

use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionCollection;
use MuckiFacilityPlugin\Core\Content\SshConnection\SshConnectionEntity;
use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Services\Content\SshConnectionRepository;
use MuckiFacilityPlugin\Services\Content\SshKeyResolver;
use MuckiFacilityPlugin\Services\Crypto\SecretCipher;
use MuckiFacilityPlugin\Exception\InvalidSshConnectionException;
use MuckiFacilityPlugin\Exception\UnresolvableSshKeyException;

class SshConnectionRepositoryTest extends TestCase
{
    private const TEST_SECRET = '0123456789abcdef0123456789abcdef';
    private const HOST_KEY = 'example.test ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBIoaEhkb7+vVsF7vTrixwurmZpfYhWyWaSAvwjZvgJj';
    private const KEY = <<<'KEY'
-----BEGIN OPENSSH PRIVATE KEY-----
b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW
QyNTUxOQAAACASKGhIZG+/r1bBe7064scLq5maX2IVslmkgL8I2b4CYwAAAIjXcUUU13FF
FAAAAAtzc2gtZWQyNTUxOQAAACASKGhIZG+/r1bBe7064scLq5maX2IVslmkgL8I2b4CYw
AAAECIFGwffkimlDVLbScB9tPr9p/tMABtE3cYpHutozDsYxIoaEhkb7+vVsF7vTrixwur
mZpfYhWyWaSAvwjZvgJjAAAABHRlc3QB
-----END OPENSSH PRIVATE KEY-----

KEY;

    private SshKeyResolver $resolver;

    /** @var array<int, array<string, mixed>> */
    private array $created = [];

    /** @var array<int, array<string, mixed>> */
    private array $updated = [];

    private ?SshConnectionEntity $stored = null;

    private function buildEntityRepository(): EntityRepository
    {
        $this->created = [];
        $this->updated = [];
        $this->stored = null;

        $entityRepository = $this->createMock(EntityRepository::class);
        $entityRepository->method('create')->willReturnCallback(function (array $data): EntityWrittenContainerEvent {
            $this->created[] = $data[0];
            return $this->createStub(EntityWrittenContainerEvent::class);
        });
        $entityRepository->method('update')->willReturnCallback(function (array $data): EntityWrittenContainerEvent {
            $this->updated[] = $data[0];
            return $this->createStub(EntityWrittenContainerEvent::class);
        });
        $entityRepository->method('search')->willReturnCallback(
            fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'muwa_ssh_connection',
                $this->stored === null ? 0 : 1,
                new SshConnectionCollection($this->stored === null ? [] : [$this->stored]),
                null,
                $criteria,
                $context
            )
        );

        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(sys_get_temp_dir());
        $this->resolver = new SshKeyResolver(new SecretCipher(self::TEST_SECRET), $kernel);

        return $entityRepository;
    }

    private function storedConnection(bool $withHostKey = true): SshConnectionEntity
    {
        $entity = new SshConnectionEntity();
        $entity->setId(Uuid::randomHex());
        $entity->internalSetEntityData('muwa_ssh_connection', new FieldVisibility([]));
        $entity->setName('Backup host');
        $entity->setHost('backup.example');
        $entity->setPort(22);
        $entity->setUsername('backup');
        $entity->setPrivateKeySource('encrypted');
        $entity->setPrivateKey($this->resolver->prepareForStorage(self::KEY, PasswordSource::ENCRYPTED));
        if ($withHostKey) {
            $entity->setHostKey(self::HOST_KEY);
            $entity->setHostKeyFingerprint('SHA256:stored');
        }

        return $entity;
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function input(array $override = []): array
    {
        return array_merge([
            'name' => 'Backup host',
            'host' => 'backup.example',
            'port' => 22,
            'username' => 'backup',
            'privateKeySource' => 'encrypted',
            'privateKey' => self::KEY,
            'hostKey' => self::HOST_KEY,
        ], $override);
    }

    private SshConnectionRepository $repository;

    protected function setUp(): void
    {
        $entityRepository = $this->buildEntityRepository();
        $this->repository = new SshConnectionRepository($entityRepository, $this->resolver, new SshProbe());
    }

    public function testCreateStoresEncryptedKeyAndHostKeyWithFingerprint(): void
    {
        $id = $this->repository->save($this->input(), Context::createDefaultContext());

        self::assertCount(1, $this->created);
        $payload = $this->created[0];
        self::assertSame($id, $payload['id']);
        self::assertSame('backup.example', $payload['host']);
        self::assertSame(22, $payload['port']);
        self::assertStringStartsWith(SecretCipher::CIPHER_PREFIX, $payload['privateKey']);
        self::assertSame('encrypted', $payload['privateKeySource']);
        self::assertSame(self::HOST_KEY, $payload['hostKey']);
        self::assertStringStartsWith('SHA256:', $payload['hostKeyFingerprint']);
    }

    public function testPortDefaultsTo22(): void
    {
        $this->repository->save($this->input(['port' => '']), Context::createDefaultContext());

        self::assertSame(22, $this->created[0]['port']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidInputProvider(): array
    {
        return [
            'host with semicolon' => [['host' => 'a;b']],
            'host with space' => [['host' => 'a b']],
            'host option like' => [['host' => '-oProxyCommand=x']],
            'host with line break' => [['host' => "a.example\n"]],
            'empty host' => [['host' => '']],
            'port zero' => [['port' => 0]],
            'port too large' => [['port' => 70000]],
            'port text' => [['port' => 'abc']],
            'username with space' => [['username' => 'a b']],
            'username option like' => [['username' => '-oProxyCommand=x']],
            'empty name' => [['name' => '  ']],
            'name with line break' => [['name' => "a\nb"]],
            'unknown source' => [['privateKeySource' => 'plain']],
            'host key garbage' => [['hostKey' => 'not a host key']],
            'host key with bad line' => [['hostKey' => self::HOST_KEY . "\ngarbage"]],
            'array field' => [['name' => ['x']]],
            'public key as private key' => [['privateKey' => 'ssh-ed25519 AAAA test']],
        ];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('invalidInputProvider')]
    public function testInvalidInputIsRejected(array $override): void
    {
        try {
            $this->repository->save($this->input($override), Context::createDefaultContext());
            self::fail('Expected InvalidSshConnectionException');
        } catch (InvalidSshConnectionException) {
            self::assertSame([], $this->created);
        }
    }

    public function testUpdateWithEmptyKeyKeepsStoredKeyAndHostKey(): void
    {
        $this->stored = $this->storedConnection();

        $this->repository->save(
            $this->input(['id' => $this->stored->getId(), 'privateKey' => '', 'hostKey' => '', 'name' => 'Renamed']),
            Context::createDefaultContext()
        );

        $payload = $this->updated[0];
        self::assertSame('Renamed', $payload['name']);
        self::assertArrayNotHasKey('privateKey', $payload);
        self::assertArrayNotHasKey('hostKey', $payload);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function targetChangeProvider(): array
    {
        return [
            'host' => [['host' => 'other.example']],
            'port' => [['port' => 2222]],
            'username' => [['username' => 'root']],
        ];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('targetChangeProvider')]
    public function testTargetChangeRequiresKeyAgain(array $change): void
    {
        $this->stored = $this->storedConnection();

        $this->expectException(InvalidSshConnectionException::class);
        $this->repository->save(
            $this->input(['id' => $this->stored->getId(), 'privateKey' => '', 'hostKey' => ''] + $change),
            Context::createDefaultContext()
        );
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('targetChangeProvider')]
    public function testTargetChangeWithoutNewHostKeyClearsHostKey(array $change): void
    {
        $this->stored = $this->storedConnection();

        $this->repository->save(
            $this->input(['id' => $this->stored->getId(), 'hostKey' => ''] + $change),
            Context::createDefaultContext()
        );

        $payload = $this->updated[0];
        self::assertArrayHasKey('hostKey', $payload);
        self::assertNull($payload['hostKey']);
        self::assertNull($payload['hostKeyFingerprint']);
    }

    public function testTargetChangeWithNewHostKeyStoresIt(): void
    {
        $this->stored = $this->storedConnection();

        $this->repository->save(
            $this->input(['id' => $this->stored->getId(), 'host' => 'other.example']),
            Context::createDefaultContext()
        );

        self::assertSame(self::HOST_KEY, $this->updated[0]['hostKey']);
    }

    public function testSourceChangeRequiresKey(): void
    {
        $this->stored = $this->storedConnection();

        $this->expectException(InvalidSshConnectionException::class);
        $this->repository->save(
            $this->input(['id' => $this->stored->getId(), 'privateKey' => '', 'privateKeySource' => 'env']),
            Context::createDefaultContext()
        );
    }

    public function testCreateWithoutKeyIsRejected(): void
    {
        $this->expectException(InvalidSshConnectionException::class);
        $this->repository->save($this->input(['privateKey' => '']), Context::createDefaultContext());
    }

    public function testKeyWithPassphraseIsRejectedOnSave(): void
    {
        $key = "-----BEGIN RSA PRIVATE KEY-----\nProc-Type: 4,ENCRYPTED\nDEK-Info: AES-128-CBC,AA\n\nAAAA\n-----END RSA PRIVATE KEY-----";

        try {
            $this->repository->save($this->input(['privateKey' => $key]), Context::createDefaultContext());
            self::fail('Expected exception');
        } catch (InvalidSshConnectionException $e) {
            self::assertStringContainsString('passphrase', $e->getMessage());
        }
    }

    public function testBuildTransientFallsBackToStoredKeyAndHostKey(): void
    {
        $this->stored = $this->storedConnection();

        $entity = $this->repository->buildTransient(['id' => $this->stored->getId()], $this->stored);

        self::assertSame($this->stored->getPrivateKey(), $entity->getPrivateKey());
        self::assertSame(self::HOST_KEY, $entity->getHostKey());
        self::assertSame(self::KEY, $this->repository->resolvePrivateKey($entity));
    }

    public function testBuildTransientWithChangedHostDoesNotUseStoredKey(): void
    {
        $this->stored = $this->storedConnection();

        $this->expectException(UnresolvableSshKeyException::class);
        $this->repository->buildTransient(['host' => 'attacker.example'], $this->stored);
    }

    public function testBuildTransientWithChangedHostDropsStoredHostKey(): void
    {
        $this->stored = $this->storedConnection();

        $entity = $this->repository->buildTransient(['host' => 'other.example', 'privateKey' => self::KEY], $this->stored);

        self::assertNull($entity->getHostKey());
    }

    public function testBuildTransientWithoutKeyAndWithoutStoredFails(): void
    {
        $this->expectException(UnresolvableSshKeyException::class);
        $this->repository->buildTransient($this->input(['privateKey' => '']), null);
    }
}
