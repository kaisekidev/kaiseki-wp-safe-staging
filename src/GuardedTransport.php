<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use WpOrg\Requests\Capability;
use WpOrg\Requests\Exception;
use WpOrg\Requests\Transport;
use WpOrg\Requests\Transport\Curl;
use WpOrg\Requests\Transport\Fsockopen;

use function is_array;
use function is_string;

/**
 * Stands in front of the real transport of the Requests library and asks the guard about each request.
 */
final class GuardedTransport implements Transport
{
    public static ?RequestGuard $guard = null;

    /**
     * @param string                         $url
     * @param array<array-key, mixed>        $headers
     * @param array<array-key, mixed>|string $data
     * @param array<array-key, mixed>        $options
     */
    public function request($url, $headers = [], $data = [], $options = [])
    {
        $blocked = $this->refuse((string)$url, $headers, $options);
        if ($blocked !== null) {
            throw $blocked;
        }

        return $this->transport()->request($url, $headers, $data, $options);
    }

    /**
     * @param array<array-key, mixed> $requests
     * @param array<array-key, mixed> $options
     *
     * @return array<array-key, mixed>
     */
    public function request_multiple($requests, $options)
    {
        $blocked = [];
        foreach ($requests as $id => $request) {
            $request = (array)$request;
            $url = $request['url'] ?? '';
            $requestOptions = $request['options'] ?? [];
            $refusal = $this->refuse(
                is_string($url) ? $url : '',
                $request['headers'] ?? [],
                is_array($requestOptions) ? $requestOptions : []
            );
            if ($refusal !== null) {
                $blocked[$id] = $refusal;
                unset($requests[$id]);
            }
        }

        return $blocked + ($requests === [] ? [] : $this->transport()->request_multiple($requests, $options));
    }

    /**
     * @param array<string, bool> $capabilities
     */
    public static function test($capabilities = [])
    {
        return Curl::test($capabilities) || Fsockopen::test($capabilities);
    }

    /**
     * @param string                  $url
     * @param mixed                   $headers
     * @param array<array-key, mixed> $options
     */
    private function refuse(string $url, mixed $headers, array $options): ?Exception
    {
        $method = is_string($options['type'] ?? null) ? $options['type'] : 'GET';
        if (self::$guard === null || self::$guard->isAllowed($url, $method, $headers)) {
            return null;
        }
        self::$guard->log($url, $method);

        return new Exception('Safe Staging blocked this request to another server.', 'safe_staging.blocked');
    }

    private function transport(): Transport
    {
        return Curl::test([Capability::SSL => true]) ? new Curl() : new Fsockopen();
    }
}
