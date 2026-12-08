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

use MuckiFacilityPlugin\Events\BackupFailedEvent;
use MuckiFacilityPlugin\Events\BackupSucceededEvent;

/**
 * Texts of the backup result mails (Migration1796731200). Twig variables are the event values of
 * AbstractBackupResultEvent; `summary` is preformatted text (restic check output or error log).
 * Frozen with the migration: later text changes need their own migration.
 */
final class BackupNotificationMails
{
    public const SENDER_NAME = 'Mucki Facility';

    private const LABELS = [
        'de' => [
            'repository' => 'Repository',
            'status' => 'Status',
            'source' => 'Quelle',
            'startedAt' => 'Gestartet',
            'finishedAt' => 'Beendet',
            'statuses' => "{'succeeded': 'erfolgreich', 'failed': 'fehlgeschlagen', 'warning': 'mit Warnung'}",
            'sources' => "{'manual': 'Manuell (Administration)', 'schedule': 'Zeitplan', 'cli': 'Kommandozeile'}",
        ],
        'en' => [
            'repository' => 'Repository',
            'status' => 'Status',
            'source' => 'Source',
            'startedAt' => 'Started',
            'finishedAt' => 'Finished',
            'statuses' => "{'succeeded': 'succeeded', 'failed': 'failed', 'warning': 'finished with warning'}",
            'sources' => "{'manual': 'Manual (administration)', 'schedule': 'Schedule', 'cli': 'Command line'}",
        ],
    ];

    private const TEXTS = [
        BackupSucceededEvent::EVENT_NAME => [
            'de' => [
                'typeName' => 'Mucki Facility: Backup erfolgreich',
                'subject' => 'Backup erfolgreich: {{ backupRepositoryName }}',
                'description' => 'Benachrichtigung nach einem erfolgreichen Backup-Lauf',
                'intro' => 'das Backup des Repositories „{{ backupRepositoryName }}“ wurde erfolgreich erstellt.',
                'summaryTitle' => 'Ergebnis der Repository-Prüfung',
            ],
            'en' => [
                'typeName' => 'Mucki Facility: Backup succeeded',
                'subject' => 'Backup succeeded: {{ backupRepositoryName }}',
                'description' => 'Notification after a successful backup run',
                'intro' => 'the backup of repository "{{ backupRepositoryName }}" was created successfully.',
                'summaryTitle' => 'Repository check result',
            ],
        ],
        BackupFailedEvent::EVENT_NAME => [
            'de' => [
                'typeName' => 'Mucki Facility: Backup fehlgeschlagen',
                'subject' => "{% if status == 'warning' %}Backup mit Warnung{% else %}Backup fehlgeschlagen{% endif %}: {{ backupRepositoryName }}",
                'description' => 'Benachrichtigung nach einem fehlgeschlagenen Backup-Lauf oder einem unvollständigen Datenbank-Dump',
                'intro' => "{% if status == 'warning' %}das Backup des Repositories „{{ backupRepositoryName }}“ wurde erstellt, der Datenbank-Dump ist aber unvollständig.{% else %}das Backup des Repositories „{{ backupRepositoryName }}“ ist fehlgeschlagen.{% endif %}",
                'summaryTitle' => 'Fehlerprotokoll',
            ],
            'en' => [
                'typeName' => 'Mucki Facility: Backup failed',
                'subject' => "{% if status == 'warning' %}Backup finished with warning{% else %}Backup failed{% endif %}: {{ backupRepositoryName }}",
                'description' => 'Notification after a failed backup run or an incomplete database dump',
                'intro' => "{% if status == 'warning' %}the backup of repository \"{{ backupRepositoryName }}\" was created, but the database dump is incomplete.{% else %}the backup of repository \"{{ backupRepositoryName }}\" failed.{% endif %}",
                'summaryTitle' => 'Error log',
            ],
        ],
    ];

    private const GREETING = ['de' => 'Hallo,', 'en' => 'Hello,'];

    /**
     * @return array{typeName: string, subject: string, description: string, contentHtml: string, contentPlain: string}
     */
    public static function get(string $eventName, string $language): array
    {
        $text = self::TEXTS[$eventName][$language];
        $labels = self::LABELS[$language];

        return [
            'typeName' => $text['typeName'],
            'subject' => $text['subject'],
            'description' => $text['description'],
            'contentHtml' => self::html($text, $labels, self::GREETING[$language]),
            'contentPlain' => self::plain($text, $labels, self::GREETING[$language]),
        ];
    }

    /**
     * @param array<string, string> $text
     * @param array<string, string> $labels
     */
    private static function html(array $text, array $labels, string $greeting): string
    {
        $rows = '';
        foreach (self::facts($labels) as $label => $value) {
            $rows .= '<tr><td style="padding:2px 12px 2px 0;"><strong>' . $label . '</strong></td><td>' . $value . '</td></tr>' . "\n";
        }

        return '<div style="font-family:arial; font-size:12px;">' . "\n"
            . '<p>' . $greeting . '<br/>' . "\n" . $text['intro'] . '</p>' . "\n"
            . '<table>' . "\n" . $rows . '</table>' . "\n"
            . '<p><strong>' . $text['summaryTitle'] . '</strong></p>' . "\n"
            . '{% if summary %}<pre style="white-space:pre-wrap;font-family:monospace;font-size:12px;background:#f5f5f5;padding:8px;">{{ summary|e(\'html\') }}</pre>{% else %}<p>-</p>{% endif %}' . "\n"
            . '</div>';
    }

    /**
     * @param array<string, string> $text
     * @param array<string, string> $labels
     */
    private static function plain(array $text, array $labels, string $greeting): string
    {
        $lines = '';
        foreach (self::facts($labels) as $label => $value) {
            $lines .= $label . ': ' . $value . "\n";
        }

        return $greeting . "\n\n" . $text['intro'] . "\n\n" . $lines . "\n"
            . $text['summaryTitle'] . ":\n\n{{ summary }}\n";
    }

    /**
     * @param array<string, string> $labels
     * @return array<string, string>
     */
    private static function facts(array $labels): array
    {
        return [
            $labels['repository'] => '{{ backupRepositoryName }}',
            $labels['status'] => '{{ ' . $labels['statuses'] . '[status]|default(status) }}',
            $labels['source'] => "{{ source ? (" . $labels['sources'] . "[source]|default(source)) : '-' }}",
            $labels['startedAt'] => "{{ startedAt|date('d.m.Y H:i:s', 'UTC') }} UTC",
            $labels['finishedAt'] => "{{ finishedAt|date('d.m.Y H:i:s', 'UTC') }} UTC",
        ];
    }
}
