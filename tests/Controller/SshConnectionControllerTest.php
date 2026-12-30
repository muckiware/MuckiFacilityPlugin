<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Controller;

use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Symfony\Component\HttpFoundation\JsonResponse;

use MuckiRestic\Entity\Result\SshProbeResult;
use MuckiRestic\Exception\ActionException;

use MuckiFacilityPlugin\Controller\SshConnectionController;
use MuckiFacilityPlugin\Services\Remote\RemoteCredentialFiles;
use MuckiFacilityPlugin\Services\SettingsInterface;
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

class SshConnectionControllerTest extends TestCase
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

    private SshProbe&\PHPUnit\Framework\MockObject\MockObject $probe;

    private SshConnectionController $controller;

    private string $projectDir;

    /** @var list<array{key: string, knownHosts: string, keyMode: string}> */
    private array $probeCalls = [];

    protected function setUp(): void
    {
        $entityRepository = $this->buildEntityRepository();
        $base = realpath(sys_get_temp_dir());
        self::assertIsString($base);
        $this->projectDir = $base . '/muwa-sshctl-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir);
        $this->probeCalls = [];

        $this->probe = $this->createMock(SshProbe::class);

        $settings = $this->createStub(SettingsInterface::class);
        $settings->method('getResticTimeout')->willReturn(60.0);

        $this->controller = new SshConnectionController(
            new SshConnectionRepository($entityRepository, $this->resolver, new SshProbe()),
            $this->probe,
            new RemoteCredentialFiles($this->projectDir, $settings)
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->projectDir));
    }

    public function testCreateRequiresCreatePrivilege(): void
    {
        $response = $this->controller->save(new RequestDataBag($this->input()), $this->context(false));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('MUWA_MISSING_PRIVILEGE', $this->decode($response)['errors'][0]['code']);
        self::assertSame([], $this->created);
    }

    public function testCreateWithPrivilegeReturnsIdWithoutKey(): void
    {
        $response = $this->controller->save(new RequestDataBag($this->input()), $this->context(true));

        $body = $this->decode($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($body['success']);
        self::assertTrue(Uuid::isValid($body['id']));
        self::assertCount(1, $this->created);
        self::assertArrayNotHasKey('privateKey', $body);
        self::assertStringNotContainsString('BEGIN OPENSSH', (string) $response->getContent());
    }

    public function testUpdateDoesNotRequireCreatePrivilege(): void
    {
        $this->stored = $this->storedConnection();

        $response = $this->controller->save(
            new RequestDataBag($this->input(['id' => $this->stored->getId(), 'privateKey' => ''])),
            $this->context(false)
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->updated);
    }

    public function testInvalidHostReturns400(): void
    {
        $response = $this->controller->save(new RequestDataBag($this->input(['host' => 'a;b'])), $this->context(true));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('MUWA_INVALID_SSH_CONNECTION', $this->decode($response)['errors'][0]['code']);
    }

    public function testScanHostKeyReturnsKeysWithoutStoring(): void
    {
        $this->probe->expects(self::once())->method('scanHostKeys')->with('backup.example', 2222)
            ->willReturn([self::HOST_KEY]);
        $this->probe->method('fingerprint')->willReturn('SHA256:abc');

        $response = $this->controller->scanHostKey(new RequestDataBag(['host' => 'backup.example', 'port' => 2222]));

        self::assertTrue($this->decode($response)['success']);
        $keys = $this->decode($response)['keys'];
        self::assertCount(1, $keys);
        self::assertSame(self::HOST_KEY, $keys[0]['line']);
        self::assertSame('ssh-ed25519', $keys[0]['type']);
        self::assertSame('SHA256:abc', $keys[0]['fingerprint']);
        self::assertSame([], $this->created);
        self::assertSame([], $this->updated);
    }

    public function testScanHostKeyWithInvalidHostReturns400WithoutScanning(): void
    {
        $this->probe->expects(self::never())->method('scanHostKeys');

        $response = $this->controller->scanHostKey(new RequestDataBag(['host' => 'a;b', 'port' => 22]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('MUWA_INVALID_SSH_CONNECTION', $this->decode($response)['errors'][0]['code']);
    }

    public function testScanHostKeyFailureIsReportedAsResult(): void
    {
        $this->probe->method('scanHostKeys')
            ->willThrowException(new ActionException('The server did not return any SSH host key'));

        $response = $this->controller->scanHostKey(new RequestDataBag(['host' => 'backup.example']));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertFalse($body['success']);
        self::assertSame([], $body['keys']);
        self::assertStringContainsString('did not return any SSH host key', $body['message']);
    }

    public function testTestRouteWritesKeyFilesAndReleasesThem(): void
    {
        $this->probe->method('testConnection')->willReturnCallback(
            function (string $host, ?int $port, string $user, string $keyPath, string $knownHostsPath): SshProbeResult {
                $this->probeCalls[] = [
                    'key' => (string) file_get_contents($keyPath),
                    'knownHosts' => (string) file_get_contents($knownHostsPath),
                    'keyMode' => substr(sprintf('%o', fileperms($keyPath)), -4),
                ];
                self::assertSame(['backup.example', 22, 'backup'], [$host, $port, $user]);

                return new SshProbeResult(true, 'The SSH connection was successful');
            }
        );

        $response = $this->controller->testConnection(new RequestDataBag($this->input()));

        $body = $this->decode($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($body['success']);
        self::assertFalse($body['hostKeyMismatch']);
        self::assertSame(self::KEY, $this->probeCalls[0]['key']);
        self::assertSame(self::HOST_KEY . "\n", $this->probeCalls[0]['knownHosts']);
        self::assertSame('0600', $this->probeCalls[0]['keyMode']);
        self::assertSame([], glob($this->projectDir . '/var/muwa-remote/*'));
    }

    /**
     * Review focus 1: the message contains neither temp paths nor key material, also on a mismatch.
     */
    public function testMismatchReturnsFlagAndNoTempPath(): void
    {
        $this->probe->method('testConnection')->willReturn(
            new SshProbeResult(false, 'The SSH host key does not match the stored host key', true)
        );

        $response = $this->controller->testConnection(new RequestDataBag($this->input()));

        $body = $this->decode($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($body['success']);
        self::assertTrue($body['hostKeyMismatch']);
        self::assertStringNotContainsString('muwa-remote', $body['message']);
        self::assertStringNotContainsString($this->projectDir, (string) $response->getContent());
        self::assertStringNotContainsString('BEGIN OPENSSH', (string) $response->getContent());
        self::assertSame([], glob($this->projectDir . '/var/muwa-remote/*'));
    }

    public function testExceptionMessageIsSanitizedAndFilesAreReleased(): void
    {
        $this->probe->method('testConnection')->willReturnCallback(
            static function (string $h, ?int $p, string $u, string $keyPath): SshProbeResult {
                throw new \RuntimeException('boom ' . file_get_contents($keyPath));
            }
        );

        $response = $this->controller->testConnection(new RequestDataBag($this->input()));

        $body = $this->decode($response);
        self::assertFalse($body['success']);
        self::assertStringNotContainsString('BEGIN OPENSSH', (string) $response->getContent());
        self::assertSame([], glob($this->projectDir . '/var/muwa-remote/*'));
    }

    public function testExceptionMessageNeverContainsTempPaths(): void
    {
        $this->probe->method('testConnection')->willReturnCallback(
            static function (string $h, ?int $p, string $u, string $keyPath, string $knownHostsPath): SshProbeResult {
                throw new \RuntimeException('cannot read ' . $keyPath . ' or ' . $knownHostsPath);
            }
        );

        $response = $this->controller->testConnection(new RequestDataBag($this->input()));

        $content = (string) $response->getContent();
        self::assertFalse($this->decode($response)['success']);
        self::assertStringNotContainsString('muwa-remote', $content);
        self::assertStringNotContainsString($this->projectDir, $content);
    }

    public function testTestRouteRequiresConfirmedHostKey(): void
    {
        $this->probe->expects(self::never())->method('testConnection');

        $response = $this->controller->testConnection(new RequestDataBag($this->input(['hostKey' => ''])));

        $body = $this->decode($response);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($body['success']);
        self::assertStringContainsString('host key', $body['message']);
    }

    public function testTestRouteWithOnlyIdUsesStoredKeyAndHostKey(): void
    {
        $this->stored = $this->storedConnection();
        $this->probe->expects(self::once())->method('testConnection')
            ->willReturn(new SshProbeResult(true, 'The SSH connection was successful'));

        $response = $this->controller->testConnection(new RequestDataBag(['id' => $this->stored->getId()]));

        self::assertTrue($this->decode($response)['success']);
    }

    public function testTestRouteWithChangedHostAndNoKeyFails(): void
    {
        $this->stored = $this->storedConnection();
        $this->probe->expects(self::never())->method('testConnection');

        $response = $this->controller->testConnection(
            new RequestDataBag(['id' => $this->stored->getId(), 'host' => 'attacker.example'])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($this->decode($response)['success']);
    }

    public function testTestRouteInvalidHostReturns400(): void
    {
        $this->probe->expects(self::never())->method('testConnection');

        $response = $this->controller->testConnection(new RequestDataBag($this->input(['host' => 'a;b'])));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('MUWA_INVALID_SSH_CONNECTION', $this->decode($response)['errors'][0]['code']);
    }

    public function testTestRouteWithPassphraseKeyFailsWithoutProbing(): void
    {
        $this->probe->expects(self::never())->method('testConnection');
        $key = "-----BEGIN RSA PRIVATE KEY-----\nProc-Type: 4,ENCRYPTED\nDEK-Info: AES-128-CBC,AA\n\nAAAA\n-----END RSA PRIVATE KEY-----";

        $response = $this->controller->testConnection(new RequestDataBag($this->input(['privateKey' => $key])));

        $body = $this->decode($response);
        self::assertFalse($body['success']);
        self::assertStringContainsString('passphrase', $body['message']);
    }

    private function context(bool $allowCreate): Context
    {
        $source = new AdminApiSource(Uuid::randomHex());
        $source->setPermissions($allowCreate ? ['muwa_ssh_connection:create'] : []);

        return new Context($source);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
