<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Override;

use Moosh2\Output\ResultFormatter;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * override:list implementation for Moodle 5.2+.
 */
class OverrideList52Handler extends BaseHandler
{
    use OverrideTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('cmid', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Course module ID(s) of assignments or quizzes')
            ->addOption('courseid', null, InputOption::VALUE_REQUIRED, 'List overrides of all the assignments and quizzes in the course')
            ->addOption('id-only', 'i', InputOption::VALUE_NONE, 'Display override IDs only');

        $command->addExampleUsage('List overrides of an activity', '12');
        $command->addExampleUsage('List all the overrides in a course', '--courseid=3');
        $command->addExampleUsage('Export overrides of a course to CSV', '--courseid=3 -o csv > overrides.csv');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $cmids = $input->getArgument('cmid');
        $courseId = $input->getOption('courseid');

        try {
            if (($courseId === null) === ($cmids === [])) {
                throw new \RuntimeException('Give either course module IDs or --courseid.');
            }
            if ($courseId !== null) {
                if (!ctype_digit($courseId) || !$DB->record_exists('course', ['id' => $courseId])) {
                    throw new \RuntimeException("Course with ID '$courseId' not found.");
                }
                $cmids = $DB->get_fieldset_sql(
                    "SELECT cm.id
                       FROM {course_modules} cm
                       JOIN {modules} m ON m.id = cm.module
                      WHERE cm.course = ? AND m.name IN ('assign', 'quiz') AND cm.deletioninprogress = 0
                   ORDER BY cm.id",
                    [$courseId],
                );
            }
            $activities = array_map($this->loadActivity(...), $cmids);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $rows = [];
        foreach ($activities as $activity) {
            foreach ($this->getOverrides($activity) as $override) {
                $settings = [];
                foreach (array_keys(self::FIELDS['quiz']) as $name) {
                    $field = $activity->fields[$name] ?? null;
                    $settings[] = $field ? $this->formatSetting($name, $override->$field) : '';
                }
                $rows[] = [
                    $override->id,
                    $activity->cm->id,
                    $activity->cm->modname,
                    $activity->cm->name,
                    $override->groupid ? 'group' : 'user',
                    $override->groupid ?: $override->userid,
                    $override->groupid
                        ? groups_get_group_name($override->groupid)
                        : $DB->get_field('user', 'username', ['id' => $override->userid]),
                    ...$settings,
                    $override->reason ?? '',
                ];
            }
        }

        if ($input->getOption('id-only')) {
            $output->writeln(implode(' ', array_column($rows, 0)));
            return Command::SUCCESS;
        }

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(
            ['id', 'cmid', 'type', 'activity', 'for', 'for id', 'for name', ...array_keys(self::FIELDS['quiz']), 'reason'],
            $rows,
        );

        return Command::SUCCESS;
    }
}
