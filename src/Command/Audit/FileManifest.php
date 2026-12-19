<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

/**
 * List of the files and directories of a standard Moodle, as used by audit:code.
 *
 * The format is gzipped text: a header line with the Moodle release, then one line per path in
 * byte order, as "N suffix", where N is the number of bytes shared with the previous path.
 * Directories end with "/". Paths are relative to the root of the Moodle package.
 */
class FileManifest
{
    /** @param array<string, true> $paths */
    public function __construct(
        public readonly string $release,
        private readonly array $paths,
    ) {
    }

    public static function path(string $branch): string
    {
        return dirname(__DIR__, 3) . "/includes/moodle-files/$branch.gz";
    }

    public static function load(string $file): self
    {
        // Not gzfile(), which does not work inside a phar.
        $data = is_file($file) ? gzdecode(file_get_contents($file)) : false;
        if ($data === false) {
            throw new \RuntimeException("Can not read the list of Moodle files: $file");
        }

        $lines = explode("\n", rtrim($data, "\n"));
        $release = array_shift($lines);
        $paths = [];
        $previous = '';
        foreach ($lines as $line) {
            [$shared, $suffix] = explode(' ', $line, 2);
            $previous = substr($previous, 0, (int) $shared) . $suffix;
            $paths[$previous] = true;
        }

        return new self($release, $paths);
    }

    /**
     * Encode a list of paths. Parent directories are added.
     *
     * @param string[] $paths
     */
    public static function encode(string $release, array $paths): string
    {
        $all = [];
        foreach ($paths as $path) {
            $all[$path] = true;
            for ($i = strpos($path, '/'); $i !== false; $i = strpos($path, '/', $i + 1)) {
                $all[substr($path, 0, $i + 1)] = true;
            }
        }
        $all = array_map('strval', array_keys($all));
        sort($all, SORT_STRING);

        $data = $release . "\n";
        $previous = '';
        foreach ($all as $path) {
            $shared = strspn($path ^ $previous, "\0");
            $data .= $shared . ' ' . substr($path, $shared) . "\n";
            $previous = $path;
        }

        return gzencode($data, 9);
    }

    /** @param array<string, true> $paths */
    public function withPaths(array $paths): self
    {
        return new self($this->release, $this->paths + $paths);
    }

    public function has(string $path): bool
    {
        return isset($this->paths[$path]);
    }

    public function count(): int
    {
        return count($this->paths);
    }
}
