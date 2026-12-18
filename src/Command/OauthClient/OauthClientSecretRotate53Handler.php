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
 * oauthclient:secret-rotate implementation for Moodle 5.3.
 */
class OauthClientSecretRotate53Handler extends BaseHandler
{
    use OauthClientTrait;
    use TimeParserTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('client', InputArgument::REQUIRED, 'Client ID or client identifier')
            ->addOption('expires', null, InputOption::VALUE_REQUIRED, 'Expiry date of the new secret: Unix timestamp or a PHP date', '+1 year')
            ->addOption('revoke-old', null, InputOption::VALUE_NONE, 'Revoke all the existing secrets');

        $command->addExampleUsage('Generate a second secret, the current one keeps working', '2 --run');
        $command->addExampleUsage('Replace a leaked secret immediately', '2 --revoke-old --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $revoke = $input->getOption('revoke-old');

        try {
            $manager = $this->getClientManager();
            $client = $this->lookupClient($input->getArgument('client'));
            $expires = $this->parseTime($input->getOption('expires'), '--expires');
            if ($expires <= time()) {
                throw new \RuntimeException('The secret has to expire in the future.');
            }
            if (!$client->isconfidential) {
                throw new \RuntimeException('Public clients do not have secrets.');
            }
            $old = $manager->get_secrets((int) $client->id);
            if (!$revoke && count($old) >= $manager::MAX_ACTIVE_SECRETS) {
                throw new \RuntimeException('The client already has ' . count($old) . ' active secrets: '
                    . implode(', ', array_keys($old)) . '. Revoke one of them first (oauthclient:secret-revoke) or use --revoke-old.');
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!$input->getOption('run')) {
            $output->writeln("<info>Dry run — a new secret would be generated for \"{$client->name}\" (use --run to execute).</info>");
            if ($revoke) {
                $output->writeln('  Secrets that would be revoked: ' . (implode(', ', array_keys($old)) ?: 'none'));
            }
            return Command::SUCCESS;
        }

        if ($revoke) {
            foreach (array_keys($old) as $id) {
                $manager->revoke_secret((int) $id);
            }
        }
        $secret = $manager->create_secret((int) $client->id, $expires);

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(
            ['client_secret', 'client_id', 'expires'],
            [[$secret, $client->clientidentifier, $this->formatTime($expires)]],
        );

        return Command::SUCCESS;
    }
}
