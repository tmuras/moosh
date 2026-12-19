<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

use core\oauth2\server\entity\client_entity;
use Moosh2\Command\BaseHandler;
use Moosh2\Command\TimeParserTrait;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:tokens implementation for Moodle 5.3.
 */
class AuditTokens53Handler extends BaseHandler
{
    use TimeParserTrait;

    private const TYPES = ['ws', 'rest', 'oauth2', 'key'];

    /** Keys which live only for minutes or for one confirmation. */
    private const SHORT_LIVED_KEYS = ['tool_mobile', 'tool_mobile/qrlogin', 'core_user/email_change'];

    /** Keys created on purpose to be given out, listed for all the users. */
    private const SHARED_KEYS = ['grade/import', 'grade/export'];

    private int $now;

    private int $maxAge;

    private bool $all;

    /** @var array<int, \stdClass|null> */
    private array $users = [];

    /** @var array<int, bool> */
    private array $admins = [];

    private int $unlistedKeys = 0;

    private int $unlistedOldKeys = 0;

    public function configureCommand(Command $command): void
    {
        $command
            ->addOption('type', 't', InputOption::VALUE_REQUIRED, 'Comma-separated types to check: ws, rest, oauth2, key')
            ->addOption('max-age', null, InputOption::VALUE_REQUIRED, 'Days after which a token is old or unused one is stale', '365')
            ->addOption('issues-only', null, InputOption::VALUE_NONE, 'List only entries with warnings')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Include expired, revoked and short lived entries and all private keys')
            ->addOption('fail-on-issues', null, InputOption::VALUE_NONE, 'Exit with code 1 if there are any warnings');

        $command->addExampleUsage('Audit all tokens and keys', '');
        $command->addExampleUsage('List only web service and REST tokens with warnings', '--type=ws,rest --issues-only');
        $command->addExampleUsage('Warn about tokens older than 90 days', '--max-age=90');
        $command->addExampleUsage('Fail a scheduled check when there is any warning', '--fail-on-issues -o csv');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $CFG;

        $type = $input->getOption('type');
        $types = $type === null ? self::TYPES : array_map('trim', explode(',', $type));
        if (array_diff($types, self::TYPES)) {
            $output->writeln('<error>Invalid --type, use: ' . implode(', ', self::TYPES) . '</error>');
            return Command::FAILURE;
        }
        $maxAge = (string) $input->getOption('max-age');
        if (!ctype_digit($maxAge) || (int) $maxAge < 1) {
            $output->writeln('<error>--max-age must be a positive number of days</error>');
            return Command::FAILURE;
        }

        $this->now = time();
        $this->maxAge = (int) $maxAge * DAYSECS;
        $this->all = (bool) $input->getOption('all');
        $this->users = $this->admins = [];
        $this->unlistedKeys = $this->unlistedOldKeys = 0;

        $entries = [];
        foreach (array_intersect(self::TYPES, $types) as $current) {
            $entries = array_merge($entries, match ($current) {
                'ws' => $this->webServiceTokens(),
                'rest' => $this->restTokens(),
                'oauth2' => array_merge($this->clientSecrets(), $this->consents()),
                'key' => $this->privateKeys(),
            });
        }

        $issues = count(array_filter($entries, fn(array $entry) => $entry['issue']));
        if ($input->getOption('issues-only')) {
            $entries = array_filter($entries, fn(array $entry) => $entry['issue']);
        }

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(
            ['type', 'id', 'name', 'user', 'access', 'created', 'expires', 'last used', 'warnings'],
            array_values(array_map(fn(array $entry) => $entry['row'], $entries)),
        );

        // Notes go to stderr, to keep CSV and JSON output valid.
        $notes = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        if (in_array('ws', $types, true) && empty($CFG->enablewebservices)) {
            $notes->writeln('Web services are disabled: web service tokens are currently dormant.');
        }
        if ($this->unlistedKeys > 0) {
            $notes->writeln("Private keys of non-administrators not listed: {$this->unlistedKeys}, "
                . "of which {$this->unlistedOldKeys} older than $maxAge days (use --all to list them).");
        }
        $notes->writeln("Entries with warnings: $issues");

        return $issues > 0 && $input->getOption('fail-on-issues') ? Command::FAILURE : Command::SUCCESS;
    }

    private function webServiceTokens(): array
    {
        global $DB;

        $tokens = $DB->get_records_sql(
            'SELECT t.id, t.name, t.userid, t.tokentype, t.iprestriction, t.validuntil, t.timecreated,
                    t.lastaccess, s.name AS service, s.enabled
               FROM {external_tokens} t
          LEFT JOIN {external_services} s ON s.id = t.externalserviceid
           ORDER BY t.id',
        );

        $entries = [];
        foreach ($tokens as $token) {
            $dead = match (true) {
                $token->validuntil && $token->validuntil < $this->now => 'EXPIRED',
                $token->tokentype == EXTERNAL_TOKEN_EMBEDDED => 'SESSION',
                default => null,
            };
            $entries[] = $this->entry(
                type: 'ws',
                id: (int) $token->id,
                name: (string) $token->name,
                userid: (int) $token->userid,
                access: $token->service . ($token->enabled ? '' : ' (disabled)'),
                created: (int) $token->timecreated,
                expires: (int) $token->validuntil,
                lastUsed: (int) $token->lastaccess,
                iprestriction: (string) $token->iprestriction,
                dead: $dead,
            );
        }

        return $this->filterDead($entries);
    }

    private function restTokens(): array
    {
        global $DB;

        $entries = [];
        foreach ($DB->get_records('rest_api_tokens', null, 'id') as $token) {
            $dead = match (true) {
                (bool) $token->revoked => 'REVOKED',
                $token->expirytime && $token->expirytime <= $this->now => 'EXPIRED',
                default => null,
            };
            $entries[] = $this->entry(
                type: 'rest',
                id: (int) $token->id,
                name: $token->name,
                userid: (int) $token->userid,
                access: $token->scopes,
                created: (int) $token->timecreated,
                expires: (int) $token->expirytime,
                lastUsed: (int) $token->lastaccessed,
                dead: $dead,
            );
        }

        return $this->filterDead($entries);
    }

    private function clientSecrets(): array
    {
        global $DB;

        $secrets = $DB->get_records_sql(
            'SELECT s.id, s.expirytime, s.revoked, s.timecreated, s.lastaccessed,
                    c.name, c.status, c.scopes, c.granttypes, c.isconfidential, x.contextlevel
               FROM {oauth2_server_client_secrets} s
               JOIN {oauth2_server_clients} c ON c.clientidentifier = s.clientidentifier
          LEFT JOIN {context} x ON x.id = c.ownercontext
           ORDER BY s.id',
        );

        $entries = [];
        foreach ($secrets as $secret) {
            $dead = match (true) {
                (bool) $secret->revoked => 'REVOKED',
                $secret->expirytime && $secret->expirytime <= $this->now => 'EXPIRED',
                $secret->status != client_entity::STATUS_ACTIVE => 'DISABLED',
                default => null,
            };
            // A client_credentials client of the system context acts as the main administrator.
            $system = $secret->isconfidential && $secret->contextlevel == CONTEXT_SYSTEM
                && in_array(client_entity::GRANT_TYPE_CLIENT_CREDENTIALS, explode(',', (string) $secret->granttypes), true);
            $entries[] = $this->entry(
                type: 'oauth2-secret',
                id: (int) $secret->id,
                name: $secret->name,
                userid: $system ? (int) get_admin()->id : null,
                access: $secret->scopes,
                created: (int) $secret->timecreated,
                expires: (int) $secret->expirytime,
                lastUsed: (int) $secret->lastaccessed,
                dead: $dead,
            );
        }

        return $this->filterDead($entries);
    }

    private function consents(): array
    {
        global $DB;

        $consents = $DB->get_records_sql(
            'SELECT g.id, g.userid, g.scope, g.timecreated, c.name, c.status, c.lastaccessed
               FROM {oauth2_server_client_granted_scopes} g
               JOIN {oauth2_server_clients} c ON c.clientidentifier = g.clientidentifier
           ORDER BY g.id',
        );

        $entries = [];
        foreach ($consents as $consent) {
            $entries[] = $this->entry(
                type: 'oauth2-consent',
                id: (int) $consent->id,
                name: $consent->name,
                userid: (int) $consent->userid,
                access: $consent->scope,
                created: (int) $consent->timecreated,
                // A consent stays until it is removed.
                expires: null,
                // Use is only recorded for the client as a whole.
                lastUsed: $consent->lastaccessed ? null : 0,
                dead: $consent->status == client_entity::STATUS_ACTIVE ? null : 'DISABLED',
            );
        }

        return $this->filterDead($entries);
    }

    private function privateKeys(): array
    {
        global $DB;

        $entries = [];
        $keys = $DB->get_recordset('user_private_key', null, 'id', 'id, script, userid, instance, iprestriction, validuntil, timecreated');
        foreach ($keys as $key) {
            $dead = match (true) {
                $key->validuntil && $key->validuntil < $this->now => 'EXPIRED',
                in_array($key->script, self::SHORT_LIVED_KEYS, true) => 'SHORT_LIVED',
                default => null,
            };
            if (!$this->all) {
                if ($dead !== null) {
                    continue;
                }
                if (!in_array($key->script, self::SHARED_KEYS, true) && !$this->isAdmin((int) $key->userid)) {
                    $this->unlistedKeys++;
                    if ($this->now - $key->timecreated > $this->maxAge) {
                        $this->unlistedOldKeys++;
                    }
                    continue;
                }
            }
            $entries[] = $this->entry(
                type: 'key',
                id: (int) $key->id,
                name: $key->script . ($key->instance ? " ({$key->instance})" : ''),
                userid: (int) $key->userid,
                access: $key->script,
                created: (int) $key->timecreated,
                expires: (int) $key->validuntil,
                lastUsed: null,
                iprestriction: (string) $key->iprestriction,
                dead: $dead,
            );
        }
        $keys->close();

        return $entries;
    }

    /**
     * Build one entry with its warnings.
     *
     * @param int|null $userid Null when the entry does not act as any particular user.
     * @param int|null $expires 0 for never, null when expiry does not apply.
     * @param int|null $lastUsed 0 for never, null when unknown.
     * @param string|null $iprestriction Null when this type can not be restricted by IP.
     * @param string|null $dead Why the entry gives no access now.
     */
    private function entry(
        string $type,
        int $id,
        string $name,
        ?int $userid,
        string $access,
        int $created,
        ?int $expires,
        ?int $lastUsed,
        ?string $iprestriction = null,
        ?string $dead = null,
    ): array {
        $user = $userid === null ? null : $this->user($userid);

        $warnings = [];
        if ($dead === null) {
            $admin = $userid !== null && $this->isAdmin($userid);
            $checks = [
                'ADMIN' => $admin,
                'OLD' => $this->now - $created > $this->maxAge,
                'NEVER_USED' => $lastUsed === 0,
                'STALE' => $lastUsed && $this->now - $lastUsed > $this->maxAge,
                'NO_EXPIRY' => $expires === 0,
                'NO_IP_LIMIT' => $admin && $iprestriction === '',
                'INACTIVE_OWNER' => $userid !== null && $this->isInactive($user),
            ];
            $warnings = array_keys(array_filter($checks));
        }

        return [
            'dead' => $dead !== null,
            'issue' => $warnings !== [],
            'row' => [
                $type,
                $id,
                $name,
                $userid === null ? '-' : ($user->username ?? "#$userid"),
                $access,
                $this->formatTime($created),
                $expires === null ? '-' : $this->formatTime($expires, 'never'),
                $lastUsed === null ? 'unknown' : $this->formatTime($lastUsed, 'never'),
                $dead ?? implode(' ', $warnings),
            ],
        ];
    }

    private function filterDead(array $entries): array
    {
        return $this->all ? $entries : array_filter($entries, fn(array $entry) => !$entry['dead']);
    }

    private function user(int $userid): ?\stdClass
    {
        global $DB;

        if (!array_key_exists($userid, $this->users)) {
            $this->users[$userid] = $DB->get_record('user', ['id' => $userid], 'id, username, auth, confirmed, suspended, deleted') ?: null;
        }

        return $this->users[$userid];
    }

    private function isAdmin(int $userid): bool
    {
        return $this->admins[$userid] ??= is_siteadmin($userid)
            || has_capability('moodle/site:config', \context_system::instance(), $userid);
    }

    private function isInactive(?\stdClass $user): bool
    {
        return $user === null || $user->deleted || $user->suspended || !$user->confirmed
            || $user->auth === 'nologin' || !is_enabled_auth($user->auth);
    }
}
