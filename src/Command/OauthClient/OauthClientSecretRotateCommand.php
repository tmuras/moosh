<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\OauthClient;

use Moosh2\Attribute\SinceVersion;
use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * oauthclient:secret-rotate — generate a new secret for an OAuth 2 server client.
 */
#[SinceVersion('5.3')]
class OauthClientSecretRotateCommand extends BaseCommand
{
    protected BootstrapLevel $bootstrapLevel = BootstrapLevel::Full;

    private BaseHandler $handler;

    public function __construct(?MoodleVersion $moodleVersion)
    {
        $this->handler = $this->resolveHandler($moodleVersion);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('oauthclient:secret-rotate')
            ->setDescription('Generate a new secret for an OAuth 2 server client')
            ->setHelp(<<<'HELP'
                Generates a new secret for a confidential OAuth 2 client and displays it once.

                By default the existing secret keeps working, so the client can be moved over without
                an outage. Run oauthclient:secret-revoke afterwards. Moodle allows two active secrets
                per client. With --revoke-old all the previous secrets stop working immediately.

                Requires --run to execute.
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
        return new OauthClientSecretRotate53Handler();
    }
}
