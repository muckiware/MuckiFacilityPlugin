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
namespace MuckiFacilityPlugin\tests\Services;

use PHPUnit\Framework\TestCase;

use MuckiFacilityPlugin\Services\ResticBinaryInfo;
use MuckiFacilityPlugin\Services\ResticReadAccess;
use MuckiFacilityPlugin\Services\SettingsInterface;

class ResticReadAccessTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/muwa-restic-read-' . uniqid();
        mkdir($this->root . '/folder', 0777, true);
    }

    protected function tearDown(): void
    {
        chmod($this->root . '/folder', 0777);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testReadableWhenResticCanOpenTheDirectory(): void
    {
        $access = $this->accessWithBinary('echo "Fatal: Resolving password failed: Readfile: read /x: is a directory" >&2; exit 1');

        static::assertTrue($access->canRead($this->root . '/folder'));
    }

    public function testNotReadableWhenResticIsDenied(): void
    {
        $access = $this->accessWithBinary('echo "Fatal: Resolving password failed: Readfile: open /x: permission denied" >&2; exit 1');

        static::assertFalse($access->canRead($this->root . '/folder'));
    }

    public function testDirectoryNameCannotFakeTheAnswer(): void
    {
        $folder = $this->root . '/read x: is a directory';
        mkdir($folder);
        $access = $this->accessWithBinary('echo "Fatal: Resolving password failed: Readfile: open $*: permission denied" >&2; exit 1');

        static::assertFalse($access->canRead($folder));
    }

    public function testNotReadableWithoutBinary(): void
    {
        static::assertFalse($this->access('/does/not/exist/restic')->canRead($this->root . '/folder'));
    }

    public function testNeverHandsAFileToRestic(): void
    {
        file_put_contents($this->root . '/secret.txt', 'secret');
        $access = $this->accessWithBinary('touch "' . $this->root . '/called"; echo "read /x: is a directory" >&2');

        static::assertFalse($access->canRead($this->root . '/secret.txt'));
        static::assertFileDoesNotExist($this->root . '/called');
    }

    public function testAnswersOfTheInstalledRestic(): void
    {
        $binary = (new ResticBinaryInfo($this->createMock(SettingsInterface::class)))->resolveBinaryPath('restic');
        if ($binary === null || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            static::markTestSkipped('needs restic and a non-root user');
        }
        $access = $this->access($binary);
        static::assertTrue($access->canRead($this->root . '/folder'));

        chmod($this->root . '/folder', 0311);
        static::assertFalse($access->canRead($this->root . '/folder'));
    }

    private function accessWithBinary(string $script): ResticReadAccess
    {
        $binary = $this->root . '/restic';
        file_put_contents($binary, "#!/bin/sh\n" . $script . "\n");
        chmod($binary, 0755);

        return $this->access($binary);
    }

    private function access(string $binary): ResticReadAccess
    {
        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('hasOwnResticBinaryPath')->willReturn(true);
        $settings->method('getOwnResticBinaryPath')->willReturn($binary);

        return new ResticReadAccess(new ResticBinaryInfo($settings));
    }
}
