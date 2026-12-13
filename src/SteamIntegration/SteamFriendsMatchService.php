<?php

declare(strict_types=1);
require_once __DIR__ . '/../Friends/FriendsService.php';
require_once __DIR__ . '/../PlayerProfile/PublicPlayerDisplayService.php';
require_once __DIR__ . '/SteamWebApi.php';

/** RATE_LIMITED of the friend match, with the seconds until the next allowed call. */
class SteamFriendsMatchRateLimited extends FriendsFailure
{
    public int $retryAfterSeconds;

    public function __construct(int $retryAfterSeconds)
    {
        parent::__construct('RATE_LIMITED', 'Steam friends can be matched once per interval', 429);
        $this->retryAfterSeconds = $retryAfterSeconds;
    }
}

/**
 * POST /api/v1/app/steam/friends/match. The game sends the Steam IDs of its Steam friend list, the
 * server answers only for players of this installation among them. Per call: one indexed read per
 * 500 IDs on idx_users_steam_id, one users row write for the interval gate, and the Friends
 * transactions only for new pairs when STEAM_AUTO_FRIENDS is on.
 *
 * The interval gate is the column users.steam_friends_match_at (8 bytes per player, read only by
 * this gate, deleted with the player). PHP keeps no memory between requests, so the gate cannot be
 * held in memory as horizOn Cloud does.
 */
class SteamFriendsMatchService
{
    private const CHUNK = 500;

    private PDO $pdo;
    private FriendsService $friends;
    private PublicPlayerDisplayService $profiles;
    private int $maxIds;
    private int $intervalSeconds;
    private bool $autoFriends;
    /** @var callable */
    private $clock;

    public function __construct(PDO $pdo, FriendsService $friends, int $maxIds, int $intervalSeconds, bool $autoFriends, ?callable $clock = null)
    {
        $this->pdo = $pdo;
        $this->friends = $friends;
        $this->profiles = new PublicPlayerDisplayService($pdo);
        $this->maxIds = $maxIds;
        $this->intervalSeconds = $intervalSeconds;
        $this->autoFriends = $autoFriends;
        $this->clock = $clock ?? static function () { return Database::nowMillis(); };
    }

    public static function fromConfig(PDO $pdo): self
    {
        return new self(
            $pdo,
            new FriendsService($pdo),
            Config::operatorLimit('STEAM_FRIENDS_MATCH_MAX_IDS', 2000, 2000),
            Config::operatorLimit('STEAM_FRIENDS_MATCH_INTERVAL_SECONDS', 600, 86400, 0),
            Config::getBool('STEAM_AUTO_FRIENDS', false)
        );
    }

    public function match(string $user, $steamIds): array
    {
        $user = FriendsRules::uuid($user);
        if (!is_array($steamIds) || $steamIds === [] || count($steamIds) > $this->maxIds || array_keys($steamIds) !== range(0, count($steamIds) - 1))
            FriendsRules::invalid('Provide 1 to ' . $this->maxIds . ' Steam IDs of 17 digits');
        foreach ($steamIds as $steamId)
            if (!is_string($steamId) || !preg_match(SteamWebApi::STEAM_ID, $steamId)) FriendsRules::invalid('Provide 1 to ' . $this->maxIds . ' Steam IDs of 17 digits');

        $query = $this->pdo->prepare('SELECT steam_id FROM users WHERE id = ?');
        $query->execute([$user]);
        $own = $query->fetchColumn();
        $query->closeCursor();
        if ($own === false) FriendsRules::missing();
        if ($own === null) FriendsRules::fail('STEAM_NOT_LINKED', 'Link Steam to this player first', 400);
        $this->gate($user);

        $requested = array_values(array_filter(array_unique($steamIds), static function ($id) use ($own) { return $id !== $own; }));
        $found = [];
        foreach (array_chunk($requested, self::CHUNK) as $batch) {
            $query = $this->pdo->prepare('SELECT id, steam_id FROM users WHERE steam_id IN (' . implode(',', array_fill(0, count($batch), '?')) . ')');
            $query->execute($batch);
            foreach ($query->fetchAll() as $row) if ($row['id'] !== $user) $found[$row['steam_id']] = $row['id'];
            $query->closeCursor();
        }

        $outcome = $this->friends->steamMatch($user, array_values($found), $this->autoFriends);
        // Blocked or unavailable players show no display, as in the Friends lookup.
        $visible = array_values(array_filter($found, static function ($id) use ($outcome) { return $outcome['states'][$id] !== 'BLOCKED_OR_UNAVAILABLE'; }));
        $displays = $this->profiles->load($visible);
        $matches = [];
        foreach ($requested as $steamId) {
            if (!isset($found[$steamId])) continue;
            $peer = $found[$steamId];
            $state = $outcome['states'][$peer] ?? 'BLOCKED_OR_UNAVAILABLE';
            $display = $state === 'BLOCKED_OR_UNAVAILABLE' ? null : ($displays[$peer]['display'] ?? null);
            $matches[] = ['steamId' => $steamId, 'userId' => $peer, 'display' => $display ?? PublicPlayerDisplayService::emptyDisplay(), 'state' => $state];
        }
        return ['matches' => $matches, 'autoFriends' => $this->autoFriends, 'friendsRevision' => $outcome['revision']];
    }

    /** One call per interval and player. A rejected call does not move the window. */
    private function gate(string $user): void
    {
        $now = ($this->clock)();
        $interval = $this->intervalSeconds * 1000;
        $update = $this->pdo->prepare('UPDATE users SET steam_friends_match_at = ? WHERE id = ? AND (steam_friends_match_at IS NULL OR steam_friends_match_at <= ?)');
        $update->execute([$now, $user, $now - $interval]);
        if ($update->rowCount() === 1) return;
        $query = $this->pdo->prepare('SELECT steam_friends_match_at FROM users WHERE id = ?');
        $query->execute([$user]);
        $last = (int)$query->fetchColumn();
        $query->closeCursor();
        throw new SteamFriendsMatchRateLimited(max(1, (int)ceil(($last + $interval - $now) / 1000)));
    }
}
