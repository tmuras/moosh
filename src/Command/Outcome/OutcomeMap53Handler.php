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
 * outcome:map implementation for Moodle 5.3.
 */
class OutcomeMap53Handler extends BaseHandler
{
    use OutcomeTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('cmid', InputArgument::REQUIRED, 'Course module ID of the activity')
            ->addArgument('outcomeid', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Outcome ID(s)')
            ->addOption('unmap', null, InputOption::VALUE_NONE, 'Remove the outcomes from the activity');

        $command->addExampleUsage('Dry run — show what would be done', '12 3');
        $command->addExampleUsage('Map two outcomes to an activity', '12 3 4 --run');
        $command->addExampleUsage('Remove an outcome from an activity', '12 3 --unmap --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $this->loadOutcomeLibrary($output);
        $unmap = $input->getOption('unmap');
        $cmid = $input->getArgument('cmid');

        $cm = ctype_digit($cmid) ? get_coursemodule_from_id('', (int) $cmid) : false;
        if (!$cm) {
            $output->writeln("<error>Activity with course module ID '$cmid' not found.</error>");
            return Command::FAILURE;
        }
        if (!plugin_supports('mod', $cm->modname, FEATURE_GRADE_OUTCOMES, true)) {
            $output->writeln("<error>Activities of type {$cm->modname} do not support outcomes.</error>");
            return Command::FAILURE;
        }

        $outcomes = [];
        foreach ($input->getArgument('outcomeid') as $id) {
            $outcome = ctype_digit($id) ? \grade_outcome::fetch(['id' => $id]) : false;
            if (!$outcome || ($outcome->courseid && $outcome->courseid != $cm->course)) {
                $output->writeln("<error>Outcome with ID '$id' not found or not available in the course of the activity.</error>");
                return Command::FAILURE;
            }
            $mapped = in_array((int) $cm->id, \grade_outcome::get_modules_mapped_to_course_outcomes((int) $id, (int) $cm->course), true);
            if ($mapped !== $unmap) {
                $output->writeln("Outcome \"{$outcome->shortname}\" (ID=$id) is " . ($unmap ? 'not' : 'already') . ' mapped to the activity.');
                continue;
            }
            $outcomes[$id] = $outcome;
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following outcomes would be ' . ($unmap ? 'removed from' : 'mapped to')
                . " \"{$cm->name}\" (use --run to execute):</info>");
            foreach ($outcomes as $outcome) {
                $note = $outcome->scaleid ? ($unmap ? ', its grade item and grades would be deleted' : ', a grade item would be created') : '';
                $output->writeln("  ID={$outcome->id}, shortname=\"{$outcome->shortname}\"$note");
            }
            return Command::SUCCESS;
        }

        foreach ($outcomes as $outcome) {
            if ($unmap) {
                $this->unmapOutcome($outcome, $cm);
            } else {
                $this->mapOutcome($outcome, $cm);
            }
            $output->writeln(($unmap ? 'Removed' : 'Mapped') . " outcome \"{$outcome->shortname}\" (ID={$outcome->id}) "
                . ($unmap ? 'from' : 'to') . " \"{$cm->name}\" (cmid={$cm->id}).");
        }

        return Command::SUCCESS;
    }

    /**
     * Follows edit_module_post_actions() of course/modlib.php.
     */
    private function mapOutcome(\grade_outcome $outcome, \stdClass $cm): void
    {
        if (empty($outcome->scaleid)) {
            $outcome->add_outcome_to_module((int) $cm->course, (int) $cm->id);
            return;
        }

        $outcome->use_in((int) $cm->course);
        $items = \grade_item::fetch_all([
            'itemtype' => 'mod',
            'itemmodule' => $cm->modname,
            'iteminstance' => $cm->instance,
            'courseid' => $cm->course,
        ]) ?: [];

        // Item numbers of outcomes start at 1000.
        $item = new \grade_item();
        $item->courseid = $cm->course;
        $item->itemtype = 'mod';
        $item->itemmodule = $cm->modname;
        $item->iteminstance = $cm->instance;
        $item->itemnumber = max(999, ...array_map(fn(\grade_item $existing): int => (int) $existing->itemnumber, array_values($items))) + 1;
        $item->itemname = $outcome->fullname;
        $item->outcomeid = $outcome->id;
        $item->gradetype = GRADE_TYPE_SCALE;
        $item->scaleid = $outcome->scaleid;
        $item->insert('moosh');

        if ($items !== []) {
            $first = reset($items);
            $item->set_parent($first->categoryid);
            $item->move_after_sortorder($first->sortorder);
        }
        $category = $item->get_parent_category();
        if ($item->set_aggregation_fields_for_aggregation(0, $category->aggregation)) {
            $item->update('moosh');
        }
    }

    private function unmapOutcome(\grade_outcome $outcome, \stdClass $cm): void
    {
        if (empty($outcome->scaleid)) {
            $outcome->remove_outcome_from_module((int) $cm->course, (int) $cm->id);
            return;
        }

        $items = \grade_item::fetch_all([
            'itemtype' => 'mod',
            'itemmodule' => $cm->modname,
            'iteminstance' => $cm->instance,
            'courseid' => $cm->course,
            'outcomeid' => $outcome->id,
        ]) ?: [];
        // Grade items delete their files with the file storage class, but do not load it.
        get_file_storage();
        foreach ($items as $item) {
            $item->delete('moosh');
        }
    }
}
