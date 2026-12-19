<?php
/**
 * moosh2 — Moodle Shell
 *
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

/**
 * Signature of the hash database. The branch is signed too, so that the database of one Moodle
 * version can not be served in place of another.
 */
class HashSignature
{
    /** The public key shipped with moosh. */
    public static function publicKeyFile(): string
    {
        return dirname(__DIR__, 3) . '/includes/moodle-hashes.pub';
    }

    public static function sign(string $data, \OpenSSLAsymmetricKey $privateKey, string $branch): string
    {
        if (!openssl_sign(self::message($data, $branch), $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Signing failed.');
        }

        return $signature;
    }

    /** @throws \RuntimeException When the data is not signed with the key. */
    public static function verify(string $data, string $signature, string $publicKeyFile, string $branch): void
    {
        if (!extension_loaded('openssl')) {
            throw new \RuntimeException('The PHP extension openssl is required.');
        }
        $pem = is_file($publicKeyFile) ? file_get_contents($publicKeyFile) : false;
        $key = $pem === false ? false : openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException("Can not read the public key: $publicKeyFile");
        }
        if (openssl_verify(self::message($data, $branch), $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new \RuntimeException('The signature of the hash database is not valid. Do not trust this database.');
        }
    }

    private static function message(string $data, string $branch): string
    {
        return "moosh-moodle-hashes:$branch\n" . hash('sha256', $data);
    }
}
