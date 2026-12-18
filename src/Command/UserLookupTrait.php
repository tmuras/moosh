<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command;

/**
 * Shared helper for finding a user given by username or ID.
 */
trait UserLookupTrait
{
    /**
     * Find exactly one, not deleted user.
     *
     * @throws \RuntimeException When the user can not be identified.
     */
    private function lookupUser(?string $username, ?string $userid): \stdClass
    {
        global $DB;

        if ($username !== null && $userid !== null) {
            throw new \RuntimeException('Use either a username or a user ID, not both.');
        }

        if ($userid !== null) {
            $user = ctype_digit($userid) ? $DB->get_record('user', ['id' => $userid, 'deleted' => 0]) : false;
            if (!$user) {
                throw new \RuntimeException("User with ID '$userid' not found.");
            }
            return $user;
        }

        $users = $DB->get_records('user', ['username' => (string) $username, 'deleted' => 0]);
        if (count($users) === 0) {
            throw new \RuntimeException("User '$username' not found.");
        }
        if (count($users) > 1) {
            throw new \RuntimeException("Username '$username' is ambiguous, use a user ID instead.");
        }

        return reset($users);
    }
}
