<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Services\Remote;

use PHPUnit\Framework\TestCase;

use MuckiFacilityPlugin\Services\Remote\RemoteCredentialFiles;
use MuckiFacilityPlugin\Services\SettingsInterface;

class RemoteCredentialFilesTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $base = realpath(sys_get_temp_dir());
        self::assertIsString($base);
        $this->projectDir = $base . '/muwa-remote-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->projectDir));
    }

    public function testWriteCreatesFileWith0600InDirectoryWith0700(): void
    {
        $files = $this->files(60.0);
        $path = $files->write("content\n");

        self::assertSame($this->projectDir . '/var/muwa-remote', dirname($path));
        self::assertMatchesRegularExpression('/^key-[0-9a-f]{32}$/', basename($path));
        self::assertSame("content\n", file_get_contents($path));
        self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        self::assertSame('0700', substr(sprintf('%o', fileperms(dirname($path))), -4));
    }

    public function testExistingDirectoryWithWrongModeIsTightened(): void
    {
        mkdir($this->projectDir . '/var/muwa-remote', 0755, true);
        chmod($this->projectDir . '/var/muwa-remote', 0755);

        $path = $this->files(60.0)->write('x');

        self::assertSame('0700', substr(sprintf('%o', fileperms(dirname($path))), -4));
    }

    public function testReleaseDeletesOnlyOwnFiles(): void
    {
        $first = $this->files(60.0);
        $other = $this->files(60.0);
        $own = $first->write('a');
        $foreign = $other->write('b');

        $first->release();

        self::assertFileDoesNotExist($own);
        self::assertFileExists($foreign);
    }

    public function testPruneStaleDeletesOnlyOlderFiles(): void
    {
        $files = $this->files(60.0);
        $old = $files->write('old');
        $fresh = $files->write('fresh');
        touch($old, time() - 7200);

        self::assertSame(1, $files->pruneStale(3600));
        self::assertFileDoesNotExist($old);
        self::assertFileExists($fresh);
    }

    public function testPruneStaleWithoutDirectoryReturnsZero(): void
    {
        self::assertSame(0, $this->files(60.0)->pruneStale(1));
    }

    public function testPruneStaleIgnoresForeignFilesAndSymlinks(): void
    {
        $files = $this->files(60.0);
        $files->write('x');
        $directory = $this->projectDir . '/var/muwa-remote';
        $outside = $this->projectDir . '/outside';
        file_put_contents($outside, 'keep');
        touch($outside, time() - 999999);
        symlink($outside, $directory . '/key-link');
        file_put_contents($directory . '/other.txt', 'keep');
        touch($directory . '/other.txt', time() - 999999);

        $files->pruneStale(1);

        self::assertFileExists($outside);
        self::assertFileExists($directory . '/other.txt');
        self::assertTrue(is_link($directory . '/key-link'));
    }

    /**
     * Review focus 2: a key left behind by a killed run is removed by the next run.
     */
    public function testStaleKeyFromKilledRunIsPruned(): void
    {
        $killedRun = $this->files(60.0);
        $leftover = $killedRun->write('PRIVATE');
        touch($leftover, time() - 2 * 86400);

        $this->files(60.0)->write('next run');

        self::assertFileDoesNotExist($leftover);
    }

    public function testFileWithinTimeoutPlusOneHourSurvivesNextWrite(): void
    {
        // resticTimeout 120 min -> files younger than 3 h stay
        $run = $this->files(7200.0);
        $running = $run->write('in use');
        touch($running, time() - 2 * 3600);

        $this->files(7200.0)->write('second');

        self::assertFileExists($running);
    }

    public function testUnlimitedTimeoutUses24Hours(): void
    {
        $run = $this->files(null);
        $recent = $run->write('recent');
        $old = $run->write('old');
        touch($recent, time() - 23 * 3600);
        touch($old, time() - 25 * 3600);

        $this->files(null)->write('next');

        self::assertFileExists($recent);
        self::assertFileDoesNotExist($old);
    }

    private function files(?float $timeoutSeconds): RemoteCredentialFiles
    {
        $settings = $this->createStub(SettingsInterface::class);
        $settings->method('getResticTimeout')->willReturn($timeoutSeconds);

        return new RemoteCredentialFiles($this->projectDir, $settings);
    }
}
