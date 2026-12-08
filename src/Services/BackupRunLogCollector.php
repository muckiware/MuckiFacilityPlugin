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
namespace MuckiFacilityPlugin\Services;

use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Psr\Log\LogLevel;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Logger of all plugin services. Forwards every record unchanged to the shop logger and, between start() and
 * stop() of a backup run (BackupExecution), keeps the records from level error upwards for the summary of the
 * backup result mail. Stateful: a long-running messenger worker reuses it, start() clears the previous run.
 */
class BackupRunLogCollector implements LoggerInterface, ResetInterface
{
    use LoggerTrait;

    public const MAX_SUMMARY_LENGTH = 20000;
    public const TRUNCATED_MARKER = "\n[truncated]";

    private const COLLECTED_LEVELS = [LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY];

    protected bool $collecting = false;

    /**
     * @var array<int, string>
     */
    protected array $entries = [];

    public function __construct(protected LoggerInterface $inner)
    {
    }

    /**
     * @param mixed $level
     * @param array<mixed> $context
     */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->inner->log($level, $message, $context);

        if ($this->collecting && in_array($level, self::COLLECTED_LEVELS, true)) {
            $this->entries[] = sprintf('[%s] %s: %s', date('Y-m-d H:i:s'), strtoupper((string) $level), (string) $message);
        }
    }

    public function start(): void
    {
        $this->entries = [];
        $this->collecting = true;
    }

    public function stop(): void
    {
        $this->collecting = false;
    }

    public function reset(): void
    {
        $this->stop();
        $this->entries = [];
    }

    public function getCollectedErrors(string ...$secrets): string
    {
        return self::limit(implode("\n\n", $this->entries), ...$secrets);
    }

    /**
     * Masks secrets, scrubs invalid UTF-8 (raw process output) and cuts the text to MAX_SUMMARY_LENGTH.
     */
    public static function limit(string $text, string ...$secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }
        $text = mb_scrub($text, 'UTF-8');
        if (mb_strlen($text, 'UTF-8') <= self::MAX_SUMMARY_LENGTH) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_SUMMARY_LENGTH, 'UTF-8') . self::TRUNCATED_MARKER;
    }
}
