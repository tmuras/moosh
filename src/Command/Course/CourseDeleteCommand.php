<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Course;

use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CourseDeleteCommand extends BaseCommand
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
            ->setName('course:delete')
            ->setDescription('Delete courses')
            ->setHelp(<<<'HELP'
                Deletes one or more courses by ID. Requires --run to execute.

                Before running, moosh checks whether the Moodle course recycle bin
                (tool_recyclebin) is enabled. If it is, Moodle would create a full
                course backup before deletion — which is usually not what you want
                when mass-deleting courses. In that case moosh refuses to proceed
                unless you pass --force.

                Dry-run mode (no --run) always reports whether a backup would be
                created, so you can verify before committing.

                Courses are deleted immediately, even when Moodle 5.3 is configured to
                delete them asynchronously. Use --async to leave the deletion to cron.
                HELP);
        $this->handler->configureCommand($this);
    }

    protected function getActiveHandler(): BaseHandler { return $this->handler; }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        return $this->handler->handle($input, $output);
    }

    private function resolveHandler(?MoodleVersion $v): BaseHandler
    {
        if ($v !== null && !$v->isAtLeast('5.3')) {
            return new CourseDelete52Handler();
        }

        return new CourseDelete53Handler();
    }
}
