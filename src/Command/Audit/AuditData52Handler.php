<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

use Moosh2\Command\BaseHandler;
use Moosh2\Output\ResultFormatter;
use Moosh2\Output\VerboseLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:data implementation for Moodle 5.2.
 */
class AuditData52Handler extends BaseHandler
{
    public function configureCommand(Command $command): void
    {
        $command
            ->addOption('type', 't', InputOption::VALUE_REQUIRED, 'Comma-separated file types to scan: ' . implode(', ', array_keys($this->scanners())))
            ->addOption('max-size', null, InputOption::VALUE_REQUIRED, 'Do not scan files larger than this, in MB', '10')
            ->addOption('fail-on-issues', null, InputOption::VALUE_NONE, 'Exit with code 1 if anything is found');

        $command->addExampleUsage('Scan all the supported files', '');
        $command->addExampleUsage('Export the suspicious SVG images', '--type=svg -o csv');
        $command->addExampleUsage('Scan only the HTML files', '--type=html');
        $command->addExampleUsage('Fail a scheduled check when anything is found', '--fail-on-issues');
    }

    /** @return array<string, FileScanner> */
    private function scanners(): array
    {
        return ['svg' => new SvgScanner(), 'html' => new HtmlScanner()];
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $verbose = new VerboseLogger($output);
        $format = $input->getOption('output');
        $scanners = $this->scanners();
        $type = $input->getOption('type');
        $types = $type === null ? array_keys($scanners) : array_map('trim', explode(',', $type));
        if (array_diff($types, array_keys($scanners))) {
            $output->writeln('<error>Invalid --type, use: ' . implode(', ', array_keys($scanners)) . '</error>');
            return Command::FAILURE;
        }
        $maxSize = (string) $input->getOption('max-size');
        if (!ctype_digit($maxSize) || (int) $maxSize < 1) {
            $output->writeln('<error>--max-size must be a positive number of MB</error>');
            return Command::FAILURE;
        }
        $maxSize = (int) $maxSize * 1024 * 1024;

        $fs = get_file_storage();
        $rows = [];
        $scanned = 0;
        foreach (array_unique($types) as $type) {
            $scanner = $scanners[$type];

            // Match by the name too, as the stored MIME type may be wrong.
            $where = [];
            $params = [];
            foreach ($scanner->mimetypes() as $i => $mimetype) {
                $where[] = $DB->sql_like('mimetype', ":mimetype$i", false);
                $params["mimetype$i"] = $DB->sql_like_escape($mimetype) . '%';
            }
            foreach ($scanner->extensions() as $i => $extension) {
                $where[] = $DB->sql_like('filename', ":extension$i", false);
                $params["extension$i"] = '%' . $DB->sql_like_escape($extension);
            }

            // Many records can share one content, which is scanned once.
            $findings = [];
            $records = $DB->get_recordset_select('files', "filename <> '.' AND (" . implode(' OR ', $where) . ')', $params, 'id');
            foreach ($records as $record) {
                if (!isset($findings[$record->contenthash])) {
                    $verbose->step("Scanning file {$record->id}: {$record->filename}");
                    $findings[$record->contenthash] = $this->scanFile($fs->get_file_instance($record), $scanner, $maxSize);
                    $scanned++;
                }
                if (!$findings[$record->contenthash]) {
                    continue;
                }
                $filename = $record->filepath . $record->filename;
                $rows[] = [
                    $type,
                    $record->id,
                    $record->component,
                    $record->filearea,
                    // A file name must not be read as console style tags in a table.
                    $format === 'table' ? OutputFormatter::escape($filename) : $filename,
                    $record->userid ?? '-',
                    $scanner->isInline($record) ? 'inline' : 'download',
                    implode(' ', $findings[$record->contenthash]),
                ];
            }
            $records->close();
        }

        $formatter = new ResultFormatter($output, $format);
        $formatter->display(['type', 'id', 'component', 'filearea', 'filename', 'userid', 'served', 'finding'], $rows);

        // Notes go to stderr, to keep CSV and JSON output valid.
        $notes = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $notes->writeln('Different contents checked: ' . $scanned . ', suspicious file records: ' . count($rows));

        return $rows && $input->getOption('fail-on-issues') ? Command::FAILURE : Command::SUCCESS;
    }

    /** @return string[] */
    private function scanFile(\stored_file $file, FileScanner $scanner, int $maxSize): array
    {
        if ($file->get_filesize() > $maxSize) {
            return ['too-large'];
        }
        try {
            $content = @$file->get_content();
        } catch (\moodle_exception) {
            $content = false;
        }

        return is_string($content) ? $scanner->scan($content, $maxSize) : ['unreadable'];
    }
}
