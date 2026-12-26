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
namespace MuckiFacilityPlugin\tests\Migration;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\Core\BackupRunSource;
use MuckiFacilityPlugin\Core\BackupRunStatus;
use MuckiFacilityPlugin\Entity\BackupDiscrepancy;
use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;
use MuckiFacilityPlugin\Migration\Migration1798275600;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Mail templates + inactive flows for the backup discrepancy events (runtime / snapshot size).
 */
final class Migration1798275600Test extends TestCase
{
    use KernelTestBehaviour;
    use DatabaseTransactionBehaviour;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = $this->getContainer()->get(Connection::class);
        $this->removeCreatedRows();
    }

    public function testCreatesMailTemplateTypesAndTemplates(): void
    {
        (new Migration1798275600())->update($this->connection);

        foreach (Migration1798275600::MAIL_TEMPLATE_TYPES as $technicalName) {
            $typeIds = $this->connection->fetchFirstColumn(
                'SELECT `id` FROM `mail_template_type` WHERE `technical_name` = :name',
                ['name' => $technicalName]
            );
            self::assertCount(1, $typeIds, $technicalName);
            $templates = $this->connection->fetchAllAssociative(
                'SELECT `system_default` FROM `mail_template` WHERE `mail_template_type_id` = :id',
                ['id' => $typeIds[0]]
            );
            self::assertCount(1, $templates, $technicalName);
            self::assertSame(1, (int) $templates[0]['system_default']);
        }
    }

    public function testTranslationsForEveryLanguage(): void
    {
        $swissGerman = $this->createLanguage('de-CH');
        $french = $this->createLanguage('fr-FR');

        (new Migration1798275600())->update($this->connection);

        $languageCount = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `language`');
        foreach (Migration1798275600::MAIL_TEMPLATE_TYPES as $technicalName) {
            $templateId = $this->templateId($technicalName);
            self::assertSame($languageCount, (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM `mail_template_translation` WHERE `mail_template_id` = :id',
                ['id' => $templateId]
            ));
            self::assertSame($languageCount, (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM `mail_template_type_translation` t JOIN `mail_template_type` m ON m.`id` = t.`mail_template_type_id` WHERE m.`technical_name` = :name',
                ['name' => $technicalName]
            ));
        }

        $succeeded = $this->templateId(BackupRuntimeDiscrepancyEvent::EVENT_NAME);
        self::assertStringStartsWith('Backup-Laufzeit weicht ab', $this->subject($succeeded, $swissGerman));
        self::assertStringStartsWith('Backup runtime differs', $this->subject($succeeded, $french));
        $systemLocale = (string) $this->connection->fetchOne(
            'SELECT `locale`.`code` FROM `language` JOIN `locale` ON `locale`.`id` = `language`.`locale_id` WHERE `language`.`id` = :id',
            ['id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
        );
        // the system language follows its locale like every other language
        self::assertStringStartsWith(
            str_starts_with($systemLocale, 'de') ? 'Backup-Laufzeit weicht ab' : 'Backup runtime differs',
            $this->subject($succeeded, Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM))
        );
    }

    public function testTemplatesRenderWithEventValues(): void
    {
        (new Migration1798275600())->update($this->connection);
        $renderer = $this->getContainer()->get(StringTemplateRenderer::class);
        $discrepancy = new BackupDiscrepancy(
            'repo-id',
            'Audio <repo>',
            BackupRunStatus::SUCCEEDED,
            BackupRunSource::SCHEDULE,
            new \DateTimeImmutable('2026-12-05T05:00:00+00:00'),
            new \DateTimeImmutable('2026-12-05T05:03:10+00:00'),
            new \DateTimeImmutable('2026-12-04T05:00:00+00:00'),
            100_000,
            12_500,
            75
        );
        $context = Context::createDefaultContext();

        foreach ([
            [new BackupRuntimeDiscrepancyEvent($discrepancy, $context), '00:01:40', '00:00:12'],
            [new BackupStorageDiscrepancyEvent($discrepancy, $context), '100.00kB', '12.50kB'],
        ] as [$event, $previous, $current]) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT `subject`, `sender_name`, `content_html`, `content_plain` FROM `mail_template_translation` WHERE `mail_template_id` = :id',
                ['id' => $this->templateId($event->getName())]
            );
            self::assertNotEmpty($rows);
            foreach ($rows as $row) {
                self::assertSame('Mucki Facility', $row['sender_name']);
                $subject = $renderer->render((string) $row['subject'], $event->getValues(), $context, false);
                self::assertMatchesRegularExpression('/^Backup.+-87[,.]5 %: Audio <repo>$/', $subject);
                foreach (['content_html', 'content_plain'] as $column) {
                    $content = $renderer->render((string) $row[$column], $event->getValues(), $context, false);
                    foreach ([$previous, $current, '75 %', '05.12.2026 05:00:00 UTC', '04.12.2026 05:00:00 UTC'] as $expected) {
                        self::assertStringContainsString($expected, $content);
                    }
                    self::assertMatchesRegularExpression('/-87[,.]5 %/', $content);
                    self::assertMatchesRegularExpression('/Zeitplan|Schedule/', $content);
                    self::assertStringNotContainsString('{{', $content);
                }
                self::assertStringNotContainsString('<repo>', $renderer->render((string) $row['content_html'], $event->getValues(), $context, false));
            }
        }
    }

    public function testFlowsAreInactiveAndSendMailToAdmins(): void
    {
        (new Migration1798275600())->update($this->connection);

        foreach ([
            Migration1798275600::FLOW_ID_RUNTIME => BackupRuntimeDiscrepancyEvent::EVENT_NAME,
            Migration1798275600::FLOW_ID_STORAGE => BackupStorageDiscrepancyEvent::EVENT_NAME,
        ] as $flowId => $eventName) {
            $flow = $this->connection->fetchAssociative(
                'SELECT `event_name`, `active`, `invalid` FROM `flow` WHERE `id` = :id',
                ['id' => Uuid::fromHexToBytes($flowId)]
            );
            self::assertIsArray($flow, $eventName);
            self::assertSame($eventName, $flow['event_name']);
            self::assertSame(0, (int) $flow['active']);
            self::assertSame(0, (int) $flow['invalid']);

            $sequences = $this->connection->fetchAllAssociative(
                'SELECT `action_name`, `config` FROM `flow_sequence` WHERE `flow_id` = :id',
                ['id' => Uuid::fromHexToBytes($flowId)]
            );
            self::assertCount(1, $sequences);
            self::assertSame('action.mail.send', $sequences[0]['action_name']);
            $config = json_decode((string) $sequences[0]['config'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame('admin', $config['recipient']['type']);
            self::assertSame([], $config['recipient']['data']);
            self::assertSame(Uuid::fromBytesToHex($this->templateId($eventName)), $config['mailTemplateId']);
        }
    }

    public function testSecondRunCreatesNothingAndKeepsUserChanges(): void
    {
        (new Migration1798275600())->update($this->connection);
        $flowId = Uuid::fromHexToBytes(Migration1798275600::FLOW_ID_STORAGE);
        $templateId = $this->templateId(BackupStorageDiscrepancyEvent::EVENT_NAME);
        $this->connection->executeStatement('UPDATE `flow` SET `active` = 1 WHERE `id` = :id', ['id' => $flowId]);
        $this->connection->executeStatement(
            'UPDATE `mail_template_translation` SET `subject` = :subject WHERE `mail_template_id` = :id',
            ['subject' => 'Own subject', 'id' => $templateId]
        );
        $counts = $this->rowCounts();

        (new Migration1798275600())->update($this->connection);

        self::assertSame($counts, $this->rowCounts());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT `active` FROM `flow` WHERE `id` = :id', ['id' => $flowId]));
        self::assertSame(['Own subject'], array_unique($this->connection->fetchFirstColumn(
            'SELECT `subject` FROM `mail_template_translation` WHERE `mail_template_id` = :id',
            ['id' => $templateId]
        )));
    }

    private function templateId(string $technicalName): string
    {
        $id = $this->connection->fetchOne(
            'SELECT m.`id` FROM `mail_template` m JOIN `mail_template_type` t ON t.`id` = m.`mail_template_type_id` WHERE t.`technical_name` = :name',
            ['name' => $technicalName]
        );
        self::assertIsString($id);

        return $id;
    }

    private function subject(string $templateId, string $languageId): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT `subject` FROM `mail_template_translation` WHERE `mail_template_id` = :id AND `language_id` = :language',
            ['id' => $templateId, 'language' => $languageId]
        );
    }

    private function createLanguage(string $localeCode): string
    {
        $localeId = $this->connection->fetchOne('SELECT `id` FROM `locale` WHERE `code` = :code', ['code' => $localeCode]);
        self::assertIsString($localeId, $localeCode);
        $id = Uuid::randomBytes();
        $this->connection->insert('language', [
            'id' => $id,
            'name' => 'Test ' . $localeCode,
            'locale_id' => $localeId,
            'translation_code_id' => $localeId,
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['mail_template_type', 'mail_template_type_translation', 'mail_template', 'mail_template_translation', 'flow', 'flow_sequence'] as $table) {
            $counts[$table] = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '`');
        }

        return $counts;
    }

    /**
     * The plugin migration may already have run on the test database: start every test from scratch
     * (rolled back by DatabaseTransactionBehaviour).
     */
    private function removeCreatedRows(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM `flow` WHERE `id` IN (:ids)',
            ['ids' => [Uuid::fromHexToBytes(Migration1798275600::FLOW_ID_RUNTIME), Uuid::fromHexToBytes(Migration1798275600::FLOW_ID_STORAGE)]],
            ['ids' => ArrayParameterType::STRING]
        );
        $this->connection->executeStatement(
            'DELETE m FROM `mail_template` m JOIN `mail_template_type` t ON t.`id` = m.`mail_template_type_id` WHERE t.`technical_name` IN (:names)',
            ['names' => Migration1798275600::MAIL_TEMPLATE_TYPES],
            ['names' => ArrayParameterType::STRING]
        );
        $this->connection->executeStatement(
            'DELETE FROM `mail_template_type` WHERE `technical_name` IN (:names)',
            ['names' => Migration1798275600::MAIL_TEMPLATE_TYPES],
            ['names' => ArrayParameterType::STRING]
        );
    }
}
