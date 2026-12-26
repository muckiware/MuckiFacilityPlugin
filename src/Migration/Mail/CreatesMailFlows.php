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
namespace MuckiFacilityPlugin\Migration\Mail;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Creates one mail template type, one mail template and one INACTIVE flow per event. Existing rows are never
 * changed, so a flow switched on or a template edited by the user stays as it is.
 */
trait CreatesMailFlows
{
    /**
     * @param array<string, array{0: string, 1: string}> $flows event name => [flow id (hex), flow name]
     * @param \Closure(string, string): array<string, string> $texts mail texts for event name and 'de'|'en'
     */
    private function ensureMailFlows(Connection $connection, array $flows, \Closure $texts, string $senderName): void
    {
        $languages = $this->languagesByText($connection);
        foreach ($flows as $eventName => [$flowId, $flowName]) {
            $typeId = $this->ensureMailTemplateType($connection, $eventName, $languages, $texts);
            $templateId = $this->ensureMailTemplate($connection, $typeId, $eventName, $languages, $texts, $senderName);
            $this->ensureFlow($connection, $eventName, Uuid::fromHexToBytes($flowId), $flowName, $templateId);
        }
    }

    /**
     * @param array<string, string> $languages language id (bytes) => 'de'|'en'
     * @param \Closure(string, string): array<string, string> $texts
     */
    private function ensureMailTemplateType(Connection $connection, string $eventName, array $languages, \Closure $texts): string
    {
        $typeId = $connection->fetchOne(
            'SELECT `id` FROM `mail_template_type` WHERE `technical_name` = :name',
            ['name' => $eventName]
        );
        if (!is_string($typeId)) {
            $typeId = Uuid::randomBytes();
            $connection->insert('mail_template_type', [
                'id' => $typeId,
                'technical_name' => $eventName,
                'available_entities' => '[]',
                'created_at' => $this->now(),
            ]);
        }

        foreach ($languages as $languageId => $text) {
            if ($this->rowExists($connection, 'mail_template_type_translation', 'mail_template_type_id', $typeId, $languageId)) {
                continue;
            }
            $connection->insert('mail_template_type_translation', [
                'mail_template_type_id' => $typeId,
                'language_id' => $languageId,
                'name' => $texts($eventName, $text)['typeName'],
                'created_at' => $this->now(),
            ]);
        }

        return $typeId;
    }

    /**
     * @param array<string, string> $languages
     * @param \Closure(string, string): array<string, string> $texts
     */
    private function ensureMailTemplate(Connection $connection, string $typeId, string $eventName, array $languages, \Closure $texts, string $senderName): string
    {
        $templateId = $connection->fetchOne(
            'SELECT `id` FROM `mail_template` WHERE `mail_template_type_id` = :typeId ORDER BY `system_default` DESC, `created_at` ASC LIMIT 1',
            ['typeId' => $typeId]
        );
        if (!is_string($templateId)) {
            $templateId = Uuid::randomBytes();
            $connection->insert('mail_template', [
                'id' => $templateId,
                'mail_template_type_id' => $typeId,
                'system_default' => 1,
                'created_at' => $this->now(),
            ]);
        }

        foreach ($languages as $languageId => $text) {
            if ($this->rowExists($connection, 'mail_template_translation', 'mail_template_id', $templateId, $languageId)) {
                continue;
            }
            $mail = $texts($eventName, $text);
            $connection->insert('mail_template_translation', [
                'mail_template_id' => $templateId,
                'language_id' => $languageId,
                'sender_name' => $senderName,
                'subject' => $mail['subject'],
                'description' => $mail['description'],
                'content_html' => $mail['contentHtml'],
                'content_plain' => $mail['contentPlain'],
                'created_at' => $this->now(),
            ]);
        }

        return $templateId;
    }

    private function ensureFlow(Connection $connection, string $eventName, string $flowId, string $flowName, string $templateId): void
    {
        if ($connection->fetchOne('SELECT 1 FROM `flow` WHERE `id` = :id', ['id' => $flowId]) === false) {
            $connection->insert('flow', [
                'id' => $flowId,
                'name' => $flowName,
                'event_name' => $eventName,
                'priority' => 1,
                'invalid' => 0,
                'active' => 0,
                'created_at' => $this->now(),
            ]);
        }

        $sequenceExists = $connection->fetchOne(
            'SELECT 1 FROM `flow_sequence` WHERE `flow_id` = :id AND `action_name` = :action',
            ['id' => $flowId, 'action' => 'action.mail.send']
        );
        if ($sequenceExists !== false) {
            return;
        }
        $connection->insert('flow_sequence', [
            'id' => Uuid::randomBytes(),
            'flow_id' => $flowId,
            'action_name' => 'action.mail.send',
            'config' => json_encode([
                'replyTo' => null,
                'mailTemplateId' => Uuid::fromBytesToHex($templateId),
                'documentTypeIds' => [],
                'recipient' => ['type' => 'admin', 'data' => []],
            ], \JSON_THROW_ON_ERROR),
            'position' => 1,
            'display_group' => 1,
            'true_case' => 0,
            'created_at' => $this->now(),
        ]);
    }

    /**
     * Every language gets a translation: locale de-* German, all others (system default included) English.
     *
     * @return array<string, string> language id (bytes) => 'de'|'en'
     */
    private function languagesByText(Connection $connection): array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT `language`.`id`, `locale`.`code` FROM `language` LEFT JOIN `locale` ON `locale`.`id` = `language`.`locale_id`'
        );
        $languages = [];
        foreach ($rows as $row) {
            $languages[(string) $row['id']] = str_starts_with(strtolower((string) $row['code']), 'de') ? 'de' : 'en';
        }
        $languages[Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)] ??= 'en';

        return $languages;
    }

    private function rowExists(Connection $connection, string $table, string $column, string $id, string $languageId): bool
    {
        return $connection->fetchOne(
            'SELECT 1 FROM `' . $table . '` WHERE `' . $column . '` = :id AND `language_id` = :languageId',
            ['id' => $id, 'languageId' => $languageId]
        ) !== false;
    }

    private function now(): string
    {
        return (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
