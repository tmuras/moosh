<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Task;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * task:run implementation for Moodle 5.3, which can schedule a task for the next cron run.
 */
class TaskRun53Handler extends TaskRun52Handler
{
    public function configureCommand(Command $command): void
    {
        parent::configureCommand($command);

        $command->addOption(
            'asap',
            null,
            InputOption::VALUE_NONE,
            'Do not run the task now, let the next cron run execute it (Moodle 5.3+)',
        );

        $command->addExampleUsage('Run the cache cron task with the next cron run', '"\\core\\task\\cache_cron_task" --asap');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('asap')) {
            return parent::handle($input, $output);
        }

        $classname = '\\' . ltrim($input->getArgument('classname'), '\\');
        $task = \core\task\manager::get_scheduled_task($classname);
        if (!$task) {
            $output->writeln("<error>Scheduled task '$classname' not found.</error>");
            return Command::FAILURE;
        }
        if ($task->get_disabled()) {
            $output->writeln("<error>Scheduled task '$classname' is disabled, cron would not run it.</error>");
            return Command::FAILURE;
        }
        if (!\core\task\manager::set_scheduled_task_nextruntime($task, time() - HOURSECS)) {
            $output->writeln("<error>Scheduled task '$classname' is already running.</error>");
            return Command::FAILURE;
        }

        $output->writeln("Task will be executed by the next cron run: {$task->get_name()}");

        return Command::SUCCESS;
    }
}
