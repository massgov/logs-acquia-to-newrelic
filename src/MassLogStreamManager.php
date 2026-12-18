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
    private const STABLE_CONNECTION_SECONDS = 30;

    protected Logger $log;
    private bool $receivedLog = false;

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
            $this->receivedLog = false;
            if ($this->streamOnce($loop, $connector)) {
                $consecutiveFailures = 0;
                $retryDelay = self::INITIAL_RETRY_DELAY;
            } elseif (++$consecutiveFailures >= $this->failureLimit) {
                throw new \RuntimeException(sprintf('Acquia streaming failed on %d consecutive attempts.', $consecutiveFailures));
            }

            $seconds = random_int(intdiv($retryDelay, 2), $retryDelay);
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
        $subscribedAt = null;
        $handshakeFailure = null;
        $handshakeTimeout = $loop->addTimer($this->getTimeout(), function () use ($connection, &$handshakeFailure) {
            $handshakeFailure = sprintf('Acquia WebSocket handshake timed out after %ds.', $this->getTimeout());
            $connection->cancel();
        });
        $connection->then(
            function (WebSocket $conn) use ($loop, $handshakeTimeout, $auth, &$handshakeCompleted, &$subscribedAt) {
                $loop->cancelTimer($handshakeTimeout);
                $handshakeCompleted = true;

                $subscriptionTimeout = $loop->addTimer($this->getTimeout(), function () use ($conn) {
                    $this->output->writeln(sprintf('Acquia WebSocket subscription timed out after %ds.', $this->getTimeout()));
                    $conn->close();
                });

                $pendingSubscriptions = [];
                $conn->on('message', function (MessageInterface $msg) use ($conn, $loop, $subscriptionTimeout, &$subscribedAt, &$pendingSubscriptions) {
                    if ($send = $this->processMessage($msg)) {
                        $conn->send($send);
                        if ($subscribedAt === null) {
                            $enable = json_decode($send);
                            if (is_string($enable->server ?? null) && is_string($enable->type ?? null)) {
                                $pendingSubscriptions[$enable->server][$enable->type] = true;
                            }
                        }
                        return;
                    }

                    if ($subscribedAt !== null) {
                        return;
                    }

                    $reply = json_decode($msg);
                    $enabled = $reply->msg ?? null;
                    if (($reply->cmd ?? null) === 'success' && ($enabled->cmd ?? null) === 'enable'
                        && is_string($enabled->server ?? null) && is_string($enabled->type ?? null)
                        && isset($pendingSubscriptions[$enabled->server][$enabled->type])) {
                        $loop->cancelTimer($subscriptionTimeout);
                        $subscribedAt = hrtime(true);
                        $pendingSubscriptions = [];
                    }
                });

                $conn->on('close', function ($code) use ($loop, $subscriptionTimeout) {
                    $loop->cancelTimer($subscriptionTimeout);
                    $this->output->writeln(sprintf('Acquia WebSocket closed (%s).', $code ?: 'no status code'));
                });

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

        return $subscribedAt !== null && ($this->receivedLog
            || hrtime(true) - $subscribedAt >= self::STABLE_CONNECTION_SECONDS * 1_000_000_000);
    }

    /**
     * Customized to buffer each message to Monolog (and on to New Relic from there).
     */
    protected function processMessage($msg)
    {
        $message = json_decode($msg);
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
            $this->receivedLog = true;
            if ($message->log_type == 'varnish-request') {
              $json = $this->processVarnish($message->text);
              $verb = $message->http_status >= 400 ? 'error' : 'info';
              $this->log->$verb($json);
            }
            elseif ($message->log_type == 'drupal-watchdog') {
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
