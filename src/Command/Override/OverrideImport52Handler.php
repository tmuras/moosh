<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Override;

use Moosh2\Command\UserLookupTrait;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * override:import implementation for Moodle 5.2+.
 */
class OverrideImport52Handler extends BaseHandler
{
    use OverrideTrait;
    use UserLookupTrait;

    private const TARGETS = ['username', 'userid', 'groupid'];
    private const SETTINGS = ['open', 'due', 'close', 'extend', 'timelimit', 'attempts', 'password', 'reason'];

    public function configureCommand(Command $command): void
    {
        $command->addArgument('file', InputArgument::REQUIRED, 'CSV file, or "-" for standard input');

        $command->addExampleUsage('Dry run — validate the file and show what would be done', 'extensions.csv');
        $command->addExampleUsage('Import the overrides', 'extensions.csv --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $file = $input->getArgument('file');
        if ($file !== '-' && !is_file($file)) {
            $output->writeln("<error>File '$file' not found.</error>");
            return Command::FAILURE;
        }
        $handle = fopen($file === '-' ? 'php://stdin' : $file, 'r');
        if ($handle === false) {
            $output->writeln("<error>File '$file' can not be read.</error>");
            return Command::FAILURE;
        }

        $header = fgetcsv($handle, null, ',', '"', '');
        $columns = array_map(fn(?string $name): string => strtolower(trim((string) $name, "\xEF\xBB\xBF \t")), $header ?: []);
        $unknown = array_diff($columns, ['cmid', ...self::TARGETS, ...self::SETTINGS]);
        if (!in_array('cmid', $columns, true) || $unknown !== [] || array_intersect(self::TARGETS, $columns) === []) {
            $output->writeln('<error>Invalid header of the CSV file' . ($unknown !== [] ? ', unknown columns: ' . implode(', ', $unknown) : '')
                . '. Expected: cmid, one of ' . implode(', ', self::TARGETS) . ' and any of ' . implode(', ', self::SETTINGS) . '.</error>');
            return Command::FAILURE;
        }

        $activities = [];
        $overrides = [];
        $errors = [];
        for ($number = 2; ($values = fgetcsv($handle, null, ',', '"', '')) !== false; $number++) {
            if ($values === [null]) {
                continue;
            }
            try {
                if (count($values) !== count($columns)) {
                    throw new \RuntimeException('Wrong number of columns.');
                }
                $row = array_map(
                    fn(string $value): ?string => trim($value) === '' ? null : trim($value),
                    array_combine($columns, $values),
                );
                $cmid = $row['cmid'] ?? '';
                $activity = $activities[$cmid] ??= $this->loadActivity($cmid);
                $target = $this->resolveTarget($activity, $row['username'] ?? null, $row['userid'] ?? null, $row['groupid'] ?? null);
                $key = "$cmid " . key($target) . ' ' . current($target);
                if (isset($overrides[$key])) {
                    throw new \RuntimeException('Duplicate, the file already contains an override for the same activity and user or group.');
                }
                $data = $this->prepareOverride($activity, $target, array_intersect_key($row, array_flip(self::SETTINGS)));
                $overrides[$key] = [$activity, $target, $data];
            } catch (\RuntimeException $e) {
                $errors[] = "Row $number: " . $e->getMessage();
            }
        }
        fclose($handle);

        if ($errors !== []) {
            foreach ($errors as $error) {
                $output->writeln("<error>$error</error>");
            }
            $output->writeln('<error>Nothing was imported.</error>');
            return Command::FAILURE;
        }
        if ($overrides === []) {
            $output->writeln('<error>The file has no overrides.</error>');
            return Command::FAILURE;
        }

        $run = $input->getOption('run');
        if (!$run) {
            $output->writeln('<info>Dry run — the following overrides would be saved (use --run to execute):</info>');
        }
        $created = 0;
        foreach ($overrides as [$activity, $target, $data]) {
            $isNew = empty($data['id']);
            $created += $isNew ? 1 : 0;
            if ($run) {
                $this->saveOverride($activity, $data);
            } else {
                $output->writeln('  ' . ($isNew ? 'create' : 'update') . ": cmid={$activity->cm->id}, " . key($target) . '=' . current($target)
                    . ', ' . $this->describeOverride($activity, $data));
            }
        }
        $output->writeln(($run ? 'Overrides created: ' : 'Overrides to create: ') . $created . ', '
            . ($run ? 'updated: ' : 'to update: ') . (count($overrides) - $created) . '.');

        return Command::SUCCESS;
    }
}
