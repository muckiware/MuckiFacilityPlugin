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
use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;
use MuckiFacilityPlugin\Migration\Migration1796731200;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Mail templates + inactive flows for the backup result events (succeeded / failed).
 */
final class Migration1796731200Test extends TestCase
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
        (new Migration1796731200())->update($this->connection);

        foreach (Migration1796731200::MAIL_TEMPLATE_TYPES as $technicalName) {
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

        (new Migration1796731200())->update($this->connection);

        $languageCount = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `language`');
        foreach (Migration1796731200::MAIL_TEMPLATE_TYPES as $technicalName) {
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

        $succeeded = $this->templateId(BackupSucceededEvent::EVENT_NAME);
        self::assertStringStartsWith('Backup erfolgreich', $this->subject($succeeded, $swissGerman));
        self::assertStringStartsWith('Backup succeeded', $this->subject($succeeded, $french));
        $systemLocale = (string) $this->connection->fetchOne(
            'SELECT `locale`.`code` FROM `language` JOIN `locale` ON `locale`.`id` = `language`.`locale_id` WHERE `language`.`id` = :id',
            ['id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
        );
        // the system language follows its locale like every other language
        self::assertStringStartsWith(
            str_starts_with($systemLocale, 'de') ? 'Backup erfolgreich' : 'Backup succeeded',
            $this->subject($succeeded, Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM))
        );
    }

    public function testTemplatesRenderSummary(): void
    {
        (new Migration1796731200())->update($this->connection);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT t.`content_html`, t.`content_plain`, t.`subject`, t.`sender_name` FROM `mail_template_translation` t
             JOIN `mail_template` m ON m.`id` = t.`mail_template_id`
             JOIN `mail_template_type` y ON y.`id` = m.`mail_template_type_id`
             WHERE y.`technical_name` IN (:names)',
            ['names' => Migration1796731200::MAIL_TEMPLATE_TYPES],
            ['names' => ArrayParameterType::STRING]
        );
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertStringContainsString("{{ summary|e('html') }}", (string) $row['content_html']);
            self::assertStringContainsString('{{ summary }}', (string) $row['content_plain']);
            self::assertStringContainsString('{{ backupRepositoryName }}', (string) $row['subject']);
            self::assertSame('Mucki Facility', $row['sender_name']);
        }
    }

    public function testTemplatesRenderWithEventValues(): void
    {
        (new Migration1796731200())->update($this->connection);
        $renderer = $this->getContainer()->get(StringTemplateRenderer::class);
        $values = [
            'backupRepositoryId' => 'repo-id',
            'backupRepositoryName' => 'Audio <repo>',
            'status' => 'warning',
            'source' => 'schedule',
            'startedAt' => '2026-12-05T05:00:00+00:00',
            'finishedAt' => '2026-12-05T05:03:10+00:00',
            'message' => 'database dump incomplete',
            'summary' => "[2026-12-05 05:00:00] ERROR: The command \"'restic' 'backup'\" failed.\n<lock> & stale",
        ];

        $failed = $this->templateId(BackupFailedEvent::EVENT_NAME);
        foreach ($this->connection->fetchAllAssociative(
            'SELECT `subject`, `content_html`, `content_plain` FROM `mail_template_translation` WHERE `mail_template_id` = :id',
            ['id' => $failed]
        ) as $row) {
            $subject = $renderer->render((string) $row['subject'], $values, Context::createDefaultContext(), false);
            $html = $renderer->render((string) $row['content_html'], $values, Context::createDefaultContext(), false);
            $plain = $renderer->render((string) $row['content_plain'], $values, Context::createDefaultContext(), false);

            self::assertMatchesRegularExpression('/^(Backup mit Warnung|Backup finished with warning): Audio <repo>$/', $subject);
            self::assertStringContainsString('&lt;lock&gt; &amp; stale', $html);
            self::assertStringNotContainsString('<lock>', $html);
            self::assertStringContainsString('05.12.2026 05:00:00 UTC', $html);
            self::assertMatchesRegularExpression('/Zeitplan|Schedule/', $html);
            self::assertStringContainsString("<lock> & stale", $plain);
        }

        $succeeded = $this->templateId(BackupSucceededEvent::EVENT_NAME);
        $values['status'] = 'succeeded';
        $values['source'] = '';
        foreach ($this->connection->fetchFirstColumn(
            'SELECT `content_plain` FROM `mail_template_translation` WHERE `mail_template_id` = :id',
            ['id' => $succeeded]
        ) as $plain) {
            $rendered = $renderer->render((string) $plain, $values, Context::createDefaultContext(), false);
            self::assertMatchesRegularExpression('/(Quelle|Source): -/', $rendered);
            self::assertMatchesRegularExpression('/(Status: erfolgreich|Status: succeeded)/', $rendered);
        }
    }

    public function testFlowsAreInactiveAndSendMailToAdmins(): void
    {
        (new Migration1796731200())->update($this->connection);

        foreach ([
            Migration1796731200::FLOW_ID_SUCCEEDED => BackupSucceededEvent::EVENT_NAME,
            Migration1796731200::FLOW_ID_FAILED => BackupFailedEvent::EVENT_NAME,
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
        (new Migration1796731200())->update($this->connection);
        $flowId = Uuid::fromHexToBytes(Migration1796731200::FLOW_ID_FAILED);
        $templateId = $this->templateId(BackupFailedEvent::EVENT_NAME);
        $this->connection->executeStatement('UPDATE `flow` SET `active` = 1 WHERE `id` = :id', ['id' => $flowId]);
        $this->connection->executeStatement(
            'UPDATE `mail_template_translation` SET `subject` = :subject WHERE `mail_template_id` = :id',
            ['subject' => 'Own subject', 'id' => $templateId]
        );
        $counts = $this->rowCounts();

        (new Migration1796731200())->update($this->connection);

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
            ['ids' => [Uuid::fromHexToBytes(Migration1796731200::FLOW_ID_SUCCEEDED), Uuid::fromHexToBytes(Migration1796731200::FLOW_ID_FAILED)]],
            ['ids' => ArrayParameterType::STRING]
        );
        $this->connection->executeStatement(
            'DELETE m FROM `mail_template` m JOIN `mail_template_type` t ON t.`id` = m.`mail_template_type_id` WHERE t.`technical_name` IN (:names)',
            ['names' => Migration1796731200::MAIL_TEMPLATE_TYPES],
            ['names' => ArrayParameterType::STRING]
        );
        $this->connection->executeStatement(
            'DELETE FROM `mail_template_type` WHERE `technical_name` IN (:names)',
            ['names' => Migration1796731200::MAIL_TEMPLATE_TYPES],
            ['names' => ArrayParameterType::STRING]
        );
    }
}
