<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Services\Content;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;

use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Exception\UnresolvableSshKeyException;
use MuckiFacilityPlugin\Services\Content\SshKeyResolver;
use MuckiFacilityPlugin\Services\Crypto\SecretCipher;

class SshKeyResolverTest extends TestCase
{
    private const TEST_SECRET = '0123456789abcdef0123456789abcdef';
    private const KEY_PLAIN = <<<'KEY'
-----BEGIN OPENSSH PRIVATE KEY-----
b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAAAMwAAAAtzc2gtZW
QyNTUxOQAAACASKGhIZG+/r1bBe7064scLq5maX2IVslmkgL8I2b4CYwAAAIjXcUUU13FF
FAAAAAtzc2gtZWQyNTUxOQAAACASKGhIZG+/r1bBe7064scLq5maX2IVslmkgL8I2b4CYw
AAAECIFGwffkimlDVLbScB9tPr9p/tMABtE3cYpHutozDsYxIoaEhkb7+vVsF7vTrixwur
mZpfYhWyWaSAvwjZvgJjAAAABHRlc3QB
-----END OPENSSH PRIVATE KEY-----

KEY;
    private const KEY_ENC = <<<'KEY'
-----BEGIN OPENSSH PRIVATE KEY-----
b3BlbnNzaC1rZXktdjEAAAAACmFlczI1Ni1jdHIAAAAGYmNyeXB0AAAAGAAAABAxXvVviz
qBngSp+yXRBo+DAAAAIAAAAAEAAAAzAAAAC3NzaC1lZDI1NTE5AAAAIMSQVYAOQq6R3ryD
CB/d7Zf9wYBwFv5V8S43yyNKXZA2AAAAkPaOki2bkqXxfmRoQlH0ey/UVSzQRVzj9oNCjX
s3viblI6wJda6jfCq5iSeaOrgMCJFqD0oA9b0frjVwoYAJF0CvD1b/mMAOLlCufoIYJ3oG
x9/CWESEROzLhZII7HmPksf2bkak2d34pQ8/vmHN06RcBQYI6mXdRteSbJ4xufUw344a3p
x9AOS1a/HzPTs6lw==
-----END OPENSSH PRIVATE KEY-----

KEY;
    private const KEY_PEMENC = <<<'KEY'
-----BEGIN RSA PRIVATE KEY-----
Proc-Type: 4,ENCRYPTED
DEK-Info: AES-128-CBC,66E7075AFA6FFFABEFF329367CE5D715

wXXQQ8TsrL+7qb/aAIsVwFdXqHa9TnI5MHuIJBa1scwSt0xJEzrqeoo8ETuWQf0C
ArKU/y4xUVUflxbTfsHO5PNL3nzbUFP2GE+rcitX9Ihic9Fz4/Hs8H+vUHSA1eBn
YLtYgGef9VkhALKlfUtWZghMY8A/e6w4QA9Zd7ITR9Rw+jzvu1F1fZIB7kA96BdY
A/7iGCHoslSdrv6g1dNHwgEobRbuC00wk8Vp7B4MEzhy8Ukzw+0ZV+4Q7PbXd+cj
FW2Hf8Osslux8Ax02P97ZYsqGedh0DtJsjYLRYVptAZuQ4yL0v+46oGYJ2eEC2qb
0ADkiRtLIY1+dWfr+FoN4DlYVhLKNgemRZGtKpo7SG4/6TjlwoGDRJloHwtgMXek
R3H/vIWhzOfJS2hJrjHcFBX0TH6z0ySwJhWaHDGdI4bCmMVeilrQ2scjc8Pd1RB9
+tMDwyBmGNAaPla7eQm+T3rGRTCwnrxhzr+jYp1j1MaOarnqxUsdYNW66mCK3m0Q
pj366ax/gUsM+S1xsxQgdJFQs8t9zzTVicY6SEA6juyon0xF6O4H8Vf4cC63kKtG
yvKPv7V4/6Yl1+iDUIJbs//gdwkfgH5eAW2arFlySiXzE5QJq8BzjRDc8e6aYpTs
5m4HwSNtVZQsFV0EVIqN/2TdAaGlmYNE0maPil1QdhqfmyVBIofz1O83/v1ClS+g
i2hwof0VL/KLVROMqK+DhDNmawYZdbi/PEUWsvyUJCsl4ND8TeprkS6PCVrLBwtP
iWbdyfmDU3Vh2xcNpx814K/bhb9wAA7vPCUqHYBRmn6a+E1nGgsBTYoCtysSdDGF
-----END RSA PRIVATE KEY-----

KEY;
    private const KEY_PEMPLAIN = <<<'KEY'
-----BEGIN EC PRIVATE KEY-----
MIIBaAIBAQQgAinxYwh5HoSFkeEXIdeykHpuIeXbZPFfBOWYJ6/XS12ggfowgfcC
AQEwLAYHKoZIzj0BAQIhAP////8AAAABAAAAAAAAAAAAAAAA////////////////
MFsEIP////8AAAABAAAAAAAAAAAAAAAA///////////////8BCBaxjXYqjqT57Pr
vVV2mIa8ZR0GsMxTsPY7zjw+J9JgSwMVAMSdNgiG5wSTamZ44ROdJreBn36QBEEE
axfR8uEsQkf4vOblY6RA8ncDfYEt6zOg9KE5RdiYwpZP40Li/hp/m47n60p8D54W
K84zV2sxXs7LtkBoN79R9QIhAP////8AAAAA//////////+85vqtpxeehPO5ysL8
YyVRAgEBoUQDQgAER5Q1Et3H+vfZV4WpGBHetgogJnHwRAbOvjmUptcE0f7iuLZW
+iMUoBni43pdwS/l9gpI2vY8QU5+VIJH9MrT0Q==
-----END EC PRIVATE KEY-----

KEY;

    private string $projectDir;

    private SshKeyResolver $resolver;

    /** @var array<int, string> */
    private array $touchedEnvKeys = [];

    protected function setUp(): void
    {
        $base = realpath(sys_get_temp_dir());
        self::assertIsString($base);
        $this->projectDir = $base . '/muwa-sshkey-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/var/secrets', 0777, true);
        file_put_contents($this->projectDir . '/composer.json', self::KEY_PLAIN);

        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn($this->projectDir);
        $this->resolver = new SshKeyResolver(new SecretCipher(self::TEST_SECRET), $kernel);
    }

    protected function tearDown(): void
    {
        foreach ($this->touchedEnvKeys as $envKey) {
            unset($_SERVER[$envKey], $_ENV[$envKey]);
        }
        exec('rm -rf ' . escapeshellarg($this->projectDir));
    }

    public function testEncryptedSourceRoundTrip(): void
    {
        $stored = $this->resolver->prepareForStorage(self::KEY_PLAIN, PasswordSource::ENCRYPTED);

        self::assertStringStartsWith(SecretCipher::CIPHER_PREFIX, $stored);
        self::assertStringNotContainsString('BEGIN', $stored);
        self::assertSame(self::KEY_PLAIN, $this->resolver->resolve($stored, PasswordSource::ENCRYPTED));
    }

    public function testKeyIsNormalizedToUnixLineEndingsWithTrailingNewline(): void
    {
        $crlf = rtrim(str_replace("\n", "\r\n", self::KEY_PLAIN));
        $stored = $this->resolver->prepareForStorage($crlf, PasswordSource::ENCRYPTED);

        $resolved = $this->resolver->resolve($stored, PasswordSource::ENCRYPTED);
        self::assertSame(self::KEY_PLAIN, $resolved);
        self::assertStringEndsWith("\n", $resolved);
        self::assertStringNotContainsString("\r", $resolved);
    }

    public function testPemKeyWithoutPassphraseIsAccepted(): void
    {
        $stored = $this->resolver->prepareForStorage(self::KEY_PEMPLAIN, PasswordSource::ENCRYPTED);

        self::assertSame(self::KEY_PEMPLAIN, $this->resolver->resolve($stored, PasswordSource::ENCRYPTED));
    }

    public function testOpensshKeyWithPassphraseIsRejected(): void
    {
        $this->assertRejectedWithPassphraseHint(self::KEY_ENC);
    }

    public function testPemKeyWithPassphraseIsRejected(): void
    {
        $this->assertRejectedWithPassphraseHint(self::KEY_PEMENC);
    }

    public function testPkcs8EncryptedKeyIsRejected(): void
    {
        $this->assertRejectedWithPassphraseHint(
            "-----BEGIN ENCRYPTED PRIVATE KEY-----\nMIIFHDBOBgkqhkiG9w0BBQ0=\n-----END ENCRYPTED PRIVATE KEY-----"
        );
    }

    public function testResolvedEncryptedStoredKeyWithPassphraseIsRejected(): void
    {
        $stored = (new SecretCipher(self::TEST_SECRET))->encrypt(self::KEY_ENC);

        $this->expectException(UnresolvableSshKeyException::class);
        $this->resolver->resolve($stored, PasswordSource::ENCRYPTED);
    }

    public function testKeyWithoutPrivateKeyFramingIsRejected(): void
    {
        foreach (['not a key', "ssh-ed25519 AAAA test", "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----"] as $input) {
            try {
                $this->resolver->prepareForStorage($input, PasswordSource::ENCRYPTED);
                self::fail('Expected exception for ' . $input);
            } catch (UnresolvableSshKeyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPlainSourceIsNotSupported(): void
    {
        $this->expectException(UnresolvableSshKeyException::class);
        $this->resolver->prepareForStorage(self::KEY_PLAIN, PasswordSource::PLAIN);
    }

    public function testEnvWithoutPrefixIsRejected(): void
    {
        $this->expectException(UnresolvableSshKeyException::class);
        $this->resolver->prepareForStorage('APP_SECRET', PasswordSource::ENV);
    }

    public function testEnvWithPrefixIsResolved(): void
    {
        $_SERVER['MUWA_SSH_TEST_KEY'] = self::KEY_PLAIN;
        $this->touchedEnvKeys[] = 'MUWA_SSH_TEST_KEY';

        self::assertSame('MUWA_SSH_TEST_KEY', $this->resolver->prepareForStorage('MUWA_SSH_TEST_KEY', PasswordSource::ENV));
        self::assertSame(self::KEY_PLAIN, $this->resolver->resolve('MUWA_SSH_TEST_KEY', PasswordSource::ENV));
    }

    public function testEnvNameWithTrailingLineBreakIsRejected(): void
    {
        $this->expectException(UnresolvableSshKeyException::class);
        $this->resolver->resolve("MUWA_SSH_TEST_KEY\n", PasswordSource::ENV);
    }

    public function testFileOutsideSecretsDirectoryIsRejected(): void
    {
        foreach ([$this->projectDir . '/composer.json', 'composer.json', 'var/secrets/../../composer.json'] as $path) {
            try {
                $this->resolver->prepareForStorage($path, PasswordSource::FILE);
                self::fail('Expected exception for ' . $path);
            } catch (UnresolvableSshKeyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSymlinkPointingOutsideIsRejected(): void
    {
        symlink($this->projectDir . '/composer.json', $this->projectDir . '/var/secrets/link');

        $this->expectException(UnresolvableSshKeyException::class);
        $this->resolver->resolve('var/secrets/link', PasswordSource::FILE);
    }

    public function testFileInsideSecretsDirectoryIsResolved(): void
    {
        file_put_contents($this->projectDir . '/var/secrets/id', rtrim(self::KEY_PLAIN));

        self::assertSame('var/secrets/id', $this->resolver->prepareForStorage('var/secrets/id', PasswordSource::FILE));
        self::assertSame(self::KEY_PLAIN, $this->resolver->resolve('var/secrets/id', PasswordSource::FILE));
    }

    public function testErrorMessagesNeverContainKeyMaterial(): void
    {
        try {
            $this->resolver->prepareForStorage(self::KEY_ENC, PasswordSource::ENCRYPTED);
            self::fail('Expected exception');
        } catch (UnresolvableSshKeyException $e) {
            self::assertStringNotContainsString('b3BlbnNzaC1rZXk', $e->getMessage());
        }
    }

    private function assertRejectedWithPassphraseHint(string $key): void
    {
        try {
            $this->resolver->prepareForStorage($key, PasswordSource::ENCRYPTED);
            self::fail('Expected exception for a key with passphrase');
        } catch (UnresolvableSshKeyException $e) {
            self::assertStringContainsString('passphrase', $e->getMessage());
        }
    }
}
