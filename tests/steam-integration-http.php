<?php

declare(strict_types=1);
// Steam Integration over HTTP against the integration suite server, which has no Steam configuration.
// The Valve paths are covered by tests/steam-integration.php with a stub transport.
$base = $argv[1] ?? ''; $key = $argv[2] ?? ''; $database = $argv[3] ?? '';
if (!preg_match('/^http:\/\/localhost:[0-9]{1,5}\/api\/v1\/app$/D', $base) || $key !== 'test-key-integration-12345' || $database !== './data/test_horizon_integration.db')
    throw new RuntimeException('Only the integration suite loopback fixture is permitted');
$passed = 0;
function check($expected, $actual, string $label): void { global $passed; if ($expected !== $actual) throw new RuntimeException($label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual)); $passed++; }
function callApi(string $method, string $path, $body = null, ?string $session = null): array
{
    global $base, $key;
    $headers = ['X-API-Key: ' . $key, 'Content-Type: application/json']; if ($session !== null) $headers[] = 'Authorization: Bearer ' . $session;
    $options = ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 5];
    if ($body !== null) $options['content'] = json_encode($body, JSON_THROW_ON_ERROR);
    $stream = fopen($base . $path, 'r', false, stream_context_create(['http' => $options]));
    $raw = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) fclose($stream);
    if ($raw === false || !preg_match('/^HTTP\/\S+ ([0-9]{3})/', $responseHeaders[0] ?? '', $match)) throw new RuntimeException('Fixture HTTP failure');
    return [(int)$match[1], json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $responseHeaders];
}

/** POST of a literal JSON body, for shapes json_encode of a PHP array cannot produce. */
function callApiRaw(string $path, string $json, string $session): array
{
    global $base, $key;
    $options = ['method' => 'POST', 'header' => "X-API-Key: $key\r\nContent-Type: application/json\r\nAuthorization: Bearer $session", 'ignore_errors' => true, 'timeout' => 5, 'content' => $json];
    $stream = fopen($base . $path, 'r', false, stream_context_create(['http' => $options]));
    $raw = stream_get_contents($stream); $headers = stream_get_meta_data($stream)['wrapper_data'] ?? []; fclose($stream);
    if (!preg_match('/^HTTP\/\S+ ([0-9]{3})/', $headers[0] ?? '', $match)) throw new RuntimeException('Fixture HTTP failure');
    return [(int)$match[1], json_decode($raw, true, 512, JSON_THROW_ON_ERROR)];
}

[$status, $body] = callApi('POST', '/user-management/signin', ['type' => 'STEAM', 'steamTicket' => '14000000AB', 'createIfMissing' => true]);
check([400, 'STEAM_NOT_CONFIGURED'], [$status, $body['authStatus']], 'Sign in without Steam configuration');
[$status, $body] = callApi('POST', '/user-management/signin', ['type' => 'STEAM', 'steamTicket' => 'not hex']);
check([401, 'INVALID_STEAM_TICKET'], [$status, $body['authStatus']], 'Malformed ticket');
[$status, $body] = callApi('POST', '/user-management/signup', ['type' => 'STEAM', 'steamTicket' => '14000000AB']);
check([400, 'STEAM_NOT_CONFIGURED'], [$status, $body['authStatus']], 'Sign up without Steam configuration');

[, $signup] = callApi('POST', '/user-management/signup', ['type' => 'ANONYMOUS', 'username' => 'SteamGuest']);
[, $signin] = callApi('POST', '/user-management/signin', ['type' => 'ANONYMOUS', 'anonymousToken' => $signup['anonymousToken']]);
$user = $signup['userId']; $session = $signin['accessToken'];
foreach (['APPLE', 'EMAIL', 'GOOGLE'] as $type) {
    [$status, $body] = callApi('POST', '/user-management/link', ['type' => $type, 'userId' => $user, 'sessionToken' => $session]);
    check([501, 'NOT_SUPPORTED'], [$status, $body['code']], 'Link ' . $type . ' is Cloud only');
}
[$status] = callApi('POST', '/user-management/link', ['type' => 'ANONYMOUS', 'userId' => $user, 'sessionToken' => $session]);
check(400, $status, 'Link needs a provider type');
[$status, $body] = callApi('POST', '/user-management/link', ['type' => 'STEAM', 'userId' => $user, 'sessionToken' => 'wrong', 'steamTicket' => '14000000AB']);
check([401, 'INVALID_CREDENTIALS'], [$status, $body['authStatus']], 'Link needs the player session');
[$status, $body] = callApi('POST', '/user-management/link', ['type' => 'STEAM', 'userId' => $user, 'sessionToken' => $session, 'steamTicket' => '14000000AB']);
check([400, 'STEAM_NOT_CONFIGURED'], [$status, $body['authStatus']], 'Link without Steam configuration');

[$status, $body] = callApi('POST', '/steam/friends/match', ['userId' => $user, 'steamIds' => ['76561198000000001']]);
check([401, 'SESSION_REQUIRED'], [$status, $body['code']], 'Match needs a Bearer session');
[$status, $body] = callApi('POST', '/steam/friends/match', ['userId' => $user, 'steamIds' => []], $session);
check([400, 'INVALID_REQUEST'], [$status, $body['code']], 'Empty Steam ID list');
[$status, $body] = callApi('POST', '/steam/friends/match', ['userId' => $user, 'steamIds' => ['76561198000000001']], $session);
check([400, 'STEAM_NOT_LINKED'], [$status, $body['code']], 'Match needs a linked Steam ID');

// A Steam ID written directly, as a successful link would: the interval gate over HTTP.
$pdo = new PDO('sqlite:' . $database, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->prepare('UPDATE users SET steam_id = ? WHERE id = ?')->execute(['76561198000000099', $user]);
[$status, $body] = callApi('POST', '/steam/friends/match', ['userId' => $user, 'steamIds' => ['0' => '76561198000000001', '1' => '76561198000000002', 'x' => '76561198000000003']], $session);
check([400, 'INVALID_REQUEST'], [$status, $body['code']], 'A JSON object is no Steam ID list');
$objectBody = '{"userId":"' . $user . '","steamIds":{"0":"76561198000000001"}}';
[$status, $body] = callApiRaw('/steam/friends/match', $objectBody, $session);
check([400, 'INVALID_REQUEST'], [$status, $body['code']], 'An object with list keys is no Steam ID list');
[$status, $body] = callApi('POST', '/steam/friends/match', ['userId' => $user, 'steamIds' => ['76561198000000001']], $session);
check([200, [], false], [$status, $body['matches'], $body['autoFriends']], 'Match with no known player');
[$status, $body, $headers] = callApi('POST', '/steam/friends/match', ['userId' => $user, 'steamIds' => ['76561198000000001']], $session);
check([429, 'RATE_LIMITED', true], [$status, $body['code'], in_array($body['retryAfterSeconds'], [599, 600], true)], 'Second match within the interval');
check(true, in_array('Retry-After: ' . $body['retryAfterSeconds'], $headers, true), 'Retry-After header');

[$status, $body] = callApi('GET', '/achievements?userId=' . $user, null, $session);
check(200, $status, 'Achievements read');
foreach ($body['definitions'] as $definition) check(true, array_key_exists('steamApiName', $definition), 'steamApiName present on ' . $definition['key']);
echo "Steam Integration HTTP: {$passed} checks passed\n";
