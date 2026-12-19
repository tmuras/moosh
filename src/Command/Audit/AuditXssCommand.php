<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:xss — search the database for stored JavaScript.
 */
class AuditXssCommand extends BaseCommand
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
            ->setName('audit:xss')
            ->setDescription('Search database content for embedded JavaScript (stored XSS)')
            ->setHelp(<<<'HELP'
                Searches all char and text columns of all the tables (forum posts, comments, profiles,
                quiz answers and so on), including the settings of blocks, for:

                  script-tag      a <script> element
                  event-handler   an HTML attribute like onerror= or onclick=
                  script-url      a javascript:, vbscript: or data:text/html link, also in Markdown
                  srcdoc          an inline document of a frame

                A match is not proof of an attack: Moodle cleans much of the content when it is
                displayed, and teachers may be allowed to add scripts. Check who wrote the content.
                The contents of uploaded files are not searched. Nothing is modified.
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
        return new AuditXss52Handler();
    }
}
