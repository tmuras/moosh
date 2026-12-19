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
 * audit:xss implementation for Moodle 5.2.
 */
class AuditXss52Handler extends BaseHandler
{
    use ScriptDetectionTrait;

    /** Logs and caches, not displayed as content. */
    private const SKIP_TABLES = 'logstore_standard_log,log,sessions,config_log,task_log,upgrade_log,backup_logs,cache_filters,cache_text';

    public function configureCommand(Command $command): void
    {
        $command
            ->addOption('tables', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of tables to scan (default: all)')
            ->addOption('skip-tables', null, InputOption::VALUE_REQUIRED, 'Comma-separated tables to skip', self::SKIP_TABLES)
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max matches reported per table, 0 for no limit', '100')
            ->addOption('snippet-length', null, InputOption::VALUE_REQUIRED, 'Max snippet length per match', '100')
            ->addOption('fail-on-issues', null, InputOption::VALUE_NONE, 'Exit with code 1 if anything is found');

        $command->addExampleUsage('Search the whole database', '');
        $command->addExampleUsage('Search only forum posts and comments', '--tables=forum_posts,comments');
        $command->addExampleUsage('Export all the matches', '--limit=0 -o csv');
        $command->addExampleUsage('Fail a scheduled check when anything is found', '--fail-on-issues');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $DB;

        $verbose = new VerboseLogger($output);
        $format = $input->getOption('output');
        $limit = (string) $input->getOption('limit');
        if (!ctype_digit($limit)) {
            $output->writeln('<error>--limit must be a number, 0 for no limit</error>');
            return Command::FAILURE;
        }
        $limit = (int) $limit;
        $snippetLength = max(20, (int) $input->getOption('snippet-length'));
        $onlyTables = $this->parseList($input->getOption('tables'));
        $skipTables = $this->parseList($input->getOption('skip-tables'));
        // Notes go to stderr, to keep CSV and JSON output valid.
        $notes = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $schema = $DB->get_manager()->get_install_xml_schema();
        $names = array_map(fn($table) => $table->getName(), $schema->getTables());
        if ($unknown = array_diff($onlyTables, $names)) {
            $output->writeln('<error>Unknown table(s): ' . implode(', ', $unknown) . '</error>');
            return Command::FAILURE;
        }

        $rows = [];
        $skipped = 0;
        foreach ($schema->getTables() as $table) {
            $name = $table->getName();
            if (($onlyTables && !in_array($name, $onlyTables, true)) || in_array($name, $skipTables, true)) {
                continue;
            }

            $columns = [];
            $hasUserId = false;
            foreach ($table->getFields() as $field) {
                if ($field->getType() === XMLDB_TYPE_CHAR || $field->getType() === XMLDB_TYPE_TEXT) {
                    $columns[] = $field->getName();
                }
                $hasUserId = $hasUserId || $field->getName() === 'userid';
            }
            if (!$columns || !$table->getField('id')) {
                continue;
            }

            $verbose->step("Searching $name");
            try {
                $matches = 0;
                foreach ($this->searchTable($name, $columns, $hasUserId) as [$id, $column, $userid, $finding, $value, $offset]) {
                    if ($limit && $matches >= $limit) {
                        $notes->writeln("Table $name: only the first $limit matches are listed, see --limit.");
                        break;
                    }
                    $snippet = $this->snippet($value, $offset, $snippetLength);
                    // Stored content must not be read as console style tags in a table.
                    if ($format === 'table') {
                        $snippet = OutputFormatter::escape($snippet);
                    }
                    $rows[] = [$name, $id, $column, $userid, $finding, $snippet];
                    $matches++;
                }
            } catch (\dml_exception $e) {
                $notes->writeln("Could not search table $name: " . $e->getMessage());
                $skipped++;
            }
        }

        $formatter = new ResultFormatter($output, $format);
        $formatter->display(['table', 'id', 'column', 'userid', 'finding', 'snippet'], $rows);

        $notes->writeln('Matches: ' . count($rows) . ($skipped ? ", tables not searched: $skipped" : ''));

        // A table which could not be searched must not pass the check.
        return ($rows || $skipped) && $input->getOption('fail-on-issues') ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @return \Generator<array{int, string, int|string, string, string, int}>
     */
    private function searchTable(string $table, array $columns, bool $hasUserId): \Generator
    {
        global $DB;

        // Block settings are base64 encoded, so they can not be filtered in SQL.
        $encoded = $table === 'block_instances' ? ['configdata'] : [];

        // Only a rough filter, the values are analysed in PHP.
        $where = [];
        $params = [];
        foreach (array_diff($columns, $encoded) as $column) {
            foreach (['<', 'javascript:', 'vbscript:', 'data:text/html'] as $i => $needle) {
                $param = "p_{$column}_$i";
                $where[] = $DB->sql_like($column, ":$param", false);
                $params[$param] = '%' . $DB->sql_like_escape($needle) . '%';
            }
        }
        foreach ($encoded as $column) {
            $where[] = $DB->sql_isnotempty($table, $column, true, true);
        }

        $select = array_merge(['id'], $hasUserId ? ['userid'] : [], array_diff($columns, ['id', 'userid']));
        $records = $DB->get_recordset_select($table, implode(' OR ', $where), $params, 'id', implode(', ', $select));
        try {
            foreach ($records as $record) {
                foreach ($columns as $column) {
                    $value = (string) ($record->$column ?? '');
                    if (in_array($column, $encoded, true)) {
                        // The serialized data is searched as text, it is never unserialized.
                        $value = (string) base64_decode($value);
                    }
                    foreach ($this->analyse($value) as $finding => $offset) {
                        yield [(int) $record->id, $column, $hasUserId ? (int) $record->userid : '-', $finding, $value, $offset];
                    }
                }
            }
        } finally {
            $records->close();
        }
    }

    /** One line of the value around the finding, safe to print on a terminal. */
    private function snippet(string $value, int $offset, int $length): string
    {
        $snippet = mb_scrub(substr($value, max(0, $offset - 20), $length * 4), 'UTF-8');
        $snippet = preg_replace('~[\p{Cc}\p{Cf}\s]+~u', ' ', $snippet);

        return trim(mb_substr($snippet, 0, $length));
    }

    private function parseList(?string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $list))));
    }
}
