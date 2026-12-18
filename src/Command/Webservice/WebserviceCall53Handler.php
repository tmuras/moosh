<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Webservice;

use Moosh2\Output\VerboseLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * webservice:call implementation for Moodle 5.3, which adds the routed REST API with bearer tokens.
 */
class WebserviceCall53Handler extends WebserviceCall52Handler
{
    private const API_PATH = '/api/rest/v2/';

    public function configureCommand(Command $command): void
    {
        parent::configureCommand($command);

        $command
            ->addOption('rest', null, InputOption::VALUE_NONE, 'Call the routed REST API: the function is a path below /api/rest/v2 and the token a personal or OAuth 2 access token (Moodle 5.3+)')
            ->addOption('method', null, InputOption::VALUE_REQUIRED, 'HTTP method for --rest (default: GET, or POST with --post)')
            ->addOption('data', null, InputOption::VALUE_REQUIRED, 'JSON request body for --rest');

        $command->addExampleUsage('Call the routed REST API with a token from apitoken:create', '--rest user/current/preferences --token=pat_abc123 --pretty');
        $command->addExampleUsage('Send a JSON body to the routed REST API', '--rest user/current/preferences/drawer-open-index --method=POST --data=\'{"value":"1"}\' --token=pat_abc123');
    }

    public function handle(InputInterface $input, OutputInterface $output): int
    {
        global $CFG;

        if (!$input->getOption('rest')) {
            if ($input->getOption('method') !== null || $input->getOption('data') !== null) {
                $output->writeln('<error>--method and --data can be used only with --rest.</error>');
                return Command::FAILURE;
            }
            return parent::handle($input, $output);
        }

        $verbose = new VerboseLogger($output);
        $token = $input->getOption('token');
        $data = $input->getOption('data');
        $method = strtoupper($input->getOption('method') ?? ($input->getOption('post') ? 'POST' : 'GET'));

        if ($input->getOption('format') !== 'json') {
            $output->writeln('<error>The routed REST API supports only the json format.</error>');
            return Command::FAILURE;
        }
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $output->writeln("<error>Invalid HTTP method '$method'.</error>");
            return Command::FAILURE;
        }
        if ($data !== null && !json_validate($data)) {
            $output->writeln('<error>--data is not a valid JSON document.</error>');
            return Command::FAILURE;
        }

        // Without URL rewriting the routes are available only below r.php.
        $url = $CFG->wwwroot . (empty($CFG->routerconfigured) ? '/r.php' : '')
            . self::API_PATH . ltrim($input->getArgument('function'), '/');
        $query = array_filter([...$input->getArgument('params'), $input->getOption('raw-params')]);
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . implode('&', $query);
        }

        $headers = ['Accept: application/json'];
        if ($token !== null) {
            $headers[] = "Authorization: Bearer $token";
        }

        $verbose->step("Calling $method $url");

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($data !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if ($response === false) {
            $output->writeln("<error>cURL error: $error</error>");
            return Command::FAILURE;
        }

        $verbose->info("HTTP status: $httpCode");

        if ($input->getOption('pretty') && json_validate($response)) {
            $response = json_encode(json_decode($response), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        echo $response . PHP_EOL;

        if ($httpCode < 200 || $httpCode >= 300) {
            $output->writeln("<error>HTTP status $httpCode</error>");
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
