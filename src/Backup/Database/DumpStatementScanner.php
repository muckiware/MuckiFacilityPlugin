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
namespace MuckiFacilityPlugin\Backup\Database;

/**
 * Finds the end of a statement inside a "DELIMITER ;;" block of a mysqldump file, line by line, the way the mysql
 * client does: ";;" only ends a statement outside of quotes ('...', "...", `...`) and comments.
 *
 * - backslash escapes inside '...' and "...", unless the statement was created under sql_mode NO_BACKSLASH_ESCAPES
 *   (setBackslashEscapes(false)); doubled quote characters simply close and reopen the quote
 * - plain comments (/* ... *\/, "-- ", #) are opaque
 * - versioned comments (/*!50003 ... *\/, /*M!... *\/) are transparent: their content is SQL, so quotes are tracked
 *
 * Not a service: a new instance is used per filter run, it is stateful.
 */
class DumpStatementScanner
{
    protected const DELIMITER = ';;';
    protected const COMMENT_NONE = '';
    protected const COMMENT_BLOCK = 'block';
    protected const COMMENT_LINE = 'line';

    protected string $quote = '';

    protected string $comment = self::COMMENT_NONE;

    protected bool $innerDelimiter = false;

    protected bool $backslashEscapes = true;

    /**
     * Starts a new statement.
     */
    public function reset(): void
    {
        $this->quote = '';
        $this->comment = self::COMMENT_NONE;
        $this->innerDelimiter = false;
    }

    /**
     * Whether a backslash escapes the next character inside '...' and "..." (false under sql_mode
     * NO_BACKSLASH_ESCAPES). Kept across reset(), the caller sets it per statement.
     */
    public function setBackslashEscapes(bool $backslashEscapes): void
    {
        $this->backslashEscapes = $backslashEscapes;
    }

    /**
     * Scans one line (including its line ending) and returns true if the statement ends with this line, i.e. the
     * line ends with ";;" and that ";;" is outside of quotes and comments. The caller resets the scanner afterwards.
     */
    public function scanLine(string $line): bool
    {
        $bare = rtrim($line, "\r\n");
        $endsWithDelimiter = str_ends_with($bare, self::DELIMITER);
        $stop = $endsWithDelimiter ? strlen($bare) - strlen(self::DELIMITER) : strlen($line);

        $position = $this->scan($line, 0, $stop);
        $ended = $endsWithDelimiter && $this->quote === '' && $this->comment === self::COMMENT_NONE;
        // the rest is the closing ";;" (or a quoted/commented one) plus the line ending: never an inner delimiter
        $innerDelimiter = $this->innerDelimiter;
        $this->scan($line, $position, strlen($line));
        $this->innerDelimiter = $innerDelimiter;

        return $ended;
    }

    /**
     * True if the current statement contains an unquoted ";;" before the end of a line. The mysql client would split
     * the statement there, so such a statement must not be removed.
     */
    public function hasInnerDelimiter(): bool
    {
        return $this->innerDelimiter;
    }

    /**
     * Scans $text from $from up to (excluding) $to, characters after $to are only used for look-ahead.
     * Returns the position where scanning stopped (may exceed $to by one if a two-character token straddles it).
     */
    protected function scan(string $text, int $from, int $to): int
    {
        $i = $from;
        while ($i < $to) {
            if ($this->comment === self::COMMENT_LINE) {
                $newline = strpos($text, "\n", $i);
                if ($newline === false || $newline >= $to) {
                    return $to;
                }
                $this->comment = self::COMMENT_NONE;
                $i = $newline + 1;
                continue;
            }
            if ($this->comment === self::COMMENT_BLOCK) {
                $end = strpos($text, '*/', $i);
                if ($end === false || $end + 2 > $to) {
                    return $to;
                }
                $this->comment = self::COMMENT_NONE;
                $i = $end + 2;
                continue;
            }
            $i = $this->quote !== '' ? $this->scanQuoted($text, $i, $to) : $this->scanCode($text, $i, $to);
        }

        return $i;
    }

    protected function scanQuoted(string $text, int $i, int $to): int
    {
        $mask = $this->quote === '`' || !$this->backslashEscapes ? $this->quote : $this->quote . '\\';
        $i += strcspn($text, $mask, $i, $to - $i);
        if ($i >= $to) {
            return $to;
        }
        if ($text[$i] === '\\') {
            return $i + 2;
        }
        $this->quote = '';

        return $i + 1;
    }

    protected function scanCode(string $text, int $i, int $to): int
    {
        $i += strcspn($text, "'\"`#-/;", $i, $to - $i);
        if ($i >= $to) {
            return $to;
        }

        $char = $text[$i];
        $next = $text[$i + 1] ?? '';
        if ($char === "'" || $char === '"' || $char === '`') {
            $this->quote = $char;

            return $i + 1;
        }
        if ($char === '#') {
            $this->comment = self::COMMENT_LINE;

            return $i + 1;
        }
        if ($char === '-' && $next === '-' && $this->isCommentDashEnd($text[$i + 2] ?? '')) {
            $this->comment = self::COMMENT_LINE;

            return $i + 2;
        }
        if ($char === '/' && $next === '*') {
            if (!$this->isVersionedComment($text, $i)) {
                $this->comment = self::COMMENT_BLOCK;
            }

            return $i + 2;
        }
        if ($char === ';' && $next === ';') {
            $this->innerDelimiter = true;

            return $i + 2;
        }

        return $i + 1;
    }

    protected function isCommentDashEnd(string $char): bool
    {
        return $char === '' || ctype_space($char) || ctype_cntrl($char);
    }

    protected function isVersionedComment(string $text, int $i): bool
    {
        return ($text[$i + 2] ?? '') === '!' || substr($text, $i + 2, 2) === 'M!';
    }
}
