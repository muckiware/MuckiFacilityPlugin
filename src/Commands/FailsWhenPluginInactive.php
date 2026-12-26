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
namespace MuckiFacilityPlugin\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

use MuckiFacilityPlugin\Schedule\DueScheduleDispatcher;

/**
 * Commands do nothing while "Global settings - Active" is off. They have to fail visibly then,
 * otherwise a cron job without a single backup looks successful.
 */
trait FailsWhenPluginInactive
{
    protected function failInactivePlugin(OutputInterface $output): int
    {
        $output->writeln(
            '<error>'.DueScheduleDispatcher::INACTIVE_PLUGIN_ERROR
            .' The command was not executed. Switch on "Active" in the plugin configuration.</error>'
        );

        return Command::FAILURE;
    }
}
