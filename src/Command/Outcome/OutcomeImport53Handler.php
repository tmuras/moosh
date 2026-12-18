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
 * outcome:import implementation for Moodle 5.3.
 *
 * The file format and the rules are the same as in grade/edit/outcome/import.php.
 */
class OutcomeImport53Handler extends BaseHandler
{
    use OutcomeTrait;

    private const COLUMNS = ['outcome_name', 'outcome_shortname', 'outcome_description', 'scale_name', 'scale_items', 'scale_description'];

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('file', InputArgument::REQUIRED, 'CSV file, or "-" for standard input')
            ->addOption('courseid', null, InputOption::VALUE_REQUIRED, 'Import the outcomes only for this course');

        $command->addExampleUsage('Dry run — validate the file and show what would be done', 'outcomes.csv');
        $command->addExampleUsage('Import site-wide outcomes', 'outcomes.csv --run');
        $command->addExampleUsage('Import outcomes for one course', 'outcomes.csv --courseid=3 --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $this->loadOutcomeLibrary($output);
        $run = $input->getOption('run');

        try {
            $courseId = $input->getOption('courseid');
            $courseId = $courseId === null ? null : (int) $this->lookupCourse($courseId)->id;
            $rows = $this->readFile($input->getArgument('file'));
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!$run) {
            $output->writeln('<info>Dry run — the following outcomes would be created (use --run to execute):</info>');
        }
        $created = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $shortname = $row['outcome_shortname'];
            if (isset($created[$shortname]) || $this->outcomeExists($shortname, $courseId)) {
                $skipped++;
                $output->writeln("Skipped \"$shortname\", the short name already exists.");
                continue;
            }
            $created[$shortname] = true;
            if (!$run) {
                $output->writeln("  shortname=\"$shortname\", fullname=\"{$row['outcome_name']}\", "
                    . ($row['scale_name'] !== '' ? "scale=\"{$row['scale_name']}\"" : 'no scale'));
                continue;
            }
            $scaleId = $row['scale_name'] !== '' ? $this->getScale($row, $courseId) : null;
            $this->createOutcome($row['outcome_name'], $shortname, $row['outcome_description'], $scaleId, $courseId);
        }
        $output->writeln(($run ? 'Outcomes created: ' : 'Outcomes to create: ') . count($created) . ", skipped: $skipped.");

        return Command::SUCCESS;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readFile(string $file): array
    {
        if ($file !== '-' && !is_file($file)) {
            throw new \RuntimeException("File '$file' not found.");
        }
        $handle = fopen($file === '-' ? 'php://stdin' : $file, 'r');
        if ($handle === false) {
            throw new \RuntimeException("File '$file' can not be read.");
        }

        $header = array_map(
            fn(?string $name): string => trim((string) $name, "\xEF\xBB\xBF \t"),
            fgetcsv($handle, null, ';', '"', '\\') ?: [],
        );
        if (array_diff(['outcome_name', 'outcome_shortname'], $header) !== []) {
            throw new \RuntimeException('Invalid header, the columns outcome_name and outcome_shortname are required. Columns have to be separated with semicolons.');
        }

        $rows = [];
        for ($number = 2; ($values = fgetcsv($handle, null, ';', '"', '\\')) !== false; $number++) {
            if ($values === [null]) {
                continue;
            }
            if (count($values) !== count($header)) {
                throw new \RuntimeException("Row $number: wrong number of columns. Nothing was imported.");
            }
            $row = array_map(trim(...), array_combine($header, $values)) + array_fill_keys(self::COLUMNS, '');
            if ($row['outcome_name'] === '' || $row['outcome_shortname'] === '') {
                throw new \RuntimeException("Row $number: outcome_name and outcome_shortname are required. Nothing was imported.");
            }
            if (($row['scale_name'] === '') !== ($row['scale_items'] === '')) {
                throw new \RuntimeException("Row $number: scale_name and scale_items have to be given together. Nothing was imported.");
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Find a scale with the same name and items in the course or in the site, or create a new one.
     */
    private function getScale(array $row, ?int $courseId): int
    {
        global $DB, $USER;

        $items = implode(',', array_map(trim(...), explode(',', $row['scale_items'])));
        $scales = $DB->get_records_select(
            'scale',
            'name = ? AND courseid ' . ($courseId ? 'IN (0, ?)' : '= ?'),
            [$row['scale_name'], $courseId ?? 0],
            'courseid DESC, id',
        );
        foreach ($scales as $scale) {
            if (implode(',', array_map(trim(...), explode(',', $scale->scale))) === $items) {
                return (int) $scale->id;
            }
        }

        $scale = new \grade_scale();
        $scale->courseid = $courseId ?? 0;
        $scale->userid = $USER->id;
        $scale->name = $row['scale_name'];
        $scale->scale = $items;
        $scale->description = $row['scale_description'];
        $scale->descriptionformat = FORMAT_HTML;

        return (int) $scale->insert('moosh');
    }
}
