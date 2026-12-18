<?php

namespace Massgov\LogsAcquiaToNewrelic;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Input\InputOption;
use AcquiaCloudApi\Connector\Client;
use AcquiaCloudApi\Connector\Connector;
use AcquiaCloudApi\Endpoints\Logs;

/**
 * Uses our own MassLogStreamManager instead of the typhonius one.
 */
class MassLogstreamCommand extends Command
{
    protected static $defaultName = 'mass:logstream';

    protected function configure()
    {
        $this
            ->setDescription('Streams logs directly from the Acquia Cloud')
            ->addOption(
                'logtypes',
                't',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Log types to stream (defaults to LOG_TYPES or all supported types)'
            )
            ->addOption(
                'servers',
                's',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Servers to stream logs from e.g. web-1234.'
            )
            ->addOption(
                'colourise',
                'c',
                InputOption::VALUE_NONE,
                'Colorise the output based on HTTP status code.'
            );
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = [
            'key' => getenv('AC_API2_KEY'),
            'secret' => getenv('AC_API2_SECRET'),
        ];
        $environment = getenv('AC_API_ENVIRONMENT_UUID');
        if (!$config['key'] || !$config['secret'] || !$environment) {
            throw new \RuntimeException('AC_API2_KEY, AC_API2_SECRET and AC_API_ENVIRONMENT_UUID are required.');
        }

        $connector = new Connector($config);
        $client = Client::factory($connector);

        $client->addOption('headers', [
            'User-Agent' => sprintf(
                "%s/%s (https://github.com/typhonius/acquia-logstream)",
                $this->getApplication()->getName(),
                $this->getApplication()->getVersion()
            )
        ]);
        $client->addOption('timeout', 15);

        $logs = new Logs($client);
        $logstream = new MassLogStreamManager($input, $output, static fn () => $logs->stream($environment));

        $logtypes = $input->getOption('logtypes');
        if ($logtypes === []) {
            $configuredTypes = trim((string) getenv('LOG_TYPES'));
            $logtypes = $configuredTypes === ''
                ? array_keys(MassLogStreamManager::AVAILABLE_TYPES)
                : array_map('trim', explode(',', $configuredTypes));
        }

        $logstream->setLogTypeFilter($logtypes);

        $logstream->setLogServerFilter($input->getOption('servers'));
        $logstream->setColourise($input->getOption('colourise'));
        $logstream->stream();
        return 0;
    }
}
