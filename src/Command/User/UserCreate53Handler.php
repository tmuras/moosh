<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\User;

/**
 * user:create implementation for Moodle 5.3, where user_create_user() is deprecated.
 */
class UserCreate53Handler extends UserCreate52Handler
{
    protected function createUser(\stdClass $user): int
    {
        return \core\user::create_user($user);
    }
}
