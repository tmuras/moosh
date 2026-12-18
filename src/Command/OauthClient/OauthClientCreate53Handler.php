<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\OauthClient;

use Moosh2\Command\BaseHandler;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * oauthclient:create implementation for Moodle 5.3.
 */
class OauthClientCreate53Handler extends BaseHandler
{
    use OauthClientTrait;

    public function configureCommand(Command $command): void
    {
        $multiple = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $command
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the client')
            ->addOption('redirect-uri', null, $multiple, 'Redirect URI (repeatable), required for the authorization_code grant')
            ->addOption('grant', null, $multiple, 'Grant type: authorization_code (default) or client_credentials (repeatable)')
            ->addOption('scope', null, $multiple, 'Scope the client may request (repeatable, or separated with commas)')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'Description of the client')
            ->addOption('public', null, InputOption::VALUE_NONE, 'Create a public client, which can not keep a secret (e.g. a mobile app)')
            ->addOption('no-pkce', null, InputOption::VALUE_NONE, 'Do not require PKCE (confidential clients only)');

        $scope = 'core_user:user:read:self';
        $command->addExampleUsage('Preview a web application client', '"My app" --redirect-uri=https://app.example.com/callback --scope=' . $scope);
        $command->addExampleUsage('Create a client for server to server access', '"Sync job" --grant=client_credentials --scope=' . $scope . ' --run');
        $command->addExampleUsage('Create a public client', '"Mobile app" --public --redirect-uri=https://app.example.com/callback --scope=' . $scope . ' --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $name = trim($input->getArgument('name'));
        $uris = $input->getOption('redirect-uri');
        $grants = array_unique($input->getOption('grant') ?: ['authorization_code']);
        $confidential = !$input->getOption('public');
        $pkce = !$input->getOption('no-pkce');

        try {
            $manager = $this->getClientManager();
            $scopes = $this->parseScopes($input->getOption('scope'));

            if ($name === '') {
                throw new \RuntimeException('The client name can not be empty.');
            }
            $unknown = array_diff($grants, ['authorization_code', 'refresh_token', 'client_credentials']);
            if ($unknown !== []) {
                throw new \RuntimeException('Unknown grant type(s): ' . implode(', ', $unknown) . '.');
            }
            // Moodle requires these two to be enabled together.
            if (array_intersect($grants, ['authorization_code', 'refresh_token']) !== []) {
                $grants = array_unique([...$grants, 'authorization_code', 'refresh_token']);
                if ($uris === []) {
                    throw new \RuntimeException('At least one --redirect-uri is required for the authorization_code grant.');
                }
            }
            if (!$confidential && in_array('client_credentials', $grants, true)) {
                throw new \RuntimeException('A public client can not use the client_credentials grant.');
            }
            if (!$confidential && !$pkce) {
                throw new \RuntimeException('PKCE is always required for a public client.');
            }
            foreach ($uris as $uri) {
                $manager->validate_redirect_uri_format($uri);
            }
        } catch (\RuntimeException | \moodle_exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following OAuth 2 client would be created (use --run to execute):</info>');
            $output->writeln("  name=\"$name\", type=" . ($confidential ? 'confidential' : 'public') . ', PKCE=' . ($pkce ? 'yes' : 'no'));
            $output->writeln('  grants: ' . implode(' ', $grants));
            $output->writeln('  redirect URIs: ' . implode(' ', $uris));
            $output->writeln('  scopes: ' . implode(' ', $scopes));
            return Command::SUCCESS;
        }

        $client = $manager->create_client(
            $name,
            \core\context\system::instance(),
            array_values($grants),
            $uris,
            $input->getOption('description'),
            $confidential,
            $pkce,
            $scopes,
        );
        $secret = $confidential ? $manager->create_secret($client->get_id()) : '';

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(
            ['id', 'name', 'client_id', 'client_secret'],
            [[$client->get_id(), $name, $client->getIdentifier(), $secret]],
        );

        return Command::SUCCESS;
    }
}
