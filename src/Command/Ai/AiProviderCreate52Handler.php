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
 * ai:provider-create implementation for Moodle 5.2+.
 */
class AiProviderCreate52Handler extends BaseHandler
{
    use AiProviderTrait;

    public function configureCommand(Command $command): void
    {
        $command
            ->addArgument('plugin', InputArgument::REQUIRED, 'Provider plugin, e.g. anthropic (see ai:provider-list --plugins)')
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the instance')
            ->addOption('apikey', null, InputOption::VALUE_REQUIRED, 'API key, or "-" to read it from standard input')
            ->addOption('setting', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Setting in the format name=value (repeatable)')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Enable the instance');

        $command->addExampleUsage('Create and enable an instance, the key is read from a file', 'anthropic "Claude" --apikey=- --enable --run < key.txt');
        $command->addExampleUsage('Create an instance for a local Ollama server', 'ollama "Local models" --setting=endpoint=http://localhost:11434 --run');
        $command->addExampleUsage('Limit the number of requests per hour for each user', 'openai "OpenAI" --apikey=- --setting=enableuserratelimit=1 --setting=userratelimit=10 --run < key.txt');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        $plugin = preg_replace('/^aiprovider_/', '', $input->getArgument('plugin'));
        $component = "aiprovider_$plugin";
        $name = trim($input->getArgument('name'));
        $enable = $input->getOption('enable');
        $class = "\\$component\\provider";

        try {
            $installed = array_keys(\core_component::get_plugin_list('aiprovider'));
            if (!in_array($plugin, $installed, true)) {
                throw new \RuntimeException("AI provider plugin '$plugin' not found. Available: " . implode(', ', $installed) . '.');
            }
            if ($name === '' || \core_text::strlen($name) > 255) {
                throw new \RuntimeException('The instance name has to be 1 to 255 characters long.');
            }
            $config = $this->parseSettings($component, $input->getOption('setting'), $input->getOption('apikey'));
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        // Same data as saved by ai/configure.php.
        $config = ['aiprovider' => $component, 'name' => $name] + $config;
        $configured = (new $class($enable, $name, json_encode($config)))->is_provider_configured();
        if (!$configured) {
            $output->writeln('<comment>Settings required by the plugin are missing, the instance will not work until they are set.</comment>');
        }

        if (!$input->getOption('run')) {
            $output->writeln('<info>Dry run — the following AI provider instance would be created (use --run to execute):</info>');
            $output->writeln("  name=\"$name\", plugin=$plugin, enabled=" . ($enable ? 'yes' : 'no'));
            $output->writeln('  ' . $this->describeConfig($config));
            return Command::SUCCESS;
        }

        $instance = $this->getManager()->create_provider_instance($class, $name, $enable, $config);
        $output->writeln("Created AI provider instance \"$name\" (ID={$instance->id}).");

        return Command::SUCCESS;
    }
}
