<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\OauthClient;

use Moosh2\Command\TimeParserTrait;
use Moosh2\Command\BaseHandler;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * oauthclient:secret-list implementation for Moodle 5.3.
 */
class OauthClientSecretList53Handler extends BaseHandler
{
    use OauthClientTrait;
    use TimeParserTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('client', InputArgument::REQUIRED, 'Client ID or client identifier')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Include expired and revoked secrets');

        $command->addExampleUsage('List active secrets of a client', '2');
        $command->addExampleUsage('List all the secrets, also revoked and expired', '2 --all');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        try {
            $manager = $this->getClientManager();
            $client = $this->lookupClient($input->getArgument('client'));
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $rows = [];
        foreach ($manager->get_secrets((int) $client->id, $input->getOption('all')) as $secret) {
            $status = match (true) {
                (bool) $secret->revoked => 'revoked',
                $secret->expirytime <= time() => 'expired',
                default => 'active',
            };
            $rows[] = [
                $secret->id,
                $status,
                $this->formatTime($secret->timecreated),
                $this->formatTime($secret->expirytime),
                $this->formatTime($secret->lastaccessed, 'never'),
            ];
        }

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(['id', 'status', 'created', 'expires', 'last used'], $rows);

        return Command::SUCCESS;
    }
}
