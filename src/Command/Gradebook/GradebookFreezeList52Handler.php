<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Gradebook;

use Moosh2\Command\BaseHandler;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * gradebook:freeze-list implementation for Moodle 5.2+.
 */
class GradebookFreezeList52Handler extends BaseHandler
{
    use GradebookFreezeTrait;

    public function configureCommand(Command $command): void
    {
        $command->addOption('id-only', 'i', InputOption::VALUE_NONE, 'Display course IDs only');

        $command->addExampleUsage('List courses with frozen gradebooks', '');
        $command->addExampleUsage('Export the list to a CSV file', '-o csv > frozen.csv');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        // The setting may outlive a deleted course.
        $rows = [];
        foreach ($this->getFrozenCourses() as $courseId => $version) {
            $course = $DB->get_record('course', ['id' => $courseId], 'id, shortname, fullname, visible');
            if (!$course) {
                continue;
            }
            $penalised = $DB->count_records_sql(
                'SELECT COUNT(g.id)
                   FROM {grade_grades} g
                   JOIN {grade_items} i ON i.id = g.itemid
                  WHERE i.courseid = ? AND g.deductedmark > 0',
                [$courseId],
            );
            $rows[] = [$courseId, $course->shortname, $course->fullname, $course->visible ? 'yes' : 'no', $version, $penalised];
        }

        if ($input->getOption('id-only')) {
            $output->writeln(implode(' ', array_column($rows, 0)));
            return Command::SUCCESS;
        }

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(
            ['courseid', 'shortname', 'fullname', 'visible', 'calculation version', 'penalised grades'],
            $rows,
        );

        return Command::SUCCESS;
    }
}
