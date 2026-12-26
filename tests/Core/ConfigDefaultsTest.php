<?php

declare(strict_types=1);

namespace MuckiFacilityPlugin\tests\Core;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Util\XmlReader;
use Shopware\Core\System\SystemConfig\Util\ConfigReader;

/**
 * Shopware only stores plugin settings on install/update that declare a `defaultValue`. Without one
 * for `active`, `Settings::isEnabled()` stays false on a fresh installation and every backup
 * (schedule, administration, CLI) is skipped without an error.
 */
class ConfigDefaultsTest extends TestCase
{
    public function testPluginIsActiveByDefault(): void
    {
        self::assertTrue($this->defaultValues()['active'] ?? null);
    }

    public function testDiscrepancyThresholdsDefaultTo75Percent(): void
    {
        self::assertSame(75, $this->defaultValues()['runtimeDiscrepancyThreshold'] ?? null);
        self::assertSame(75, $this->defaultValues()['storageDiscrepancyThreshold'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultValues(): array
    {
        $defaults = [];
        foreach ((new ConfigReader())->read(dirname(__DIR__, 2).'/src/Resources/config/config.xml') as $entry) {
            // Shopware 6.7 returns tabs containing the cards, 6.6 returns the cards directly
            foreach ($entry['cards'] ?? [$entry] as $card) {
                foreach ($card['elements'] as $element) {
                    $default = $element['defaultValue'] ?? null;
                    // 6.7 reads typed values, 6.6 reads strings and converts them this way when saving
                    $defaults[$element['name']] = is_string($default) ? XmlReader::phpize($default) : $default;
                }
            }
        }

        return $defaults;
    }
}
