<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Outcome;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shared helpers for the outcome:* commands.
 */
trait OutcomeTrait
{
    private function loadOutcomeLibrary(OutputInterface $output): void
    {
        global $CFG;

        require_once $CFG->libdir . '/gradelib.php';
        require_once $CFG->libdir . '/grade/grade_outcome.php';
        require_once $CFG->libdir . '/grade/grade_scale.php';

        if (empty($CFG->enableoutcomes)) {
            $stderr = $output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $stderr->writeln('<comment>Outcomes are disabled in Moodle, enable them with: moosh config:set enableoutcomes 1 --run</comment>');
        }
    }

    /**
     * @throws \RuntimeException When the course does not exist.
     */
    private function lookupCourse(string $id): \stdClass
    {
        global $DB;

        $course = ctype_digit($id) && (int) $id !== SITEID ? $DB->get_record('course', ['id' => $id]) : false;
        if (!$course) {
            throw new \RuntimeException("Course with ID '$id' not found.");
        }

        return $course;
    }

    private function outcomeExists(string $shortname, ?int $courseId): bool
    {
        global $DB;

        return $DB->record_exists('grade_outcomes', ['shortname' => $shortname, 'courseid' => $courseId]);
    }

    private function createOutcome(string $name, string $shortname, string $description, ?int $scaleId, ?int $courseId): int
    {
        $outcome = new \grade_outcome();
        $outcome->courseid = $courseId;
        $outcome->fullname = $name;
        $outcome->shortname = $shortname;
        $outcome->scaleid = $scaleId;
        $outcome->description = $description;
        $outcome->descriptionformat = FORMAT_HTML;

        return (int) $outcome->insert('moosh');
    }
}
