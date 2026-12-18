<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Outcome;

use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * outcome:create implementation for Moodle 5.3, where the scale of an outcome is optional.
 */
class OutcomeCreate53Handler extends BaseHandler
{
    use OutcomeTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('shortname', InputArgument::REQUIRED, 'Short name, e.g. LO1')
            ->addArgument('fullname', InputArgument::REQUIRED, 'Full name')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'Description', '')
            ->addOption('courseid', null, InputOption::VALUE_REQUIRED, 'Create the outcome only for this course')
            ->addOption('scaleid', null, InputOption::VALUE_REQUIRED, 'ID of a scale used to grade the outcome');

        $command->addExampleUsage('Create a site-wide outcome without a scale', 'LO1 "Can analyse a text critically" --run');
        $command->addExampleUsage('Create an outcome graded with a scale in one course', 'LO2 "Can work in a team" --courseid=3 --scaleid=1 --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $this->loadOutcomeLibrary($output);
        $shortname = trim($input->getArgument('shortname'));
        $fullname = trim($input->getArgument('fullname'));
        $courseId = $input->getOption('courseid');
        $scaleId = $input->getOption('scaleid');

        try {
            if ($shortname === '' || $fullname === '') {
                throw new \RuntimeException('The short name and the full name can not be empty.');
            }
            $courseId = $courseId === null ? null : (int) $this->lookupCourse($courseId)->id;
            if ($scaleId !== null) {
                $scale = ctype_digit($scaleId) ? $DB->get_record('scale', ['id' => $scaleId]) : false;
                if (!$scale || ($scale->courseid && (int) $scale->courseid !== $courseId)) {
                    throw new \RuntimeException("Scale with ID '$scaleId' not found or not available for this outcome.");
                }
                $scaleId = (int) $scaleId;
            }
            if ($this->outcomeExists($shortname, $courseId)) {
                throw new \RuntimeException("Outcome with short name '$shortname' already exists.");
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following outcome would be created (use --run to execute):</info>');
            $output->writeln("  shortname=\"$shortname\", fullname=\"$fullname\", " . ($courseId ? "courseid=$courseId" : 'site-wide')
                . ', ' . ($scaleId ? "scaleid=$scaleId" : 'no scale'));
            return Command::SUCCESS;
        }

        $id = $this->createOutcome($fullname, $shortname, $input->getOption('description'), $scaleId, $courseId);
        $output->writeln("Created outcome \"$shortname\" (ID=$id).");

        return Command::SUCCESS;
    }
}
