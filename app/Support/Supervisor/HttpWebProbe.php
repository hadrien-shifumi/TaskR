<?php

namespace App\Support\Supervisor;

/**
 * A plain HTTP GET on PHP's own streams: no curl, no client, so the health
 * command costs the container nothing it does not already have. A server
 * that answers with an error is not a healthy web.
 */
final class HttpWebProbe implements WebProbe
{
    private const float TIMEOUT_SECONDS = 2.0;

    public function responds(string $url): bool
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => self::TIMEOUT_SECONDS,
                'ignore_errors' => true,
                'user_agent' => 'TaskR health check',
            ],
        ]);

        $body = @file_get_contents($url, false, $context);

        if ($body === false || ! isset($http_response_header[0])) {
            return false;
        }

        $status = preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $http_response_header[0], $matches) === 1 ? (int) $matches[1] : 0;

        return $status >= 200 && $status < 400;
    }
}
