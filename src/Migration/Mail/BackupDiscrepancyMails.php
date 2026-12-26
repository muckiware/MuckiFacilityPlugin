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

use MuckiFacilityPlugin\Events\BackupRuntimeDiscrepancyEvent;
use MuckiFacilityPlugin\Events\BackupStorageDiscrepancyEvent;

/**
 * Texts of the backup discrepancy mails (Migration1798275600). Twig variables are the event values of
 * AbstractBackupDiscrepancyEvent. Frozen with the migration: later text changes need their own migration.
 */
final class BackupDiscrepancyMails
{
    public const SENDER_NAME = 'Mucki Facility';

    private const PERCENT = [
        'de' => "{{ discrepancyPercent|replace({'.': ','}) }} %",
        'en' => '{{ discrepancyPercent }} %',
    ];

    private const TEXTS = [
        BackupRuntimeDiscrepancyEvent::EVENT_NAME => [
            'de' => [
                'typeName' => 'Mucki Facility: Abweichung der Backup-Laufzeit',
                'subject' => 'Backup-Laufzeit weicht ab, %percent%: {{ backupRepositoryName }}',
                'description' => 'Benachrichtigung, wenn die Laufzeit eines Backups stark vom vorherigen Backup abweicht',
                'intro' => 'die Laufzeit des Backups „%name%“ weicht stark vom vorherigen Backup ab.',
                'previous' => 'Vorherige Laufzeit',
                'current' => 'Aktuelle Laufzeit',
            ],
            'en' => [
                'typeName' => 'Mucki Facility: Backup runtime discrepancy',
                'subject' => 'Backup runtime differs, %percent%: {{ backupRepositoryName }}',
                'description' => 'Notification when the runtime of a backup differs strongly from the previous backup',
                'intro' => 'the runtime of the backup "%name%" differs strongly from the previous backup.',
                'previous' => 'Previous runtime',
                'current' => 'Current runtime',
            ],
        ],
        BackupStorageDiscrepancyEvent::EVENT_NAME => [
            'de' => [
                'typeName' => 'Mucki Facility: Abweichung der Snapshot-Größe',
                'subject' => 'Backup-Größe weicht ab, %percent%: {{ backupRepositoryName }}',
                'description' => 'Benachrichtigung, wenn die Snapshot-Größe eines Backups stark vom vorherigen Backup abweicht',
                'intro' => 'die Größe des Backups „%name%“ weicht stark vom vorherigen Backup ab. Bitte prüfe, ob Daten fehlen oder unerwartet hinzugekommen sind.',
                'previous' => 'Vorherige Größe',
                'current' => 'Aktuelle Größe',
            ],
            'en' => [
                'typeName' => 'Mucki Facility: Backup snapshot size discrepancy',
                'subject' => 'Backup size differs, %percent%: {{ backupRepositoryName }}',
                'description' => 'Notification when the snapshot size of a backup differs strongly from the previous backup',
                'intro' => 'the size of the backup "%name%" differs strongly from the previous backup. Please check whether data is missing or was added unexpectedly.',
                'previous' => 'Previous size',
                'current' => 'Current size',
            ],
        ],
    ];

    private const LABELS = [
        'de' => [
            'greeting' => 'Hallo,',
            'discrepancy' => 'Abweichung',
            'threshold' => 'Schwelle',
            'source' => 'Quelle',
            'sources' => "{'manual': 'Manuell (Administration)', 'schedule': 'Zeitplan', 'cli': 'Kommandozeile'}",
            'startedAt' => 'Gestartet',
            'finishedAt' => 'Beendet',
            'previousStartedAt' => 'Vorheriges Backup',
        ],
        'en' => [
            'greeting' => 'Hello,',
            'discrepancy' => 'Discrepancy',
            'threshold' => 'Threshold',
            'source' => 'Source',
            'sources' => "{'manual': 'Manual (administration)', 'schedule': 'Schedule', 'cli': 'Command line'}",
            'startedAt' => 'Started',
            'finishedAt' => 'Finished',
            'previousStartedAt' => 'Previous backup',
        ],
    ];

    /**
     * @return array{typeName: string, subject: string, description: string, contentHtml: string, contentPlain: string}
     */
    public static function get(string $eventName, string $language): array
    {
        $text = self::TEXTS[$eventName][$language];
        $greeting = self::LABELS[$language]['greeting'];
        $html = '';
        $plain = '';
        foreach (self::facts($text, $language) as $label => $value) {
            $html .= '<tr><td style="padding:2px 12px 2px 0;"><strong>' . $label . '</strong></td><td>' . $value . '</td></tr>' . "\n";
            $plain .= $label . ': ' . $value . "\n";
        }

        return [
            'typeName' => $text['typeName'],
            'subject' => str_replace('%percent%', self::PERCENT[$language], $text['subject']),
            'description' => $text['description'],
            'contentHtml' => '<div style="font-family:arial; font-size:12px;">' . "\n"
                . '<p>' . $greeting . '<br/>' . "\n" . str_replace('%name%', "{{ backupRepositoryName|e('html') }}", $text['intro']) . '</p>' . "\n"
                . '<table>' . "\n" . $html . '</table>' . "\n" . '</div>',
            'contentPlain' => $greeting . "\n\n" . str_replace('%name%', '{{ backupRepositoryName }}', $text['intro']) . "\n\n" . $plain,
        ];
    }

    /**
     * @param array<string, string> $text
     * @return array<string, string>
     */
    private static function facts(array $text, string $language): array
    {
        $labels = self::LABELS[$language];

        return [
            $labels['discrepancy'] => self::PERCENT[$language],
            $labels['threshold'] => '{{ threshold }} %',
            $text['previous'] => '{{ previousValueFormatted }}',
            $text['current'] => '{{ currentValueFormatted }}',
            $labels['previousStartedAt'] => "{{ previousStartedAt|date('d.m.Y H:i:s', 'UTC') }} UTC",
            $labels['startedAt'] => "{{ startedAt|date('d.m.Y H:i:s', 'UTC') }} UTC",
            $labels['finishedAt'] => "{{ finishedAt|date('d.m.Y H:i:s', 'UTC') }} UTC",
            $labels['source'] => "{{ source ? (" . $labels['sources'] . "[source]|default(source)) : '-' }}",
        ];
    }
}
