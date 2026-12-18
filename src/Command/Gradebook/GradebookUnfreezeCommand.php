<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Gradebook;

use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * gradebook:unfreeze — accept gradebook calculation changes and unfreeze courses.
 */
class GradebookUnfreezeCommand extends BaseCommand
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
            ->setName('gradebook:unfreeze')
            ->setDescription('Accept gradebook calculation changes and unfreeze courses')
            ->setHelp(<<<'HELP'
                Lifts the gradebook calculation freeze that was set by a Moodle upgrade and regrades the
                course. It does the same as "Accept grade changes and fix calculation errors" in the gradebook.

                Existing grades MAY CHANGE and the operation can not be reverted. Back up the course or
                export its grades first. The number of changed grades is reported for each course.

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
        return new GradebookUnfreeze52Handler();
    }
}
