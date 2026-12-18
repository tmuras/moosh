<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\User;

/**
 * user:delete implementation for Moodle 5.3, where user_delete_user() is deprecated.
 */
class UserDelete53Handler extends UserDelete52Handler
{
    protected function deleteUser(\stdClass $user): void
    {
        \core\user::delete_user($user);
    }
}
