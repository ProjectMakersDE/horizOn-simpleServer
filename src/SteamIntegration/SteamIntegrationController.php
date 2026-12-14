<?php

declare(strict_types=1);
require_once __DIR__ . '/SteamAuthService.php';
require_once __DIR__ . '/SteamFriendsMatchService.php';

/**
 * HTTP glue of Steam Integration: sign in and sign up with type STEAM (dispatched from
 * UserManagementController), account link and Steam friend match.
 */
class SteamIntegrationController
{
    private static function service(): SteamAuthService
    {
        return new SteamAuthService(Database::connect(), SteamIdentityService::fromConfig());
    }

    private static function answer(array $result): void
    {
        Response::json($result['body'], $result['status']);
    }

    private static function body(Request $request): array
    {
        $body = $request->body();
        return is_array($body) ? $body : [];
    }

    public static function signIn(Request $request): void
    {
        self::answer(self::service()->signIn(self::body($request)));
    }

    public static function signUp(Request $request): void
    {
        self::answer(self::service()->signUp(self::body($request)));
    }

    /**
     * POST /api/v1/app/user-management/link. This server links only STEAM: it has no email or
     * Google sign in, and Apple players are created by the Apple sign in.
     */
    public static function link(Request $request): void
    {
        $type = $request->body('type');
        if ($type === 'STEAM') {
            self::answer(self::service()->link(self::body($request)));
            return;
        }
        if (in_array($type, ['EMAIL', 'GOOGLE', 'APPLE'], true)) {
            Response::error('Linking ' . $type . ' is available in horizOn Cloud only', 'NOT_SUPPORTED', 501);
            return;
        }
        Response::badRequest('Type must be STEAM');
    }

    /** POST /api/v1/app/steam/friends/match, Bearer session of userId. Errors use the Friends body. */
    public static function friendsMatch(Request $request): void
    {
        try {
            $user = FriendsRules::uuid($request->body('userId'));
            Auth::requirePlayerSession($request, $user);
            // Read without assoc decoding: a JSON object {"0":"..."} must not pass as a list.
            Response::json(SteamFriendsMatchService::fromConfig(Database::connect())->match($user, $request->objectBody('steamIds')));
        } catch (SteamFriendsMatchRateLimited $failure) {
            header('Retry-After: ' . $failure->retryAfterSeconds);
            Response::json(['code' => $failure->errorCode, 'message' => $failure->getMessage(), 'retryAfterSeconds' => $failure->retryAfterSeconds], $failure->status);
        } catch (FriendsFailure $failure) {
            Response::json(['code' => $failure->errorCode, 'message' => $failure->getMessage()], $failure->status);
        } catch (InboxFailure $failure) {
            Response::json(['code' => $failure->errorCode, 'message' => $failure->getMessage()], $failure->status);
        }
    }
}
