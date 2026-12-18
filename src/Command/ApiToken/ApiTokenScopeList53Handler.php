<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\ApiToken;

use Moosh2\Command\BaseHandler;
use Moosh2\Command\ScopeTrait;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * apitoken:scope-list implementation for Moodle 5.3.
 */
class ApiTokenScopeList53Handler extends BaseHandler
{
    use ScopeTrait;

    public function configureCommand(Command $command): void
    {
        $command->addExampleUsage('List all the scopes', '');
        $command->addExampleUsage('List the scopes as JSON', '-o json');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        try {
            $scopes = $this->getAvailableScopes();
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $rows = [];
        foreach ($scopes as $identifier => $scope) {
            $rows[] = [$identifier, (string) $scope::get_summary()];
        }

        $formatter = new ResultFormatter($output, $input->getOption('output'));
        $formatter->display(['scope', 'summary'], $rows);

        return Command::SUCCESS;
    }
}
