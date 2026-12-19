<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

/**
 * SQLite database with the hashes of the files of all the weekly releases of a Moodle branch.
 *
 * It is created by bin/build-moodle-hashes.php, published on moosh-online.com and used by
 * audit:code --check-hashes. The hashes are the ones of git: SHA1 of "blob <size>\0<content>".
 * One row describes a content of a file, which did not change from release "first" to "last".
 */
class HashDatabase
{
    public const SCHEMA = <<<'SQL'
        CREATE TABLE release (id INTEGER PRIMARY KEY, name TEXT NOT NULL, version TEXT NOT NULL);
        CREATE TABLE file (path TEXT NOT NULL, hash BLOB NOT NULL, first INTEGER NOT NULL, last INTEGER NOT NULL,
            PRIMARY KEY (path, first)) WITHOUT ROWID;
        SQL;

    private const MAX_SIZE = 500 * 1024 * 1024;

    private \PDO $db;

    /** Uncompressed copy of the verified database. */
    private string $temporary;

    /**
     * Open a gzipped database, signed in the file with the same name and ".sig" added.
     * The signature is checked every time, the file may have been changed since the download.
     */
    public function __construct(string $file, string $publicKeyFile, string $branch)
    {
        $data = self::verified(
            is_file($file) ? @file_get_contents($file) : false,
            is_file("$file.sig") ? @file_get_contents("$file.sig") : false,
            $file,
            $publicKeyFile,
            $branch,
        );
        // Created with access for the current user only.
        $this->temporary = tempnam(sys_get_temp_dir(), 'moosh');
        if (file_put_contents($this->temporary, $data) !== strlen($data)) {
            throw new \RuntimeException('Can not write a temporary file.');
        }
        $this->db = new \PDO("sqlite:{$this->temporary}", options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA query_only = ON');
    }

    public function __destruct()
    {
        if (isset($this->temporary)) {
            @unlink($this->temporary);
        }
    }

    /** The uncompressed database, after checking the signature. */
    private static function verified(
        string|false $compressed,
        string|false $signature,
        string $name,
        string $publicKeyFile,
        string $branch,
    ): string {
        if ($compressed === false || $signature === false) {
            throw new \RuntimeException("Can not read $name and its signature $name.sig");
        }
        HashSignature::verify($compressed, $signature, $publicKeyFile, $branch);
        $data = @gzdecode($compressed, self::MAX_SIZE);
        if ($data === false || !str_starts_with($data, "SQLite format 3\0")) {
            throw new \RuntimeException("$name is not a hash database");
        }

        return $data;
    }

    public static function url(string $branch): string
    {
        return "https://moosh-online.com/data/moodle-hashes-$branch.sqlite.gz";
    }

    /** Where the downloaded database is kept. */
    public static function cacheFile(string $branch): string
    {
        $cache = getenv('XDG_CACHE_HOME') ?: (getenv('HOME') ? getenv('HOME') . '/.cache' : null);
        if ($cache === null) {
            throw new \RuntimeException('HOME is not set, use --hashes-db.');
        }

        return "$cache/moosh/moodle-hashes-$branch.sqlite.gz";
    }

    /** Download a database and its signature. The target is replaced only by a correctly signed one. */
    public static function download(string $url, string $target, string $publicKeyFile, string $branch): void
    {
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true)) {
            throw new \RuntimeException("Can not create $directory, use --hashes-db.");
        }
        $context = stream_context_create(['http' => ['timeout' => 60]]);
        $data = @file_get_contents($url, context: $context, length: self::MAX_SIZE);
        $signature = @file_get_contents("$url.sig", context: $context, length: 4096);
        if ($data === false || $signature === false) {
            throw new \RuntimeException("Can not download $url and its signature");
        }
        self::verified($data, $signature, $url, $publicKeyFile, $branch);

        foreach ([$target => $data, "$target.sig" => $signature] as $file => $content) {
            $temporary = "$file." . getmypid();
            if (@file_put_contents($temporary, $content) !== strlen($content) || !rename($temporary, $file)) {
                @unlink($temporary);
                throw new \RuntimeException("Can not write $file");
            }
        }
    }

    /** ID of the release with the given name, like "5.3.2+ (Build: 20261215)". */
    public function releaseId(string $name): ?int
    {
        $statement = $this->db->prepare('SELECT id FROM release WHERE name = ?');
        $statement->execute([$name]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function latestRelease(): string
    {
        return (string) $this->db->query('SELECT name FROM release ORDER BY id DESC LIMIT 1')->fetchColumn();
    }

    /**
     * @return array{array<string, string>, array<string, array<string, true>>} Hash of every file
     * of the given release, and all the hashes each file ever had.
     */
    public function hashes(?int $release): array
    {
        $current = $known = [];
        foreach ($this->db->query('SELECT path, hash, first, last FROM file', \PDO::FETCH_NUM) as [$path, $hash, $first, $last]) {
            $known[$path][$hash] = true;
            if ($release !== null && $release >= $first && $release <= $last) {
                $current[$path] = $hash;
            }
        }

        return [$current, $known];
    }

    public static function hashFile(string $file): ?string
    {
        $size = @filesize($file);
        if ($size === false || !is_readable($file)) {
            return null;
        }
        $context = hash_init('sha1');
        hash_update($context, "blob $size\0");
        hash_update_file($context, $file);

        return hash_final($context, true);
    }
}
