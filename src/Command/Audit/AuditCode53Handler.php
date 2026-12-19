<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

use Moosh2\Command\BaseHandler;
use Moosh2\Command\TimeParserTrait;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:code implementation for Moodle 5.3.
 */
class AuditCode53Handler extends BaseHandler
{
    use TimeParserTrait;

    /** Added to every installation, relative to the root. */
    private const EXPECTED = ['config.php', 'vendor/', 'node_modules/', '.git/'];

    private FileManifest $manifest;

    private string $root;

    private bool $all;

    private bool $expand;

    private array $rows = [];

    /** @var string[] */
    private array $skipped = [];

    private int $unreadable = 0;

    /** Files which are expected, but their content can not be verified. */
    private int $unverifiable = 0;

    /** Null when the hashes are not checked. */
    private ?array $knownHashes = null;

    /** Hashes of the installed release, empty if it is not in the database. */
    private array $releaseHashes = [];

    public function configureCommand(Command $command): void
    {
        $command
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Also check config.php, vendor/, node_modules/ and .git/')
            ->addOption('expand', null, InputOption::VALUE_NONE, 'List every file inside of new directories')
            ->addOption('check-hashes', null, InputOption::VALUE_NONE, 'Also find modified files, downloads the hash database if needed')
            ->addOption('update-hashes', null, InputOption::VALUE_NONE, 'Download the hash database again, implies --check-hashes')
            ->addOption('hashes-db', null, InputOption::VALUE_REQUIRED, 'Use this signed hash database (.sqlite.gz), implies --check-hashes')
            ->addOption('public-key', null, InputOption::VALUE_REQUIRED, 'Verify the hash database with this key instead of the one of moosh')
            ->addOption('fail-on-issues', null, InputOption::VALUE_NONE, 'Exit with code 1 if anything is found');

        $command->addExampleUsage('List additional files and directories', '');
        $command->addExampleUsage('List every new file', '--expand -o csv');
        $command->addExampleUsage('Also find modified files', '--check-hashes');
        $command->addExampleUsage('Fail a scheduled check when anything is found', '--fail-on-issues');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $application = $this->moodleDirectory($input);
        if ($application === null) {
            $output->writeln('<error>Could not find a Moodle installation, use --moodle-path.</error>');
            return Command::FAILURE;
        }
        // Since Moodle 5.1 the web root is the public/ directory of the package.
        $this->root = basename($application) === 'public' && is_file(dirname($application) . '/composer.json')
            ? dirname($application) : $application;

        $version = \Moosh2\Bootstrap\MoodleVersion::fromMoodleDir($application);
        try {
            $this->manifest = FileManifest::load(FileManifest::path($version->getBranch()));
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        // Notes go to stderr, to keep CSV and JSON output valid.
        $notes = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $this->knownHashes = null;
        $this->releaseHashes = [];
        if ($input->getOption('check-hashes') || $input->getOption('update-hashes') || $input->getOption('hashes-db') !== null) {
            try {
                $this->loadHashes($input, $notes, $version->getBranch(), $version->getRelease());
            } catch (\RuntimeException | \PDOException $e) {
                $output->writeln('<error>' . $e->getMessage() . '</error>');
                return Command::FAILURE;
            }
        }

        $this->all = (bool) $input->getOption('all');
        $this->expand = (bool) $input->getOption('expand');
        $this->rows = $this->skipped = [];
        $this->unreadable = $this->unverifiable = 0;
        $this->walk('', false);

        $format = $input->getOption('output');
        if ($format === 'table') {
            // File names must not be read as console style tags.
            foreach ($this->rows as &$row) {
                $row[1] = OutputFormatter::escape($row[1]);
            }
            unset($row);
        }
        $formatter = new ResultFormatter($output, $format);
        $formatter->display(['type', 'path', 'files', 'php files', 'plugin', 'modified'], $this->rows);

        $notes->writeln("Compared {$this->root} ({$version->getRelease()}) with Moodle {$this->manifest->release}.");
        if (!$this->releaseHashes && $version->getNumericVersion() > (float) $this->manifestVersion()) {
            $notes->writeln('This Moodle is newer than the list of files, standard files may be reported as new.');
        }
        if ($this->unverifiable) {
            $notes->writeln("Not verifiable: {$this->unverifiable} files generated by Composer in vendor/.");
        }
        if ($this->skipped) {
            $notes->writeln('Not checked (see --all): ' . implode(', ', $this->skipped));
        }
        $notes->writeln(($this->knownHashes === null ? 'Additional entries: ' : 'Additional and modified entries: ') . count($this->rows)
            . ($this->unreadable ? ", unreadable: {$this->unreadable}" : ''));

        // What could not be read must not pass the check.
        return ($this->rows || $this->unreadable) && $input->getOption('fail-on-issues') ? Command::FAILURE : Command::SUCCESS;
    }

    private function loadHashes(InputInterface $input, OutputInterface $notes, string $branch, string $release): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new \RuntimeException('The PHP extension pdo_sqlite is required (package php-sqlite3).');
        }

        $key = $input->getOption('public-key');
        $key = $key === null ? HashSignature::publicKeyFile() : $this->absolute($key);
        if (!is_file($key)) {
            throw new \RuntimeException("No public key to verify the hash database with: $key");
        }

        $file = $input->getOption('hashes-db');
        $downloaded = false;
        if ($file !== null) {
            $file = $this->absolute($file);
        } else {
            $file = HashDatabase::cacheFile($branch);
            if ($input->getOption('update-hashes') || !is_file($file)) {
                $notes->writeln('Downloading ' . HashDatabase::url($branch));
                HashDatabase::download(HashDatabase::url($branch), $file, $key, $branch);
                $downloaded = true;
            }
        }

        $database = new HashDatabase($file, $key, $branch);
        $id = $database->releaseId($release);
        // A newer Moodle than the cached database: try to get a newer one.
        if ($id === null && !$downloaded && $input->getOption('hashes-db') === null) {
            try {
                $notes->writeln("$release is not in the hash database, downloading it again.");
                HashDatabase::download(HashDatabase::url($branch), $file, $key, $branch);
                $database = new HashDatabase($file, $key, $branch);
                $id = $database->releaseId($release);
            } catch (\RuntimeException $e) {
                $notes->writeln($e->getMessage());
            }
        }

        [$this->releaseHashes, $this->knownHashes] = $database->hashes($id);
        if ($id === null) {
            $notes->writeln("$release is not in the hash database (latest: {$database->latestRelease()}), "
                . 'files are compared with all the releases.');
            // The bundled list has no vendor/, take it from all the releases of the database.
            $vendor = preg_grep('~^vendor/~', array_keys($this->knownHashes));
            $this->manifest = $this->manifest->withPaths($this->paths($vendor));
            return;
        }

        // The names are compared with the same release too. githash.php is added by packaging.
        $this->manifest = new FileManifest(
            $release,
            $this->paths(array_merge(array_keys($this->releaseHashes), ['githash.php'])),
        );
    }

    private function absolute(string $path): string
    {
        return $path !== '' && $path[0] !== '/' ? \Moosh2\Application::getOriginalCwd() . '/' . $path : $path;
    }

    /** @return array<string, true> The files and all their directories. */
    private function paths(array $files): array
    {
        $paths = [];
        foreach ($files as $path) {
            $paths[$path] = true;
            for ($i = strpos($path, '/'); $i !== false; $i = strpos($path, '/', $i + 1)) {
                $paths[substr($path, 0, $i + 1)] = true;
            }
        }

        return $paths;
    }

    private function checkHash(string $path): void
    {
        $file = "{$this->root}/$path";
        if ($path === 'githash.php') {
            // Differs in every build. It must contain nothing but the assignment.
            if (!preg_match('~^<\?php\s+\$githash = \'[0-9a-f]+\';\s*$~', (string) @php_strip_whitespace($file))) {
                $this->addRow('modified', $path, '', '', '');
            }
            return;
        }
        // In the list bundled with moosh, but not in the database.
        if (!isset($this->knownHashes[$path])) {
            return;
        }
        // Stored with an empty hash.
        if (isset($this->knownHashes[$path][''])) {
            $this->unverifiable++;
            return;
        }

        $hash = HashDatabase::hashFile($file);
        if ($hash === null) {
            $this->unreadable++;
            $this->addRow('unreadable', $path, '', '', '');
        } else if (!isset($this->knownHashes[$path][$hash])) {
            $this->addRow('modified', $path, '', '', '');
        } else if (isset($this->releaseHashes[$path]) && $this->releaseHashes[$path] !== $hash) {
            $this->addRow('other-release', $path, '', '', '');
        }
    }

    /** The numeric version, stored in the header of the list after the release. */
    private function manifestVersion(): string
    {
        return preg_match('~\[([\d.]+)\]$~', $this->manifest->release, $match) ? $match[1] : '0';
    }

    private function moodleDirectory(InputInterface $input): ?string
    {
        $path = $input->getOption('moodle-path') ?? (new \Moosh2\Bootstrap\MoodlePathResolver())->resolve();
        if ($path !== null && $path !== '' && $path[0] !== '/') {
            $path = \Moosh2\Application::getOriginalCwd() . '/' . $path;
        }
        $path = $path === null ? false : realpath($path);

        return $path !== false && is_file("$path/version.php") ? $path : null;
    }

    /**
     * Report the entries of a directory which are not in the list.
     *
     * @param string $directory Relative to the root, empty or ending with "/".
     * @param bool $new True inside of a directory which is not standard, with --expand.
     */
    private function walk(string $directory, bool $new): void
    {
        foreach ($this->entries($directory) as $name) {
            $path = $directory . $name;
            $full = "{$this->root}/$path";
            $link = is_link($full);
            $isDirectory = !$link && is_dir($full);
            $key = $isDirectory ? "$path/" : $path;

            // vendor/ is checked when the hash database has it.
            if (!$this->all && in_array($key, self::EXPECTED, true)
                && !($key === 'vendor/' && $this->manifest->has($key))) {
                $this->skipped[] = $key;
                continue;
            }

            // Links are not followed. Standard Moodle has none, so every link is reported,
            // as what it points to is not checked.
            $standard = !$new && !$link && $this->manifest->has($key);
            if ($standard) {
                if ($isDirectory) {
                    $this->walk($key, false);
                } else if ($this->knownHashes !== null) {
                    $this->checkHash($path);
                }
                continue;
            }

            if ($isDirectory) {
                [$files, $php] = $this->countFiles($key);
                // Some Composer packages contain empty directories, which the file lists do not have.
                if ($files === 0 && str_starts_with($key, 'vendor/')) {
                    continue;
                }
                $this->addRow('directory', $key, $files, $php, $this->component($full));
                if ($this->expand) {
                    $this->walk($key, true);
                }
            } else {
                $this->addRow($link ? 'link' : 'file', $path, '', '', '');
            }
        }
    }

    /** @return string[] */
    private function entries(string $directory): array
    {
        $names = @scandir("{$this->root}/$directory");
        if ($names === false) {
            $this->unreadable++;
            return [];
        }

        return array_values(array_diff($names, ['.', '..']));
    }

    /** @return array{int, int} All the files and the PHP files. */
    private function countFiles(string $directory): array
    {
        $files = $php = 0;
        foreach ($this->entries($directory) as $name) {
            $full = "{$this->root}/$directory$name";
            if (!is_link($full) && is_dir($full)) {
                [$moreFiles, $morePhp] = $this->countFiles("$directory$name/");
                $files += $moreFiles;
                $php += $morePhp;
            } else {
                $files++;
                $php += preg_match('~\.(php\d?|phtml|phar)$~i', $name);
            }
        }

        return [$files, $php];
    }

    /** Component name of a plugin in the given directory. The file is read, never executed. */
    private function component(string $directory): string
    {
        $file = "$directory/version.php";
        $content = is_file($file) ? (string) @file_get_contents($file, length: 65536) : '';

        return preg_match('~\$plugin->component\s*=\s*[\'"](\w+)[\'"]~', $content, $match) ? $match[1] : '';
    }

    private function addRow(string $type, string $path, int|string $files, int|string $php, string $component): void
    {
        $modified = @lstat("{$this->root}/$path")['mtime'] ?? 0;
        $this->rows[] = [$type, $path, $files, $php, $component, $this->formatTime($modified)];
    }
}
