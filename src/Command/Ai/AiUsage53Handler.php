<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Ai;

use Moosh2\Command\BaseHandler;
use Moosh2\Command\TimeParserTrait;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * ai:usage implementation for Moodle 5.3, which records the course of each request.
 */
class AiUsage53Handler extends BaseHandler
{
    use TimeParserTrait;

    private const GROUPS = [
        'provider' => 'r.provider',
        'model' => 'r.model',
        'action' => 'r.actionname',
        'course' => 'r.courseid',
        'user' => 'r.userid',
        'error' => 'r.errorcode',
        'day' => null,
    ];

    public function configureCommand(Command $command): void
    {
        $command
            ->addOption('by', null, InputOption::VALUE_REQUIRED, 'Group by: ' . implode(', ', array_keys(self::GROUPS)), 'provider')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Only requests made since: Unix timestamp or a PHP date')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Only requests made before: Unix timestamp or a PHP date')
            ->addOption('courseid', null, InputOption::VALUE_REQUIRED, 'Only requests made in this course')
            ->addOption('userid', null, InputOption::VALUE_REQUIRED, 'Only requests made by this user');

        $command->addExampleUsage('Usage by provider', '');
        $command->addExampleUsage('Usage by course in the last 30 days', '--by=course --from="-30 days"');
        $command->addExampleUsage('Daily usage of one user as CSV', '--by=day --userid=5 -o csv');
        $command->addExampleUsage('What kind of errors were returned by providers', '--by=error');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $by = $input->getOption('by');
        if (!array_key_exists($by, self::GROUPS)) {
            $output->writeln("<error>Invalid --by '$by'. Available: " . implode(', ', array_keys(self::GROUPS)) . '.</error>');
            return Command::FAILURE;
        }

        $where = ['1 = 1'];
        $params = [];
        try {
            foreach (['from' => '>=', 'to' => '<'] as $option => $operator) {
                if ($input->getOption($option) !== null) {
                    $where[] = "r.timecreated $operator :time$option";
                    $params["time$option"] = $this->parseTime($input->getOption($option), "--$option");
                }
            }
            foreach (['courseid', 'userid'] as $option) {
                $value = $input->getOption($option);
                if ($value !== null) {
                    if (!ctype_digit($value)) {
                        throw new \RuntimeException("--$option has to be a number.");
                    }
                    $where[] = "r.$option = :$option";
                    $params[$option] = $value;
                }
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $where = implode(' AND ', $where);

        $rows = $by === 'day' ? $this->getDailyUsage($where, $params) : $this->getUsage($by, $where, $params);

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(
            [$by, 'requests', 'failed', 'users', 'prompt tokens', 'completion tokens', 'total tokens'],
            $rows,
        );

        return Command::SUCCESS;
    }

    private function getUsage(string $by, string $where, array $params): array
    {
        global $DB;

        $field = self::GROUPS[$by];
        $records = $DB->get_recordset_sql(
            "SELECT $field AS item,
                    COUNT(r.id) AS requests,
                    SUM(CASE WHEN r.success = 1 THEN 0 ELSE 1 END) AS failed,
                    COUNT(DISTINCT r.userid) AS users,
                    COALESCE(SUM(r.prompttokens), 0) AS prompttokens,
                    COALESCE(SUM(r.completiontokens), 0) AS completiontokens
               FROM {ai_action_register} r
              WHERE $where
           GROUP BY $field
           ORDER BY COUNT(r.id) DESC, $field",
            $params,
        );

        $rows = [];
        foreach ($records as $record) {
            $rows[] = [
                $this->getLabel($by, $record->item),
                (int) $record->requests,
                (int) $record->failed,
                (int) $record->users,
                (int) $record->prompttokens,
                (int) $record->completiontokens,
                $record->prompttokens + $record->completiontokens,
            ];
        }
        $records->close();

        return $rows;
    }

    /**
     * Days depend on the time zone, so they are not grouped by the database.
     */
    private function getDailyUsage(string $where, array $params): array
    {
        global $DB;

        $days = [];
        $users = [];
        $records = $DB->get_recordset_sql(
            "SELECT r.id, r.timecreated, r.success, r.userid, r.prompttokens, r.completiontokens
               FROM {ai_action_register} r
              WHERE $where
           ORDER BY r.timecreated, r.id",
            $params,
        );
        foreach ($records as $record) {
            $day = userdate((int) $record->timecreated, '%Y-%m-%d', 99, false);
            $days[$day] ??= [$day, 0, 0, 0, 0, 0, 0];
            $users[$day][$record->userid] = true;
            $days[$day][1]++;
            $days[$day][2] += $record->success ? 0 : 1;
            $days[$day][3] = count($users[$day]);
            $days[$day][4] += (int) $record->prompttokens;
            $days[$day][5] += (int) $record->completiontokens;
            $days[$day][6] = $days[$day][4] + $days[$day][5];
        }
        $records->close();

        return array_values($days);
    }

    private function getLabel(string $by, string|int|null $item): string
    {
        global $DB;

        if ($by === 'course') {
            // See \core_ai\manager::resolve_courseid().
            return match ((int) $item) {
                -1 => '(outside of courses)',
                0 => '(not known yet)',
                default => ($DB->get_field('course', 'shortname', ['id' => $item]) ?: '(deleted)') . " (ID=$item)",
            };
        }
        if ($by === 'user') {
            return ($DB->get_field('user', 'username', ['id' => $item]) ?: '(deleted)') . " (ID=$item)";
        }

        return (string) $item === '' ? ($by === 'error' ? '(none)' : '(unknown)') : (string) $item;
    }
}
