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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use MuckiFacilityPlugin\Commands\BackupCheck;
use MuckiFacilityPlugin\Commands\BackupCreate;
use MuckiFacilityPlugin\Commands\Dump;
use MuckiFacilityPlugin\Commands\ManageForget;
use MuckiFacilityPlugin\Commands\ManageSnapshots;
use MuckiFacilityPlugin\Commands\RepositoryStats;
use MuckiFacilityPlugin\Commands\RestoreSnapshot;
use MuckiFacilityPlugin\Services\CliOutput;
use MuckiFacilityPlugin\Services\SettingsInterface;

/**
 * With "Global settings - Active" switched off the commands do nothing. They must say so and fail,
 * otherwise a cron job without a single backup looks successful.
 */
class InactivePluginTest extends TestCase
{
    private const REPOSITORY = ['backupRepositoryId' => '0123456789abcdef0123456789abcdef'];

    /**
     * @return array<string, array{class-string<Command>, array<string, string>}>
     */
    public static function commandProvider(): array
    {
        return [
            'backup:create' => [BackupCreate::class, self::REPOSITORY],
            'backup:check' => [BackupCheck::class, self::REPOSITORY],
            'backup:forget' => [ManageForget::class, self::REPOSITORY],
            'backup:snapshots' => [ManageSnapshots::class, self::REPOSITORY],
            'backup:restore' => [RestoreSnapshot::class, self::REPOSITORY + ['snapshotId' => '8888ec40']],
            'repository:stats' => [RepositoryStats::class, self::REPOSITORY],
            'db:dump' => [Dump::class, ['backupType' => 'completeDatabaseSingleFile']],
        ];
    }

    /**
     * @param class-string<Command> $commandClass
     * @param array<string, string> $input
     */
    #[DataProvider('commandProvider')]
    public function testFailsWithAHintAndDoesNothing(string $commandClass, array $input): void
    {
        $tester = new CommandTester($this->commandOfInactivePlugin($commandClass));

        static::assertSame(Command::FAILURE, $tester->execute($input));
        static::assertStringContainsString('MuckiFacilityPlugin is inactive', $tester->getDisplay());
        static::assertStringNotContainsString('done', $tester->getDisplay());
    }

    /**
     * Creates the command with mocks for its constructor arguments; no service may be called.
     *
     * @param class-string<Command> $commandClass
     */
    private function commandOfInactivePlugin(string $commandClass): Command
    {
        $arguments = [];
        foreach ((new \ReflectionMethod($commandClass, '__construct'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            static::assertInstanceOf(\ReflectionNamedType::class, $type);
            /** @var class-string $service */
            $service = $type->getName();
            $mock = $this->createMock($service);
            if ($service === SettingsInterface::class) {
                $mock->method('isEnabled')->willReturn(false);
            } elseif (!in_array($service, [LoggerInterface::class, CliOutput::class], true)) {
                $mock->expects(static::never())->method(static::anything());
            }
            $arguments[] = $mock;
        }

        return new $commandClass(...$arguments);
    }
}
