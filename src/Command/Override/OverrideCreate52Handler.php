<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Override;

use Moosh2\Command\UserLookupTrait;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * override:create implementation for Moodle 5.2+.
 */
class OverrideCreate52Handler extends BaseHandler
{
    use OverrideTrait;
    use UserLookupTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('cmid', InputArgument::REQUIRED, 'Course module ID of an assignment or a quiz')
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'User the override is for')
            ->addOption('userid', null, InputOption::VALUE_REQUIRED, 'User the override is for, by user ID')
            ->addOption('groupid', null, InputOption::VALUE_REQUIRED, 'Group the override is for')
            ->addOption('open', null, InputOption::VALUE_REQUIRED, 'Opening date')
            ->addOption('due', null, InputOption::VALUE_REQUIRED, 'Due date (for a quiz since Moodle 5.3)')
            ->addOption('close', null, InputOption::VALUE_REQUIRED, 'Closing (cut-off) date')
            ->addOption('extend', null, InputOption::VALUE_REQUIRED, 'Extend the due and the closing date of the activity, e.g. "+3 days"')
            ->addOption('timelimit', null, InputOption::VALUE_REQUIRED, 'Time limit in seconds, 0 for no limit')
            ->addOption('attempts', null, InputOption::VALUE_REQUIRED, 'Number of allowed attempts, 0 for unlimited (quiz only)')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Password (quiz only)')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason of the override, visible to teachers');

        $command->addExampleUsage('Give a student 3 more days', '12 --username=student01 --extend="+3 days" --reason="Illness" --run');
        $command->addExampleUsage('Set a due date for a group', '12 --groupid=4 --due="2027-01-31 23:59" --run');
        $command->addExampleUsage('Give a student a longer time limit and unlimited attempts in a quiz', '15 --username=student01 --timelimit=5400 --attempts=0 --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $settings = [];
        foreach (['open', 'due', 'close', 'extend', 'timelimit', 'attempts', 'password', 'reason'] as $name) {
            $settings[$name] = $input->getOption($name);
        }

        try {
            if (array_filter($settings, fn(?string $value): bool => $value !== null) === []) {
                throw new \RuntimeException('No settings to override were given, see --help for the available options.');
            }
            $activity = $this->loadActivity($input->getArgument('cmid'));
            $target = $this->resolveTarget(
                $activity,
                $input->getOption('username'),
                $input->getOption('userid'),
                $input->getOption('groupid'),
            );
            $data = $this->prepareOverride($activity, $target, $settings);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $isNew = empty($data['id']);
        $for = isset($target['groupid']) ? "group {$target['groupid']}" : "user {$target['userid']}";
        $summary = "override for $for in \"{$activity->cm->name}\" (cmid={$activity->cm->id}): " . $this->describeOverride($activity, $data);

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following override would be ' . ($isNew ? 'created' : 'updated') . ' (use --run to execute):</info>');
            $output->writeln("  $summary");
            return Command::SUCCESS;
        }

        $id = $this->saveOverride($activity, $data);
        $output->writeln(($isNew ? 'Created ' : 'Updated ') . "$summary (ID=$id).");

        return Command::SUCCESS;
    }
}
