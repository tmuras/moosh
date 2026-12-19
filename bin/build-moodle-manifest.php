#!/usr/bin/env php
<?php
/**
 * moosh2 — Moodle Shell
 *
 * Refreshes the list of the files of standard Moodle, used by audit:code.
 *
 * Usage: php bin/build-moodle-manifest.php [--branch=503] [package.zip]
 * Without a package the latest release of the branch is downloaded (about 150 MB).
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use Moosh2\Command\Audit\FileManifest;

require dirname(__DIR__) . '/vendor/autoload.php';

function fail(string $message): never {
    fwrite(STDERR, "$message\n");
    exit(1);
}

$branch = '503';
$package = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--branch=(\d{3})$/', $arg, $matches)) {
        $branch = $matches[1];
    } else if (str_starts_with($arg, '-')) {
        fail("Unknown option $arg");
    } else {
        $package = $arg;
    }
}

$download = null;
if ($package === null) {
    $url = "https://packaging.moodle.org/stable$branch/moodle-latest-$branch.zip";
    echo "Downloading $url\n";
    $package = $download = tempnam(sys_get_temp_dir(), 'moodle');
    register_shutdown_function(fn() => @unlink($download));
    if (!copy($url, $download)) {
        fail('Download failed');
    }
}

$zip = new ZipArchive();
if ($zip->open($package, ZipArchive::RDONLY) !== true) {
    fail("Can not open $package");
}

// Everything in the package is inside of one directory.
$paths = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $path = explode('/', $zip->getNameIndex($i), 2)[1] ?? '';
    if ($path !== '') {
        $paths[] = $path;
    }
}

$version = (string) $zip->getFromName('moodle/public/version.php');
if (!preg_match('/^\$release\s*=\s*\'([^\']+)\'/m', $version, $release)
    || !preg_match('/^\$version\s*=\s*([\d.]+)/m', $version, $number)
    || !preg_match('/^\$branch\s*=\s*\'(\d+)\'/m', $version, $found)) {
    fail('This is not a Moodle 5.1+ package');
}
if ($found[1] !== $branch) {
    fail("The package is of branch {$found[1]}, not $branch");
}

$file = FileManifest::path($branch);
if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0755, true)) {
    fail('Can not create ' . dirname($file));
}
file_put_contents($file, FileManifest::encode("{$release[1]} [{$number[1]}]", $paths)) !== false
    || fail("Can not write $file");

$manifest = FileManifest::load($file);
echo "Written $file\n";
echo "Moodle {$manifest->release}, {$manifest->count()} paths, " . round(filesize($file) / 1024) . " KB\n";
