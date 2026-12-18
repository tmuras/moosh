<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Outcome;

use Moosh2\Command\BaseHandler;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * outcome:list implementation for Moodle 5.3.
 */
class OutcomeList53Handler extends BaseHandler
{
    use OutcomeTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addOption('courseid', null, InputOption::VALUE_REQUIRED, 'Only outcomes available in this course')
            ->addOption('cmid', null, InputOption::VALUE_REQUIRED, 'Only outcomes mapped to this activity')
            ->addOption('id-only', 'i', InputOption::VALUE_NONE, 'Display outcome IDs only');

        $command->addExampleUsage('List all the outcomes', '');
        $command->addExampleUsage('List outcomes mapped to an activity', '--cmid=12');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $this->loadOutcomeLibrary($output);

        // Activities linked with outcomes: with a scale (grade items) and without a scale.
        $mapping = "SELECT gi.outcomeid, cm.id AS cmid
                      FROM {grade_items} gi
                      JOIN {modules} m ON m.name = gi.itemmodule
                      JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = gi.iteminstance
                     WHERE gi.itemtype = 'mod' AND gi.outcomeid IS NOT NULL
                     UNION
                    SELECT goc.outcomeid, gom.cmid
                      FROM {grade_outcomes_modules} gom
                      JOIN {grade_outcomes_courses} goc ON goc.id = gom.outcomecourseid";

        $where = ['1 = 1'];
        $params = [];
        foreach (['courseid', 'cmid'] as $option) {
            $value = $input->getOption($option);
            if ($value === null) {
                continue;
            }
            $table = $option === 'cmid' ? 'course_modules' : 'course';
            if (!ctype_digit($value) || !$DB->record_exists($table, ['id' => $value])) {
                $output->writeln('<error>' . ($option === 'cmid' ? 'Activity' : 'Course') . " with ID '$value' not found.</error>");
                return Command::FAILURE;
            }
            $where[] = $option === 'cmid'
                ? "EXISTS (SELECT 1 FROM ($mapping) mc WHERE mc.outcomeid = o.id AND mc.cmid = :cmid)"
                : 'EXISTS (SELECT 1 FROM {grade_outcomes_courses} oc WHERE oc.outcomeid = o.id AND oc.courseid = :courseid)';
            $params[$option] = $value;
        }

        $outcomes = $DB->get_records_sql(
            "SELECT o.id, o.shortname, o.fullname, o.courseid, c.shortname AS course, s.name AS scale,
                    (SELECT COUNT(1) FROM ($mapping) ma WHERE ma.outcomeid = o.id) AS activities
               FROM {grade_outcomes} o
          LEFT JOIN {course} c ON c.id = o.courseid
          LEFT JOIN {scale} s ON s.id = o.scaleid
              WHERE " . implode(' AND ', $where) . '
           ORDER BY o.id',
            $params,
        );

        if ($input->getOption('id-only')) {
            $output->writeln(implode(' ', array_keys($outcomes)));
            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($outcomes as $outcome) {
            $rows[] = [
                $outcome->id,
                $outcome->shortname,
                $outcome->fullname,
                $outcome->courseid ? "{$outcome->course} (ID={$outcome->courseid})" : 'site',
                $outcome->scale ?? '',
                $outcome->activities,
            ];
        }
        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(['id', 'shortname', 'fullname', 'defined in', 'scale', 'activities'], $rows);

        return Command::SUCCESS;
    }
}
