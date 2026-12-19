<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Audit;

use Moosh2\Bootstrap\BootstrapLevel;
use Moosh2\Bootstrap\MoodleVersion;
use Moosh2\Command\BaseCommand;
use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:data — scan stored files for malicious content.
 */
class AuditDataCommand extends BaseCommand
{
    protected BootstrapLevel $bootstrapLevel = BootstrapLevel::FullNoAdminCheck;

    private BaseHandler $handler;

    public function __construct(?MoodleVersion $moodleVersion)
    {
        $this->handler = $this->resolveHandler($moodleVersion);
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('audit:data')
            ->setDescription('Scan uploaded files for malicious content (SVG and HTML with JavaScript)')
            ->setHelp(<<<'HELP'
                Scans the files stored in Moodle. SVG (and SVGZ) images and HTML files are checked,
                any with JavaScript is reported as suspicious:

                  script-tag      a <script> element
                  event-handler   an attribute like onload=, also set by an animation
                  script-url      a javascript:, vbscript: or data:text/html link
                  srcdoc          an inline document of a frame
                  stylesheet      an XSL or script style sheet
                  entity-markup   markup hidden in an XML entity
                  unpack-failed   an SVGZ which can not be unpacked or is over --max-size
                  too-large       over --max-size, not scanned
                  unreadable      the content can not be read, not scanned

                The "served" column: "inline" files are displayed by the browser, where a script would run,
                "download" files are not. Moodle makes browsers download SVG files, except for SCORM
                content, and HTML files of forum posts, submissions, private files and the like.

                HTML files with scripts are normal in SCORM and other packages made by teachers, check
                who uploaded them.

                Files which are part of the Moodle code are not checked. Nothing is modified.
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
        return new AuditData52Handler();
    }
}
