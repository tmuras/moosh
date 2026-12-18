<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Ai;

use core_ai\provider;

/**
 * Shared helpers for the ai:provider-* commands.
 */
trait AiProviderTrait
{
    private const ACTION_PREFIX = 'core_ai\\aiactions\\';

    private function getManager(): \core_ai\manager
    {
        return \core\di::get(\core_ai\manager::class);
    }

    /**
     * @throws \RuntimeException When there is no such instance.
     */
    private function lookupProvider(string $id): provider
    {
        $instances = ctype_digit($id) ? $this->getManager()->get_provider_instances(['id' => (int) $id]) : [];
        if ($instances === []) {
            throw new \RuntimeException("AI provider instance with ID '$id' not found.");
        }

        return reset($instances);
    }

    /**
     * Names of the settings that the configuration form of the plugin would accept.
     *
     * @return string[]
     */
    private function getSettingNames(string $component): array
    {
        global $CFG;
        require_once $CFG->libdir . '/formslib.php';

        $form = new \MoodleQuickForm('moosh', 'post', '');
        \core\di::get(\core\hook\manager::class)->dispatch(
            new \core_ai\hook\after_ai_provider_form_hook($form, $component),
        );

        return [
            ...array_values(array_filter(
                array_keys($form->_elementIndex),
                fn(string|int $name): bool => $name !== '' && !is_int($name) && $form->getElementType($name) !== 'header',
            )),
            'enableglobalratelimit',
            'globalratelimit',
            'enableuserratelimit',
            'userratelimit',
        ];
    }

    /**
     * Read --setting and --apikey options.
     *
     * @param string[] $settings Values in the format name=value.
     * @return array<string, string>
     * @throws \RuntimeException When a setting is invalid.
     */
    private function parseSettings(string $component, array $settings, ?string $apikey): array
    {
        $known = $this->getSettingNames($component);
        $result = [];
        if ($apikey !== null) {
            $settings[] = 'apikey=' . ($apikey === '-' ? trim((string) stream_get_contents(STDIN)) : $apikey);
        }
        foreach ($settings as $setting) {
            [$name, $value] = explode('=', $setting, 2) + [1 => null];
            if ($value === null) {
                // Do not repeat the value, it may be a secret.
                throw new \RuntimeException('Invalid --setting, the expected format is name=value.');
            }
            if (!in_array($name, $known, true)) {
                throw new \RuntimeException("Unknown setting '$name' for $component. Available: " . implode(', ', $known) . '.');
            }
            $result[$name] = $value;
        }
        if (array_key_exists('apikey', $result) && $result['apikey'] === '') {
            throw new \RuntimeException('The API key is empty.');
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $config
     * @param bool $shorten Shorten long texts, e.g. system instructions, so that they fit in a table.
     */
    private function describeConfig(array $config, bool $shorten = false): string
    {
        $result = [];
        foreach ($config as $name => $value) {
            if (in_array($name, ['aiprovider', 'name', 'id', 'returnurl', 'updateandreturn'], true) || $value === '' || $value === null) {
                continue;
            }
            $secret = preg_match('/key|secret|password|token/i', (string) $name) === 1;
            $text = is_scalar($value) ? (string) $value : json_encode($value);
            if ($shorten) {
                $text = mb_strimwidth(preg_replace('/\s+/', ' ', $text), 0, 60, '…');
            }
            $result[] = "$name=" . ($secret ? '********' : $text);
        }

        return implode(', ', $result);
    }
}
