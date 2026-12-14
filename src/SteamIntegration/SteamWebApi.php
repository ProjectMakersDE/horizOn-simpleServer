<?php

declare(strict_types=1);

/**
 * Calls to Valve's partner Web API for Steam Integration.
 *
 * Every call carries the publisher Web API key as the `key` query parameter, as Valve
 * requires. The request URL is therefore never logged, transport warnings are suppressed and
 * failures are logged by path and HTTP status only. No method throws for a Valve or network
 * failure: each answers a result array so the caller can map it to a stable auth status.
 *
 * The transport is injectable: a callable `(string $url, int $connectMs, int $readMs): ?array`
 * that answers `['status' => int, 'body' => string]`, or null when no HTTP answer arrived.
 * Tests pass a stub, so no test reaches Valve.
 *
 * Valve documents the parameters and the success value of AuthenticateUserTicket, not the JSON
 * envelope (checked 2026-12-13, same parser as horizOn-Server SteamWebApiClient.kt): accepted are
 * `response.params` with `result: "OK"` and `steamid`, or `response.error`. Any other answer is
 * UNAVAILABLE, so an unknown shape never creates a player.
 */
class SteamWebApi
{
    public const BASE_URL = 'https://partner.steam-api.com';
    public const STEAM_ID = '/^[0-9]{17}$/D';
    private const AUTHENTICATE_PATH = '/ISteamUserAuth/AuthenticateUserTicket/v1/';
    private const OWNERSHIP_PATH = '/ISteamUser/CheckAppOwnership/v4/';

    /** @var callable */
    private $transport;
    private int $connectMs;
    private int $readMs;

    public function __construct(?callable $transport = null, int $connectMs = 3000, int $readMs = 5000)
    {
        $this->transport = $transport ?? self::defaultTransport();
        $this->connectMs = $connectMs;
        $this->readMs = $readMs;
    }

    /** Timeouts from `.env` (STEAM_API_CONNECT_TIMEOUT_MS, STEAM_API_READ_TIMEOUT_MS). */
    public static function fromConfig(?callable $transport = null): self
    {
        return new self(
            $transport,
            Config::operatorLimit('STEAM_API_CONNECT_TIMEOUT_MS', 3000, 60000),
            Config::operatorLimit('STEAM_API_READ_TIMEOUT_MS', 5000, 60000)
        );
    }

    /**
     * ISteamUserAuth/AuthenticateUserTicket/v1.
     *
     * @return array result VALID (with steamId), INVALID, KEY_REJECTED or UNAVAILABLE
     */
    public function authenticateUserTicket(string $publisherKey, int $appId, string $ticketHex, string $identity): array
    {
        $response = $this->get(self::AUTHENTICATE_PATH, [
            'key' => $publisherKey,
            'appid' => (string)$appId,
            'ticket' => $ticketHex,
            'identity' => $identity,
        ]);
        if ($response === null) {
            return ['result' => 'UNAVAILABLE'];
        }
        $status = $response['status'];
        if ($status === 400) {
            return ['result' => 'INVALID'];
        }
        if ($status === 401 || $status === 403) {
            return ['result' => 'KEY_REJECTED'];
        }
        if ($status < 200 || $status > 299) {
            error_log('horizOn Steam AuthenticateUserTicket answered HTTP ' . $status);
            return ['result' => 'UNAVAILABLE'];
        }

        $root = self::json($response['body']);
        $envelope = is_array($root) && isset($root['response']) && is_array($root['response']) ? $root['response'] : null;
        if ($envelope === null) {
            error_log('horizOn Steam AuthenticateUserTicket answered without a readable response');
            return ['result' => 'UNAVAILABLE'];
        }
        if (isset($envelope['error']) && is_array($envelope['error'])) {
            return ['result' => 'INVALID'];
        }
        $params = $envelope['params'] ?? null;
        if (!is_array($params)) {
            error_log('horizOn Steam AuthenticateUserTicket answer has neither params nor error');
            return ['result' => 'UNAVAILABLE'];
        }
        $steamId = self::steamId($params['steamid'] ?? null);
        if (($params['result'] ?? null) !== 'OK' || $steamId === null) {
            return ['result' => 'INVALID'];
        }
        return ['result' => 'VALID', 'steamId' => $steamId];
    }

    /**
     * ISteamUser/CheckAppOwnership/v4.
     *
     * @return array result CHECKED (with ownsApp), KEY_REJECTED or UNAVAILABLE
     */
    public function checkAppOwnership(string $publisherKey, int $appId, string $steamId): array
    {
        $response = $this->get(self::OWNERSHIP_PATH, [
            'key' => $publisherKey,
            'steamid' => $steamId,
            'appid' => (string)$appId,
        ]);
        if ($response === null) {
            return ['result' => 'UNAVAILABLE'];
        }
        $status = $response['status'];
        if ($status === 401 || $status === 403) {
            return ['result' => 'KEY_REJECTED'];
        }
        if ($status < 200 || $status > 299) {
            error_log('horizOn Steam CheckAppOwnership answered HTTP ' . $status);
            return ['result' => 'UNAVAILABLE'];
        }
        $root = self::json($response['body']);
        if (is_array($root)) {
            foreach ([$root['appownership'] ?? null, $root['response'] ?? null, $root] as $node) {
                if (is_array($node) && isset($node['ownsapp']) && is_bool($node['ownsapp'])) {
                    return ['result' => 'CHECKED', 'ownsApp' => $node['ownsapp']];
                }
            }
        }
        error_log('horizOn Steam CheckAppOwnership answered without ownsapp');
        return ['result' => 'UNAVAILABLE'];
    }

    private function get(string $path, array $params): ?array
    {
        $url = self::BASE_URL . $path . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        try {
            $response = ($this->transport)($url, $this->connectMs, $this->readMs);
        } catch (Throwable $error) {
            // The message of a transport error may contain the URL and with it the key.
            error_log('horizOn Steam Web API call ' . $path . ' failed (' . get_class($error) . ')');
            return null;
        }
        if (!is_array($response) || !isset($response['status']) || !is_int($response['status']) || $response['status'] <= 0) {
            error_log('horizOn Steam Web API call ' . $path . ' got no answer');
            return null;
        }
        return ['status' => $response['status'], 'body' => is_string($response['body'] ?? null) ? $response['body'] : ''];
    }

    private static function json(string $body)
    {
        if (trim($body) === '') {
            return null;
        }
        // Big integers as strings: a numeric 64 bit Steam ID must not turn into a float.
        $decoded = json_decode($body, true, 32, JSON_BIGINT_AS_STRING);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    private static function steamId($value): ?string
    {
        if (is_int($value)) {
            $value = (string)$value;
        }
        return is_string($value) && preg_match(self::STEAM_ID, $value) ? $value : null;
    }

    /** curl when present, else PHP streams. Redirects are not followed. */
    public static function defaultTransport(): callable
    {
        return static function (string $url, int $connectMs, int $readMs): ?array {
            if (function_exists('curl_init')) {
                $handle = curl_init($url);
                if ($handle === false) {
                    return null;
                }
                curl_setopt_array($handle, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT_MS => $connectMs,
                    CURLOPT_TIMEOUT_MS => $connectMs + $readMs,
                    CURLOPT_NOSIGNAL => true,
                    CURLOPT_HTTPHEADER => ['Accept: application/json'],
                ]);
                $body = curl_exec($handle);
                $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                if (PHP_VERSION_ID < 80000) {
                    curl_close($handle);
                }
                return $body === false || $status === 0 ? null : ['status' => $status, 'body' => (string)$body];
            }

            $context = stream_context_create(['http' => [
                'method' => 'GET',
                'header' => "Accept: application/json\r\n",
                'timeout' => ($connectMs + $readMs) / 1000,
                'ignore_errors' => true,
                'follow_location' => 0,
            ]]);
            // Suppressed: the warning text would contain the URL and with it the key.
            $stream = @fopen($url, 'r', false, $context);
            if ($stream === false) {
                return null;
            }
            $body = @stream_get_contents($stream);
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            fclose($stream);
            if ($body === false || !preg_match('/^HTTP\/\S+\s+([0-9]{3})/', (string)($headers[0] ?? ''), $match)) {
                return null;
            }
            return ['status' => (int)$match[1], 'body' => $body];
        };
    }
}
