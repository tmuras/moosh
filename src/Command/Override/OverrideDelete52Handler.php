<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Override;

use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * override:delete implementation for Moodle 5.2+.
 */
class OverrideDelete52Handler extends BaseHandler
{
    use OverrideTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('cmid', InputArgument::REQUIRED, 'Course module ID of an assignment or a quiz')
            ->addArgument('overrideid', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Override ID(s) to delete')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Delete all the overrides of the activity');

        $command->addExampleUsage('Dry run — show what would be deleted', '12 5');
        $command->addExampleUsage('Delete two overrides', '12 5 6 --run');
        $command->addExampleUsage('Delete all the overrides of an activity', '12 --all --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $ids = array_unique($input->getArgument('overrideid'));
        $all = $input->getOption('all');

        try {
            $activity = $this->loadActivity($input->getArgument('cmid'));
            if ($all === ($ids !== [])) {
                throw new \RuntimeException('Give either override IDs or --all.');
            }
            $existing = $this->getOverrides($activity);
            foreach ($ids as $id) {
                if (!isset($existing[$id])) {
                    throw new \RuntimeException("Override with ID '$id' not found in the activity.");
                }
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $overrides = $all ? $existing : array_intersect_key($existing, array_flip($ids));
        if ($overrides === []) {
            $output->writeln('The activity has no overrides.');
            return Command::SUCCESS;
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following overrides would be deleted (use --run to execute):</info>');
            foreach ($overrides as $override) {
                $for = $override->groupid ? "group {$override->groupid}" : "user {$override->userid}";
                $output->writeln("  ID={$override->id}, $for, " . $this->describeOverride($activity, (array) $override));
            }
            return Command::SUCCESS;
        }

        $this->deleteOverrides($activity, array_map(intval(...), array_keys($overrides)));
        $output->writeln('Deleted override(s): ' . implode(', ', array_keys($overrides)) . '.');

        return Command::SUCCESS;
    }
}
