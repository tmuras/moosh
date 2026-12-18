<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command;

/**
 * Shared helper for reading dates given on the command line.
 */
trait TimeParserTrait
{
    /**
     * Convert a Unix timestamp or any date understood by PHP to a timestamp.
     *
     * @throws \RuntimeException When the value is not a date.
     */
    private function parseTime(string $value, string $name): int
    {
        $value = trim($value);
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $time = $value === '' ? false : strtotime($value);
        if ($time === false) {
            throw new \RuntimeException("Invalid date '$value' for $name.");
        }

        return $time;
    }

    private function formatTime(int|string|null $time, string $empty = '-'): string
    {
        return $time ? date('Y-m-d H:i:s', (int) $time) : $empty;
    }
}
