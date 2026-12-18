<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\OauthClient;

use Moosh2\Command\ScopeTrait;
use core\oauth2\server\client_manager;

/**
 * Shared helpers for the oauthclient:* commands.
 */
trait OauthClientTrait
{
    use ScopeTrait;

    private function getClientManager(): client_manager
    {
        $this->requireComposerPackages();

        return \core\di::get(client_manager::class);
    }

    /**
     * Find a client by its numeric ID or by its client identifier.
     *
     * @throws \RuntimeException When there is no such client.
     */
    private function lookupClient(string $client): \stdClass
    {
        global $DB;

        $record = $DB->get_record('oauth2_server_clients', ['clientidentifier' => $client]);
        if (!$record && ctype_digit($client) && strlen($client) < 19) {
            $record = $DB->get_record('oauth2_server_clients', ['id' => $client]);
        }
        if (!$record) {
            throw new \RuntimeException("OAuth 2 client '$client' not found.");
        }

        return $record;
    }
}
