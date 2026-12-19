#!/usr/bin/env php
<?php
/**
 * moosh2 — Moodle Shell
 *
 * Creates the database with the file hashes of all the weekly releases of a Moodle branch,
 * used by audit:code --check-hashes. It is published with the documentation site.
 *
 * Usage: php bin/build-moodle-hashes.php [--repo=DIR] [--key=FILE] [--public-key=FILE] [output.sqlite.gz]
 * The output is signed with the private key, see bin/generate-hashes-key.php. The signature is
 * written next to it, with ".sig" added.
 * Without --repo a clone without file contents is kept in ~/.cache/moosh and updated.
 * With --repo the given clone of moodle.git is read and not fetched.
 *
 * vendor/ is not part of Moodle releases. It is installed with Composer from the composer.lock of each
 * release (kept in ~/.cache/moosh, without running scripts or plugins) and its files are hashed too.
 * COMPOSER_BINARY sets the Composer to use.
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use Moosh2\Command\Audit\HashDatabase;
use Moosh2\Command\Audit\HashSignature;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/signing-key.php';

const BRANCH = '503';
const GIT_BRANCH = 'MOODLE_503_STABLE';
const FIRST_TAG = 'v5.3.0';
// Nothing older than this is needed from the history.
const SINCE = '2026-09-01';
const URL = 'https://github.com/moodle/moodle.git';

function fail(string $message): never {
    fwrite(STDERR, "$message\n");
    exit(1);
}

function git(?string $repo, string ...$arguments): string {
    $command = array_merge(['git'], $repo === null ? [] : ['-C', $repo], $arguments);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $output = stream_get_contents($pipes[1]);
    if (proc_close($process) !== 0) {
        fail('Failed: ' . implode(' ', $command));
    }

    return $output;
}

$repo = null;
$keyFile = defaultKeyFile();
$publicKeyFile = HashSignature::publicKeyFile();
$output = dirname(__DIR__) . '/documentation/public/data/moodle-hashes-' . BRANCH . '.sqlite.gz';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--repo=')) {
        $repo = substr($arg, strlen('--repo='));
    } else if (str_starts_with($arg, '--key=')) {
        $keyFile = substr($arg, strlen('--key='));
    } else if (str_starts_with($arg, '--public-key=')) {
        $publicKeyFile = substr($arg, strlen('--public-key='));
    } else if (str_starts_with($arg, '-')) {
        fail("Unknown option $arg");
    } else {
        $output = $arg;
    }
}

// Read the key first, there is no point to do the work without it.
$pem = is_file($keyFile) ? file_get_contents($keyFile) : false;
if ($pem === false) {
    fail("No signing key: $keyFile\nCreate one with: php bin/generate-hashes-key.php");
}
$passphrase = str_contains($pem, 'ENCRYPTED')
    ? (getenv('MOOSH_SIGNING_PASSPHRASE') ?: askPassphrase("Passphrase of $keyFile: "))
    : null;
$privateKey = openssl_pkey_get_private($pem, $passphrase) ?: fail('Can not read the signing key, wrong passphrase?');

if ($repo === null) {
    $repo = dirname(HashDatabase::cacheFile(BRANCH)) . '/moodle-' . BRANCH . '.git';
    if (is_dir($repo)) {
        git($repo, 'fetch', '--tags', 'origin', '+' . GIT_BRANCH . ':' . GIT_BRANCH);
    } else {
        git(null, 'clone', '--bare', '--filter=blob:none', '--single-branch', '--branch', GIT_BRANCH,
            '--shallow-since=' . SINCE, URL, $repo);
    }
    $ref = GIT_BRANCH;
} else {
    $ref = trim(git($repo, 'for-each-ref', '--format=%(refname)', 'refs/remotes/origin/' . GIT_BRANCH)) ?: 'HEAD';
}

// The first release and every release commit after it, oldest first.
$commits = array_merge(
    [trim(git($repo, 'rev-parse', FIRST_TAG . '^{commit}'))],
    array_filter(explode("\n", git($repo, 'log', '--reverse', '--format=%H', '--extended-regexp',
        '--grep=^(weekly release|Moodle release) 5\.3', FIRST_TAG . '..' . $ref))),
);

/**
 * Files which Composer generates. Their content depends on its version and options, so they are
 * stored with an empty hash: expected, but not verifiable.
 */
function isGenerated(string $path): bool {
    return preg_match('~^vendor/(autoload\.php|bin/[^/]+|composer/(autoload_\w+\.php|ClassLoader\.php'
        . '|InstalledVersions\.php|installed\.(php|json)|platform_check\.php|LICENSE))$~', $path) === 1;
}

/**
 * Install vendor/ of one composer.lock and hash it.
 *
 * @return array<string, string> Hex hash, or empty, of every file by path.
 */
function vendorFiles(string $repo, string $commit): array {
    $lock = trim(git($repo, 'rev-parse', "$commit:composer.lock"));
    $directory = dirname(HashDatabase::cacheFile(BRANCH)) . "/vendor-$lock";
    if (!is_file("$directory/complete")) {
        is_dir($directory) || mkdir($directory, 0700, true) || fail("Can not create $directory");
        foreach (['composer.json', 'composer.lock'] as $name) {
            file_put_contents("$directory/$name", git($repo, 'show', "$commit:$name")) !== false
                || fail("Can not write $directory/$name");
        }
        echo "Installing vendor/ in $directory\n";
        // It would name another file than composer.json.
        putenv('COMPOSER');
        // With the development packages: their files are a superset of an installation without them.
        $process = proc_open([getenv('COMPOSER_BINARY') ?: 'composer', 'install', '--working-dir=' . $directory,
            '--prefer-dist', '--no-scripts', '--no-plugins', '--no-interaction', '--ignore-platform-reqs',
            '--no-progress'], [1 => STDERR, 2 => STDERR], $pipes);
        if (proc_close($process) !== 0) {
            fail('composer install failed');
        }
        touch("$directory/complete");
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator("$directory/vendor", FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $file) {
        $path = substr($file->getPathname(), strlen($directory) + 1);
        // Composer falls back to a clone when a download fails, which has other files than the archive.
        if ($file->getFilename() === '.git') {
            fail("$path: a package was installed from source, not from an archive. Remove $directory and run again.");
        }
        if (!$file->isLink() && $file->isFile()) {
            $files[$path] = isGenerated($path) ? '' : bin2hex(HashDatabase::hashFile($file->getPathname())
                ?? fail("Can not read $path"));
        }
    }

    return $files;
}

$temporary = tempnam(sys_get_temp_dir(), 'hashes');
register_shutdown_function(fn() => @unlink($temporary));
$db = new PDO("sqlite:$temporary", options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec(HashDatabase::SCHEMA);
$db->beginTransaction();
$addRelease = $db->prepare('INSERT INTO release (id, name, version) VALUES (?, ?, ?)');
$addFile = $db->prepare('INSERT INTO file (path, hash, first, last) VALUES (?, ?, ?, ?)');
$store = function (string $path, array $range) use ($addFile) {
    $addFile->bindValue(1, $path);
    $addFile->bindValue(2, hex2bin($range[0]), PDO::PARAM_LOB);
    $addFile->bindValue(3, $range[1], PDO::PARAM_INT);
    $addFile->bindValue(4, $range[2], PDO::PARAM_INT);
    $addFile->execute();
};

// Path => [hash, first release, last release] of the current content.
$open = [];
// Releases with the same composer.lock share vendor/.
$vendors = [];
foreach ($commits as $id => $commit) {
    $version = git($repo, 'show', "$commit:public/version.php");
    if (!preg_match('/^\$release\s*=\s*\'([^\']+)\'/m', $version, $release)
        || !preg_match('/^\$version\s*=\s*([\d.]+)/m', $version, $number)) {
        fail("Can not read version.php of $commit");
    }
    $addRelease->execute([$id, $release[1], $number[1]]);

    $files = [];
    foreach (explode("\0", rtrim(git($repo, 'ls-tree', '-r', '-z', '--full-tree', $commit), "\0")) as $line) {
        [$meta, $path] = explode("\t", $line, 2);
        [$mode, , $hash] = explode(' ', $meta);
        // Not in the release packages. Symbolic links are never compared.
        if ($path !== '.gitignore' && $mode !== '120000') {
            $files[$path] = $hash;
        }
    }
    $lock = trim(git($repo, 'rev-parse', "$commit:composer.lock"));
    $files += $vendors[$lock] ??= vendorFiles($repo, $commit);
    foreach ($open as $path => $range) {
        if (($files[$path] ?? null) !== $range[0]) {
            $store($path, $range);
            unset($open[$path]);
        }
    }
    foreach ($files as $path => $hash) {
        $open[$path] = [$hash, $open[$path][1] ?? $id, $id];
    }
    echo "{$release[1]}: " . count($files) . " files\n";
}
foreach ($open as $path => $range) {
    $store($path, $range);
}
$db->commit();
$rows = $db->query('SELECT COUNT(*) FROM file')->fetchColumn();
$db->exec('VACUUM');
$db = null;

if (!is_dir(dirname($output)) && !mkdir(dirname($output), 0755, true)) {
    fail('Can not create ' . dirname($output));
}
$compressed = gzencode(file_get_contents($temporary), 9);
$signature = HashSignature::sign($compressed, $privateKey, BRANCH);
// Never publish a database which moosh would refuse.
try {
    HashSignature::verify($compressed, $signature, $publicKeyFile, BRANCH);
} catch (RuntimeException $e) {
    fail("The signing key does not match the public key $publicKeyFile");
}
file_put_contents($output, $compressed) !== false || fail("Can not write $output");
file_put_contents("$output.sig", $signature) !== false || fail("Can not write $output.sig");
echo "Written $output and $output.sig\n";
echo count($commits) . " releases, $rows rows, " . round(filesize($temporary) / 1024 / 1024, 1) . ' MB, '
    . round(filesize($output) / 1024 / 1024, 1) . " MB compressed\n";
