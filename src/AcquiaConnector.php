<?php

namespace Massgov\LogsAcquiaToNewrelic;

use AcquiaCloudApi\Connector\Connector;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Path;

final class AcquiaConnector extends Connector
{
    private const REQUEST_TIMEOUT_SECONDS = 15;
    private readonly string $clientId;

    public function __construct(array $config)
    {
        parent::__construct($config);
        $this->clientId = $config['key'];
        $this->client = $this->createHttpClient();
        $this->provider->setHttpClient($this->createHttpClient(oauth: true));
    }

    public function sendRequest(string $verb, string $path, array $options): ResponseInterface
    {
        $request = $this->createRequest($verb, $path);
        try {
            return $this->client->send($request, $options);
        } catch (AcquiaHttpException $error) {
            if ($error->status !== 401) {
                throw $error;
            }
        }

        $this->invalidateAccessToken();
        return parent::sendRequest($verb, $path, $options);
    }

    private function invalidateAccessToken(): void
    {
        unset($this->accessToken);

        // The SDK also caches tokens on disk. Evict its entry before requesting a replacement.
        $cacheHome = getenv('XDG_CACHE_HOME') ?: Path::join(Path::getHomeDirectory(), '.cache');
        $cache = new FilesystemAdapter('cache', 300, Path::join($cacheHome, 'acquia-php-sdk-v2'));
        $organization = getenv('AH_ORGANIZATION_UUID');
        if (!$cache->deleteItem('cloudapi-token-' . $this->clientId . $organization)) {
            $options = $organization ? ['scope' => 'organization:' . $organization] : [];
            $this->accessToken = $this->provider->getAccessToken('client_credentials', $options);
        }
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
