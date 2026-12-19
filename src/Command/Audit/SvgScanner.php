<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

/**
 * Finds JavaScript in SVG images.
 */
class SvgScanner implements FileScanner
{
    use ScriptDetectionTrait;

    public function extensions(): array
    {
        return ['.svg', '.svgz'];
    }

    public function mimetypes(): array
    {
        return ['image/svg+xml'];
    }

    public function isInline(\stdClass $file): bool
    {
        // Moodle forces the download of SVG files, except for SCORM content.
        return $file->component === 'mod_scorm' && $file->filearea === 'content';
    }

    public function scan(string $content, int $maxSize): array
    {
        // SVGZ is a gzipped SVG. The size is limited, as a small file can unpack to a huge one.
        if (str_starts_with($content, "\x1f\x8b")) {
            $content = @gzdecode($content, $maxSize);
            if ($content === false) {
                return ['unpack-failed'];
            }
        }
        if (trim($content) === '') {
            return [];
        }

        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        // No LIBXML_NOENT nor DTD loading: the file is not trusted.
        $loaded = $document->loadXML($content, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            // Browsers may run scripts before the point of the error, so search it as text.
            $content = $this->toUtf8($content);
            $found = array_keys($this->analyse($content));
            // Prefixed names, like <svg:script>.
            if (preg_match('~<[\w.-]+:script[\s/>]~i', $content)) {
                $found[] = 'script-tag';
            }

            return array_values(array_unique($found));
        }

        $found = [];
        foreach ($document->childNodes as $node) {
            if ($node instanceof \DOMProcessingInstruction && $node->target === 'xml-stylesheet'
                && preg_match('~xsl|javascript:|data:~i', $node->data)) {
                $found['stylesheet'] = true;
            }
        }
        // Entities can hide markup. Plain text entities are common in files of drawing programs.
        if (preg_match('~<!ENTITY[^>]*?(["\'])(?:(?!\1).)*?(?:<|&#|javascript:)~is', (string) $document->doctype?->internalSubset)) {
            $found['entity-markup'] = true;
        }

        $found += $this->analyseElements($document);
        foreach ($document->getElementsByTagName('*') as $element) {
            // Animations can set a handler or a link after the file is loaded.
            if ($element->hasAttribute('attributeName')) {
                $target = strtolower($element->getAttribute('attributeName'));
                if (str_starts_with($target, 'on')) {
                    $found['event-handler'] = true;
                } else if (str_ends_with($target, 'href')) {
                    foreach (['to', 'from', 'by', 'values'] as $name) {
                        foreach (explode(';', $element->getAttribute($name)) as $value) {
                            if ($this->isScriptUrl($value)) {
                                $found['script-url'] = true;
                            }
                        }
                    }
                }
            }
        }

        return array_keys($found);
    }
}
