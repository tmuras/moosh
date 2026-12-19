<?php
/**
 * moosh2 — Moodle Shell
 *
 * Helpers of the scripts which sign the hash database.
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

function defaultKeyFile(): string {
    return getenv('MOOSH_SIGNING_KEY') ?: getenv('HOME') . '/.config/moosh/moodle-hashes-key.pem';
}

/** Read a passphrase from the terminal, without showing it. */
function askPassphrase(string $prompt): string {
    if (!stream_isatty(STDIN)) {
        fwrite(STDERR, "No terminal to ask for the passphrase, set MOOSH_SIGNING_PASSPHRASE.\n");
        exit(1);
    }
    fwrite(STDERR, $prompt);
    shell_exec('stty -echo');
    $passphrase = rtrim((string) fgets(STDIN), "\r\n");
    shell_exec('stty echo');
    fwrite(STDERR, "\n");

    return $passphrase;
}
