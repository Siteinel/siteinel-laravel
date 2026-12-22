<?php

namespace Siteinel\Laravel;

use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Siteinel\Core\Api\FailureType;
use Siteinel\Core\Api\Transport;
use Siteinel\Core\Api\TransportException;
use Siteinel\Core\Api\TransportResponse;

final class HttpTransport implements Transport
{
    public function __construct(private Factory $http) {}

    public function send(string $method, string $url, array $headers, string $body, int $timeoutMs): TransportResponse
    {
        if (! self::isSafeUrl($url)) {
            throw new TransportException(FailureType::Tls, 'https_required');
        }
        $seconds = max(1, $timeoutMs) / 1000;
        $request = $this->http->withHeaders($headers)->withoutRedirecting()->withOptions(['timeout' => $seconds, 'connect_timeout' => $seconds]);
        if ($body !== '') {
            // Byte for byte as it was signed.
            $request = $request->withBody($body, $headers['Content-Type'] ?? 'application/json');
        }
        try {
            $response = $request->send($method, $url);
        } catch (ConnectionException $e) {
            throw new TransportException(self::failureType($e->getMessage()), $e->getMessage());
        } catch (Exception $e) { // Anything else must not look like a broken site either.
            throw new TransportException(FailureType::Other, $e->getMessage());
        }

        return new TransportResponse($response->status(), $response->body(), array_map(static fn (array $values): string => implode(', ', $values), array_change_key_case($response->headers(), CASE_LOWER)));
    }

    /** Credentials and reports never travel in the open. Only a computer talking to itself may use http. */
    public static function isSafeUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return match (strtolower((string) parse_url($url, PHP_URL_SCHEME))) {
            'https' => $host !== '',
            'http' => in_array($host, ['localhost', '127.0.0.1', '[::1]'], true),
            default => false,
        };
    }

    private static function failureType(string $message): FailureType
    {
        $message = strtolower($message);

        return match (true) {
            str_contains($message, 'timed out') || str_contains($message, 'timeout') => FailureType::Timeout,
            str_contains($message, 'resolve host') => FailureType::Dns,
            str_contains($message, 'ssl') || str_contains($message, 'certificate') || str_contains($message, 'tls') => FailureType::Tls,
            str_contains($message, 'connect') || str_contains($message, 'refused') => FailureType::Connect,
            default => FailureType::Other,
        };
    }
}
