<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

/**
 * Finding JavaScript in text containing markup.
 */
trait ScriptDetectionTrait
{
    /**
     * Find JavaScript in one value.
     *
     * @return array<string, int> Offset of the first occurrence, by type of the finding.
     */
    private function analyse(string $value): array
    {
        $found = [];

        preg_match_all(
            // A quote starts a quoted value only after "=", elsewhere browsers read it as any other character.
            '~<([a-z][^\s/<>]*)((?:=\s*+(?:"[^"]*+"|\'[^\']*+\')|=|[^=<>])*+)~i',
            $value,
            $tags,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );
        foreach ($tags as $tag) {
            $offset = $tag[0][1];
            if (strcasecmp($tag[1][0], 'script') === 0) {
                $found['script-tag'] ??= $offset;
            }
            preg_match_all(
                '~([^\s/=<>]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?~',
                $tag[2][0],
                $attributes,
                PREG_SET_ORDER,
            );
            foreach ($attributes as $attribute) {
                $name = strtolower($attribute[1]);
                if (!isset($attribute[2])) {
                    continue;
                }
                if (preg_match('~^on[a-z]+$~', $name)) {
                    $found['event-handler'] ??= $offset;
                } else if ($name === 'srcdoc') {
                    $found['srcdoc'] ??= $offset;
                } else if (in_array($name, ['href', 'src', 'action', 'formaction', 'data', 'xlink:href', 'poster', 'background'], true) && $this->isScriptUrl(trim($attribute[2], '"\''))) {
                    $found['script-url'] ??= $offset;
                }
            }
        }

        // Markdown link: [text](javascript:...)
        if (preg_match('~\]\(\s*(?:javascript|vbscript|data:text/html)~i', $value, $match, PREG_OFFSET_CAPTURE)) {
            $found['script-url'] ??= $match[0][1];
        }
        // A link stored on its own, e.g. in a URL column. It has to look like code,
        // otherwise a title like "JavaScript: the basics" would match.
        if ($this->isScriptUrl($value) && preg_match('~[(=`<]~', $value)) {
            $found['script-url'] ??= 0;
        }

        return $found;
    }

    /**
     * Find JavaScript in the elements of a parsed document.
     *
     * @return array<string, true> Keyed by the type of the finding.
     */
    private function analyseElements(\DOMDocument $document): array
    {
        $found = [];
        foreach ($document->getElementsByTagName('*') as $element) {
            $tag = strtolower($element->localName ?? $element->nodeName);
            if ($tag === 'script' || str_ends_with($tag, ':script')) {
                $found['script-tag'] = true;
            }
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->localName ?? $attribute->nodeName);
                if (preg_match('~^on[a-z]+$~', $name)) {
                    $found['event-handler'] = true;
                } else if ($name === 'srcdoc') {
                    $found['srcdoc'] = true;
                } else if (in_array($name, ['href', 'xlink:href', 'src', 'action', 'formaction', 'data'], true)
                    && $this->isScriptUrl($attribute->value)) {
                    $found['script-url'] = true;
                }
            }
        }

        return $found;
    }

    private function toUtf8(string $content): string
    {
        return preg_match('~^(\xff\xfe|\xfe\xff)~', $content) ? mb_convert_encoding($content, 'UTF-8', 'UTF-16') : $content;
    }

    private function isScriptUrl(string $url): bool
    {
        // Browsers decode entities and ignore white space and control characters inside the scheme.
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = preg_replace('~[\x00-\x20]+~', '', $url);

        return preg_match('~^(?:javascript:(?!(?:void\((?:0)?\))?;?$)|vbscript:|data:text/html)~i', $url) === 1;
    }
}
