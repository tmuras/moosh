<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\OauthClient;

use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * oauthclient:delete implementation for Moodle 5.3.
 */
class OauthClientDelete53Handler extends BaseHandler
{
    use OauthClientTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('client', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Client ID(s) or client identifier(s)')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Delete also active clients');

        $command->addExampleUsage('Dry run — show what would be deleted', '2');
        $command->addExampleUsage('Delete a disabled client', '2 --run');
        $command->addExampleUsage('Delete a client that is still active', '2 --force --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        try {
            $manager = $this->getClientManager();
            $clients = [];
            foreach ($input->getArgument('client') as $identifier) {
                $client = $this->lookupClient($identifier);
                $clients[$client->id] = $client;
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $active = array_filter($clients, fn(\stdClass $client): bool => (int) $client->status === 1);

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following OAuth 2 clients would be deleted (use --run to execute):</info>');
            foreach ($clients as $client) {
                $note = isset($active[$client->id]) ? ' — active, --force is required' : '';
                $output->writeln("  ID={$client->id}, name=\"{$client->name}\"$note");
            }
            return Command::SUCCESS;
        }

        if ($active !== [] && !$input->getOption('force')) {
            $output->writeln('<error>Client(s) still active: ' . implode(', ', array_keys($active))
                . '. Disable them first (oauthclient:mod --disable) or use --force.</error>');
            return Command::FAILURE;
        }

        foreach ($clients as $client) {
            if (isset($active[$client->id])) {
                $manager->disable_client((int) $client->id);
            }
            $manager->delete_client((int) $client->id);
            $output->writeln("Deleted OAuth 2 client \"{$client->name}\" (ID={$client->id}).");
        }

        return Command::SUCCESS;
    }
}
