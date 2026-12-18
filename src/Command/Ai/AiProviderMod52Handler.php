<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Ai;

use Moosh2\Command\BaseHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * ai:provider-mod implementation for Moodle 5.2+.
 */
class AiProviderMod52Handler extends BaseHandler
{
    use AiProviderTrait;

    public function configureCommand(Command $command): void
    {
        $multiple = InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY;
        $command
            ->addArgument('id', InputArgument::REQUIRED, 'ID of the provider instance')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Set the name')
            ->addOption('apikey', null, InputOption::VALUE_REQUIRED, 'Set the API key, or "-" to read it from standard input')
            ->addOption('setting', null, $multiple, 'Change a setting, in the format name=value (repeatable)')
            ->addOption('action-setting', null, $multiple, 'Change a setting of an action, in the format action:name=value (repeatable)')
            ->addOption('enable-action', null, $multiple, 'Enable an action (repeatable)')
            ->addOption('disable-action', null, $multiple, 'Disable an action (repeatable)')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Enable the instance')
            ->addOption('disable', null, InputOption::VALUE_NONE, 'Disable the instance')
            ->addOption('first', null, InputOption::VALUE_NONE, 'Make Moodle try this instance before the others');

        $command->addExampleUsage('Enable an instance', '1 --enable --run');
        $command->addExampleUsage('Replace the API key', '1 --apikey=- --run < key.txt');
        $command->addExampleUsage('Change the model used for text generation', '1 --action-setting=generate_text:model=claude-opus-5-5 --run');
        $command->addExampleUsage('Do not use the instance for generating images', '1 --disable-action=generate_image --run');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $enable = $input->getOption('enable');
        $disable = $input->getOption('disable');
        $first = $input->getOption('first');
        $name = $input->getOption('name');
        $changes = [];

        try {
            $instance = $this->lookupProvider($input->getArgument('id'));
            $actionConfig = $instance->actionconfig;

            if ($name !== null) {
                $name = trim($name);
                if ($name === '' || \core_text::strlen($name) > 255) {
                    throw new \RuntimeException('The instance name has to be 1 to 255 characters long.');
                }
                $changes[] = "name=\"$name\"";
            }
            $settings = $this->parseSettings($instance->provider, $input->getOption('setting'), $input->getOption('apikey'));
            foreach ($settings as $key => $value) {
                $changes[] = $value === '' ? "$key is cleared" : $this->describeConfig([$key => $value]);
            }
            foreach (['enable-action' => true, 'disable-action' => false] as $option => $enabled) {
                foreach ($input->getOption($option) as $action) {
                    $actionConfig[$this->getActionClass($actionConfig, $action)]['enabled'] = $enabled;
                    $changes[] = ($enabled ? 'enable' : 'disable') . " action $action";
                }
            }
            foreach ($input->getOption('action-setting') as $setting) {
                if (!preg_match('/^(\w+):(\w+)=(.*)$/s', $setting, $matches)) {
                    throw new \RuntimeException("Invalid --action-setting '$setting', the expected format is action:name=value.");
                }
                [, $action, $key, $value] = $matches;
                $class = $this->getActionClass($actionConfig, $action);
                $known = array_keys($actionConfig[$class]['settings'] ?? []);
                if (!in_array($key, $known, true)) {
                    throw new \RuntimeException("Unknown setting '$key' of action $action. Available: " . (implode(', ', $known) ?: 'none') . '.');
                }
                $actionConfig[$class]['settings'][$key] = $value;
                $changes[] = "$action: $key=$value";
            }
            if ($enable && $disable) {
                throw new \RuntimeException('Use either --enable or --disable, not both.');
            }
            if ($first && ($disable || (!$enable && !$instance->enabled))) {
                throw new \RuntimeException('Only an enabled instance can be used first.');
            }
            foreach (['enable' => $enable, 'disable' => $disable, 'use first' => $first] as $label => $set) {
                if ($set) {
                    $changes[] = $label;
                }
            }
            if ($changes === []) {
                throw new \RuntimeException('Nothing to change, see --help for the available options.');
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!$input->getOption('run')) {
            $output->writeln("<info>Dry run — AI provider instance \"{$instance->name}\" (ID={$instance->id}) would be modified (use --run to execute):</info>");
            foreach ($changes as $change) {
                $output->writeln("  $change");
            }
            return Command::SUCCESS;
        }

        $manager = $this->getManager();
        if ($name !== null) {
            $instance->name = $name;
            $settings['name'] = $name;
        }
        $instance = $manager->update_provider_instance($instance, array_merge($instance->config, $settings), $actionConfig);
        if ($enable) {
            $instance = $manager->enable_provider_instance($instance);
        } else if ($disable) {
            $instance = $manager->disable_provider_instance($instance);
            if ($instance->enabled) {
                $output->writeln('<error>The instance was not disabled, because it is in use by another plugin.</error>');
                return Command::FAILURE;
            }
        }
        if ($first) {
            $steps = count($manager->get_sorted_providers());
            for ($i = 1; $i < $steps; $i++) {
                $manager->update_provider_order($instance->id, \core\plugininfo\aiprovider::MOVE_UP);
            }
        }
        $output->writeln("Modified AI provider instance \"{$instance->name}\" (ID={$instance->id}).");

        return Command::SUCCESS;
    }

    /**
     * @param array<string, array> $actionConfig
     */
    private function getActionClass(array $actionConfig, string $action): string
    {
        $class = self::ACTION_PREFIX . $action;
        if (!isset($actionConfig[$class])) {
            $known = array_map(fn(string $name): string => $name::get_basename(), array_keys($actionConfig));
            throw new \RuntimeException("Unknown action '$action'. Available: " . implode(', ', $known) . '.');
        }

        return $class;
    }
}
