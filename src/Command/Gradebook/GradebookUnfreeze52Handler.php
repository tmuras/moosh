<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Gradebook;

use Moosh2\Command\BaseHandler;
use Moosh2\Output\VerboseLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * gradebook:unfreeze implementation for Moodle 5.2+.
 */
class GradebookUnfreeze52Handler extends BaseHandler
{
    use GradebookFreezeTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('courseid', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Course ID(s) to unfreeze')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Unfreeze all the frozen courses');

        $command->addExampleUsage('Dry run — show what would be done', '5');
        $command->addExampleUsage('Unfreeze and regrade two courses', '5 6 --run');
        $command->addExampleUsage('Unfreeze and regrade all the frozen courses', '--all --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $CFG, $DB;

        $verbose = new VerboseLogger($output);
        require_once $CFG->libdir . '/gradelib.php';

        $ids = $input->getArgument('courseid');
        $all = $input->getOption('all');
        if ($all === ($ids !== [])) {
            $output->writeln('<error>Give either course IDs or --all.</error>');
            return Command::FAILURE;
        }

        $frozen = $this->getFrozenCourses();
        $courses = [];
        foreach ($all ? array_keys($frozen) : $ids as $id) {
            $course = ctype_digit((string) $id) ? $DB->get_record('course', ['id' => $id], 'id, shortname') : false;
            if (!$course) {
                if ($all) {
                    continue; // Left over after a deleted course.
                }
                $output->writeln("<error>Course with ID '$id' not found.</error>");
                return Command::FAILURE;
            }
            if (!isset($frozen[$course->id])) {
                $output->writeln("<error>Gradebook of course \"{$course->shortname}\" (ID={$course->id}) is not frozen.</error>");
                return Command::FAILURE;
            }
            $courses[$course->id] = $course;
        }

        if ($courses === []) {
            $output->writeln('No frozen gradebooks found.');
            return Command::SUCCESS;
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — gradebooks of the following courses would be unfrozen and regraded (use --run to execute):</info>');
            foreach ($courses as $course) {
                $output->writeln("  ID={$course->id}, shortname=\"{$course->shortname}\"");
            }
            $output->writeln('<comment>Existing grades may change and this can not be reverted.</comment>');
            return Command::SUCCESS;
        }

        $failed = false;
        foreach ($courses as $course) {
            $courseId = (int) $course->id;
            $verbose->step("Unfreezing course $courseId");
            $before = $this->getFinalGrades($courseId);

            // The same steps as in print_natural_aggregation_upgrade_notice() of grade/lib.php.
            // The repair exists only in Moodle 5.3+.
            if (method_exists(\core_grades\penalty_manager::class, 'repair_penalised_rawgrade')) {
                \core_grades\penalty_manager::repair_penalised_rawgrade($courseId);
            }
            $DB->set_field('grade_items', 'needsupdate', 1, ['courseid' => $courseId]);
            unset_config(self::FREEZE_PREFIX . $courseId);
            $result = grade_regrade_final_grades($courseId);

            $after = $this->getFinalGrades($courseId);
            $changed = 0;
            foreach ($before + $after as $id => $unused) {
                if (grade_floats_different($before[$id] ?? null, $after[$id] ?? null)) {
                    $changed++;
                }
            }

            $output->writeln("Unfrozen gradebook of course \"{$course->shortname}\" (ID=$courseId), grades changed: $changed.");
            if ($result !== true) {
                $failed = true;
                $output->writeln('<error>Regrading finished with errors: ' . implode('; ', (array) $result) . '</error>');
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @return array<int, string|null> Final grades of the course, keyed by grade ID.
     */
    private function getFinalGrades(int $courseId): array
    {
        global $DB;

        return $DB->get_records_sql_menu(
            'SELECT g.id, g.finalgrade
               FROM {grade_grades} g
               JOIN {grade_items} i ON i.id = g.itemid
              WHERE i.courseid = ?',
            [$courseId],
        );
    }
}
