<?php

declare(strict_types=1);
require_once __DIR__ . '/SteamIdentityService.php';

/**
 * Steam sign in, sign up and link with the horizOn Cloud contract
 * (docs/features/steam-integration/API-ENDPOINTS.md of the horizOn workspace).
 *
 * Every method answers `['status' => HTTP status, 'body' => JSON body]`. One Steam ID belongs to
 * at most one player of this installation, enforced by the unique index idx_users_steam_id.
 * Nothing is created or changed when Valve cannot answer.
 */
class SteamAuthService
{
    public const DEFAULT_NAME = 'Steam Player';
    private const NAME_LENGTH = 30;
    private const HTTP = [
        'INVALID_STEAM_TICKET' => 401,
        'STEAM_NOT_CONFIGURED' => 400,
        'STEAM_NOT_OWNED' => 403,
        'STEAM_UNAVAILABLE' => 503,
        'USER_NOT_FOUND' => 404,
        'USER_ALREADY_EXISTS' => 409,
        'PROVIDER_ALREADY_SET' => 409,
        'PROVIDER_ALREADY_LINKED' => 409,
        'INVALID_CREDENTIALS' => 401,
    ];

    private PDO $pdo;
    private SteamIdentityService $steam;

    public function __construct(PDO $pdo, SteamIdentityService $steam)
    {
        $this->pdo = $pdo;
        $this->steam = $steam;
    }

    /** POST user-management/signin with type STEAM. Creates the player with createIfMissing. */
    public function signIn(array $body): array
    {
        $ticket = $body['steamTicket'] ?? null;
        $verified = SteamIdentityService::isTicket($ticket)
            ? $this->steam->verify($ticket)
            : ['status' => 'INVALID_STEAM_TICKET'];
        if ($verified['status'] !== 'VERIFIED') {
            return $this->signInFailure($verified['status']);
        }
        $steamId = $verified['steamId'];

        $created = false;
        $user = $this->findBySteamId($steamId);
        if ($user === null) {
            if (($body['createIfMissing'] ?? false) !== true) {
                return $this->signInFailure('USER_NOT_FOUND', 'Steam user not found. Sign up first or send createIfMissing.', $steamId);
            }
            $user = $this->create($steamId, $body['displayName'] ?? null);
            if ($user === null) {
                // A parallel first sign in of the same Steam ID won the unique index.
                $user = $this->findBySteamId($steamId);
                if ($user === null) {
                    throw new RuntimeException('Steam player vanished after a unique index conflict');
                }
            } else {
                $created = true;
            }
        }

        $token = $this->issueSession($user['id']);
        return ['status' => 200, 'body' => [
            'userId' => $user['id'],
            'username' => $user['display_name'],
            'email' => $user['email'],
            'accessToken' => $token,
            'authStatus' => 'AUTHENTICATED',
            'appleUserId' => $user['apple_user_id'],
            'isPrivateRelayEmail' => (bool)$user['is_private_relay_email'],
            'message' => null,
            'created' => $created,
            'steamId' => $steamId,
        ]];
    }

    /** POST user-management/signup with type STEAM. Always creates or answers USER_ALREADY_EXISTS. */
    public function signUp(array $body): array
    {
        $ticket = $body['steamTicket'] ?? null;
        $verified = SteamIdentityService::isTicket($ticket)
            ? $this->steam->verify($ticket)
            : ['status' => 'INVALID_STEAM_TICKET'];
        if ($verified['status'] !== 'VERIFIED') {
            return $this->signUpFailure($verified['status'], SteamIdentityService::message($verified['status']));
        }
        $steamId = $verified['steamId'];
        $user = $this->findBySteamId($steamId) === null ? $this->create($steamId, $body['displayName'] ?? null) : null;
        if ($user === null) {
            return $this->signUpFailure('USER_ALREADY_EXISTS', 'A player with this Steam account already exists');
        }

        $token = $this->issueSession($user['id']);
        return ['status' => 201, 'body' => [
            'userId' => $user['id'],
            'username' => $user['display_name'],
            'email' => null,
            'isAnonymous' => false,
            'isVerified' => true,
            'anonymousToken' => null,
            'appleUserId' => null,
            'isPrivateRelayEmail' => false,
            'googleId' => null,
            'accessToken' => $token,
            'authStatus' => 'AUTHENTICATED',
            'message' => null,
            'createdAt' => Database::now(),
            'created' => true,
            'steamId' => $steamId,
        ]];
    }

    /**
     * POST user-management/link with type STEAM. The signed in player links Steam to its own
     * account and keeps its user ID. A guest becomes a Steam player and its anonymous token stops
     * working. An Apple player keeps Apple and gains Steam.
     */
    public function link(array $body): array
    {
        $userId = $body['userId'] ?? null;
        $sessionToken = $body['sessionToken'] ?? null;
        $user = is_string($userId) && is_string($sessionToken) && $sessionToken !== '' ? $this->sessionUser($userId, $sessionToken) : null;
        if ($user === null) {
            return $this->linkFailure('INVALID_CREDENTIALS', 'Invalid or expired session token');
        }
        if ($user['steam_id'] !== null) {
            return $this->linkFailure('PROVIDER_ALREADY_SET', 'This sign-in method is already set on the account', $user['id']);
        }

        $ticket = $body['steamTicket'] ?? null;
        $verified = SteamIdentityService::isTicket($ticket)
            ? $this->steam->verify($ticket)
            : ['status' => 'INVALID_STEAM_TICKET'];
        if ($verified['status'] !== 'VERIFIED') {
            return $this->linkFailure($verified['status'], SteamIdentityService::message($verified['status']));
        }
        $steamId = $verified['steamId'];

        $owner = $this->findBySteamId($steamId);
        if ($owner !== null) {
            return $owner['id'] === $user['id']
                ? $this->linkFailure('PROVIDER_ALREADY_SET', 'This sign-in method is already set on the account', $user['id'])
                : $this->linkFailure('PROVIDER_ALREADY_LINKED', 'This Steam account belongs to another player', $user['id']);
        }

        $guest = $user['apple_user_id'] === null;
        // The session is checked again in the same statement: a sign in elsewhere during the Valve
        // call replaced it, and the old session must not link.
        $session = ' AND session_token = ? AND (session_expires_at IS NULL OR session_expires_at >= ?)';
        try {
            if ($guest) {
                // The guest token stops working: the column is NOT NULL UNIQUE, so it gets a placeholder
                // that the anonymous sign in can never be sent, like Apple players.
                $update = $this->pdo->prepare('UPDATE users SET steam_id = ?, anonymous_token = ? WHERE id = ? AND steam_id IS NULL' . $session);
                $update->execute([$steamId, 'steam:' . bin2hex(random_bytes(16)), $user['id'], $sessionToken, Database::now()]);
            } else {
                $update = $this->pdo->prepare('UPDATE users SET steam_id = ? WHERE id = ? AND steam_id IS NULL' . $session);
                $update->execute([$steamId, $user['id'], $sessionToken, Database::now()]);
            }
        } catch (PDOException $error) {
            if (self::isUniqueViolation($error)) {
                return $this->linkFailure('PROVIDER_ALREADY_LINKED', 'This Steam account belongs to another player', $user['id']);
            }
            throw $error;
        }
        if ($update->rowCount() !== 1) {
            $current = $this->sessionUser($user['id'], $sessionToken);
            return $current !== null && $current['steam_id'] !== null
                // A parallel link of this player won.
                ? $this->linkFailure('PROVIDER_ALREADY_SET', 'This sign-in method is already set on the account', $user['id'])
                : $this->linkFailure('INVALID_CREDENTIALS', 'Invalid or expired session token');
        }

        return ['status' => 200, 'body' => [
            'userId' => $user['id'],
            'steamId' => $steamId,
            'isPrivateRelayEmail' => false,
            'isAnonymous' => false,
            'isVerified' => true,
            'authStatus' => 'AUTHENTICATED',
            'message' => 'Account linked to Steam',
        ]];
    }

    private function findBySteamId(string $steamId): ?array
    {
        $query = $this->pdo->prepare('SELECT id, display_name, email, apple_user_id, is_private_relay_email FROM users WHERE steam_id = ?');
        $query->execute([$steamId]);
        $row = $query->fetch();
        $query->closeCursor();
        return $row === false ? null : $row;
    }

    /** The player of a valid, unexpired session token, the rule of check-auth. */
    private function sessionUser(string $userId, string $sessionToken): ?array
    {
        $query = $this->pdo->prepare('SELECT id, session_token, session_expires_at, apple_user_id, steam_id FROM users WHERE id = ?');
        $query->execute([$userId]);
        $row = $query->fetch();
        $query->closeCursor();
        if ($row === false || $row['session_token'] === null || !hash_equals((string)$row['session_token'], $sessionToken)) {
            return null;
        }
        if (Database::sessionExpired($row['session_expires_at'])) {
            return null;
        }
        return $row;
    }

    /** @return array|null the new player, null when the Steam ID already has one */
    private function create(string $steamId, $displayName): ?array
    {
        $userId = Database::uuid();
        $name = self::playerName($displayName);
        try {
            $insert = $this->pdo->prepare(
                'INSERT INTO users (id, display_name, anonymous_token, steam_id, created_at, created_at_millis) VALUES (?, ?, ?, ?, ?, ?)'
            );
            // anonymous_token is NOT NULL UNIQUE: a placeholder the anonymous sign in can never be sent.
            $insert->execute([$userId, $name, 'steam:' . bin2hex(random_bytes(16)), $steamId, Database::now(), Database::nowMillis()]);
        } catch (PDOException $error) {
            if (self::isUniqueViolation($error)) {
                return null;
            }
            throw $error;
        }
        return ['id' => $userId, 'display_name' => $name, 'email' => null, 'apple_user_id' => null, 'is_private_relay_email' => 0];
    }

    /** The optional Steam persona name, trimmed and cut to the column size, else a neutral default. */
    public static function playerName($displayName): string
    {
        $name = is_string($displayName) ? trim($displayName) : '';
        // PCRE in UTF-8 mode instead of mbstring, which this server does not require.
        if ($name === '' || !preg_match('/^.{1,' . self::NAME_LENGTH . '}/us', $name, $match)) {
            return self::DEFAULT_NAME;
        }
        return $match[0];
    }

    /** 30 days, the session of the anonymous and Apple sign in. */
    private function issueSession(string $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $expiresAt = gmdate('Y-m-d\TH:i:s', time() + 86400 * 30);
        $loginMillis = Database::nowMillis();
        $this->pdo->prepare('UPDATE users SET session_token = ?, session_expires_at = ?, last_login_millis = CASE WHEN last_login_millis IS NULL OR last_login_millis < ? THEN ? ELSE last_login_millis END WHERE id = ?')
            ->execute([$token, $expiresAt, $loginMillis, $loginMillis, $userId]);
        return $token;
    }

    private static function isUniqueViolation(PDOException $error): bool
    {
        return ($error->errorInfo[0] ?? $error->getCode()) === '23000';
    }

    private function signInFailure(string $status, ?string $message = null, ?string $steamId = null): array
    {
        $body = [
            'userId' => null,
            'username' => null,
            'email' => null,
            'accessToken' => null,
            'authStatus' => $status,
            'appleUserId' => null,
            'isPrivateRelayEmail' => false,
            'message' => $message ?? SteamIdentityService::message($status),
        ];
        if ($steamId !== null) {
            $body['steamId'] = $steamId;
        }
        return ['status' => self::HTTP[$status], 'body' => $body];
    }

    private function signUpFailure(string $status, string $message): array
    {
        return ['status' => self::HTTP[$status], 'body' => [
            'userId' => null,
            'username' => '',
            'email' => null,
            'isAnonymous' => false,
            'isVerified' => false,
            'anonymousToken' => null,
            'authStatus' => $status,
            'message' => $message,
            'createdAt' => null,
        ]];
    }

    private function linkFailure(string $status, string $message, ?string $userId = null): array
    {
        $body = $userId === null ? [] : ['userId' => $userId];
        return ['status' => self::HTTP[$status], 'body' => $body + [
            'isPrivateRelayEmail' => false,
            'isAnonymous' => false,
            'isVerified' => false,
            'authStatus' => $status,
            'message' => $message,
        ]];
    }
}
