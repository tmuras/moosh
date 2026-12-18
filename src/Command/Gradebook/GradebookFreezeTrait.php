<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Gradebook;

/**
 * Shared helper for courses with frozen gradebook calculations.
 *
 * Moodle keeps the freeze as a core setting gradebook_calculations_freeze_<courseid>, with the version
 * of the calculations to be used as the value.
 */
trait GradebookFreezeTrait
{
    private const FREEZE_PREFIX = 'gradebook_calculations_freeze_';

    /**
     * @return array<int, int> Frozen calculation version, keyed by course ID.
     */
    private function getFrozenCourses(): array
    {
        global $DB;

        $frozen = [];
        $settings = $DB->get_records_select_menu(
            'config',
            $DB->sql_like('name', '?'),
            [$DB->sql_like_escape(self::FREEZE_PREFIX) . '%'],
            '',
            'name, value',
        );
        foreach ($settings as $name => $value) {
            $courseId = substr($name, strlen(self::FREEZE_PREFIX));
            if (ctype_digit($courseId) && $value) {
                $frozen[(int) $courseId] = (int) $value;
            }
        }
        ksort($frozen);

        return $frozen;
    }
}
