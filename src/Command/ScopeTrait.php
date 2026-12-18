<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command;

/**
 * Shared helpers for the scopes of the Moodle REST API (Moodle 5.3+).
 */
trait ScopeTrait
{
    /**
     * The REST API and the OAuth 2 server need packages that are not a part of the Moodle code.
     */
    private function requireComposerPackages(): void
    {
        try {
            $installed = \core\di::get(\core\composer::class)->get_package_status('league/oauth2-server')->installed;
        } catch (\Throwable) {
            $installed = false;
        }
        if (!$installed) {
            throw new \RuntimeException(
                'The Moodle Composer packages are not installed. Run "composer install --no-dev" in the Moodle directory.',
            );
        }
    }

    /**
     * @return array<string, object> Scopes known to this Moodle, keyed by identifier.
     */
    private function getAvailableScopes(): array
    {
        $this->requireComposerPackages();

        $scopes = \core\di::get(\core\router\scope\util::class)->get_all_scopes();
        ksort($scopes);

        return $scopes;
    }

    /**
     * Read scopes from a repeatable option. Each value may hold several scopes separated
     * with a comma or a space.
     *
     * @param string[] $values
     * @return string[]
     * @throws \RuntimeException When a scope is unknown.
     */
    private function parseScopes(array $values): array
    {
        $scopes = array_values(array_unique(
            preg_split('/[\s,]+/', implode(' ', $values), -1, PREG_SPLIT_NO_EMPTY),
        ));
        $unknown = array_diff($scopes, array_keys($this->getAvailableScopes()));
        if ($unknown !== []) {
            throw new \RuntimeException(
                'Unknown scope(s): ' . implode(', ', $unknown) . '. Run apitoken:scope-list to see the available ones.',
            );
        }

        return $scopes;
    }
}
