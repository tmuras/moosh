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
use Symfony\Component\Console\Output\OutputInterface;

/**
 * oauthclient:secret-revoke implementation for Moodle 5.3.
 */
class OauthClientSecretRevoke53Handler extends BaseHandler
{
    use OauthClientTrait;

    public function configureCommand(Command $command): void
    {
        $command->addArgument('secretid', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Secret ID(s) to revoke');

        $command->addExampleUsage('Dry run — show what would be revoked', '5');
        $command->addExampleUsage('Revoke a secret', '5 --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $secrets = [];
        foreach ($input->getArgument('secretid') as $id) {
            $secret = ctype_digit($id) ? $DB->get_record_sql(
                'SELECT s.id, c.name
                   FROM {oauth2_server_client_secrets} s
                   JOIN {oauth2_server_clients} c ON c.clientidentifier = s.clientidentifier
                  WHERE s.id = ?',
                [$id],
            ) : false;
            if (!$secret) {
                $output->writeln("<error>Secret with ID '$id' not found.</error>");
                return Command::FAILURE;
            }
            $secrets[$secret->id] = $secret;
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following secrets would be revoked (use --run to execute):</info>');
            foreach ($secrets as $secret) {
                $output->writeln("  ID={$secret->id}, client=\"{$secret->name}\"");
            }
            return Command::SUCCESS;
        }

        try {
            $manager = $this->getClientManager();
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        foreach ($secrets as $secret) {
            $manager->revoke_secret((int) $secret->id);
            $output->writeln("Revoked secret ID={$secret->id} of client \"{$secret->name}\".");
        }

        return Command::SUCCESS;
    }
}
