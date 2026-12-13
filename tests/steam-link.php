<?php

declare(strict_types=1);
/**
 * Steam Link on SQLite: Valve client parsing and error mapping through a stub transport, sign in,
 * sign up, the link matrix, the unique Steam ID, friend match and Steam names of achievements.
 * No test reaches Valve: every Web API call goes to the stub below.
 */
require_once __DIR__ . '/../src/Core/Config.php';
require_once __DIR__ . '/../src/Core/Database.php';
require_once __DIR__ . '/../src/SteamLink/SteamAuthService.php';
require_once __DIR__ . '/../src/SteamLink/SteamFriendsMatchService.php';
require_once __DIR__ . '/../src/Achievements/AchievementService.php';
require_once __DIR__ . '/../src/Inbox/InboxService.php';

$passed = 0;
function check($expected, $actual, string $label): void { global $passed; if ($expected !== $actual) throw new RuntimeException($label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual)); $passed++; }
function reject(string $code, callable $work): ?Throwable
{
    try { $work(); }
    catch (FriendsFailure $error) { check($code, $error->errorCode, 'Friends rejection'); return $error; }
    catch (AchievementFailure $error) { check($code, $error->errorCode, 'Achievement rejection'); return $error; }
    throw new RuntimeException('Expected rejection ' . $code);
}

const KEY = '0123456789abcdef0123456789ABCDEF';
const S1 = '76561198000000001'; const S2 = '76561198000000002'; const S3 = '76561198000000003';
const S4 = '76561198000000004'; const S5 = '76561198000000005'; const S6 = '76561198000000006';

// Stub of partner.steam-api.com. Ticket AA0n verifies Steam ID S n. Envelopes as horizOn-Server's
// SteamWebApiClient.kt accepts them (Valve documents no envelope, checked 2026-12-13).
$calls = [];
$transport = static function (string $url, int $connectMs, int $readMs) use (&$calls): ?array {
    $parts = parse_url($url); parse_str($parts['query'] ?? '', $query); $calls[] = ['path' => $parts['path'], 'query' => $query, 'connect' => $connectMs, 'read' => $readMs];
    if ($parts['scheme'] . '://' . $parts['host'] !== SteamWebApi::BASE_URL) throw new RuntimeException('Unexpected host');
    if ($parts['path'] === '/ISteamUser/CheckAppOwnership/v4/')
        return ['status' => 200, 'body' => json_encode(['appownership' => ['ownsapp' => $query['steamid'] !== S3, 'result' => 'OK']])];
    switch ($query['ticket']) {
        case 'BAD0': return ['status' => 200, 'body' => '{"response":{"error":{"errorcode":101,"errordesc":"Invalid ticket"}}}'];
        case 'BAD1': return ['status' => 400, 'body' => 'bad request'];
        case 'DEAD': return ['status' => 500, 'body' => ''];
        case 'FA11': return null; // timeout or network error
        case 'FA12': throw new RuntimeException('connect failed for ' . $url);
        case 'CAFE': return ['status' => 403, 'body' => ''];
        case 'B00B': return ['status' => 200, 'body' => '{"unexpected":true}'];
        case 'B00C': return ['status' => 200, 'body' => 'not json'];
    }
    if (preg_match('/^AA0([1-6])$/', $query['ticket'], $match))
        return ['status' => 200, 'body' => '{"response":{"params":{"result":"OK","steamid":"7656119800000000' . $match[1] . '","ownersteamid":"7656119800000000' . $match[1] . '","vacbanned":false,"publisherbanned":false}}}'];
    return ['status' => 200, 'body' => '{"response":{"error":{"errorcode":3}}}'];
};
$api = new SteamWebApi($transport, 3000, 5000);
$config = ['appId' => '480', 'publisherKey' => KEY, 'identity' => 'horizon', 'requireOwnership' => false];

$target = tempnam(sys_get_temp_dir(), 'horizon-steam-'); $log = tempnam(sys_get_temp_dir(), 'horizon-steam-log-');
ini_set('error_log', $log);
try {
    $pdo = new PDO('sqlite:' . $target, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON');
    // An installation from before Steam Link: the users table without the Steam columns.
    $pdo->exec("CREATE TABLE users (id TEXT PRIMARY KEY, display_name TEXT NOT NULL, anonymous_token TEXT UNIQUE NOT NULL, session_token TEXT, session_expires_at TEXT, email TEXT, apple_user_id TEXT, is_private_relay_email INTEGER NOT NULL DEFAULT 0, avatar_id TEXT, frame_id TEXT, badges TEXT, unlocks TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $pdo->exec(file_get_contents(__DIR__ . '/../migrations/sqlite.sql'));
    Database::ensurePlayerValuesConfig($pdo); Database::ensureStatisticsConfig($pdo); Database::ensureInboxConfig($pdo); Database::ensureAchievementsConfig($pdo);
    Database::ensureUserActivityColumns($pdo); Database::ensureUserActivityColumns($pdo);
    $columns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    check(true, in_array('steam_id', $columns, true) && in_array('steam_friends_match_at', $columns, true), 'Upgrade adds the Steam columns once');
    $index = array_values(array_filter($pdo->query('PRAGMA index_list(users)')->fetchAll(), static function ($row) { return $row['name'] === 'idx_users_steam_id'; }));
    check(1, (int)($index[0]['unique'] ?? 0), 'Steam ID index is unique');

    $users = static function () use ($pdo): int { return (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(); };
    $service = new SteamAuthService($pdo, new SteamIdentityService($api, $config));

    // --- Configuration ---
    foreach ([['appId' => ''], ['publisherKey' => ''], ['publisherKey' => 'short'], ['appId' => '0'], ['identity' => 'bad identity']] as $override) {
        $calls = [];
        $off = new SteamAuthService($pdo, new SteamIdentityService($api, array_replace($config, $override)));
        $result = $off->signIn(['type' => 'STEAM', 'steamTicket' => 'AA01', 'createIfMissing' => true]);
        check([400, 'STEAM_NOT_CONFIGURED'], [$result['status'], $result['body']['authStatus']], 'Not configured: ' . json_encode($override));
        check([], $calls, 'No Valve call without configuration');
    }
    check(false, (new SteamIdentityService($api, []))->configured(), 'Empty configuration is off');

    // --- Sign in ---
    $calls = [];
    foreach ([null, '', 'xyz', str_repeat('a', 4097), 12] as $ticket) {
        $result = $service->signIn(['type' => 'STEAM', 'steamTicket' => $ticket, 'createIfMissing' => true]);
        check([401, 'INVALID_STEAM_TICKET'], [$result['status'], $result['body']['authStatus']], 'Malformed ticket ' . json_encode($ticket));
    }
    check([], $calls, 'A malformed ticket never reaches Valve');

    $result = $service->signIn(['type' => 'STEAM', 'steamTicket' => 'AA01']);
    check([404, 'USER_NOT_FOUND', S1], [$result['status'], $result['body']['authStatus'], $result['body']['steamId']], 'Sign in without createIfMissing');
    check(0, $users(), 'Nothing created without createIfMissing');
    check(['key' => KEY, 'appid' => '480', 'ticket' => 'AA01', 'identity' => 'horizon'], $calls[0]['query'], 'AuthenticateUserTicket parameters');
    check(['/ISteamUserAuth/AuthenticateUserTicket/v1/', 3000, 5000], [$calls[0]['path'], $calls[0]['connect'], $calls[0]['read']], 'Endpoint and timeouts');

    $first = $service->signIn(['type' => 'STEAM', 'steamTicket' => 'AA01', 'createIfMissing' => true, 'displayName' => '  A Steam persona name that is far too long  ']);
    check([200, 'AUTHENTICATED', true, S1], [$first['status'], $first['body']['authStatus'], $first['body']['created'], $first['body']['steamId']], 'First sign in creates');
    check(['userId', 'username', 'email', 'accessToken', 'authStatus', 'appleUserId', 'isPrivateRelayEmail', 'message', 'created', 'steamId'], array_keys($first['body']), 'Sign in answer shape');
    check('A Steam persona name that is f', $first['body']['username'], 'Display name trimmed to the column size');
    check(64, strlen($first['body']['accessToken']), 'Session issued');
    $again = $service->signIn(['type' => 'STEAM', 'steamTicket' => 'AA01', 'createIfMissing' => true, 'displayName' => 'Other']);
    check([200, false, $first['body']['userId'], 'A Steam persona name that is f'], [$again['status'], $again['body']['created'], $again['body']['userId'], $again['body']['username']], 'Second sign in finds the player');
    check(1, $users(), 'One player per Steam ID');
    $userA = $first['body']['userId'];
    $token = $pdo->query("SELECT anonymous_token FROM users WHERE id='" . $userA . "'")->fetchColumn();
    check(1, preg_match('/^steam:[0-9a-f]{32}$/', $token), 'Steam players get an anonymous token placeholder');

    foreach (['BAD0' => [401, 'INVALID_STEAM_TICKET'], 'BAD1' => [401, 'INVALID_STEAM_TICKET'], 'ABCD' => [401, 'INVALID_STEAM_TICKET'],
              'DEAD' => [503, 'STEAM_UNAVAILABLE'], 'FA11' => [503, 'STEAM_UNAVAILABLE'], 'FA12' => [503, 'STEAM_UNAVAILABLE'],
              'B00B' => [503, 'STEAM_UNAVAILABLE'], 'B00C' => [503, 'STEAM_UNAVAILABLE'], 'CAFE' => [400, 'STEAM_NOT_CONFIGURED']] as $ticket => $expected) {
        $result = $service->signIn(['type' => 'STEAM', 'steamTicket' => $ticket, 'createIfMissing' => true]);
        check($expected, [$result['status'], $result['body']['authStatus']], 'Valve answer ' . $ticket);
        check(null, $result['body']['userId'], 'No player on ' . $ticket);
    }
    check(1, $users(), 'Nothing created on a Valve failure');
    $default = $service->signIn(['type' => 'STEAM', 'steamTicket' => 'AA02', 'createIfMissing' => true, 'displayName' => '   ']);
    check(SteamAuthService::DEFAULT_NAME, $default['body']['username'], 'Blank display name falls back');
    $userB = $default['body']['userId'];

    // --- Ownership ---
    $owned = new SteamAuthService($pdo, new SteamIdentityService($api, array_replace($config, ['requireOwnership' => true])));
    $calls = [];
    $result = $owned->signIn(['type' => 'STEAM', 'steamTicket' => 'AA03', 'createIfMissing' => true]);
    check([403, 'STEAM_NOT_OWNED'], [$result['status'], $result['body']['authStatus']], 'Ownership required');
    check(['/ISteamUser/CheckAppOwnership/v4/', ['key' => KEY, 'steamid' => S3, 'appid' => '480']], [$calls[1]['path'], $calls[1]['query']], 'CheckAppOwnership parameters');
    check(2, $users(), 'Nothing created when not owned');
    check(200, $owned->signIn(['type' => 'STEAM', 'steamTicket' => 'AA01'])['status'], 'Owner passes the ownership check');

    // --- Sign up ---
    $result = $service->signUp(['type' => 'STEAM', 'steamTicket' => 'AA01']);
    check([409, 'USER_ALREADY_EXISTS'], [$result['status'], $result['body']['authStatus']], 'Sign up of a known Steam ID');
    $result = $service->signUp(['type' => 'STEAM', 'steamTicket' => 'AA04', 'displayName' => 'Dora']);
    check([201, 'AUTHENTICATED', true, S4, 'Dora', false], [$result['status'], $result['body']['authStatus'], $result['body']['created'], $result['body']['steamId'], $result['body']['username'], $result['body']['isAnonymous']], 'Sign up creates');
    $userD = $result['body']['userId'];
    $result = $service->signUp(['type' => 'STEAM', 'steamTicket' => 'DEAD']);
    check([503, 'STEAM_UNAVAILABLE'], [$result['status'], $result['body']['authStatus']], 'Sign up Valve failure');

    // --- Unique Steam ID ---
    try { $pdo->prepare('UPDATE users SET steam_id = ? WHERE id = ?')->execute([S1, $userB]); throw new LogicException('Duplicate Steam ID was stored'); }
    catch (PDOException $error) { check('23000', $error->errorInfo[0], 'Unique index refuses a second player with one Steam ID'); }

    // --- Link ---
    $insert = $pdo->prepare('INSERT INTO users (id, display_name, anonymous_token, session_token, session_expires_at, apple_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $guest = Database::uuid(); $guestToken = bin2hex(random_bytes(16)); $guestSession = bin2hex(random_bytes(32));
    $insert->execute([$guest, 'Guest', $guestToken, $guestSession, gmdate('Y-m-d\TH:i:s', time() + 3600), null, Database::now()]);
    $apple = Database::uuid(); $appleSession = bin2hex(random_bytes(32)); $appleToken = 'apple:' . bin2hex(random_bytes(16));
    $insert->execute([$apple, 'Apple', $appleToken, $appleSession, gmdate('Y-m-d\TH:i:s', time() + 3600), 'apple.sub.1', Database::now()]);
    $expired = Database::uuid(); $insert->execute([$expired, 'Expired', bin2hex(random_bytes(16)), 'old-session', '2000-01-01T00:00:00', null, Database::now()]);

    $calls = [];
    foreach ([['userId' => $guest, 'sessionToken' => 'wrong'], ['userId' => $guest], ['userId' => Database::uuid(), 'sessionToken' => $guestSession], ['userId' => $expired, 'sessionToken' => 'old-session']] as $body) {
        $result = $service->link($body + ['type' => 'STEAM', 'steamTicket' => 'AA05']);
        check([401, 'INVALID_CREDENTIALS'], [$result['status'], $result['body']['authStatus']], 'Link needs the player session');
    }
    check([], $calls, 'No Valve call without a session');
    $result = $service->link(['type' => 'STEAM', 'userId' => $guest, 'sessionToken' => $guestSession, 'steamTicket' => 'AA01']);
    check([409, 'PROVIDER_ALREADY_LINKED', $guest], [$result['status'], $result['body']['authStatus'], $result['body']['userId']], 'Guest links a Steam ID of another player');
    $result = $service->link(['type' => 'STEAM', 'userId' => $guest, 'sessionToken' => $guestSession, 'steamTicket' => 'FA11']);
    check([503, 'STEAM_UNAVAILABLE'], [$result['status'], $result['body']['authStatus']], 'Link Valve failure');
    $result = $service->link(['type' => 'STEAM', 'userId' => $guest, 'sessionToken' => $guestSession, 'steamTicket' => 'xyz']);
    check([401, 'INVALID_STEAM_TICKET'], [$result['status'], $result['body']['authStatus']], 'Link malformed ticket');
    $row = $pdo->query("SELECT steam_id, anonymous_token FROM users WHERE id='" . $guest . "'")->fetch();
    check([null, $guestToken], [$row['steam_id'], $row['anonymous_token']], 'Failed links change nothing');

    $result = $service->link(['type' => 'STEAM', 'userId' => $guest, 'sessionToken' => $guestSession, 'steamTicket' => 'AA05']);
    check([200, 'AUTHENTICATED', $guest, S5, true, false], [$result['status'], $result['body']['authStatus'], $result['body']['userId'], $result['body']['steamId'], $result['body']['isVerified'], $result['body']['isAnonymous']], 'Guest becomes a Steam player');
    check(['userId', 'steamId', 'isPrivateRelayEmail', 'isAnonymous', 'isVerified', 'authStatus', 'message'], array_keys($result['body']), 'Link answer shape');
    $row = $pdo->query("SELECT steam_id, anonymous_token, session_token FROM users WHERE id='" . $guest . "'")->fetch();
    check([S5, 1, $guestSession], [$row['steam_id'], preg_match('/^steam:[0-9a-f]{32}$/', $row['anonymous_token']), $row['session_token']], 'Guest token stops working, session stays');
    $signedIn = $service->signIn(['type' => 'STEAM', 'steamTicket' => 'AA05']);
    check([200, $guest, false], [$signedIn['status'], $signedIn['body']['userId'], $signedIn['body']['created']], 'Steam sign in reaches the linked guest');
    $guestSession = $signedIn['body']['accessToken'];
    $calls = [];
    $result = $service->link(['type' => 'STEAM', 'userId' => $guest, 'sessionToken' => $guestSession, 'steamTicket' => 'AA06']);
    check([409, 'PROVIDER_ALREADY_SET'], [$result['status'], $result['body']['authStatus']], 'A Steam player cannot link Steam again');
    check([], $calls, 'PROVIDER_ALREADY_SET needs no Valve call');

    $result = $service->link(['type' => 'STEAM', 'userId' => $apple, 'sessionToken' => $appleSession, 'steamTicket' => 'AA02']);
    check([409, 'PROVIDER_ALREADY_LINKED'], [$result['status'], $result['body']['authStatus']], 'Non guest links a Steam ID of another player');
    $result = $service->link(['type' => 'STEAM', 'userId' => $apple, 'sessionToken' => $appleSession, 'steamTicket' => 'AA06']);
    check([200, $apple, S6], [$result['status'], $result['body']['userId'], $result['body']['steamId']], 'Apple player adds Steam');
    $row = $pdo->query("SELECT steam_id, anonymous_token, apple_user_id FROM users WHERE id='" . $apple . "'")->fetch();
    check([S6, $appleToken, 'apple.sub.1'], [$row['steam_id'], $row['anonymous_token'], $row['apple_user_id']], 'Apple player keeps Apple');

    // --- Friend match ---
    $now = (int)(strtotime('2026-12-13T12:00:00Z') * 1000); $clock = static function () use (&$now) { return $now; };
    $friends = new FriendsService($pdo, $clock); $inbox = new InboxService($pdo, $clock);
    $match = new SteamFriendsMatchService($pdo, $friends, 5, 600, true, $clock);
    $plain = Database::uuid(); $insert->execute([$plain, 'Plain', bin2hex(random_bytes(16)), null, null, null, Database::now()]);
    reject('STEAM_NOT_LINKED', static function () use ($match, $plain) { $match->match($plain, [S1]); });
    foreach ([[], 'x', [S1 . '0'], ['7656119800000000a'], [76561198000000001], [S1, S2, S3, S4, S5, S6], ['a' => S2]] as $bad)
        reject('INVALID_REQUEST', static function () use ($match, $userA, $bad) { $match->match($userA, $bad); });

    $result = $match->match($userA, [S2, '76561198999999999', S1, S5, S2]);
    check(['matches', 'autoFriends', 'friendsRevision'], array_keys($result), 'Match answer shape');
    check([[S2, $userB, 'REQUEST_SENT'], [S5, $guest, 'REQUEST_SENT']], array_map(static function ($m) { return [$m['steamId'], $m['userId'], $m['state']]; }, $result['matches']), 'Only requested players, in request order');
    check(['name' => SteamAuthService::DEFAULT_NAME, 'profile' => PlayerProfileController::emptyProfile()], $result['matches'][0]['display'], 'Public display');
    check([true, 2], [$result['autoFriends'], $result['friendsRevision']], 'Auto friends and revision');
    check(0, count($inbox->get($userB)['entries']), 'Steam requests are silent');
    $limited = reject('RATE_LIMITED', static function () use ($match, $userA) { $match->match($userA, [S2]); });
    check([429, 600], [$limited->status, $limited->retryAfterSeconds], 'One match per interval');
    $now += 599000;
    check(1, reject('RATE_LIMITED', static function () use ($match, $userA) { $match->match($userA, [S2]); })->retryAfterSeconds, 'Retry after rounds up');

    $result = $match->match($userB, [S1]);
    check('FRIEND', $result['matches'][0]['state'], 'The mutual match accepts the pending request');
    check($userB, $friends->get($userA)['friends'][0]['userId'], 'Friends on both sides');
    check('friend_accept', $inbox->get($userA)['entries'][0]['type'] ?? null, 'Acceptance sends the normal notice');

    $manual = new SteamFriendsMatchService($pdo, $friends, 5, 600, false, $clock);
    $result = $manual->match($guest, [S1, S4]);
    check([['INCOMING', $userA], ['NONE', $userD]], array_map(static function ($m) { return [$m['state'], $m['userId']]; }, $result['matches']), 'Auto friends off changes nothing');
    check([false, 0], [$result['autoFriends'], $friends->get($userD)['revision']], 'No request with auto friends off');

    $friends->change('block', $userD, $userA, 0);
    $now += 2000;
    $result = $match->match($userA, [S4, S2]);
    check([['BLOCKED_OR_UNAVAILABLE', null], ['FRIEND', SteamAuthService::DEFAULT_NAME]], array_map(static function ($m) { return [$m['state'], $m['display']['name']]; }, $result['matches']), 'Blocked players show no display');

    // --- Achievements: Steam API names ---
    $achievements = new AchievementService($pdo, $clock);
    (new StatisticsService($pdo, $clock))->configure([['key' => 'kills', 'name' => 'Kills', 'mode' => 'sum']], 0);
    $definition = static function (string $key, ?string $steam, bool $manual = true) {
        $row = ['key' => $key, 'name' => 'Achievement ' . $key, 'mode' => $manual ? 'manual' : 'statistic', 'condition' => $manual ? null : ['statisticKey' => 'kills', 'threshold' => 1]];
        return $steam === null ? $row : $row + ['steamApiName' => $steam];
    };
    reject('STEAM_API_NAME_DUPLICATE', static function () use ($achievements, $definition) { $achievements->configure([$definition('a', 'ACH_WIN'), $definition('b', 'ACH_WIN')], 0); });
    foreach (['', 'ACH WIN', str_repeat('A', 129), 12] as $bad)
        reject('INVALID_REQUEST', static function () use ($achievements, $definition, $bad) { $achievements->configure([['steamApiName' => $bad] + $definition('a', null)], 0); });
    $catalog = $achievements->configure([$definition('first_win', 'ACH_WIN_ONE_GAME'), $definition('plain', null), $definition('killer', 'ACH_KILL', false)], 0);
    check(['ACH_WIN_ONE_GAME', null, 'ACH_KILL'], array_column($catalog['definitions'], 'steamApiName'), 'Operator view names');
    $stored = json_decode($pdo->query('SELECT data FROM achievement_catalog WHERE id=1')->fetchColumn(), true);
    check(false, array_key_exists('steamApiName', $stored['definitions'][1]), 'Unset name is not stored');
    $view = $achievements->get($userA);
    check(['ACH_WIN_ONE_GAME', null, 'ACH_KILL'], array_column($view['definitions'], 'steamApiName'), 'App definitions carry steamApiName');
    $unlock = $achievements->unlock($userA, 'first_win');
    check([['first_win'], ['ACH_WIN_ONE_GAME']], [$unlock['newlyUnlocked'], $unlock['newlyUnlockedSteamApiNames']], 'Unlock names the Steam achievement');
    check([[], []], [$achievements->unlock($userA, 'first_win')['newlyUnlocked'], $achievements->unlock($userA, 'first_win')['newlyUnlockedSteamApiNames']], 'Replay names nothing');
    check([], $achievements->unlock($userA, 'plain')['newlyUnlockedSteamApiNames'], 'No name without steamApiName');
    $report = $achievements->report($userA, ($now++) . ':' . Database::uuid(), [['key' => 'kills', 'value' => 1]]);
    check([['killer'], ['ACH_KILL']], [$report['newlyUnlocked'], $report['newlyUnlockedSteamApiNames']], 'Statistic unlock names the Steam achievement');
    $report = $achievements->report($userA, ($now++) . ':' . Database::uuid(), [['key' => 'kills', 'value' => 1]]);
    check([[], []], [$report['newlyUnlocked'], $report['newlyUnlockedSteamApiNames']], 'Statistic without new unlock');

    // --- Secret ---
    check(false, strpos((string)file_get_contents($log), KEY) !== false, 'The publisher key never reaches the log');
    check(true, filesize($log) > 0, 'Failures were logged');
    echo "Steam Link: {$passed} checks passed\n";
} finally {
    @unlink($target); @unlink($target . '-wal'); @unlink($target . '-shm'); @unlink($log);
}
