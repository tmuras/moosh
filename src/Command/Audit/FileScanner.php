<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

/**
 * Checks one type of file for audit:data. Add an implementation for each new file type.
 */
interface FileScanner
{
    /** @return string[] Lower case file name endings of this type, with the dot. */
    public function extensions(): array;

    /** @return string[] MIME types of this type of file. */
    public function mimetypes(): array;

    /** Whether the browser displays the file from the given record, instead of downloading it. */
    public function isInline(\stdClass $file): bool;

    /** @return string[] Types of the findings, empty when the content is not suspicious. */
    public function scan(string $content, int $maxSize): array;
}
