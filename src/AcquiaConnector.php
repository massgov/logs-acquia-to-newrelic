<?php

namespace Massgov\LogsAcquiaToNewrelic;

use AcquiaCloudApi\Connector\Connector;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\ResponseInterface;

final class AcquiaConnector extends Connector
{
    private const REQUEST_TIMEOUT_SECONDS = 15;

    public function __construct(array $config)
    {
        parent::__construct($config);
        $this->client = $this->createHttpClient();
        $this->provider->setHttpClient($this->createHttpClient(oauth: true));
    }

    private function createHttpClient(bool $oauth = false): Client
    {
        $handlers = HandlerStack::create();
        // Keep the HTTP status available before the Acquia SDK or OAuth provider parses the error.
        $handlers->push(Middleware::mapResponse(static function (ResponseInterface $response) use ($oauth): ResponseInterface {
            $status = $response->getStatusCode();
            if ($status < 400) {
                return $response;
            }

            $credentialsRejected = $status === 401 || $status === 403;
            if ($oauth && $status === 400) {
                $error = json_decode((string) $response->getBody(), true);
                $credentialsRejected = in_array($error['error'] ?? null, ['invalid_client', 'unauthorized_client'], true);
            }

            throw new AcquiaHttpException($status, $credentialsRejected);
        }));

        return new Client(['handler' => $handlers, 'timeout' => self::REQUEST_TIMEOUT_SECONDS]);
    }
}
