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
namespace MuckiFacilityPlugin\tests\Administration;

use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;
use MuckiFacilityPlugin\Events\DatabaseDumpFailedEvent;
use MuckiFacilityPlugin\Events\DatabaseDumpIncompleteEvent;
use MuckiFacilityPlugin\Events\RepositoryUploadFailedEvent;
use MuckiFacilityPlugin\Events\RepositoryUploadSucceededEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every Flow Builder trigger of the plugin needs two snippets in the administration:
 * - flow list (sw-flow-list getTranslatedEventName): `sw-flow-custom-event.flow-list.<event_name_with_underscores>`
 * - trigger tree (sw-flow-trigger getEventNameTranslated): `sw-flow.triggers.<camelCase segment>` per name segment
 */
final class FlowEventSnippetAdministrationTest extends TestCase
{
    private const SNIPPET_PATH = __DIR__ . '/../../src/Resources/app/administration/src/module/muwa-backup-repository/snippet/';

    private const EVENT_NAMES = [
        BackupSucceededEvent::EVENT_NAME,
        BackupFailedEvent::EVENT_NAME,
        BackupRuntimeDiscrepancyEvent::EVENT_NAME,
        BackupStorageDiscrepancyEvent::EVENT_NAME,
        RepositoryUploadSucceededEvent::EVENT_NAME,
        RepositoryUploadFailedEvent::EVENT_NAME,
        DatabaseDumpFailedEvent::EVENT_NAME,
        DatabaseDumpIncompleteEvent::EVENT_NAME,
    ];

    /**
     * @return array<string, array{0: string}>
     */
    public static function locales(): array
    {
        return ['de-DE' => ['de-DE'], 'en-GB' => ['en-GB']];
    }

    #[DataProvider('locales')]
    public function testFlowListHasLabelForEveryEvent(string $locale): void
    {
        $flowList = $this->snippets($locale)['sw-flow-custom-event']['flow-list'] ?? [];

        foreach (self::EVENT_NAMES as $eventName) {
            $key = str_replace('.', '_', $eventName);
            self::assertArrayHasKey($key, $flowList, $locale . ': ' . $key);
            self::assertNotSame('', trim((string) $flowList[$key]));
        }
    }

    #[DataProvider('locales')]
    public function testTriggerTreeHasLabelForEveryNameSegment(string $locale): void
    {
        $triggers = $this->snippets($locale)['sw-flow']['triggers'] ?? [];

        foreach (self::EVENT_NAMES as $eventName) {
            foreach (explode('.', $eventName) as $segment) {
                $key = lcfirst(str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $segment))));
                self::assertArrayHasKey($key, $triggers, $locale . ': ' . $eventName . ' → ' . $key);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snippets(string $locale): array
    {
        return json_decode((string) file_get_contents(self::SNIPPET_PATH . $locale . '.json'), true, 512, \JSON_THROW_ON_ERROR);
    }
}
