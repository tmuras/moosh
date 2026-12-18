<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Override;

use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * override:create — create or update an assignment or quiz override.
 */
class OverrideCreateCommand extends BaseCommand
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
            ->setName('override:create')
            ->setDescription('Create or update an assignment or quiz override')
            ->setHelp(<<<'HELP'
                Creates a user or group override for an assignment or a quiz. When the user or the group
                already has an override, only the given settings are changed in it.

                Dates can be given as a Unix timestamp or in any format understood by PHP, in the server
                time zone, for example "2027-01-31 23:59". Use 0 to remove the limit.
                With --extend the due and the closing dates of the activity are moved by the given interval.

                --open, --due and --close mean "allow submissions from", "due date" and "cut-off date" for
                an assignment and "open the quiz", "due date" (Moodle 5.3) and "close the quiz" for a quiz.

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
        return new OverrideCreate52Handler();
    }
}
