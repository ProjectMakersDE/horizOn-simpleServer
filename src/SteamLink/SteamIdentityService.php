<?php

declare(strict_types=1);
require_once __DIR__ . '/SteamWebApi.php';

/**
 * Turns a Steam Web API ticket into a verified Steam ID for this installation.
 *
 * simpleServer is single-tenant: the Steam configuration comes from `.env` (STEAM_APP_ID,
 * STEAM_WEB_API_KEY, STEAM_IDENTITY, STEAM_REQUIRE_OWNERSHIP), not from a per API key setting.
 * Per call: one Valve call, a second one only with STEAM_REQUIRE_OWNERSHIP. No database access.
 * The publisher key is never logged and never part of an answer.
 */
class SteamIdentityService
{
    public const TICKET = '/^[0-9A-Fa-f]{1,4096}$/D';
    public const DEFAULT_IDENTITY = 'horizon';

    private SteamWebApi $api;
    private ?int $appId;
    private ?string $publisherKey;
    private ?string $identity;
    private bool $requireOwnership;

    /**
     * @param array $config appId (string or int), publisherKey, identity, requireOwnership.
     *        An invalid App ID, key or identity leaves Steam not configured.
     */
    public function __construct(SteamWebApi $api, array $config)
    {
        $this->api = $api;
        $appId = trim((string)($config['appId'] ?? ''));
        $this->appId = preg_match('/^[1-9][0-9]{0,9}$/D', $appId) && (int)$appId <= 2147483647 ? (int)$appId : null;
        $key = trim((string)($config['publisherKey'] ?? ''));
        // Valve publisher Web API keys are 32 hex characters, the rule of horizOn-Server.
        $this->publisherKey = preg_match('/^[0-9A-Fa-f]{32}$/D', $key) ? $key : null;
        $identity = trim((string)($config['identity'] ?? self::DEFAULT_IDENTITY));
        if ($identity === '') {
            $identity = self::DEFAULT_IDENTITY;
        }
        $this->identity = preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $identity) ? $identity : null;
        $this->requireOwnership = (bool)($config['requireOwnership'] ?? false);
    }

    public static function fromConfig(?SteamWebApi $api = null): self
    {
        return new self($api ?? SteamWebApi::fromConfig(), [
            'appId' => Config::get('STEAM_APP_ID', ''),
            'publisherKey' => Config::get('STEAM_WEB_API_KEY', ''),
            'identity' => Config::get('STEAM_IDENTITY', self::DEFAULT_IDENTITY),
            'requireOwnership' => Config::getBool('STEAM_REQUIRE_OWNERSHIP', false),
        ]);
    }

    public static function isTicket($ticket): bool
    {
        return is_string($ticket) && preg_match(self::TICKET, $ticket) === 1;
    }

    public function configured(): bool
    {
        return $this->appId !== null && $this->publisherKey !== null && $this->identity !== null;
    }

    /**
     * @return array status VERIFIED (with steamId), or STEAM_NOT_CONFIGURED, INVALID_STEAM_TICKET,
     *         STEAM_NOT_OWNED, STEAM_UNAVAILABLE
     */
    public function verify(string $ticketHex): array
    {
        if (!$this->configured()) {
            return ['status' => 'STEAM_NOT_CONFIGURED'];
        }
        $ticket = $this->api->authenticateUserTicket($this->publisherKey, $this->appId, $ticketHex, $this->identity);
        switch ($ticket['result']) {
            case 'VALID':
                break;
            case 'INVALID':
                return ['status' => 'INVALID_STEAM_TICKET'];
            case 'KEY_REJECTED':
                return $this->keyRejected();
            default:
                return ['status' => 'STEAM_UNAVAILABLE'];
        }
        $steamId = $ticket['steamId'];

        if ($this->requireOwnership) {
            $ownership = $this->api->checkAppOwnership($this->publisherKey, $this->appId, $steamId);
            if ($ownership['result'] === 'KEY_REJECTED') {
                return $this->keyRejected();
            }
            if ($ownership['result'] !== 'CHECKED') {
                return ['status' => 'STEAM_UNAVAILABLE'];
            }
            if (!$ownership['ownsApp']) {
                return ['status' => 'STEAM_NOT_OWNED'];
            }
        }
        return ['status' => 'VERIFIED', 'steamId' => $steamId];
    }

    /** A refused publisher key is the operator's configuration error, answered as not configured. */
    private function keyRejected(): array
    {
        error_log('horizOn Steam: Valve rejected STEAM_WEB_API_KEY, check the key and STEAM_APP_ID');
        return ['status' => 'STEAM_NOT_CONFIGURED'];
    }

    public static function message(string $status): string
    {
        switch ($status) {
            case 'STEAM_NOT_CONFIGURED': return 'Steam is not configured on this server';
            case 'INVALID_STEAM_TICKET': return 'Invalid Steam ticket';
            case 'STEAM_NOT_OWNED': return 'This Steam account does not own the game';
            case 'STEAM_UNAVAILABLE': return 'Steam could not be reached, try again';
            default: return $status;
        }
    }
}
