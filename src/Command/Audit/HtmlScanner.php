<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

/**
 * Finds JavaScript in HTML files.
 */
class HtmlScanner implements FileScanner
{
    use ScriptDetectionTrait;

    /**
     * File areas which Moodle always makes the browser download, by component. Null means all the areas.
     * Everything else is treated as displayed in the browser.
     */
    private const array DOWNLOAD_ONLY = [
        'blog' => null,
        'mod_forum' => ['post', 'attachment'],
        'mod_data' => ['content'],
        'mod_glossary' => ['entry', 'attachment'],
        'mod_workshop' => ['submission_content', 'submission_attachment', 'overallfeedback_content', 'overallfeedback_attachment'],
        'user' => ['private', 'profile', 'backup', 'draft'],
        'tag' => ['description'],
        'badges' => ['userbadge'],
        'contentbank' => ['public'],
    ];

    public function extensions(): array
    {
        return ['.html', '.htm', '.xhtml', '.xht'];
    }

    public function mimetypes(): array
    {
        return ['text/html', 'application/xhtml+xml'];
    }

    public function isInline(\stdClass $file): bool
    {
        // Submissions and feedback of the assignment plugins.
        if (preg_match('~^assign(submission|feedback)_~', $file->component)) {
            return false;
        }
        if (!array_key_exists($file->component, self::DOWNLOAD_ONLY)) {
            return true;
        }
        $areas = self::DOWNLOAD_ONLY[$file->component];

        return $areas !== null && !in_array($file->filearea, $areas, true);
    }

    public function scan(string $content, int $maxSize): array
    {
        if (trim($content) === '') {
            return [];
        }
        $content = $this->toUtf8($content);

        // Two ways of reading, as neither sees everything a browser does: a search of the text...
        $found = array_fill_keys(array_keys($this->analyse($content)), true);

        // ...and a parser, which copes with broken markup.
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        if ($document->loadHTML('<?xml encoding="UTF-8">' . $content, LIBXML_NONET)) {
            $found += $this->analyseElements($document);
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return array_keys($found);
    }
}
