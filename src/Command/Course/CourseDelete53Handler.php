<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Course;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * course:delete implementation for Moodle 5.3, where delete_course() may only schedule the deletion.
 */
class CourseDelete53Handler extends CourseDelete52Handler
{
    public function configureCommand(Command $command): void
    {
        parent::configureCommand($command);

        $command->addOption(
            'async',
            null,
            InputOption::VALUE_NONE,
            'Let cron delete the courses in the background. Requires the "Delete courses asynchronously" setting (Moodle 5.3+)',
        );

        $command->addExampleUsage('Schedule the deletion to be done by cron', '5 --async --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('async') && !get_config('moodlecourse', 'enablecourseasyncdeletion')) {
            $output->writeln('<error>Asynchronous course deletion is disabled in Moodle. Enable it with: '
                . 'moosh config:set enablecourseasyncdeletion 1 --plugin=moodlecourse --run</error>');
            return Command::FAILURE;
        }

        return parent::handle($input, $output);
    }

    protected function deleteCourse(\stdClass $course, InputInterface $input): bool
    {
        return delete_course($course, true, $input->getOption('async'));
    }

    protected function getSuccessMessage(\stdClass $course, InputInterface $input): string
    {
        if ($input->getOption('async')) {
            return "Scheduled deletion of course \"{$course->shortname}\" (ID={$course->id}), it will be deleted by cron.";
        }

        return parent::getSuccessMessage($course, $input);
    }
}
