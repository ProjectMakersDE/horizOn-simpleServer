<?php

declare(strict_types=1);

class UserManagementController
{
    public static function signup(Request $request): void
    {
        if ($request->body('type') === 'STEAM') {
            SteamIntegrationController::signUp($request);
            return;
        }

        // --- Apple Sign-In path ---
        $appleToken = (string)$request->body('appleIdentityToken', '');
        if ($appleToken !== '') {
            $firstName = self::stringOrNull($request->body('appleFirstName'));
            $lastName = self::stringOrNull($request->body('appleLastName'));
            $result = AppleSignInController::authenticate($appleToken, $firstName, $lastName);

            if ($result['authStatus'] !== 'AUTHENTICATED') {
                Response::json([
                    'userId' => null,
                    'username' => null,
                    'email' => null,
                    'isAnonymous' => false,
                    'isVerified' => false,
                    'anonymousToken' => null,
                    'appleUserId' => null,
                    'isPrivateRelayEmail' => false,
                    'googleId' => null,
                    'authStatus' => $result['authStatus'],
                    'message' => $result['message'] ?? null,
                    'createdAt' => null,
                ]);
                return;
            }

            $user = $result['user'];
            $status = !empty($result['created']) ? 201 : 200;
            Response::json([
                'userId' => $user['id'],
                'username' => $user['display_name'],
                'email' => $user['email'],
                'isAnonymous' => false,
                'isVerified' => true,
                'anonymousToken' => null,
                'appleUserId' => $user['apple_user_id'],
                'isPrivateRelayEmail' => (bool)$user['is_private_relay_email'],
                'googleId' => null,
                'accessToken' => $result['accessToken'],
                'authStatus' => 'AUTHENTICATED',
                'message' => null,
                'createdAt' => Database::now(),
            ], $status);
            return;
        }

        // --- Anonymous signup path (existing behaviour) ---
        $type = $request->body('type');
        $username = $request->body('username', '');

        if ($type !== 'ANONYMOUS') {
            Response::badRequest('Only ANONYMOUS and STEAM signup are supported by this server (or provide appleIdentityToken)');
            return;
        }

        if ($username === '' || strlen($username) > 30) {
            Response::badRequest('username is required and must be max 30 characters');
            return;
        }

        $pdo = Database::connect();
        $userId = Database::uuid();
        $anonymousToken = bin2hex(random_bytes(16)); // 32 char hex token
        $now = Database::now();

        $stmt = $pdo->prepare('INSERT INTO users (id, display_name, anonymous_token, created_at, created_at_millis) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $username, $anonymousToken, $now, Database::nowMillis()]);

        Response::created([
            'userId' => $userId,
            'username' => $username,
            'email' => null,
            'isAnonymous' => true,
            'isVerified' => false,
            'anonymousToken' => $anonymousToken,
            'appleUserId' => null,
            'isPrivateRelayEmail' => false,
            'googleId' => null,
            'message' => null,
            'createdAt' => $now,
        ]);
    }

    public static function signin(Request $request): void
    {
        if ($request->body('type') === 'STEAM') {
            SteamIntegrationController::signIn($request);
            return;
        }

        // --- Apple Sign-In path ---
        $appleToken = (string)$request->body('appleIdentityToken', '');
        if ($appleToken !== '') {
            $result = AppleSignInController::authenticate($appleToken, null, null);

            if ($result['authStatus'] !== 'AUTHENTICATED') {
                Response::json([
                    'userId' => null,
                    'username' => null,
                    'email' => null,
                    'accessToken' => null,
                    'appleUserId' => null,
                    'isPrivateRelayEmail' => false,
                    'authStatus' => $result['authStatus'],
                    'message' => $result['message'] ?? null,
                ]);
                return;
            }

            $user = $result['user'];
            Response::json([
                'userId' => $user['id'],
                'username' => $user['display_name'],
                'email' => $user['email'],
                'accessToken' => $result['accessToken'],
                'appleUserId' => $user['apple_user_id'],
                'isPrivateRelayEmail' => (bool)$user['is_private_relay_email'],
                'authStatus' => 'AUTHENTICATED',
                'message' => null,
            ]);
            return;
        }

        // --- Anonymous signin path (existing behaviour) ---
        $type = $request->body('type');
        $anonymousToken = $request->body('anonymousToken', '');

        if ($type !== 'ANONYMOUS') {
            Response::badRequest('Only ANONYMOUS and STEAM signin are supported by this server (or provide appleIdentityToken)');
            return;
        }

        if ($anonymousToken === '') {
            Response::badRequest('anonymousToken is required');
            return;
        }

        $pdo = Database::connect();
        $stmt = $pdo->prepare('SELECT id, display_name FROM users WHERE anonymous_token = ?');
        $stmt->execute([$anonymousToken]);
        $user = $stmt->fetch();

        if ($user === false) {
            Response::json([
                'userId' => null,
                'username' => null,
                'email' => null,
                'accessToken' => null,
                'authStatus' => 'USER_NOT_FOUND',
                'message' => 'No user found with this anonymous token',
            ], 404);
            return;
        }

        $sessionToken = self::issueAnonymousSession($pdo, $user['id'], $anonymousToken);
        if ($sessionToken === null) {
            // Linking Steam replaced the guest token between the read and the session write.
            Response::json([
                'userId' => null,
                'username' => null,
                'email' => null,
                'accessToken' => null,
                'authStatus' => 'USER_NOT_FOUND',
                'message' => 'No user found with this anonymous token',
            ], 404);
            return;
        }

        Response::json([
            'userId' => $user['id'],
            'username' => $user['display_name'],
            'email' => null,
            'accessToken' => $sessionToken,
            'authStatus' => 'AUTHENTICATED',
            'message' => null,
        ]);
    }

    public static function checkAuth(Request $request): void
    {
        $userId = $request->body('userId', '');
        $sessionToken = $request->body('sessionToken', '');

        if ($userId === '' || $sessionToken === '') {
            Response::badRequest('userId and sessionToken are required');
            return;
        }

        $pdo = Database::connect();
        $stmt = $pdo->prepare('SELECT session_token, session_expires_at FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if ($user === false) {
            Response::json([
                'userId' => null,
                'isAuthenticated' => false,
                'authStatus' => 'USER_NOT_FOUND',
                'message' => 'User not found',
            ]);
            return;
        }

        if ($user['session_token'] === null || !hash_equals($user['session_token'], $sessionToken)) {
            Response::json([
                'userId' => $userId,
                'isAuthenticated' => false,
                'authStatus' => 'INVALID_TOKEN',
                'message' => 'Invalid session token',
            ]);
            return;
        }

        if (Database::sessionExpired($user['session_expires_at'])) {
            Response::json([
                'userId' => $userId,
                'isAuthenticated' => false,
                'authStatus' => 'TOKEN_EXPIRED',
                'message' => 'Session token has expired',
            ]);
            return;
        }

        Response::json([
            'userId' => $userId,
            'isAuthenticated' => true,
            'authStatus' => 'AUTHENTICATED',
            'message' => null,
        ]);
    }

    /**
     * 30 day session for a guest, written only while the presented guest token is still the
     * player's and no Steam ID is linked. A link that converted the guest in the meantime wins.
     *
     * @return string|null the session token, null when the guest token no longer opens the player
     */
    public static function issueAnonymousSession(PDO $pdo, string $userId, string $anonymousToken): ?string
    {
        $sessionToken = bin2hex(random_bytes(32)); // 64 char hex token
        $expiresAt = gmdate('Y-m-d\TH:i:s', time() + 86400 * 30); // 30 days
        $loginMillis = Database::nowMillis();
        $stmt = $pdo->prepare('UPDATE users SET session_token = ?, session_expires_at = ?, last_login_millis = CASE WHEN last_login_millis IS NULL OR last_login_millis < ? THEN ? ELSE last_login_millis END WHERE id = ? AND anonymous_token = ? AND steam_id IS NULL');
        $stmt->execute([$sessionToken, $expiresAt, $loginMillis, $loginMillis, $userId, $anonymousToken]);
        return $stmt->rowCount() === 1 ? $sessionToken : null;
    }

    private static function stringOrNull($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string)$value);
        return $str === '' ? null : $str;
    }
}
