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
namespace MuckiFacilityPlugin\Tests\Commands;

use MuckiFacilityPlugin\Commands\Dump;
use MuckiFacilityPlugin\Services\Backup;
use MuckiFacilityPlugin\Services\Helper;
use MuckiFacilityPlugin\Services\SettingsInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class DumpTest extends TestCase
{
    protected const INPUT = ['backupType' => 'completeDatabaseSingleFile'];

    public function testPrintsTheDumpWarningAndSucceeds(): void
    {
        $backup = $this->backup(null, 'database dump incomplete: 1 object skipped (view `v_orphan`)');

        $tester = new CommandTester($this->command($backup));

        static::assertSame(Command::SUCCESS, $tester->execute(self::INPUT));
        static::assertStringContainsString(
            'database dump incomplete: 1 object skipped (view `v_orphan`)',
            $tester->getDisplay()
        );
    }

    public function testPrintsTheDumpFailureWithUnchangedExitCode(): void
    {
        $backup = $this->backup('database dump failed: mysqldump exit code 2', null);

        $tester = new CommandTester($this->command($backup));

        static::assertSame(Command::SUCCESS, $tester->execute(self::INPUT));
        static::assertStringContainsString('database dump failed: mysqldump exit code 2', $tester->getDisplay());
    }

    public function testPrintsNothingExtraForACompleteDump(): void
    {
        $tester = new CommandTester($this->command($this->backup(null, null)));

        static::assertSame(Command::SUCCESS, $tester->execute(self::INPUT));
        static::assertSame('Start to create database dump', trim($tester->getDisplay()));
    }

    protected function backup(?string $failure, ?string $warning): Backup
    {
        $backup = $this->createMock(Backup::class);
        $backup->expects(static::once())->method('createDump');
        $backup->method('getDumpFailure')->willReturn($failure);
        $backup->method('getDumpWarning')->willReturn($warning);

        return $backup;
    }

    protected function command(Backup $backup): Dump
    {
        $settings = $this->createMock(SettingsInterface::class);
        $settings->method('isEnabled')->willReturn(true);

        return new Dump($this->createMock(LoggerInterface::class), $settings, $backup, $this->createMock(Helper::class));
    }
}
