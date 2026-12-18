<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Ai;

use Moosh2\Command\BaseHandler;
use Moosh2\Output\ResultFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * ai:provider-list implementation for Moodle 5.2+.
 */
class AiProviderList52Handler extends BaseHandler
{
    use AiProviderTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addOption('plugins', null, InputOption::VALUE_NONE, 'List installed provider plugins and their settings instead')
            ->addOption('actions', null, InputOption::VALUE_NONE, 'List settings of the actions instead')
            ->addOption('id-only', 'i', InputOption::VALUE_NONE, 'Display instance IDs only');

        $command->addExampleUsage('List all the provider instances', '');
        $command->addExampleUsage('Show which plugins are installed and what can be set for them', '--plugins');
        $command->addExampleUsage('Show models used for the actions', '--actions');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $formatter = new ResultFormatter($output, $input->getOption('output'));

        if ($input->getOption('plugins')) {
            $enabled = \core\plugininfo\aiprovider::get_enabled_plugins();
            $rows = [];
            foreach (array_keys(\core_component::get_plugin_list('aiprovider')) as $name) {
                $rows[] = [$name, isset($enabled[$name]) ? 'yes' : 'no', implode(', ', $this->getSettingNames("aiprovider_$name"))];
            }
            $formatter->display(['plugin', 'enabled', 'settings'], $rows);
            return Command::SUCCESS;
        }

        // Disabled instances are not a part of the sorted list.
        $instances = [];
        $manager = $this->getManager();
        foreach ([...$manager->get_sorted_providers(), ...$manager->get_provider_instances()] as $instance) {
            $instances[$instance->id] ??= $instance;
        }

        if ($input->getOption('id-only')) {
            $output->writeln(implode(' ', array_keys($instances)));
            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($instances as $instance) {
            if ($input->getOption('actions')) {
                foreach ($instance->actionconfig as $action => $config) {
                    $rows[] = [
                        $instance->id,
                        $instance->name,
                        $action::get_basename(),
                        empty($config['enabled']) ? 'no' : 'yes',
                        $this->describeConfig($config['settings'] ?? [], $input->getOption('output') === 'table'),
                    ];
                }
                continue;
            }
            $actions = array_filter($instance->actionconfig, fn(array $config): bool => !empty($config['enabled']));
            $rows[] = [
                $instance->id,
                $instance->name,
                str_replace('aiprovider_', '', $instance->provider),
                $instance->enabled ? 'yes' : 'no',
                $instance->is_provider_configured() ? 'yes' : 'no',
                implode(', ', array_map(fn(string $action): string => $action::get_basename(), array_keys($actions))),
                $this->describeConfig($instance->config),
            ];
        }
        $formatter->display(
            $input->getOption('actions')
                ? ['id', 'name', 'action', 'enabled', 'settings']
                : ['id', 'name', 'plugin', 'enabled', 'configured', 'actions', 'settings'],
            $rows,
        );

        return Command::SUCCESS;
    }
}
