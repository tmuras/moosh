<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\ApiToken;

use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * apitoken:revoke implementation for Moodle 5.3.
 */
class ApiTokenRevoke53Handler extends BaseHandler
{
    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('tokenid', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Token ID(s) to revoke')
            ->addOption('delete', null, InputOption::VALUE_NONE, 'Also delete the token records');

        $command->addExampleUsage('Dry run — show what would be revoked', '3');
        $command->addExampleUsage('Revoke two tokens', '3 4 --run');
        $command->addExampleUsage('Revoke a token and delete its record', '3 --delete --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $delete = $input->getOption('delete');
        $action = $delete ? 'deleted' : 'revoked';

        $tokens = [];
        foreach ($input->getArgument('tokenid') as $id) {
            $token = ctype_digit($id) ? $DB->get_record('rest_api_tokens', ['id' => $id], 'id, name, userid') : false;
            if (!$token) {
                $output->writeln("<error>API token with ID '$id' not found.</error>");
                return Command::FAILURE;
            }
            $tokens[$token->id] = $token;
        }

        if (!$input->getOption('run')) {
            $output->writeln("<info>Dry run — the following tokens would be $action (use --run to execute):</info>");
            foreach ($tokens as $token) {
                $output->writeln("  ID={$token->id}, name=\"{$token->name}\", userid={$token->userid}");
            }
            return Command::SUCCESS;
        }

        $repository = \core\di::get(\core\api\repository\api_token_repository::class);
        foreach ($tokens as $token) {
            if ($delete) {
                $repository->delete_token((int) $token->id);
            } else {
                $repository->revoke_token((int) $token->id);
            }
            $output->writeln(ucfirst($action) . " API token \"{$token->name}\" (ID={$token->id}).");
        }

        return Command::SUCCESS;
    }
}
