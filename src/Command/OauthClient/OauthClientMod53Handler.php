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
 * oauthclient:mod implementation for Moodle 5.3.
 */
class OauthClientMod53Handler extends BaseHandler
{
    use OauthClientTrait;

    public function configureCommand(Command $command): void
    {
        $multiple = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $command
            ->addArgument('client', InputArgument::REQUIRED, 'Client ID or client identifier')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Set the name')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'Set the description')
            ->addOption('pkce', null, InputOption::VALUE_REQUIRED, 'Require PKCE: 1 or 0 (confidential clients only)')
            ->addOption('scope', null, $multiple, 'Replace the scopes (repeatable, or separated with commas)')
            ->addOption('add-redirect-uri', null, $multiple, 'Add a redirect URI (repeatable)')
            ->addOption('remove-redirect-uri', null, $multiple, 'Remove a redirect URI (repeatable)')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Enable the client')
            ->addOption('disable', null, InputOption::VALUE_NONE, 'Disable the client and revoke all its tokens');

        $command->addExampleUsage('Disable a client', '2 --disable --run');
        $command->addExampleUsage('Change a redirect URI', '2 --add-redirect-uri=https://new.example.com/cb --remove-redirect-uri=https://old.example.com/cb --run');
        $command->addExampleUsage('Replace the scopes', '2 --scope=core_user:user:read:self --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $changes = [];
        $updates = [];
        $add = $input->getOption('add-redirect-uri');
        $remove = $input->getOption('remove-redirect-uri');
        $enable = $input->getOption('enable');
        $disable = $input->getOption('disable');

        try {
            $manager = $this->getClientManager();
            $client = $this->lookupClient($input->getArgument('client'));
            $id = (int) $client->id;

            foreach (['name', 'description'] as $field) {
                $value = $input->getOption($field);
                if ($value !== null) {
                    if ($field === 'name' && trim($value) === '') {
                        throw new \RuntimeException('The client name can not be empty.');
                    }
                    $updates[$field] = $value;
                    $changes[] = "$field = \"$value\"";
                }
            }
            $pkce = $input->getOption('pkce');
            if ($pkce !== null) {
                if (!in_array($pkce, ['0', '1'], true)) {
                    throw new \RuntimeException('--pkce has to be 0 or 1.');
                }
                if (!$client->isconfidential && $pkce === '0') {
                    throw new \RuntimeException('PKCE is always required for a public client.');
                }
                $updates['ispkcerequired'] = $pkce === '1';
                $changes[] = "PKCE required = $pkce";
            }
            if ($input->getOption('scope') !== []) {
                $updates['scopes'] = $this->parseScopes($input->getOption('scope'));
                $changes[] = 'scopes = ' . implode(' ', $updates['scopes']);
            }
            foreach ($add as $uri) {
                $manager->validate_redirect_uri_format($uri);
                $changes[] = "add redirect URI $uri";
            }
            foreach ($remove as $uri) {
                if (!$manager->validate_redirect_uri($client->clientidentifier, $uri)) {
                    throw new \RuntimeException("Redirect URI '$uri' is not registered for this client.");
                }
                $changes[] = "remove redirect URI $uri";
            }
            if ($enable && $disable) {
                throw new \RuntimeException('Use either --enable or --disable, not both.');
            }
            if ($enable || $disable) {
                $changes[] = $enable ? 'enable' : 'disable and revoke all the tokens';
            }
            if ($changes === []) {
                throw new \RuntimeException('Nothing to change, see --help for the available options.');
            }
        } catch (\RuntimeException | \moodle_exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!$input->getOption('run')) {
            $output->writeln("<info>Dry run — OAuth 2 client \"{$client->name}\" (ID=$id) would be modified (use --run to execute):</info>");
            foreach ($changes as $change) {
                $output->writeln("  $change");
            }
            return Command::SUCCESS;
        }

        $manager->update_client($id, $updates);
        foreach ($add as $uri) {
            $manager->add_redirect_uri($id, $uri);
        }
        foreach ($remove as $uri) {
            $manager->remove_redirect_uri($id, $uri);
        }
        if ($enable) {
            $manager->reactivate_client($id);
        } else if ($disable) {
            $manager->disable_client($id);
        }

        $output->writeln("Modified OAuth 2 client \"" . ($updates['name'] ?? $client->name) . "\" (ID=$id).");

        return Command::SUCCESS;
    }
}
