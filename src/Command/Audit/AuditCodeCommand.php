<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

use Moosh2\Attribute\SinceVersion;
use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:code — find files which are not part of standard Moodle.
 */
#[SinceVersion('5.3')]
class AuditCodeCommand extends BaseCommand
{
    protected BootstrapLevel $bootstrapLevel = BootstrapLevel::None;

    private BaseHandler $handler;

    public function __construct(?MoodleVersion $moodleVersion)
    {
        $this->handler = $this->resolveHandler($moodleVersion);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('audit:code')
            ->setDescription('List files and directories which are not part of standard Moodle')
            ->setHelp(<<<'HELP'
                Compares the files of the Moodle installation with the list of files of the latest
                standard Moodle release of the same branch: additional plugins, local changes,
                left overs of upgrades and possibly malicious files. By default only the names are
                compared. The database of the site is not used.

                With --check-hashes the content of the standard files is compared too, using a hash
                database of all the weekly releases, downloaded from moosh-online.com on first use
                (and again if the installed release is not in it). It needs the pdo_sqlite extension.
                The database is signed, its signature is verified with the public key of moosh.

                  modified        the content is not from any release
                  other-release   the content is from another release than the installed one

                vendor/, installed with Composer, is checked too: additional files and changes of the
                packages. The files which Composer generates (vendor/autoload.php, vendor/bin/ and
                the loader files in vendor/composer/) differ between installations and can not be
                verified. Packages installed from source (--prefer-source) are reported as different.

                A new directory is listed once, with the number of files and PHP files inside, and
                the component name if it is a plugin.

                config.php of the site, vendor/, node_modules/ and .git/ are expected additions and
                are not checked, unless --all is given or, for vendor/, with --check-hashes.
                HELP);

        $this->handler->configureCommand($this);
    }

    protected function getActiveHandler(): BaseHandler
    {
        return $this->handler;
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        return $this->handler->handle($input, $output);
    }

    private function resolveHandler(?MoodleVersion $moodleVersion): BaseHandler
    {
        return new AuditCode53Handler();
    }
}
