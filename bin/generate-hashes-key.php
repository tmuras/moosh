#!/usr/bin/env php
<?php
/**
 * moosh2 — Moodle Shell
 *
 * Creates the key pair which signs the hash database of audit:code. Run it once.
 *
 * Usage: php bin/generate-hashes-key.php [--key=FILE] [--public-key=FILE]
 * The private key stays outside of the repository, the public key is shipped with moosh.
 * The passphrase may be empty. It is asked for, or taken from MOOSH_SIGNING_PASSPHRASE.
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use Moosh2\Command\Audit\HashSignature;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/signing-key.php';

function fail(string $message): never {
    fwrite(STDERR, "$message\n");
    exit(1);
}

$keyFile = defaultKeyFile();
$publicKeyFile = HashSignature::publicKeyFile();
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--key=')) {
        $keyFile = substr($arg, strlen('--key='));
    } else if (str_starts_with($arg, '--public-key=')) {
        $publicKeyFile = substr($arg, strlen('--public-key='));
    } else {
        fail("Unknown option $arg");
    }
}
// A lost or replaced key makes the released versions of moosh refuse the database.
foreach ([$keyFile, $publicKeyFile] as $file) {
    if (file_exists($file)) {
        fail("$file already exists, it is not replaced.");
    }
}

$passphrase = getenv('MOOSH_SIGNING_PASSPHRASE');
if ($passphrase === false) {
    $passphrase = askPassphrase('Passphrase for the new private key (empty for none): ');
    if ($passphrase !== '' && askPassphrase('Repeat it: ') !== $passphrase) {
        fail('The passphrases differ.');
    }
}

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072])
    ?: fail('Can not create a key.');
openssl_pkey_export($key, $pem, $passphrase === '' ? null : $passphrase) || fail('Can not export the key.');

umask(0077);
is_dir(dirname($keyFile)) || mkdir(dirname($keyFile), 0700, true) || fail('Can not create ' . dirname($keyFile));
file_put_contents($keyFile, $pem) !== false || fail("Can not write $keyFile");
umask(0022);
file_put_contents($publicKeyFile, openssl_pkey_get_details($key)['key']) !== false || fail("Can not write $publicKeyFile");

echo "Private key: $keyFile - keep a backup of it in a safe place.\n";
echo "Public key:  $publicKeyFile - commit it.\n";
