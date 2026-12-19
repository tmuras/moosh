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
