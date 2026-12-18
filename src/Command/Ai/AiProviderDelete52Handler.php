<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Ai;

use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * ai:provider-delete implementation for Moodle 5.2+.
 */
class AiProviderDelete52Handler extends BaseHandler
{
    use AiProviderTrait;

    public function configureCommand(Command $command): void
    {
        $command->addArgument('id', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'ID(s) of the provider instances to delete');

        $command->addExampleUsage('Dry run — show what would be deleted', '1');
        $command->addExampleUsage('Delete two provider instances', '1 2 --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        try {
            $instances = [];
            foreach ($input->getArgument('id') as $id) {
                $instance = $this->lookupProvider($id);
                $instances[$instance->id] = $instance;
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following AI provider instances would be deleted (use --run to execute):</info>');
            foreach ($instances as $instance) {
                $output->writeln("  ID={$instance->id}, name=\"{$instance->name}\", plugin={$instance->provider}");
            }
            return Command::SUCCESS;
        }

        $failed = false;
        foreach ($instances as $instance) {
            if ($this->getManager()->delete_provider_instance($instance)) {
                $output->writeln("Deleted AI provider instance \"{$instance->name}\" (ID={$instance->id}).");
            } else {
                $failed = true;
                $output->writeln("<error>AI provider instance \"{$instance->name}\" (ID={$instance->id}) was not deleted, because it is in use by another plugin.</error>");
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
