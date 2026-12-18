<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\ApiToken;

use Moosh2\Command\BaseHandler;
use Moosh2\Command\TimeParserTrait;
use Moosh2\Command\UserLookupTrait;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * apitoken:list implementation for Moodle 5.3.
 */
class ApiTokenList53Handler extends BaseHandler
{
    use TimeParserTrait;
    use UserLookupTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'Only tokens of this user')
            ->addOption('userid', null, InputOption::VALUE_REQUIRED, 'Only tokens of this user, by user ID')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Include expired and revoked tokens')
            ->addOption('id-only', 'i', InputOption::VALUE_NONE, 'Display token IDs only');

        $command->addExampleUsage('List active tokens of all the users', '');
        $command->addExampleUsage('List all the tokens of one user, also revoked and expired', '--username=teacher01 --all');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $username = $input->getOption('username');
        $userid = $input->getOption('userid');
        $now = time();

        $where = ['1 = 1'];
        $params = [];
        if ($username !== null || $userid !== null) {
            try {
                $params['userid'] = $this->lookupUser($username, $userid)->id;
            } catch (\RuntimeException $e) {
                $output->writeln('<error>' . $e->getMessage() . '</error>');
                return Command::FAILURE;
            }
            $where[] = 't.userid = :userid';
        }
        if (!$input->getOption('all')) {
            $where[] = 't.revoked = 0 AND (t.expirytime IS NULL OR t.expirytime > :now)';
            $params['now'] = $now;
        }

        $tokens = $DB->get_records_sql(
            'SELECT t.id, t.name, t.scopes, t.expirytime, t.revoked, t.timecreated, t.lastaccessed, u.username
               FROM {rest_api_tokens} t
          LEFT JOIN {user} u ON u.id = t.userid
              WHERE ' . implode(' AND ', $where) . '
           ORDER BY t.id',
            $params,
        );

        if ($input->getOption('id-only')) {
            $output->writeln(implode(' ', array_keys($tokens)));
            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($tokens as $token) {
            $status = match (true) {
                (bool) $token->revoked => 'revoked',
                $token->expirytime && $token->expirytime <= $now => 'expired',
                default => 'active',
            };
            $rows[] = [
                $token->id,
                $token->name,
                $token->username,
                $status,
                $token->scopes,
                $this->formatTime($token->timecreated),
                $this->formatTime($token->expirytime, 'never'),
                $this->formatTime($token->lastaccessed, 'never'),
            ];
        }

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(['id', 'name', 'username', 'status', 'scopes', 'created', 'expires', 'last used'], $rows);

        return Command::SUCCESS;
    }
}
