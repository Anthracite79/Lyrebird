<?php
// JSON API. Dispatch on ?a=<action>. Guest actions are public; phone actions need X-Api-Key.
require __DIR__ . '/lib.php';

// Safety net: whatever goes wrong (DB hiccup, bad input, anything unanticipated), a guest
// at a party sees a clean JSON error and can retry — never a raw PHP error page/stack trace.
set_exception_handler(function ($e) {
    error_log('jukebox api.php uncaught: ' . $e->getMessage());
    if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json'); }
    echo json_encode(['error' => 'server_error']);
    exit;
});

$a = $_GET['a'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

function require_api_key() {
    $sent = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if (!hash_equals((string)cfg()['api_key'], (string)$sent)) json_out(['error' => 'unauthorized'], 401);
}

function body() {
    $raw = file_get_contents('php://input');
    if ($raw !== '' && ($j = json_decode($raw, true)) !== null) return $j;
    return $_POST;
}

switch ($a) {

// ---- GUEST: song list for the active playlist, vote-sorted ----
case 'songs':
    $st = settings();
    $guest = trim($_GET['guest'] ?? '');
    $params = [':pl' => $st['active_playlist'], ':cut' => cooldown_cutoff($st),
               ':np' => $st['now_playing_song_id'], ':gid' => $guest];
    touch_guest($guest);
    $where = "(:pl = '__all__' OR s.playlist = :pl) AND s.active = 1 AND s.held = 0
              AND s.opening_order IS NULL
              AND (s.last_played_at IS NULL OR s.last_played_at < :cut)
              AND (:np IS NULL OR s.id <> :np)";
    // Song chips: "popular" = has votes right now; the rest come from song_chips().
    $chip = $_GET['chip'] ?? '';
    $tags = song_chips($st);
    if ($chip === 'popular') $where .= " AND EXISTS (SELECT 1 FROM votes v WHERE v.song_id = s.id)";
    elseif (isset(CHIPS[$chip])) {
        $ids = array_keys(array_filter($tags, fn($c) => in_array($chip, $c, true)));
        $where .= ' AND s.id IN (' . ($ids ? implode(',', array_map('intval', $ids)) : '0') . ')';
    }
    // Word-split search so "journey believin" matches title+artist in any order.
    foreach (explode(' ', search_blob($_GET['q'] ?? '', '')) as $i => $w) {
        if ($w === '') continue;
        $where .= " AND s.search_blob LIKE :q$i";
        $params[":q$i"] = "%$w%";
    }
    $sql = "SELECT s.id, s.title, s.artist, s.bpm, s.energy, s.music_key,
              (SELECT COUNT(*) FROM votes v WHERE v.song_id = s.id) AS votes,
              (SELECT COUNT(*) FROM boosts b WHERE b.song_id = s.id) AS boosts,
              (SELECT MIN(created_at) FROM votes v WHERE v.song_id = s.id) AS first_vote,
              (SELECT COUNT(*) FROM votes v WHERE v.song_id = s.id AND v.guest_id = :gid) AS voted
            FROM songs s WHERE $where
            ORDER BY s.artist COLLATE NOCASE ASC, s.title COLLATE NOCASE ASC LIMIT 2500";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = ['id' => (int)$r['id'], 'title' => $r['title'], 'artist' => $r['artist'],
                   'votes' => (int)$r['votes'], 'voted' => ((int)$r['voted']) > 0,
                   'boosted' => ((int)$r['boosts']) > 0,
                   'bpm' => $r['bpm'] !== null ? round((float)$r['bpm']) : null,
                   'energy' => $r['energy'] !== null ? round((float)$r['energy'], 2) : null,
                   'key' => $r['music_key']];
    }
    // Per-guest state so the UI can show boost availability and remaining votes.
    $boostUsed = 0; $votesUsed = 0;
    if ($guest !== '') {
        $bc = db()->prepare("SELECT 1 FROM boost_cooldown WHERE guest_id = ?");
        $bc->execute([$guest]);
        $boostUsed = $bc->fetchColumn() ? 1 : 0;
        $vu = db()->prepare("SELECT COUNT(*) FROM votes WHERE guest_id = ?");
        $vu->execute([$guest]);
        $votesUsed = (int)$vu->fetchColumn();
    }
    json_out(['event' => $st['event_name'], 'paused' => (int)$st['paused'], 'songs' => $rows,
              'connected' => phone_online($st) ? 1 : 0, 'mine' => guest_picks($st, $guest),
              'band_on' => (int)$st['band_on'], 'chips' => available_chips($tags),
              'boost_used' => $boostUsed, 'votes_used' => $votesUsed, 'vote_limit' => VOTE_LIMIT]);

// ---- GUEST: toggle a vote (one per guest per song) ----
case 'vote':
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $b = body();
    $songId = (int)($b['song_id'] ?? 0);
    $guest = trim($b['guest'] ?? '');
    if (!$songId || $guest === '') json_out(['error' => 'bad_request'], 400);
    $st = settings();
    if ((int)$st['paused']) json_out(['error' => 'paused'], 403);
    if (!phone_online($st)) json_out(['error' => 'offline'], 403);   // nothing would play the vote
    $pdo = db();
    $del = $pdo->prepare("DELETE FROM votes WHERE song_id = ? AND guest_id = ?");
    $del->execute([$songId, $guest]);
    $voted = false;
    if ($del->rowCount() === 0) {
        // Enforce the per-guest active-vote cap (votes free up when their songs play).
        $used = $pdo->prepare("SELECT COUNT(*) FROM votes WHERE guest_id = ?");
        $used->execute([$guest]);
        if ((int)$used->fetchColumn() >= VOTE_LIMIT)
            json_out(['error' => 'vote_limit', 'limit' => VOTE_LIMIT], 403);
        try {
            $pdo->prepare("INSERT INTO votes (song_id, guest_id, created_at) VALUES (?,?,?)")
                ->execute([$songId, $guest, now_utc()]);
        } catch (PDOException $e) { /* unique race — already counted */ }
        $voted = true;
        touch_guest($guest, true);
    }
    $c = $pdo->prepare("SELECT COUNT(*) FROM votes WHERE song_id = ?");
    $c->execute([$songId]);
    $u = $pdo->prepare("SELECT COUNT(*) FROM votes WHERE guest_id = ?");
    $u->execute([$guest]);
    $e = $voted ? (queue_eta($st)[$songId] ?? null) : null;
    json_out(['voted' => $voted, 'votes' => (int)$c->fetchColumn(), 'pos' => $e['pos'] ?? null, 'eta' => $e['eta'] ?? null,
              'votes_used' => (int)$u->fetchColumn(), 'vote_limit' => VOTE_LIMIT]);

// ---- GUEST: now playing + up next ----
case 'now':
    $st = settings();
    $next = peek_next($st);
    $rx = live_reactions();
    json_out([
        'event' => $st['event_name'],
        'paused' => (int)$st['paused'],
        'band_on' => (int)$st['band_on'],
        'connected' => phone_online($st) ? 1 : 0,   // is the jukebox phone live? guests can only vote when it is
        'now_playing' => now_playing_full($st),   // includes id, so a guest can spot their own pick
        'up_next' => $next ? ['title' => $next['title'], 'artist' => $next['artist'], 'votes' => (int)$next['vote_count']] : null,
        'reactions' => $rx['counts'],
        'hype' => $rx['hype'],
    ]);

// ---- GUEST: tap a live emoji reaction on the now-playing song ----
case 'react':
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $emoji = trim((string)(body()['emoji'] ?? ''));
    if (!in_array($emoji, ['❤️', '🔥', '🕺', '😂'], true)) json_out(['error' => 'bad_request'], 400);
    $pdo = db();
    $pdo->prepare("INSERT INTO reactions (emoji, created_at) VALUES (?,?)")->execute([$emoji, now_utc()]);
    $pdo->prepare("DELETE FROM reactions WHERE created_at < ?")->execute([gmdate('Y-m-d H:i:s', time() - 120)]);
    json_out(['ok' => true]);

// ---- GUEST: boost a song (super-vote worth BOOST_WEIGHT votes; ONE per guest per event) ----
case 'boost':
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $b = body();
    $songId = (int)($b['song_id'] ?? 0);
    $guest = trim((string)($b['guest'] ?? ''));
    if (!$songId || $guest === '') json_out(['error' => 'bad_request'], 400);
    $st = settings();
    if ((int)$st['paused']) json_out(['error' => 'paused'], 403);
    if (!phone_online($st)) json_out(['error' => 'offline'], 403);
    $pdo = db();
    $row = $pdo->prepare("SELECT 1 FROM boost_cooldown WHERE guest_id = ?");
    $row->execute([$guest]);
    if ($row->fetchColumn()) json_out(['error' => 'already_used'], 429);
    $pdo->prepare("INSERT INTO boosts (song_id, guest_id, created_at) VALUES (?,?,?)")->execute([$songId, $guest, now_utc()]);
    $pdo->prepare("INSERT INTO boost_cooldown (guest_id, last_at) VALUES (?,?)")->execute([$guest, now_utc()]);
    json_out(['ok' => true]);

// ---- APP ADMIN: reset everyone's "one boost per event" — call when starting a new event ----
// ---- APP ADMIN: full reset for a brand new event — wipes the queue and the event name ----
case 'admin_reset_event':
    require_api_key();
    $pdo = db();
    $pdo->exec("DELETE FROM votes");             // wipe the queue — nothing carries over
    $pdo->exec("DELETE FROM boosts");             // any still-active boost weighting from the last event
    $pdo->exec("DELETE FROM boost_cooldown");     // every guest's one-boost eligibility, so it's available again
    $pdo->exec("DELETE FROM reactions");          // stale hype/reactions from the last event
    $pdo->exec("DELETE FROM play_log");           // Journey's build-arc/spacing memory restarts at 0
    $pdo->exec("DELETE FROM guests");             // Live-screen stats start again for the new event
    $pdo->exec("UPDATE songs SET last_played_at = NULL, forced_at = NULL");  // fresh eligibility — clear replay cooldowns + stale DJ forces
    $pdo->exec("UPDATE settings SET event_name = '', paused = 0, band_on = 0,
                now_playing_song_id = NULL, now_playing_since = NULL WHERE id = 1");
    json_out(['ok' => true]);

// ---- APP ADMIN: read current event/voting settings (replaces the web admin) ----
case 'admin_get':
    require_api_key();
    maybe_auto_backup();   // opportunistic server-side snapshot (no-op unless one is due)
    $st = settings();
    $pools = [];
    foreach (db()->query("SELECT DISTINCT playlist FROM songs WHERE active=1 ORDER BY playlist COLLATE NOCASE") as $r)
        $pools[] = $r['playlist'];
    $songsTotal = (int)db()->query("SELECT COUNT(*) FROM songs WHERE active=1")->fetchColumn();
    json_out([
        'event_name' => $st['event_name'],
        'paused' => (int)$st['paused'],
        'active_playlist' => $st['active_playlist'],
        'replay_cooldown_minutes' => (int)$st['replay_cooldown_minutes'],
        'fill_random' => (int)$st['fill_random'],
        'queue_mode' => $st['queue_mode'] ?? 'chart',
        'must_play_every_n' => (int)($st['must_play_every_n'] ?? 5),
        'pools' => $pools,
        'songs_total' => $songsTotal,   // active-song count, for the app's "Songs" traffic light
    ]);

// ---- APP: Live-screen numbers (guests, votes, songs played) ----
case 'stats':
    require_api_key();
    json_out(live_stats(settings()));

// ---- APP: Song bank (held songs) + play-next ----
case 'bank_get':
    require_api_key();
    json_out(['songs' => bank_songs()]);

case 'bank_set':   // POST {song_id, held: true|false}
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $b = body();
    if (!(int)($b['song_id'] ?? 0)) json_out(['error' => 'bad_request'], 400);
    set_held((int)$b['song_id'], !empty($b['held']));
    json_out(['ok' => true, 'songs' => bank_songs()]);

case 'play_next':  // POST {song_id} — 0 cancels
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    set_play_next((int)(body()['song_id'] ?? 0));
    json_out(['ok' => true, 'songs' => bank_songs()]);

// ---- APP ADMIN: update event/voting settings (only the fields provided) ----
case 'admin_set':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $b = body();
    $pdo = db();
    if (array_key_exists('event_name', $b))
        $pdo->prepare("UPDATE settings SET event_name=? WHERE id=1")->execute([mb_substr(trim((string)$b['event_name']), 0, 120)]);
    if (array_key_exists('paused', $b))
        $pdo->prepare("UPDATE settings SET paused=? WHERE id=1")->execute([(int)!!$b['paused']]);
    if (array_key_exists('active_playlist', $b))
        $pdo->prepare("UPDATE settings SET active_playlist=? WHERE id=1")->execute([mb_substr(trim((string)$b['active_playlist']), 0, 120)]);
    if (array_key_exists('replay_cooldown_minutes', $b))
        $pdo->prepare("UPDATE settings SET replay_cooldown_minutes=? WHERE id=1")->execute([max(0, min(100000, (int)$b['replay_cooldown_minutes']))]);
    if (array_key_exists('fill_random', $b))
        $pdo->prepare("UPDATE settings SET fill_random=? WHERE id=1")->execute([(int)!!$b['fill_random']]);
    if (array_key_exists('queue_mode', $b))
        $pdo->prepare("UPDATE settings SET queue_mode=? WHERE id=1")
            ->execute([$b['queue_mode'] === 'journey' ? 'journey' : 'chart']);
    if (array_key_exists('must_play_every_n', $b))
        $pdo->prepare("UPDATE settings SET must_play_every_n=? WHERE id=1")->execute([max(1, min(50, (int)$b['must_play_every_n']))]);
    json_out(['ok' => true]);

// ---- APP: the live vote queue (what's coming up), highest first ----
case 'queue':
    $st = settings();
    $q = [];
    foreach (queue_rows($st, 40) as $r)
        $q[] = ['title' => $r['title'], 'artist' => $r['artist'],
                'votes' => (int)$r['votes'], 'boosts' => (int)$r['boosts'], 'next' => $r['forced_at'] !== null];
    json_out(['now_playing' => now_playing_full($st), 'queue' => $q, 'hype' => live_reactions()['hype']]);

// ---- PHONE: fetch + commit the next track (called at the crossfade lead point) ----
case 'next':
    require_api_key();
    touch_phone();
    $st = settings();
    if ((int)$st['paused']) json_out(['paused' => true, 'song' => null]);
    // Pick-and-claim as one atomic step so two near-simultaneous calls (e.g. the DJ's
    // manual "Play Now" landing at the same moment as the automatic crossfade trigger)
    // can't both win the same song.
    $song = claim_next($st);
    // Nobody's voted? If gap-filling is on, play a random hit from the (already curated) pool
    // instead of going silent.
    if (!$song && (int)$st['fill_random']) {
        $song = random_eligible($st);
        if ($song) { mark_playing($song['id']); log_play($song['id'], 0); }  // gap-fill = a breather in Journey's memory
    }
    if (!$song) json_out(['song' => null]);
    json_out(['song' => ['id' => (int)$song['id'], 'title' => $song['title'],
                         'artist' => $song['artist'], 'pa_ref' => $song['pa_ref'],
                         'blend' => $song['blend'] ?? null]]);

// ---- PHONE: report the track actually playing now (source of truth for admin/display) ----
case 'now_playing':
    require_api_key();
    touch_phone();
    set_now_playing(trim((string)(body()['pa_ref'] ?? '')));
    json_out(['ok' => true]);

// ---- PHONE: liveness ping so admin can show the jukebox is connected ----
case 'heartbeat':
    require_api_key();
    touch_phone();
    maybe_auto_backup();   // during events the phone heartbeats regularly → a daily snapshot happens on its own
    $st = settings();
    json_out(['ok' => true, 'lead' => (int)$st['crossfade_lead_seconds'], 'paused' => (int)$st['paused'],
              'cued' => cued_count($st), 'bpm_todo' => bpm_todo($st), 'band_on' => (int)$st['band_on']]);

// ---- APP: band on (music fades out, guests vote for the break) / break (music back) ----
case 'band':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $on = !empty(body()['on']) ? 1 : 0;
    db()->prepare("UPDATE settings SET band_on = ? WHERE id = 1")->execute([$on]);
    json_out(['ok' => true, 'band_on' => $on]);

// ---- APP/TOOLS: force a server-side DB backup now (key-gated). Also lets an external cron curl it. ----
case 'backup':
    require_api_key();
    json_out(do_backup(true));

// ---- PHONE: report an on-device BPM/key/energy analysis for a song ----
case 'set_bpm':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $b = body();
    if (!isset($b['id'])) json_out(['error' => 'bad_request'], 400);
    set_bpm((int)$b['id'], $b['bpm'] ?? 0, $b['energy'] ?? 0, array_key_exists('key', $b) ? $b['key'] : null);
    json_out(['ok' => true]);

// ---- PHONE: next chunk of the whole-library analysis queue (+ how many remain) ----
case 'analysis_pending':
    require_api_key();
    json_out(analysis_pending((int)($_GET['limit'] ?? 8)));

// ---- APP: current opening-night picks (slots 1-3, sparse), each {id,title,artist,played} ----
// ---- APP: whole-library search for DJ tools (opening-song picker) — no pool/cooldown filter ----
case 'catalogue_search':
    require_api_key();
    json_out(['songs' => catalogue_search(trim((string)($_GET['q'] ?? '')))]);

case 'opening_get':
    require_api_key();
    json_out(['slots' => opening_songs()]);

// ---- APP: current must-play pool + played state + cadence setting ----
case 'must_play_get':
    require_api_key();
    $st = settings();
    json_out(['songs' => must_play_songs(), 'every_n' => (int)($st['must_play_every_n'] ?? 5)]);

// ---- APP: add a song to the must-play pool ----
case 'must_play_add':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $songId = (int)(body()['song_id'] ?? 0);
    if (!$songId) json_out(['error' => 'bad_request'], 400);
    set_must_play($songId, true);
    json_out(['ok' => true]);

// ---- APP: remove a song from the must-play pool ----
case 'must_play_remove':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $songId = (int)(body()['song_id'] ?? 0);
    if (!$songId) json_out(['error' => 'bad_request'], 400);
    set_must_play($songId, false);
    json_out(['ok' => true]);

// ---- APP: bulk-tag every song in a folder as must-play (e.g. a Spotify-playlist-sourced folder) ----
case 'must_play_tag_playlist':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $playlist = trim((string)(body()['playlist'] ?? ''));
    if ($playlist === '') json_out(['error' => 'bad_request'], 400);
    json_out(['ok' => true, 'tagged' => tag_playlist_must_play($playlist)]);

// ---- APP: mark every must-play song unplayed again (testing, or a deliberate second pass) ----
case 'must_play_reset':
    require_api_key();
    reset_must_play_played();
    json_out(['ok' => true]);

// ---- APP: one-shot override — make the very next claim a must-play pick ----
case 'must_play_force':
    require_api_key();
    db()->exec("UPDATE settings SET must_play_force_next = 1 WHERE id = 1");
    json_out(['ok' => true]);

// ---- APP: assign a song to an opening slot (1-3) ----
case 'opening_set':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $b = body();
    $songId = (int)($b['song_id'] ?? 0);
    $slot = (int)($b['slot'] ?? 0);
    if (!$songId || $slot < 1 || $slot > 3) json_out(['error' => 'bad_request'], 400);
    set_opening_song($songId, $slot);
    json_out(['ok' => true]);

// ---- APP: mark all 3 opening picks as unplayed again (testing, or a real DJ redo) ----
case 'opening_reset':
    require_api_key();
    reset_opening_played();
    json_out(['ok' => true]);

// ---- APP: empty an opening slot (1-3) ----
case 'opening_clear':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $slot = (int)(body()['slot'] ?? 0);
    if ($slot < 1 || $slot > 3) json_out(['error' => 'bad_request'], 400);
    clear_opening_slot($slot);
    json_out(['ok' => true]);

// ---- TOOLS: full song manifest (id + file ref) for matching an external analysis pass ----
case 'manifest':
    require_api_key();
    $rows = [];
    foreach (db()->query("SELECT id, pa_ref FROM songs WHERE active = 1 AND pa_ref <> ''") as $r)
        $rows[] = ['id' => (int)$r['id'], 'pa_ref' => $r['pa_ref']];
    json_out(['songs' => $rows]);

// ---- TOOLS: bulk-apply analysis {items:[{id,bpm,energy,key}]} in one transaction ----
case 'set_bpm_bulk':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $items = body()['items'] ?? null;
    if (!is_array($items)) json_out(['error' => 'bad_request'], 400);
    $pdo = db();
    $pdo->beginTransaction();
    $n = 0;
    foreach ($items as $it) {
        if (!isset($it['id'])) continue;
        set_bpm((int)$it['id'], $it['bpm'] ?? 0, $it['energy'] ?? 0, array_key_exists('key', $it) ? $it['key'] : null);
        $n++;
    }
    $pdo->commit();
    json_out(['ok' => true, 'updated' => $n]);

// ---- PHONE: bulk catalogue import from Poweramp (full replace of all songs) ----
case 'catalogue':
    require_api_key();
    if ($method !== 'POST') json_out(['error' => 'method'], 405);
    $songs = body()['songs'] ?? null;
    if (!is_array($songs)) json_out(['error' => 'bad_request'], 400);
    // Non-destructive: upsert by pa_ref so re-importing mid-event (e.g. the DJ adds a few
    // tracks) never touches existing votes or play history. See upsert_catalogue() in lib.php.
    $result = upsert_catalogue($songs);
    json_out(array_merge(['ok' => true], $result));

default:
    json_out(['error' => 'unknown_action'], 404);
}
