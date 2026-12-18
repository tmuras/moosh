<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Moodle;

use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * moodle:preupgrade-check — check if the site is ready to be upgraded to Moodle 5.3.
 */
class MoodlePreupgradeCheckCommand extends BaseCommand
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
            ->setName('moodle:preupgrade-check')
            ->setDescription('Check if the site is ready to be upgraded to Moodle 5.3')
            ->setHelp(<<<'HELP'
                Checks the current site and server against the requirements of Moodle 5.3: PHP, database
                and Moodle versions, use of the removed Classic theme and gradebooks that may get frozen.

                Nothing is modified. Exits with an error code if any of the checks fails.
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
        return new MoodlePreupgradeCheck52Handler();
    }
}
