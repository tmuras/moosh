<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\ApiToken;

use Moosh2\Command\ScopeTrait;
use Moosh2\Command\TimeParserTrait;
use Moosh2\Command\UserLookupTrait;
use Moosh2\Command\BaseHandler;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * apitoken:create implementation for Moodle 5.3.
 */
class ApiTokenCreate53Handler extends BaseHandler
{
    use ScopeTrait;
    use TimeParserTrait;
    use UserLookupTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the token')
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'Owner of the token (default: the main administrator)')
            ->addOption('userid', null, InputOption::VALUE_REQUIRED, 'Owner of the token, by user ID')
            ->addOption('scope', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Scope to grant (repeatable, or separated with commas)')
            ->addOption('expires', null, InputOption::VALUE_REQUIRED, 'Expiry date: Unix timestamp or a PHP date, at most one year from now', '+90 days')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'Description of the token');

        $scope = 'core_user:user:read:self';
        $command->addExampleUsage('Preview a token for the administrator', '"My script" --scope=' . $scope);
        $command->addExampleUsage('Create a token for another user, valid for 30 days', '"My script" --username=teacher01 --scope=' . $scope . ' --expires="+30 days" --run');
        $command->addExampleUsage('Get only the token, for use in a script', '"CI" --scope=' . $scope . ' --run -o oneline');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $USER;

        $name = trim($input->getArgument('name'));
        $username = $input->getOption('username');
        $userid = $input->getOption('userid');

        try {
            if ($name === '') {
                throw new \RuntimeException('The token name can not be empty.');
            }
            $owner = ($username === null && $userid === null) ? $USER : $this->lookupUser($username, $userid);
            $scopes = $this->parseScopes($input->getOption('scope'));
            if ($scopes === []) {
                throw new \RuntimeException('At least one --scope is required. Run apitoken:scope-list to see the available ones.');
            }
            $manager = \core\di::get(\core\api\token_manager::class);
            $expires = $this->parseTime($input->getOption('expires'), '--expires');
            if ($expires <= $manager->get_current_time() || $expires > $manager->get_maximum_expiry()) {
                throw new \RuntimeException('The token has to expire in the future, but within one year.');
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following token would be created (use --run to execute):</info>');
            $output->writeln("  name=\"$name\", user=\"{$owner->username}\" (ID={$owner->id}), expires=" . $this->formatTime($expires));
            $output->writeln('  scopes: ' . implode(' ', $scopes));
            return Command::SUCCESS;
        }

        $token = $manager->issue_token($name, (int) $owner->id, $scopes, $input->getOption('description'), $expires);

        // A token is base64("<id>/<secret>") with a prefix.
        $decoded = base64_decode(substr($token, strlen($manager::TOKEN_PREFIX)));
        $id = (int) strtok($decoded, '/');

        // The token goes first, so that "-o oneline" returns nothing else.
        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(
            ['token', 'id', 'name', 'username', 'expires'],
            [[$token, $id, $name, $owner->username, $this->formatTime($expires)]],
        );

        return Command::SUCCESS;
    }
}
