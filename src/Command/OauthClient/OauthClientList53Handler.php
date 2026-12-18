<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\OauthClient;

use Moosh2\Command\BaseHandler;
use Moosh2\Command\TimeParserTrait;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * oauthclient:list implementation for Moodle 5.3.
 */
class OauthClientList53Handler extends BaseHandler
{
    use TimeParserTrait;

    public function configureCommand(Command $command): void
    {
        $command->addOption('id-only', 'i', InputOption::VALUE_NONE, 'Display client IDs only');

        $command->addExampleUsage('List all the clients', '');
        $command->addExampleUsage('List the clients as JSON', '-o json');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $clients = $DB->get_records('oauth2_server_clients', null, 'id');

        if ($input->getOption('id-only')) {
            $output->writeln(implode(' ', array_keys($clients)));
            return Command::SUCCESS;
        }

        $uris = [];
        foreach ($DB->get_records('oauth2_server_client_redirect_uris', null, 'id') as $uri) {
            $uris[$uri->clientidentifier][] = $uri->uri;
        }

        $rows = [];
        foreach ($clients as $client) {
            $rows[] = [
                $client->id,
                $client->name,
                $client->clientidentifier,
                (int) $client->status === 1 ? 'active' : 'disabled',
                $client->isconfidential ? 'confidential' : 'public',
                $client->ispkcerequired ? 'yes' : 'no',
                $client->granttypes,
                implode(' ', $uris[$client->clientidentifier] ?? []),
                $client->scopes,
                $this->formatTime($client->lastaccessed, 'never'),
            ];
        }

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(
            ['id', 'name', 'client_id', 'status', 'type', 'pkce', 'grants', 'redirect URIs', 'scopes', 'last used'],
            $rows,
        );

        return Command::SUCCESS;
    }
}
