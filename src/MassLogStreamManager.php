<?php


namespace Massgov\LogsAcquiaToNewrelic;


use AcquiaCloudApi\Response\LogstreamResponse;
use Closure;
use Monolog\Handler\BufferHandler;
use Monolog\Logger;
use NewRelic\Monolog\Enricher\{Handler, Processor};
use Ratchet\Client\Connector as WebSocketConnector;
use Ratchet\Client\WebSocket;
use Ratchet\RFC6455\Messaging\MessageInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Socket\Connector as SocketConnector;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class MassLogStreamManager extends \AcquiaLogstream\LogstreamManager
{
    private const INITIAL_RETRY_DELAY = 2;
    private const MAX_RETRY_DELAY = 30;
    private const WATCHDOG_INACTIVITY_SECONDS = 3600;
    private const WATCHDOG_RECOVERY_SECONDS = 120;

    protected Logger $log;
    private ?int $watchdogInactivitySince = null;
    private bool $watchdogInactivityReported = false;
    private bool $varnishPreviouslyConfirmed = false;

    /** @param Closure(): LogstreamResponse $fetchStream */
    public function __construct(
        InputInterface $input,
        private readonly OutputInterface $output,
        private readonly Closure $fetchStream,
        private readonly int $failureLimit,
    ) {
        parent::__construct($input, $output);
        $log = new Logger('log');
        $log->pushProcessor(new Processor);
        $handler = new Handler;
        $handler->setLicenseKey(getenv('NR_LICENSE_KEY'));
        $records_until_http_send = getenv('NUM_BUFFER') ?: 50;
        $log->pushHandler(new BufferHandler($handler, $records_until_http_send, Logger::DEBUG, true, true));
        $this->log = $log;
    }

    public function stream(): void
    {
        $loop = Loop::get();
        $socketConnector = new SocketConnector([
            'dns' => $this->getDns(),
            'timeout' => $this->getTimeout(),
        ], $loop);
        $connector = new WebSocketConnector($loop, $socketConnector);

        $retryDelay = self::INITIAL_RETRY_DELAY;
        $consecutiveFailures = 0;
        while (true) {
            $this->reportWatchdogInactivityIfDue();
            $healthy = $this->streamOnce($loop, $connector);
            if ($this->reportWatchdogInactivityIfDue()) {
                $healthy = false;
            }

            if ($healthy) {
                $consecutiveFailures = 0;
                $retryDelay = self::INITIAL_RETRY_DELAY;
            } elseif (++$consecutiveFailures >= $this->failureLimit) {
                throw new \RuntimeException(sprintf('Acquia streaming failed on %d consecutive attempts.', $consecutiveFailures));
            }

            $seconds = random_int(intdiv($retryDelay, 2), $retryDelay);
            $remaining = $this->watchdogSecondsRemaining();
            if (!$this->watchdogInactivityReported && $remaining !== null) {
                $seconds = min($seconds, (int) ceil(max(0, $remaining)));
            }
            $this->output->writeln(sprintf('Reconnecting to Acquia in %ds.', $seconds));
            sleep($seconds);
            $retryDelay = min($retryDelay * 2, self::MAX_RETRY_DELAY);
        }
    }

    private function streamOnce(LoopInterface $loop, WebSocketConnector $connector): bool
    {
        try {
            $stream = ($this->fetchStream)()->logstream;
        } catch (AcquiaHttpException $error) {
            if ($error->credentialsRejected) {
                throw new \RuntimeException(sprintf('Acquia rejected the collector credentials (%s).', $error->getMessage()));
            }

            $this->output->writeln(sprintf('Could not fetch Acquia stream details (%s).', $error->getMessage()));
            return false;
        } catch (\Throwable $error) {
            // The API error message can contain credentials or response data.
            $this->output->writeln(sprintf('Could not fetch Acquia stream details (%s).', $error::class));
            return false;
        }

        try {
            $url = $stream->url ?? null;
            $params = $stream->params ?? null;
            if (!is_string($url) || $url === '' || !($params instanceof \stdClass)) {
                throw new \UnexpectedValueException('The Acquia response is missing WebSocket connection details.');
            }
            $this->setParams($params);
            $auth = json_encode($this->getAuthArray(), JSON_THROW_ON_ERROR);
            $connection = $connector($url);
        } catch (\Throwable $error) {
            // Exceptions can include signed connection details or API response bodies.
            $this->output->writeln(sprintf('Could not prepare the Acquia stream (%s).', $error::class));
            return false;
        }

        $handshakeCompleted = false;
        $subscriptions = new LogStreamSubscriptions($this->varnishPreviouslyConfirmed);
        $handshakeFailure = null;
        $handshakeTimeout = $loop->addTimer($this->getTimeout(), function () use ($connection, &$handshakeFailure) {
            $handshakeFailure = sprintf('Acquia WebSocket handshake timed out after %ds.', $this->getTimeout());
            $connection->cancel();
        });
        $connection->then(
            function (WebSocket $conn) use ($loop, $handshakeTimeout, $auth, $subscriptions, &$handshakeCompleted) {
                $loop->cancelTimer($handshakeTimeout);
                $handshakeCompleted = true;
                $this->listenForSubscriptions($conn, $loop, $subscriptions);

                $conn->send($auth);
                $this->output->writeln('Connected to the Acquia WebSocket.');
            },
            function (\Throwable $error) use ($loop, $handshakeTimeout, &$handshakeFailure) {
                $loop->cancelTimer($handshakeTimeout);
                $this->output->writeln($handshakeFailure ?? sprintf('Acquia WebSocket handshake failed (%s).', $error::class));
            }
        );

        try {
            // Let the connection finish closing before fetching new details.
            $loop->run();
        } catch (\Throwable $error) {
            if ($handshakeCompleted) {
                throw $error;
            }

            // Pawl can throw from its upgrade response parser before settling the promise.
            $handshakeFailure = sprintf('Acquia WebSocket handshake failed (%s).', $error::class);
            $connection->cancel();
        }

        return $subscriptions->isHealthy($this->watchdogInactivityReported);
    }

    private function listenForSubscriptions(
        WebSocket $conn,
        LoopInterface $loop,
        LogStreamSubscriptions $subscriptions,
    ): void {
        $watchdogTimer = null;
        $scheduleWatchdogTimer = function () use ($conn, $loop, &$watchdogTimer) {
            $remaining = $this->watchdogSecondsRemaining();
            if ($remaining === null) {
                return;
            }
            if ($watchdogTimer !== null) {
                $loop->cancelTimer($watchdogTimer);
            }
            // The inactivity deadline can expire while connection setup is in progress.
            if (!$this->watchdogInactivityReported && $remaining <= 0) {
                $this->reportWatchdogInactivity();
            }
            $seconds = $this->watchdogInactivityReported ? self::WATCHDOG_RECOVERY_SECONDS : $remaining;
            $watchdogTimer = $loop->addTimer($seconds, function () use ($conn) {
                $this->reportWatchdogInactivity();
                $conn->close();
            });
        };
        $scheduleWatchdogTimer();
        $varnishOfferTimer = null;
        $checkSubscriptions = function () use ($conn, $subscriptions, &$varnishOfferTimer) {
            $waitingForVarnishOffer = $varnishOfferTimer !== null;
            $unavailable = $subscriptions->unavailableLogTypes($waitingForVarnishOffer);
            if ($unavailable !== []) {
                $this->output->writeln(sprintf('Acquia has no usable subscription for %s.', implode(', ', $unavailable)));
                $conn->close();
            } elseif (!$waitingForVarnishOffer && !$subscriptions->hasConfirmedSubscription()) {
                if ($subscriptions->hasWatchdogSource()) {
                    $this->output->writeln('Waiting for Drupal Watchdog log activity.', OutputInterface::VERBOSITY_VERBOSE);
                    return;
                }
                $this->output->writeln(sprintf('Acquia WebSocket subscription timed out after %ds.', $this->getTimeout()));
                $conn->close();
            }
        };
        $subscriptionTimer = null;
        $checkAfterSetup = function () use ($checkSubscriptions, &$subscriptionTimer) {
            $subscriptionTimer = null;
            $checkSubscriptions();
        };
        $subscriptionTimer = $loop->addTimer($this->getTimeout(), function () use (
            $loop, $subscriptions, $checkAfterSetup, $checkSubscriptions, &$varnishOfferTimer,
        ) {
            $logTypes = $this->getLogTypeFilter();
            $streamsOtherLogTypes = $logTypes === [] || array_diff($logTypes, ['varnish-request']) !== [];
            if ($this->varnishPreviouslyConfirmed && !$subscriptions->hasRequestsFor('varnish-request')
                && $streamsOtherLogTypes) {
                $varnishOfferTimer = $loop->addTimer($this->getTimeout(), function () use ($checkSubscriptions, &$varnishOfferTimer) {
                    $varnishOfferTimer = null;
                    $checkSubscriptions();
                });
            }
            $checkAfterSetup();
        });

        $conn->on('message', function (MessageInterface $msg) use (
            $conn, $loop, $subscriptions, $scheduleWatchdogTimer, $checkSubscriptions, $checkAfterSetup,
            &$subscriptionTimer, &$varnishOfferTimer,
        ) {
            $message = json_decode($msg);
            if (!is_object($message)) {
                return;
            }

            if ($send = $this->processMessage($msg, $message)) {
                $type = $message->type ?? null;
                $server = $message->server ?? null;
                if (is_string($type) && is_string($server)) {
                    // Switch from waiting for the late offer to a full confirmation window.
                    if ($type === 'varnish-request' && $varnishOfferTimer !== null) {
                        $loop->cancelTimer($varnishOfferTimer);
                        $varnishOfferTimer = null;
                        if ($subscriptionTimer !== null) {
                            $loop->cancelTimer($subscriptionTimer);
                            $subscriptionTimer = null;
                        }
                    }
                    // Acquia can announce a log type after the initial setup window.
                    if ($subscriptionTimer === null && !$subscriptions->hasRequestsFor($type)
                        && in_array($type, ['drupal-watchdog', 'varnish-request'], true)) {
                        $subscriptionTimer = $loop->addTimer($this->getTimeout(), $checkAfterSetup);
                    }
                    $subscriptions->request($type, $server);
                    if ($type === 'drupal-watchdog' && $this->watchdogInactivitySince === null) {
                        $this->watchdogInactivitySince = hrtime(true);
                        $scheduleWatchdogTimer();
                    }
                }
                $conn->send($send);
                return;
            }

            $command = $message->cmd ?? null;
            $isLog = $command === 'line';
            $source = $isLog ? $message : $this->subscriptionReply($message);
            $type = $source->log_type ?? $source->type ?? null;
            $server = $source->server ?? null;
            if (!is_string($type) || !is_string($server) || !$subscriptions->hasRequest($type, $server)) {
                return;
            }

            if ($command === 'error') {
                $subscriptions->reject($type, $server);
                if ($subscriptionTimer === null) {
                    $checkSubscriptions();
                }
                return;
            }

            $subscriptions->confirm($type, $server, $isLog);
            if ($type === 'varnish-request') {
                $this->varnishPreviouslyConfirmed = true;
            }
            if ($isLog && $type === 'drupal-watchdog') {
                $this->watchdogInactivitySince = hrtime(true);
                $this->watchdogInactivityReported = false;
                $scheduleWatchdogTimer();
            }
        });

        $conn->on('close', function ($code) use ($conn, $loop, &$subscriptionTimer, &$varnishOfferTimer, &$watchdogTimer) {
            $conn->removeAllListeners('message');
            if ($subscriptionTimer !== null) {
                $loop->cancelTimer($subscriptionTimer);
            }
            if ($varnishOfferTimer !== null) {
                $loop->cancelTimer($varnishOfferTimer);
            }
            if ($watchdogTimer !== null) {
                $loop->cancelTimer($watchdogTimer);
            }
            $this->output->writeln(sprintf('Acquia WebSocket closed (%s).', $code ?: 'no status code'));
        });
    }

    private function watchdogSecondsRemaining(): ?float
    {
        return $this->watchdogInactivitySince === null ? null
            : self::WATCHDOG_INACTIVITY_SECONDS - (hrtime(true) - $this->watchdogInactivitySince) / 1_000_000_000;
    }

    private function reportWatchdogInactivityIfDue(): bool
    {
        $remaining = $this->watchdogSecondsRemaining();
        if ($this->watchdogInactivityReported || $remaining === null || $remaining > 0) {
            return false;
        }

        $this->reportWatchdogInactivity();
        return true;
    }

    private function reportWatchdogInactivity(): void
    {
        $this->output->writeln($this->watchdogInactivityReported
            ? 'No matching Drupal Watchdog logs after reconnecting.'
            : 'No matching Drupal Watchdog logs for one hour.');
        $this->watchdogInactivityReported = true;
    }

    private function subscriptionReply(object $message): ?object
    {
        $request = match ($message->cmd ?? null) {
            'success' => $message->msg ?? null,
            'error' => $message->during ?? null,
            default => null,
        };
        if (is_string($request)) {
            $request = json_decode($request);
        }

        return ($request->cmd ?? null) === 'enable' ? $request : null;
    }

    /**
     * Customized to buffer each message to Monolog (and on to New Relic from there).
     */
    protected function processMessage($msg, ?object $message = null)
    {
        $message ??= json_decode($msg);
        if (($message->cmd ?? null) === 'error') {
            $this->output->writeln('Acquia WebSocket reported a protocol error.');
            return null;
        }
        // Control messages may contain authentication data. Only pass log lines and
        // stream announcements to the parent, which can print raw messages in debug mode.
        if (!in_array($message->cmd ?? null, ['line', 'available'], true)) {
            return null;
        }

        if ($message->cmd === 'line') {
            $logType = $message->log_type ?? $message->type ?? null;
            if ($logType === 'varnish-request') {
              $json = $this->processVarnish($message->text);
              $verb = $message->http_status >= 400 ? 'error' : 'info';
              $this->log->$verb($json);
            }
            elseif ($logType === 'drupal-watchdog') {
              $this->processWatchdog($message->text);
            }
        }
        return parent::processMessage($msg);
    }

    protected function processVarnish($json)
    {
        $record = json_decode($json);
        $time = $record->time;
        unset($record->time);
        $record->timestamp = strtotime(str_replace(['[', ']'], '', $time));
        $record->logtype = 'varnish.request';
        return json_encode($record);
    }

  protected function processWatchdog($line)
  {
    $start_pos = strpos($line, '{');
    $end_pos = strlen($line) - strrpos($line, '}') - 1;

    if ($start_pos === false) {
      return;
    }

    $json = substr($line, $start_pos, strlen($line) - $start_pos - $end_pos);
    $record = json_decode($json, JSON_OBJECT_AS_ARRAY);
    unset($record['datetime'], $record['extra']['user'], $record['extra']['base_url']);
    $record['logtype'] = 'drupal.watchdog';
    $this->log->addRecord($this->log->toMonologLevel($record['level_name']), json_encode($record), $record['context']);
  }
}
