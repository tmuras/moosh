<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

use Moosh2\Attribute\SinceVersion;
use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:tokens — report tokens and keys which give access to Moodle.
 */
#[SinceVersion('5.3')]
class AuditTokensCommand extends BaseCommand
{
    protected BootstrapLevel $bootstrapLevel = BootstrapLevel::FullNoAdminCheck;

    private BaseHandler $handler;

    public function __construct(?MoodleVersion $moodleVersion)
    {
        $this->handler = $this->resolveHandler($moodleVersion);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('audit:tokens')
            ->setDescription('Audit tokens and keys which give access to Moodle')
            ->setHelp(<<<'HELP'
                Lists web service tokens (ws), REST API tokens (rest), OAuth2 client secrets and user
                consents (oauth2) and private access keys (key). Token values are never printed.
                Nothing is modified.

                Warnings:
                  ADMIN           the owner is a site administrator or has moodle/site:config
                  OLD             created more than --max-age days ago (Moodle records no rotation date)
                  NEVER_USED      no recorded use
                  STALE           last used more than --max-age days ago
                  NO_EXPIRY       never expires
                  NO_IP_LIMIT     an administrator token or key without an IP restriction
                  INACTIVE_OWNER  the owner can not log in now, the token works again if they can

                Expired, revoked, disabled, session bound and short lived entries are only listed with --all.
                Private keys of other users than administrators are only counted, except for the grade
                import and export keys. Use of private keys is not recorded by Moodle ("unknown").
                For web service tokens "last used" is also set when the token is handed out at login.
                HELP);

        $this->handler->configureCommand($this);
    }

    protected function getActiveHandler(): BaseHandler
    {
        return $this->handler;
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        return $this->handler->handle($input, $output);
    }

    private function resolveHandler(?MoodleVersion $moodleVersion): BaseHandler
    {
        return new AuditTokens53Handler();
    }
}
