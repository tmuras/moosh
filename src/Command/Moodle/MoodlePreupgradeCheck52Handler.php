<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Moodle;

use Moosh2\Command\BaseHandler;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * moodle:preupgrade-check implementation for Moodle 5.2+.
 *
 * Requirements: https://moodledev.io/general/releases/5.3
 */
class MoodlePreupgradeCheck52Handler extends BaseHandler
{
    private const DATABASES = [
        'postgres' => ['PostgreSQL', '17'],
        'mysql' => ['MySQL', '8.4'],
        'mariadb' => ['MariaDB', '11.4'],
        'mssql' => ['Microsoft SQL Server', '15'], // 2019 is version 15.
        'auroramysql' => ['Aurora MySQL', '8.0'],
    ];

    /** @var array<int, array{string, string, string}> */
    private array $rows = [];

    public function configureCommand(Command $command): void
    {
        $command->addExampleUsage('Check if the site can be upgraded', '');
        $command->addExampleUsage('Get the results as JSON', '-o json');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $this->rows = [];
        $this->checkVersions();
        $this->checkClassicTheme();
        $this->checkPenalties();

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(['check', 'status', 'details'], $this->rows);

        return in_array('FAIL', array_column($this->rows, 1), true) ? Command::FAILURE : Command::SUCCESS;
    }

    private function add(string $check, string $status, string $details): void
    {
        $this->rows[] = [$check, $status, $details];
    }

    private function checkVersions(): void
    {
        global $CFG, $DB;

        $branch = (int) $CFG->branch;
        $this->add('Moodle version', 'OK', $CFG->release . ($branch >= 503 ? ' — already on 5.3 or later' : ', required: 4.4 or later'));

        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
        $phpTooNew = version_compare(PHP_VERSION, '8.5.0', '>=');
        $this->add(
            'PHP version',
            $phpOk ? ($phpTooNew ? 'WARNING' : 'OK') : 'FAIL',
            PHP_VERSION . ' (CLI), ' . ($phpTooNew ? 'supported: 8.3 and 8.4' : 'required: 8.3.0') . '. Check PHP of the web server as well.',
        );
        $this->add('PHP 64-bit', PHP_INT_SIZE >= 8 ? 'OK' : 'FAIL', PHP_INT_SIZE * 8 . '-bit');
        $this->add('PHP extension sodium', extension_loaded('sodium') ? 'OK' : 'FAIL', extension_loaded('sodium') ? 'loaded' : 'missing');
        $maxInputVars = (int) ini_get('max_input_vars');
        $this->add(
            'PHP max_input_vars',
            $maxInputVars >= 5000 ? 'OK' : 'FAIL',
            "$maxInputVars (CLI), required: 5000. Check PHP of the web server as well.",
        );

        $family = $DB->get_dbfamily();
        $vendor = $DB->get_dbvendor();
        $key = isset(self::DATABASES[$vendor]) ? $vendor : $family;
        $info = $DB->get_server_info();
        if (isset(self::DATABASES[$key])) {
            [$name, $required] = self::DATABASES[$key];
            $this->add(
                'Database version',
                version_compare($info['version'], $required, '>=') ? 'OK' : 'FAIL',
                "$name {$info['version']}, required: $required",
            );
        } else {
            $this->add('Database version', 'FAIL', "Unsupported database: $vendor");
        }
    }

    /**
     * Moodle 5.3 does not include the Classic theme.
     */
    private function checkClassicTheme(): void
    {
        global $CFG, $DB;

        $uses = [];
        if (($CFG->theme ?? '') === 'classic') {
            $forced = isset($CFG->config_php_settings['theme']) ? ' (set in config.php, remove it there)' : '';
            $uses[] = "site theme$forced";
        }
        foreach (['course' => 'courses', 'course_categories' => 'categories', 'cohort' => 'cohorts', 'user' => 'users'] as $table => $label) {
            $count = $DB->count_records($table, ['theme' => 'classic']);
            if ($count > 0) {
                $uses[] = "$label: $count";
            }
        }
        $this->add(
            'Classic theme in use',
            $uses === [] ? 'OK' : 'WARNING',
            $uses === [] ? 'no' : implode(', ', $uses) . '. The theme is removed in 5.3 and Boost will be used instead.',
        );

        $children = [];
        foreach (\core_component::get_plugin_list('theme') as $name => $dir) {
            if ($name === 'classic' || !is_readable("$dir/config.php")) {
                continue;
            }
            if (in_array('classic', \theme_config::load($name)->parents ?: [], true)) {
                $children[] = $name;
            }
        }
        $this->add(
            'Themes based on Classic',
            $children === [] ? 'OK' : 'FAIL',
            $children === [] ? 'none' : implode(', ', $children),
        );
    }

    /**
     * The upgrade to 5.3 freezes gradebooks with penalties that were calculated incorrectly.
     */
    private function checkPenalties(): void
    {
        global $DB;

        $courses = $DB->get_fieldset_sql(
            'SELECT DISTINCT i.courseid
               FROM {grade_grades} g
               JOIN {grade_items} i ON i.id = g.itemid
              WHERE g.deductedmark > 0
           ORDER BY i.courseid',
        );
        $this->add(
            'Grade penalties',
            $courses === [] ? 'OK' : 'WARNING',
            $courses === [] ? 'not used' : 'Gradebooks of these courses may get frozen: ' . implode(', ', $courses)
                . '. Run gradebook:freeze-list after the upgrade.',
        );
    }
}
