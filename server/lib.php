<?php
// Shared library: config, database, schema, helpers, and the song-selection logic.
// Runs on SQLite (local dev) and MySQL (shared hosting) with the same code.

const BOOST_WEIGHT = 5;          // a boost counts as this many votes
const REACTION_WINDOW_SECONDS = 8;   // reactions from the last N seconds are "live"
const VOTE_LIMIT = 5;                // max active votes per guest (freed when their song plays)

// Journey mode (see pick_next_journey()): radio-style "power rotation" spacing so the crowd's
// favourites are spread across the night into distinct peaks, instead of draining out back-to-
// back at the start. Modelled on how music-scheduling software (PowerGold/Selector/MusicMaster)
// spaces "power/gold" category songs, plus a weighted lottery (used by party-voting apps like
// Party Bucket's epsilon-greedy queue) so the pick isn't a deterministic top-vote-always-wins.
const JOURNEY_TIER1_RATIO = 0.25;  // top ~quarter of eligible songs (by score) count as a "big hit"
const JOURNEY_SPACING_GAP = 1;     // at least this many non-hit plays between two big-hit plays
// Build arc: the chance a big hit is allowed through ramps from PEAK_MIN early in the night to
// PEAK_MAX once BUILD_PLAYS songs have played — so the monsters are held back at the start and
// unleashed as the event peaks ("bigger, more climactic moments as it unfolds"). BUILD_PLAYS is
// set to the play_log retention (20) so event progress reuses that rolling window for free.
const JOURNEY_PEAK_MIN = 0.20;
const JOURNEY_PEAK_MAX = 0.85;
const JOURNEY_BUILD_PLAYS = 20;
// Harmonic mixing: give songs whose key transitions smoothly from the current track a lottery boost,
// so back-to-back songs sound like a DJ beat-matched them (same key / relative major-minor / a fifth
// away). It's a nudge on top of votes, never an override — a perfect key match multiplies weight by
// (1 + this). Needs both songs analysed (music_key); unanalysed pairs stay neutral.
const JOURNEY_HARMONIC_WEIGHT = 1.5;
// Tempo-aware mixing: boost candidates whose BPM sits close to the current track (half/double time
// folded, so 128↔64 counts as a match) so the set never lurches between wildly different tempos.
const JOURNEY_TEMPO_WEIGHT = 1.1;
// Reading the room: a hot dancefloor (live 🔥 reactions) makes the night "feel later" — it pushes the
// build-arc forward, releasing the anthems and lifting energy to ride the peak. 0 = ignore the crowd.
const JOURNEY_HYPE_WEIGHT = 0.4;
// Anti-starvation: the longer a voted song has waited to play, the stronger its pull — so a popular
// track the arc keeps holding back (a low-energy anthem held early AND penalised late by the energy
// tilt) always gets its moment instead of being squeezed out by both filters. This is the release
// valve that keeps the vote-arc and energy-arc from fighting each other.
const JOURNEY_AGE_WEIGHT = 4.0;      // strong enough to overpower the energy tilt for a stuck song
const JOURNEY_AGE_FULL_SEC = 1500;   // a request waiting ~25 min reaches full anti-starvation pull

// Self-backup: the whole catalogue + analysis + event state is one SQLite file with no server-side
// redundancy (it was lost once — see maybe_auto_backup). do_backup() snapshots it into data/backups/;
// maybe_auto_backup() is called from busy endpoints and only actually runs once per interval.
const BACKUP_MIN_INTERVAL_HOURS = 12;
const BACKUP_KEEP = 10;

function cfg() {
    static $c = null;
    if ($c === null) {
        $p = __DIR__ . '/config.php';
        if (!file_exists($p)) {
            http_response_code(500);
            exit('Missing config.php — copy config.example.php to config.php and fill it in.');
        }
        $c = require $p;
        // Test seam: point at a throwaway SQLite file without touching config.php.
        if ($env = getenv('JUKEBOX_SQLITE')) { $c['db_driver'] = 'sqlite'; $c['sqlite_path'] = $env; }
    }
    return $c;
}

function db() {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $c = cfg();
    $opt = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    if (($c['db_driver'] ?? 'sqlite') === 'mysql') {
        $m = $c['mysql'];
        $pdo = new PDO("mysql:host={$m['host']};dbname={$m['name']};charset=utf8mb4", $m['user'], $m['pass'], $opt);
    } else {
        $f = $c['sqlite_path'];
        if (!is_dir(dirname($f))) mkdir(dirname($f), 0775, true);
        $pdo = new PDO('sqlite:' . $f, null, null, $opt);
        $pdo->exec('PRAGMA journal_mode = WAL');
        // Wait up to 5s for a write lock instead of throwing "database is locked" —
        // matters when several guests vote at the same instant.
        $pdo->exec('PRAGMA busy_timeout = 5000');
    }
    init_schema($pdo, $c['db_driver'] ?? 'sqlite');
    return $pdo;
}

function init_schema($pdo, $driver) {
    // ponytail: schema self-creates on first request — no manual SQL import on shared hosting.
    $auto = $driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS songs (
        id $auto,
        playlist VARCHAR(120) NOT NULL,   -- Poweramp folder name (or a pool tag)
        title VARCHAR(255) NOT NULL,
        artist VARCHAR(255) NOT NULL,
        pa_ref VARCHAR(1024) NOT NULL DEFAULT '',
        search_blob VARCHAR(600) NOT NULL DEFAULT '',
        active INTEGER NOT NULL DEFAULT 1,
        last_played_at VARCHAR(32) DEFAULT NULL,
        play_count INTEGER NOT NULL DEFAULT 0,
        created_at VARCHAR(32) NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS votes (
        id $auto,
        song_id INTEGER NOT NULL,
        guest_id VARCHAR(36) NOT NULL,
        created_at VARCHAR(32) NOT NULL,
        UNIQUE (song_id, guest_id)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        id INTEGER PRIMARY KEY,
        event_name VARCHAR(120) NOT NULL DEFAULT '',
        active_playlist VARCHAR(16) NOT NULL DEFAULT 'country',
        paused INTEGER NOT NULL DEFAULT 0,
        crossfade_lead_seconds INTEGER NOT NULL DEFAULT 6,
        replay_cooldown_minutes INTEGER NOT NULL DEFAULT 90,
        now_playing_song_id INTEGER DEFAULT NULL,
        now_playing_since VARCHAR(32) DEFAULT NULL,
        phone_seen_at VARCHAR(32) DEFAULT NULL
    )");
    if ($pdo->query("SELECT COUNT(*) FROM settings")->fetchColumn() == 0) {
        $pdo->exec("INSERT INTO settings (id, event_name) VALUES (1, '')");
    }

    // Boosts: a "super-vote" worth several votes (one per guest per cooldown window).
    $pdo->exec("CREATE TABLE IF NOT EXISTS boosts (
        id $auto,
        song_id INTEGER NOT NULL,
        guest_id VARCHAR(36) NOT NULL,
        created_at VARCHAR(32) NOT NULL
    )");
    // Personal boost cooldown (separate so a song's boosts can be cleared on play like votes,
    // while a guest's once-per-window limit survives).
    $pdo->exec("CREATE TABLE IF NOT EXISTS boost_cooldown (
        guest_id VARCHAR(36) PRIMARY KEY,
        last_at VARCHAR(32) NOT NULL
    )");
    // Live emoji reactions to the now-playing song (ephemeral — only the last few seconds matter).
    $pdo->exec("CREATE TABLE IF NOT EXISTS reactions (
        id $auto,
        emoji VARCHAR(8) NOT NULL,
        created_at VARCHAR(32) NOT NULL
    )");
    // Short rolling history of picks (see pick_next_journey()) — just enough to know whether the
    // last play was a "big hit" and who its artist was, for the spacing/anti-repeat rules. Trimmed
    // to the last 20 rows on every insert, so it never needs its own cleanup job.
    $pdo->exec("CREATE TABLE IF NOT EXISTS play_log (
        id $auto,
        song_id INTEGER NOT NULL,
        tier INTEGER NOT NULL,
        claimed_at VARCHAR(32) NOT NULL
    )");

    // Migrations for existing databases (ALTER errors if the column exists — ignore).
    foreach ([
        "ALTER TABLE songs ADD COLUMN forced_at VARCHAR(32) DEFAULT NULL",      // DJ 'play next'
        "ALTER TABLE songs ADD COLUMN blocked INTEGER NOT NULL DEFAULT 0",      // DJ 'block'
        "ALTER TABLE songs ADD COLUMN artwork_url VARCHAR(500) DEFAULT NULL",   // cached album art (NULL=untried, 'none'=not found)
        "ALTER TABLE settings ADD COLUMN fill_random INTEGER NOT NULL DEFAULT 0", // play a random song when nobody has voted
        "ALTER TABLE settings ADD COLUMN queue_mode VARCHAR(16) NOT NULL DEFAULT 'chart'", // 'chart' or 'journey'
        "ALTER TABLE songs ADD COLUMN bpm REAL DEFAULT NULL",     // analysed on-device by the bridge (NULL=unknown)
        "ALTER TABLE songs ADD COLUMN energy REAL DEFAULT NULL",  // 0..1 loudness/onset energy, shapes the Journey arc
        "ALTER TABLE songs ADD COLUMN music_key VARCHAR(16) DEFAULT NULL",  // e.g. 'A minor' ('key' is a SQL reserved word)
        "ALTER TABLE songs ADD COLUMN opening_order INTEGER DEFAULT NULL",  // 1-3: an "opens the night" pick (first dance etc)
        "ALTER TABLE songs ADD COLUMN must_play INTEGER NOT NULL DEFAULT 0",  // guaranteed-airtime pool (e.g. the groom's playlist)
        "ALTER TABLE play_log ADD COLUMN was_must_play INTEGER NOT NULL DEFAULT 0",  // did a must-play song claim this slot (organically or via the guarantee)?
        "ALTER TABLE settings ADD COLUMN must_play_every_n INTEGER NOT NULL DEFAULT 5",  // guarantee cadence: insert one at least every N claims
        "ALTER TABLE settings ADD COLUMN must_play_force_next INTEGER NOT NULL DEFAULT 0",  // one-shot DJ override: next claim must be a must-play pick
        "ALTER TABLE songs ADD COLUMN held INTEGER NOT NULL DEFAULT 0",
        "ALTER TABLE settings ADD COLUMN band_on INTEGER NOT NULL DEFAULT 0",  // band's playing live: music held, guests vote for the break  // Song bank: never auto-played or shown to guests; plays only when the DJ taps it
        "CREATE TABLE IF NOT EXISTS guests (guest_id VARCHAR(36) PRIMARY KEY, first_seen VARCHAR(32) NOT NULL,
            last_seen VARCHAR(32) NOT NULL, votes INTEGER NOT NULL DEFAULT 0)",  // per-event usage stats (votes table is cleared on play, so it can't count)
    ] as $mig) {
        try { $pdo->exec($mig); } catch (Exception $e) { /* already applied */ }
    }
}

function settings() {
    return db()->query("SELECT * FROM settings WHERE id = 1")->fetch();
}

function now_utc() { return gmdate('Y-m-d H:i:s'); }

function touch_phone() {
    db()->prepare("UPDATE settings SET phone_seen_at = ? WHERE id = 1")->execute([now_utc()]);
}

// Is the jukebox phone connected? True if it pinged (heartbeat/next/now_playing) within the window.
// The bridge heartbeats ~every 15s while live, so 60s tolerates a couple of missed beats. Guests may
// only vote while it's connected — nothing would play a vote otherwise.
const PHONE_ONLINE_WINDOW = 60;
function phone_online($st) {
    return !empty($st['phone_seen_at']) && strtotime($st['phone_seen_at'] . ' UTC') > time() - PHONE_ONLINE_WINDOW;
}

// Normalised text for LIKE search: lowercase "title artist" with punctuation stripped.
function search_blob($title, $artist) {
    $s = strtolower($title . ' ' . $artist);
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function json_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// The UTC cutoff before which a played song becomes eligible again.
function cooldown_cutoff($st) {
    return gmdate('Y-m-d H:i:s', time() - ((int)$st['replay_cooldown_minutes'] * 60));
}

// Pick the next eligible song for the active playlist: highest votes, then playlist order.
// Returns the song row (with vote_count) or null. Excludes the current now-playing track.
// Returns the next track to play, or null if nothing qualifies. Playback is 100%
// vote-driven: a song is only ever returned here if it has at least one vote or was
// DJ-forced. With zero votes anywhere, this returns null and the bridge leaves
// Poweramp alone rather than picking something on its own.
function peek_next($st) {
    $cut = cooldown_cutoff($st);
    // active_playlist holds a folder name, or '__all__' for party mode (every folder).
    // Order: DJ-forced songs first (in the order forced), then most votes, then
    // longest-waiting (earliest first-vote) as the tiebreaker.
    // A boost counts as BOOST_WEIGHT votes, so a boosted song leaps the queue.
    $sql = "SELECT s.*,
              (SELECT COUNT(*) FROM votes v WHERE v.song_id = s.id) AS vote_count,
              (SELECT COUNT(*) FROM boosts b WHERE b.song_id = s.id) AS boost_count,
              (SELECT MIN(created_at) FROM votes v WHERE v.song_id = s.id) AS first_vote
            FROM songs s
            WHERE (:pl = '__all__' OR s.playlist = :pl OR s.forced_at IS NOT NULL) AND s.active = 1 AND s.blocked = 0
              AND (s.held = 0 OR s.forced_at IS NOT NULL)
              AND (s.forced_at IS NOT NULL OR s.opening_order IS NULL)
              AND (s.forced_at IS NOT NULL OR s.last_played_at IS NULL OR s.last_played_at < :cut)
              AND (:np IS NULL OR s.id <> :np)
              AND (s.forced_at IS NOT NULL
                   OR EXISTS (SELECT 1 FROM votes v WHERE v.song_id = s.id)
                   OR EXISTS (SELECT 1 FROM boosts b WHERE b.song_id = s.id))
            ORDER BY (s.forced_at IS NOT NULL) DESC, s.forced_at ASC,
                     (vote_count + " . BOOST_WEIGHT . " * boost_count) DESC, first_vote ASC, s.id ASC
            LIMIT 1";
    $q = db()->prepare($sql);
    $q->execute([':pl' => $st['active_playlist'], ':cut' => $cut, ':np' => $st['now_playing_song_id']]);
    $row = $q->fetch();
    return $row ?: null;
}

// Same eligibility as peek_next() (active, not blocked, in the pool, not in cooldown, not the
// current track, and has a vote/boost/force) but returns every candidate, not just the winner —
// pick_next_journey() needs the whole field to spread picks across, not a single top row. Keep
// this WHERE clause in sync with peek_next()'s if either changes.
function eligible_candidates($st) {
    $cut = cooldown_cutoff($st);
    $sql = "SELECT s.*,
              (SELECT COUNT(*) FROM votes v WHERE v.song_id = s.id) AS vote_count,
              (SELECT COUNT(*) FROM boosts b WHERE b.song_id = s.id) AS boost_count,
              (SELECT MIN(created_at) FROM votes v WHERE v.song_id = s.id) AS first_vote
            FROM songs s
            WHERE (:pl = '__all__' OR s.playlist = :pl OR s.forced_at IS NOT NULL) AND s.active = 1 AND s.blocked = 0
              AND (s.held = 0 OR s.forced_at IS NOT NULL)
              AND (s.forced_at IS NOT NULL OR s.opening_order IS NULL)
              AND (s.forced_at IS NOT NULL OR s.last_played_at IS NULL OR s.last_played_at < :cut)
              AND (:np IS NULL OR s.id <> :np)
              AND (s.forced_at IS NOT NULL
                   OR EXISTS (SELECT 1 FROM votes v WHERE v.song_id = s.id)
                   OR EXISTS (SELECT 1 FROM boosts b WHERE b.song_id = s.id))";
    $q = db()->prepare($sql);
    $q->execute([':pl' => $st['active_playlist'], ':cut' => $cut, ':np' => $st['now_playing_song_id']]);
    return $q->fetchAll();
}

// Journey mode: spreads the crowd's favourites across the night instead of draining the top of
// the queue back-to-back (the exact complaint that motivated this — "it expands its best songs
// first"). Modelled on radio music-scheduling practice (PowerGold/Selector/MusicMaster space
// "power/gold" hit categories rather than stacking them) plus a weighted lottery, in the spirit
// of the epsilon-greedy queues some party-voting apps use: higher score means much better odds,
// not a guaranteed win, so the 2nd/3rd/4th most-voted songs get woven in rather than queued solid.
//
// 1. A DJ-forced song always wins immediately, exactly like chart mode — an explicit override
//    is absolute in both modes.
// 2. Every other eligible song is ranked by score (votes + BOOST_WEIGHT*boosts) and split into
//    Tier 1 (top ~quarter — the "big hits" right now) and Tier 2 (everyone else voted-for).
// 3. Spacing rule: if the last JOURNEY_SPACING_GAP play(s) were all Tier 1, this pick is forced
//    to come from Tier 2 (a breather track) if one exists — so two big hits never land back-to-
//    back, giving the set peaks and valleys instead of one long plateau.
// 4. Within whichever pool applies, pick via weighted lottery (weight = score), with a same-
//    artist-as-recent penalty (halved, not excluded) so the same act doesn't repeat immediately.
// Parse a key string like "C# minor" into [pitchClass 0..11, isMinor], or null if unparseable.
function parse_key($str) {
    if (!$str) return null;
    $parts = explode(' ', trim($str));
    if (count($parts) < 2) return null;
    $names = ['C'=>0,'C#'=>1,'D'=>2,'D#'=>3,'E'=>4,'F'=>5,'F#'=>6,'G'=>7,'G#'=>8,'A'=>9,'A#'=>10,'B'=>11];
    if (!isset($names[$parts[0]])) return null;
    return [$names[$parts[0]], strtolower($parts[1]) === 'minor'];
}

// How smoothly key B follows key A, 0..1 (higher = nicer DJ transition). Models the Camelot wheel:
// same key = perfect; relative major/minor share all notes; a perfect fifth apart is one Camelot
// step; parallel major/minor is a passable energy-shift blend; anything else clashes (0).
function harmonic_compat($a, $b) {
    if ($a === null || $b === null) return null;   // caller treats null as "no preference"
    [$pa, $minA] = $a; [$pb, $minB] = $b;
    if ($pa === $pb && $minA === $minB) return 1.0;                       // identical
    if ($minA !== $minB) {
        // relative pair: a major key's relative minor sits 3 semitones below its tonic
        $majPc = $minA ? $pb : $pa; $minPc = $minA ? $pa : $pb;
        if ($minPc === ($majPc + 9) % 12) return 0.9;                     // relative major/minor
        if ($pa === $pb) return 0.5;                                      // parallel major/minor
        return 0.0;
    }
    if ($pb === ($pa + 7) % 12 || $pb === ($pa + 5) % 12) return 0.8;     // perfect fifth up/down
    return 0.0;
}

// How smoothly tempo B follows tempo A, 0..1 (higher = closer BPM, easy to mix). Folds half/double
// time (128 next to 64 is a match). Within ~6% ≈ perfect, fading to 0 by a ~30% gap. Null if unknown.
function tempo_compat($refBpm, $candBpm) {
    $refBpm = (float)$refBpm; $candBpm = (float)$candBpm;
    if ($refBpm <= 0 || $candBpm <= 0) return null;
    $c = $candBpm;
    while ($c < $refBpm / 1.5) $c *= 2;      // fold up toward the reference octave
    while ($c > $refBpm * 1.5) $c /= 2;      // fold down
    $ratio = abs($c - $refBpm) / $refBpm;
    return $ratio >= 0.30 ? 0.0 : 1.0 - $ratio / 0.30;
}

// Combined transition smoothness (key + tempo) between the now-playing track and $song, 0..1 — the
// bridge stretches the crossfade for smooth pairs and shortens it for deliberate jumps. Null if there
// isn't enough analysed data (or nothing playing) to judge; the bridge then uses its default fade.
function transition_blend($st, $song) {
    $refId = $st['now_playing_song_id'] ?? null;
    if (!$refId || !$song) return null;
    $r = db()->prepare("SELECT music_key, bpm FROM songs WHERE id = ?");
    $r->execute([$refId]);
    $ref = $r->fetch();
    if (!$ref) return null;
    $hc = harmonic_compat(parse_key($ref['music_key'] ?? ''), parse_key($song['music_key'] ?? ''));
    $tc = tempo_compat($ref['bpm'] ?? 0, $song['bpm'] ?? 0);
    $vals = array_filter([$hc, $tc], fn($v) => $v !== null);
    return $vals ? array_sum($vals) / count($vals) : null;
}

function pick_next_journey($st) {
    $cands = eligible_candidates($st);
    if (!$cands) return null;

    $forced = array_values(array_filter($cands, fn($c) => $c['forced_at'] !== null));
    if ($forced) {
        usort($forced, fn($a, $b) => strcmp($a['forced_at'], $b['forced_at']));
        $forced[0]['tier'] = 1;
        return $forced[0];
    }

    foreach ($cands as &$c) $c['score'] = (int)$c['vote_count'] + BOOST_WEIGHT * (int)$c['boost_count'];
    unset($c);
    usort($cands, fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['first_vote'], $b['first_vote']));

    $tier1Count = max(1, (int)ceil(count($cands) * JOURNEY_TIER1_RATIO));
    foreach ($cands as $i => &$c) $c['tier'] = $i < $tier1Count ? 1 : 0;
    unset($c);

    $recent = db()->query("SELECT tier, song_id FROM play_log ORDER BY id DESC LIMIT " . JOURNEY_SPACING_GAP)->fetchAll();
    $mustBreathe = count($recent) >= JOURNEY_SPACING_GAP && !array_filter($recent, fn($r) => (int)$r['tier'] === 0);
    $recentArtists = [];
    foreach (array_slice($recent, 0, 2) as $r) {
        $a = db()->prepare("SELECT artist FROM songs WHERE id = ?");
        $a->execute([$r['song_id']]);
        if ($artist = $a->fetchColumn()) $recentArtists[] = $artist;
    }

    // Build arc: how far into the night are we? play_log is trimmed to JOURNEY_BUILD_PLAYS rows, so
    // its count rises to that cap then holds — progress 0→1. peakChance ramps with it; when a coin
    // toss beats it we "hold the hits" (pick from Tier 2), rarely early, seldom late. Composes with
    // the spacing breather: either reason restricts this pick to Tier 2.
    $plays = (int)db()->query("SELECT COUNT(*) FROM play_log")->fetchColumn();
    $progress = min(1.0, $plays / JOURNEY_BUILD_PLAYS);
    // Read the room: a hot floor (live reactions) advances the arc, so anthems release and energy
    // lifts to ride the peak instead of waiting on the clock. hype is 0..100.
    $hype = live_reactions()['hype'] / 100.0;
    $progress = min(1.0, $progress + JOURNEY_HYPE_WEIGHT * $hype);
    $peakChance = JOURNEY_PEAK_MIN + (JOURNEY_PEAK_MAX - JOURNEY_PEAK_MIN) * $progress;
    $holdHits = (mt_rand() / mt_getrandmax()) > $peakChance;

    $pool = ($mustBreathe || $holdHits) ? array_values(array_filter($cands, fn($c) => $c['tier'] === 0)) : $cands;
    if (!$pool) $pool = $cands;   // never starve the queue if Tier 2 happens to be empty

    // Harmonic-mixing reference: the key we're transitioning FROM — the track that's actually audible
    // now, falling back to the most recent claim. Candidates that mix smoothly out of it get a boost.
    $refKey = null; $refBpm = 0;
    $refId = $st['now_playing_song_id'] ?? ($recent[0]['song_id'] ?? null);
    if ($refId) {
        $rk = db()->prepare("SELECT music_key, bpm FROM songs WHERE id = ?");
        $rk->execute([$refId]);
        if ($row = $rk->fetch()) { $refKey = parse_key($row['music_key'] ?? ''); $refBpm = (float)($row['bpm'] ?? 0); }
    }

    $weights = [];
    $total = 0.0;
    $now = time();
    foreach ($pool as $i => $c) {
        $w = (float)($c['score'] + 1);   // +1 baseline so nothing is mathematically unreachable
        if (in_array($c['artist'], $recentArtists, true)) $w = max(1.0, $w / 2);
        // Anti-starvation: a song that's been waited on for ages gets a growing pull, so held-back
        // anthems always land eventually rather than being buried by the hold + energy filters.
        if (!empty($c['first_vote'])) {
            $age = max(0, $now - strtotime($c['first_vote'] . ' UTC'));
            $w *= 1.0 + JOURNEY_AGE_WEIGHT * min(1.0, $age / JOURNEY_AGE_FULL_SEC);
        }
        // Energy shaping: tilt the lottery by each track's energy relative to how far the night has
        // progressed — early on favour calmer songs, late on favour the bangers, so the set's energy
        // climbs alongside the hit-release arc. Unanalysed songs (energy NULL) sit neutral at 0.5.
        $e = $c['energy'] !== null ? (float)$c['energy'] : 0.5;
        $w = max(1.0, $w * (1.0 + (2 * $progress - 1) * ($e - 0.5)));   // up to ±50% nudge
        // Harmonic mixing: boost songs whose key transitions smoothly from the current track, so the
        // set flows like a DJ chose the order. A nudge, not a filter — strong votes still win.
        $compat = harmonic_compat($refKey, parse_key($c['music_key'] ?? ''));
        if ($compat !== null) $w *= (1.0 + JOURNEY_HARMONIC_WEIGHT * $compat);
        // Tempo-aware: same idea for BPM — avoid lurching between wildly different tempos.
        $tc = tempo_compat($refBpm, $c['bpm'] ?? 0);
        if ($tc !== null) $w *= (1.0 + JOURNEY_TEMPO_WEIGHT * $tc);
        $weights[$i] = $w;
        $total += $w;
    }
    $r = (mt_rand() / mt_getrandmax()) * $total;
    $acc = 0.0;
    foreach ($weights as $i => $w) {
        $acc += $w;
        if ($r <= $acc) return $pool[$i];
    }
    return $pool[array_key_last($pool)];   // unreachable in practice
}

// Record a claim for pick_next_journey()'s spacing memory. $tier: 1 = this was a "big hit" pick
// (or chart-mode's literal top pick — chart mode IS always tier 1 by definition), 0 = a breather/
// lottery/gap-fill pick. Trimmed to the last 20 rows so it never needs its own cleanup job.
function log_play($songId, $tier, $wasMustPlay = false) {
    $pdo = db();
    $pdo->prepare("INSERT INTO play_log (song_id, tier, was_must_play, claimed_at) VALUES (?,?,?,?)")
        ->execute([$songId, $tier, $wasMustPlay ? 1 : 0, now_utc()]);
    $pdo->exec("DELETE FROM play_log WHERE id NOT IN (SELECT id FROM play_log ORDER BY id DESC LIMIT 20)");
}

// A random eligible song for gap-filling when nobody has voted. Same eligibility as peek_next
// (active, not blocked, in the pool, not in replay cooldown, not the current track) but no vote
// requirement. The library is already curated to well-known/chart songs, so this plays a hit
// rather than dead air. Only used when the 'fill_random' setting is on.
function random_eligible($st) {
    $cut = cooldown_cutoff($st);
    $sql = "SELECT s.* FROM songs s
            WHERE (:pl = '__all__' OR s.playlist = :pl) AND s.active = 1 AND s.blocked = 0 AND s.held = 0
              AND (s.last_played_at IS NULL OR s.last_played_at < :cut)
              AND (:np IS NULL OR s.id <> :np)
            ORDER BY RANDOM() LIMIT 1";
    $q = db()->prepare($sql);
    $q->execute([':pl' => $st['active_playlist'], ':cut' => $cut, ':np' => $st['now_playing_song_id']]);
    return $q->fetch() ?: null;
}

// Non-destructive catalogue re-import: upsert songs by pa_ref (Poweramp's stable file
// id). Existing songs are updated in place (preserving id, votes, play history);
// anything missing from $songs is soft-deactivated (active=0), not deleted, so it
// transparently comes back if re-added later. Returns ['imported' => n, 'deactivated' => n].
function upsert_catalogue($songs) {
    $pdo = db();
    // Reentrant: if a caller (e.g. a test harness) already has a transaction open, join
    // it rather than trying to nest one (PDO has no true nested transactions).
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        $existing = [];
        foreach ($pdo->query("SELECT id, pa_ref FROM songs WHERE pa_ref != ''") as $row) {
            $existing[$row['pa_ref']] = (int)$row['id'];
        }
        $update = $pdo->prepare("UPDATE songs SET playlist=?, title=?, artist=?, search_blob=?, active=1 WHERE id=?");
        // NOTE: the literal 1 belongs in the `active` slot — an earlier version had it in the
        // search_blob slot, which shifted every later value left so `active` got the blob string and
        // every freshly-inserted song was invisible (active != 1). Keep the column↔value alignment.
        $insert = $pdo->prepare("INSERT INTO songs (playlist, title, artist, pa_ref, search_blob, active, created_at)
                                VALUES (?,?,?,?,?,1,?)");
        $now = now_utc();
        $seen = [];
        $processed = [];   // [id, title, artist] for every song touched, for the analysis backfill below
        $n = 0;
        foreach ($songs as $s) {
            $folder = trim((string)($s['folder'] ?? ''));
            $title = trim((string)($s['title'] ?? ''));
            $artist = trim((string)($s['artist'] ?? ''));
            $paRef = trim((string)($s['pa_ref'] ?? ''));
            if ($folder === '' || $title === '' || $paRef === '') continue;
            $folder = mb_substr($folder, 0, 120); $title = mb_substr($title, 0, 255);
            $artist = mb_substr($artist, 0, 255); $paRef = mb_substr($paRef, 0, 1024);
            $blob = search_blob($title, $artist);
            $seen[$paRef] = true;
            if (isset($existing[$paRef])) {
                $update->execute([$folder, $title, $artist, $blob, $existing[$paRef]]);
                $processed[] = [$existing[$paRef], $title, $artist];
            } else {
                $insert->execute([$folder, $title, $artist, $paRef, $blob, $now]);
                $processed[] = [(int)$pdo->lastInsertId(), $title, $artist];
            }
            $n++;
        }
        $stale = array_diff_key($existing, $seen);
        if ($stale) {
            $deactivate = $pdo->prepare("UPDATE songs SET active=0 WHERE id=?");
            foreach ($stale as $paRef => $id) $deactivate->execute([$id]);
        }
        // Restore analysis from the durable cache: any song that came in without bpm gets its
        // previously-computed bpm/energy/key back (matched by normalised artist+title), so a DB
        // rebuild never loses the hours of analysis. The `bpm IS NULL` guard never clobbers fresh data.
        $restored = 0;
        try {
            $cache = [];
            foreach (acache()->query("SELECT k, bpm, energy, music_key FROM analysis_cache") as $r) $cache[$r['k']] = $r;
            if ($cache) {
                $fill = $pdo->prepare("UPDATE songs SET bpm=?, energy=?, music_key=? WHERE id=? AND bpm IS NULL");
                foreach ($processed as [$id, $t, $a]) {
                    $c = $cache[analysis_key($t, $a)] ?? null;
                    if ($c && $c['bpm'] !== null) { $fill->execute([$c['bpm'], $c['energy'], $c['music_key'], $id]); $restored += $fill->rowCount(); }
                }
            }
        } catch (Exception $e) { error_log('jukebox upsert analysis backfill: ' . $e->getMessage()); }
        if ($ownTransaction) $pdo->commit();
        return ['imported' => $n, 'deactivated' => count($stale), 'analysis_restored' => $restored];
    } catch (Exception $e) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Opening songs: up to 3 DJ-picked tracks (first dance, parent dances, etc.) that play in order
// at the start of the night, ahead of any votes — and can be triggered manually before the event
// ever goes live. Independent of the active pool/playlist filter (a first-dance song is often
// outside the Country/Party pools). "Played" = last_played_at set, so a fresh admin_reset_event
// (which nulls last_played_at) automatically re-arms the opening set for a new event.
function opening_songs() {
    $rows = [];
    $q = db()->query("SELECT id, title, artist, opening_order, last_played_at FROM songs
                       WHERE opening_order IS NOT NULL ORDER BY opening_order ASC");
    foreach ($q->fetchAll() as $r)
        $rows[(int)$r['opening_order']] = ['id' => (int)$r['id'], 'title' => $r['title'], 'artist' => $r['artist'],
                                            'played' => $r['last_played_at'] !== null];
    return $rows;   // keyed by slot 1..3, sparse
}

// Assign $songId to $slot (1-3), bumping whatever song currently holds that slot (or was in
// another slot) out first — a song can only occupy one slot at a time.
function set_opening_song($songId, $slot) {
    $slot = max(1, min(3, (int)$slot));
    $pdo = db();
    $pdo->prepare("UPDATE songs SET opening_order = NULL WHERE id = ?")->execute([(int)$songId]);
    $pdo->prepare("UPDATE songs SET opening_order = NULL WHERE opening_order = ?")->execute([$slot]);
    $pdo->prepare("UPDATE songs SET opening_order = ? WHERE id = ?")->execute([$slot, (int)$songId]);
}

function clear_opening_slot($slot) {
    db()->prepare("UPDATE songs SET opening_order = NULL WHERE opening_order = ?")->execute([max(1, min(3, (int)$slot))]);
}

// Mark all 3 opening picks as "not played" again, WITHOUT touching the rest of the event (votes,
// other songs' cooldowns, event name, etc). For testing, or a real DJ contingency — wrong trigger,
// a technical hiccup, wanting to redo the couple's dance — without needing a full event reset.
function reset_opening_played() {
    db()->exec("UPDATE songs SET last_played_at = NULL WHERE opening_order IS NOT NULL");
}

// DJ catalogue search for tools like the opening-song picker: unlike the guest a=songs search,
// this is NOT scoped to the active playlist pool (a first-dance song is often outside whichever
// pool is currently live for voting) or replay cooldown — just the whole active, unblocked library.
function catalogue_search($q, $limit = 8) {
    $where = "active = 1 AND blocked = 0";
    $params = [];
    foreach (explode(' ', search_blob($q, '')) as $i => $w) {
        if ($w === '') continue;
        $where .= " AND search_blob LIKE :q$i";
        $params[":q$i"] = "%$w%";
    }
    $stmt = db()->prepare("SELECT id, title, artist FROM songs WHERE $where
                            ORDER BY artist COLLATE NOCASE ASC, title COLLATE NOCASE ASC LIMIT " . max(1, (int)$limit));
    $stmt->execute($params);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) $rows[] = ['id' => (int)$r['id'], 'title' => $r['title'], 'artist' => $r['artist']];
    return $rows;
}

// The next unplayed opening song, or null once all picked ones have played (or none are set).
function next_opening_song() {
    $q = db()->query("SELECT * FROM songs WHERE opening_order IS NOT NULL AND active = 1 AND blocked = 0
                       AND last_played_at IS NULL AND pa_ref <> '' ORDER BY opening_order ASC LIMIT 1");
    return $q->fetch() ?: null;
}

// Must-play pool (e.g. a groom's Spotify playlist): songs guaranteed airtime across the whole
// night regardless of votes, unlike Opening Songs they stay fully visible/votable to guests the
// whole time — the guarantee below is only a backstop for whichever ones nobody votes for
// organically. "Played" reuses last_played_at, same as everywhere else, so admin_reset_event's
// existing blanket reset re-arms the pool for a new event for free.
function must_play_songs() {
    $rows = [];
    foreach (db()->query("SELECT id, title, artist, last_played_at FROM songs
                           WHERE must_play = 1 ORDER BY artist COLLATE NOCASE, title COLLATE NOCASE")->fetchAll() as $r) {
        $rows[] = ['id' => (int)$r['id'], 'title' => $r['title'], 'artist' => $r['artist'],
                    'played' => $r['last_played_at'] !== null];
    }
    return $rows;
}

function set_must_play($songId, $on) {
    db()->prepare("UPDATE songs SET must_play = ? WHERE id = ?")->execute([$on ? 1 : 0, (int)$songId]);
}

// Bulk-tag every song in a Poweramp folder as must-play in one go — the practical way to load in
// a whole Spotify-sourced playlist (20-50 songs) without hand-searching each one individually.
function tag_playlist_must_play($playlist) {
    $n = db()->prepare("UPDATE songs SET must_play = 1 WHERE playlist = ?");
    $n->execute([(string)$playlist]);
    return $n->rowCount();
}

// Mark every must-play song unplayed again — testing, or a deliberate second pass later in a long
// reception — without touching any other song's cooldown or the rest of the event.
function reset_must_play_played() {
    db()->exec("UPDATE songs SET last_played_at = NULL WHERE must_play = 1");
}

// Has enough of the night passed since the last must-play insertion (organic or guaranteed) that
// the guarantee should fire again? Counts play_log rows since the last was_must_play=1 row, same
// counting style as Journey's build-arc. A pending manual override always fires immediately.
// Cadence only — the one-shot DJ override is handled separately in claim_next() so it can be
// consumed exactly once regardless of whether a candidate is actually found.
function should_insert_must_play($st) {
    $everyN = max(1, (int)($st['must_play_every_n'] ?? 5));
    $lastId = (int)db()->query("SELECT COALESCE(MAX(id), 0) FROM play_log WHERE was_must_play = 1")->fetchColumn();
    $q = db()->prepare("SELECT COUNT(*) FROM play_log WHERE id > ?");
    $q->execute([$lastId]);
    return (int)$q->fetchColumn() >= $everyN;
}

// The best-fitting unplayed must-play song to fill a guaranteed slot: scored by the same
// harmonic/tempo compatibility transition_blend() already uses for the crossfade, so a guaranteed
// insertion still lands at a "suitable moment" rather than jarring against whatever's playing.
// Ties (including "nothing analysed yet") broken by id — stable, arbitrary, deterministic.
function pick_must_play_song($st) {
    $q = db()->prepare("SELECT * FROM songs WHERE must_play = 1 AND active = 1 AND blocked = 0 AND held = 0
                         AND last_played_at IS NULL AND pa_ref <> '' AND (:np IS NULL OR id <> :np)");
    $q->execute([':np' => $st['now_playing_song_id']]);
    $cands = $q->fetchAll();
    if (!$cands) return null;
    $best = null; $bestScore = -1.0;
    foreach ($cands as $c) {
        $score = transition_blend($st, $c) ?? 0.0;
        if ($best === null || $score > $bestScore) { $best = $c; $bestScore = $score; }
    }
    return $best;
}

// Pick-and-claim the next track. Deliberately simple: no transaction wrapping. An
// earlier version used BEGIN IMMEDIATE for extra locking safety against a genuinely
// rare race (two near-simultaneous claims), but PDO does not reliably recognise a
// transaction started via raw SQL when it comes to committing/rolling it back via
// PDO's own API (commit() can work while rollBack() throws "There is no active
// transaction" for the exact same transaction) -- that caused two live production
// outages where every single claim attempt failed. The race this was protecting
// against is far cheaper than the fragility it introduced, so it's gone.
function claim_next($st) {
    // Opening songs gate the start of the night, ahead of votes — unless the DJ has explicitly
    // forced a different song right now, which is a deliberate in-the-moment override and wins.
    $forcedPending = (int)db()->query("SELECT COUNT(*) FROM songs WHERE forced_at IS NOT NULL AND active = 1 AND blocked = 0")->fetchColumn();
    if (!$forcedPending && ($opening = next_opening_song())) {
        $opening['blend'] = transition_blend($st, $opening);
        mark_playing($opening['id']);
        log_play($opening['id'], 1, true);
        return $opening;
    }
    // Must-play guarantee: fires every N claims (or on a one-shot DJ override) so a song like the
    // groom's playlist pick eventually gets airtime even if guests never vote for it. Mode-agnostic
    // — sits ahead of chart/journey dispatch the same way the opening-song check does, so Chart mode
    // gets this for free too. Songs stay fully visible/votable elsewhere; this is only a backstop.
    // A one-shot DJ override is consumed the moment it's acted on, whether or not the pool turns out
    // to have anything eligible — otherwise a tap that finds nothing would silently keep retrying
    // forever instead of just no-opping once.
    $forceNext = !$forcedPending && (int)($st['must_play_force_next'] ?? 0);
    if ($forceNext) db()->exec("UPDATE settings SET must_play_force_next = 0 WHERE id = 1");
    if (!$forcedPending && ($forceNext || should_insert_must_play($st)) && ($mp = pick_must_play_song($st))) {
        $mp['blend'] = transition_blend($st, $mp);
        mark_playing($mp['id']);
        log_play($mp['id'], 1, true);
        return $mp;
    }
    $journey = ($st['queue_mode'] ?? 'chart') === 'journey';
    $song = $journey ? pick_next_journey($st) : peek_next($st);
    if ($song) {
        // How smooth is this transition from the current track? (bridge adapts the crossfade length).
        // Computed before mark_playing, while now_playing is still the outgoing song.
        $song['blend'] = transition_blend($st, $song);
        mark_playing($song['id']);
        // Chart mode's pick IS the top pick by definition, so it always logs as tier 1; journey
        // mode already tagged its pick's tier (1 = big hit, 0 = breather) while selecting it.
        // A must-play song that won organically (real votes, no guarantee needed) still counts
        // toward the guarantee's cadence, so it doesn't get double-inserted right after.
        log_play($song['id'], (int)($song['tier'] ?? 1), (int)($song['must_play'] ?? 0) === 1);
    }
    return $song;
}

// Commit a song as now-playing: stamp it played, clear its votes, update settings.
function mark_playing($songId) {
    $pdo = db();
    $now = now_utc();
    // Marks a song as SELECTED (starts its cooldown, clears its votes). Does NOT set
    // now_playing — that is reported by the bridge from the real TRACK_CHANGED, so the
    // admin/display reflect what is actually audible, not the crossfade look-ahead.
    $pdo->prepare("UPDATE songs SET last_played_at = ?, play_count = play_count + 1, forced_at = NULL WHERE id = ?")
        ->execute([$now, $songId]);
    $pdo->prepare("DELETE FROM votes WHERE song_id = ?")->execute([$songId]);
    $pdo->prepare("DELETE FROM boosts WHERE song_id = ?")->execute([$songId]);
}

// Set the actual now-playing track from the bridge (by Poweramp pa_ref).
function set_now_playing($paRef) {
    $pdo = db();
    if ($paRef === '') return;
    $s = $pdo->prepare("SELECT id, title, artist, artwork_url FROM songs WHERE pa_ref = ? LIMIT 1");
    $s->execute([$paRef]);
    $row = $s->fetch();
    if (!$row) return;
    $pdo->prepare("UPDATE settings SET now_playing_song_id = ?, now_playing_since = ? WHERE id = 1")
        ->execute([$row['id'], now_utc()]);
    // Lazily cache album art the first time we see a song (NULL = never tried).
    if ($row['artwork_url'] === null) {
        $art = fetch_artwork($row['artist'], $row['title']) ?: 'none';
        $pdo->prepare("UPDATE songs SET artwork_url = ? WHERE id = ?")->execute([$art, $row['id']]);
    }
}

// Look up album art via the free iTunes Search API. Returns a URL or null.
function fetch_artwork($artist, $title) {
    $term = urlencode(trim($artist . ' ' . $title));
    if ($term === '') return null;
    $url = "https://itunes.apple.com/search?term=$term&media=music&entity=song&limit=1";
    $body = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3,
            CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_USERAGENT => 'jukebox']);
        $body = curl_exec($ch);
    } elseif (ini_get('allow_url_fopen')) {
        $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 3]]));
    }
    if (!$body) return null;
    $art = json_decode($body, true)['results'][0]['artworkUrl100'] ?? null;
    return $art ? str_replace('100x100bb', '600x600bb', $art) : null;   // bump to hi-res
}

// Normalise a song's cached art for output (hide the 'none' sentinel).
function art_of($url) { return ($url && $url !== 'none') ? $url : null; }

// The full now-playing payload (with art) for guest + display pages.
function now_playing_full($st) {
    if (!$st['now_playing_song_id']) return null;
    $s = db()->prepare("SELECT title, artist, artwork_url FROM songs WHERE id = ?");
    $s->execute([$st['now_playing_song_id']]);
    $r = $s->fetch();
    return $r ? ['id' => (int)$st['now_playing_song_id'], 'title' => $r['title'],
                 'artist' => $r['artist'], 'artwork' => art_of($r['artwork_url'])] : null;
}

// Live emoji reactions from the last few seconds, grouped by emoji, plus a 0–100 "hype" level.
function live_reactions() {
    $cut = gmdate('Y-m-d H:i:s', time() - REACTION_WINDOW_SECONDS);
    $q = db()->prepare("SELECT emoji, COUNT(*) n FROM reactions WHERE created_at >= ? GROUP BY emoji");
    $q->execute([$cut]);
    $by = [];
    $total = 0;
    foreach ($q->fetchAll() as $r) { $by[$r['emoji']] = (int)$r['n']; $total += (int)$r['n']; }
    // Hype ramps up fast then saturates: ~12 reactions in the window = full bar.
    $hype = (int)min(100, round($total / 12 * 100));
    return ['counts' => $by, 'hype' => $hype];
}

// Songs the bridge should analyse for BPM/key/energy next: active, in-pool, actually in contention
// (voted/boosted/forced) but not yet fully analysed. Lazy by design — the handful the crowd is
// queuing, not the whole library. Returns [{id,pa_ref}].
function bpm_todo($st, $limit = 3) {
    $q = db()->prepare("SELECT s.id, s.pa_ref FROM songs s
        WHERE (:pl = '__all__' OR s.playlist = :pl) AND s.active = 1 AND s.blocked = 0
          AND (s.bpm IS NULL OR s.music_key IS NULL) AND s.pa_ref <> ''
          AND (s.forced_at IS NOT NULL OR s.must_play = 1
               OR EXISTS (SELECT 1 FROM votes v WHERE v.song_id = s.id)
               OR EXISTS (SELECT 1 FROM boosts b WHERE b.song_id = s.id))
        LIMIT " . max(1, (int)$limit));
    $q->execute([':pl' => $st['active_playlist']]);
    $out = [];
    foreach ($q->fetchAll() as $r) $out[] = ['id' => (int)$r['id'], 'pa_ref' => $r['pa_ref']];
    return $out;
}

// Whole-library analysis queue (NOT pool/vote filtered): every active song with a file ref that
// still lacks BPM or key. Powers the bridge's "analyse whole library" batch — returns the remaining
// count plus the next chunk to work on, so the job is resumable and auto-skips anything already done.
function analysis_pending($limit = 8) {
    $pdo = db();
    $where = "active = 1 AND pa_ref <> '' AND (bpm IS NULL OR music_key IS NULL)";
    $count = (int)$pdo->query("SELECT COUNT(*) FROM songs WHERE $where")->fetchColumn();
    $q = $pdo->prepare("SELECT id, pa_ref FROM songs WHERE $where ORDER BY id LIMIT " . max(1, (int)$limit));
    $q->execute();
    $songs = [];
    foreach ($q->fetchAll() as $r) $songs[] = ['id' => (int)$r['id'], 'pa_ref' => $r['pa_ref']];
    return ['pending' => $count, 'songs' => $songs];
}

// ---- Server-side self-backup (SQLite only) --------------------------------------------------
// Snapshots data/jukebox.sqlite into data/backups/ so the catalogue+analysis+events can be restored
// in place if the live DB is wiped/corrupted (it was, 2026-08-27). data/.htaccess already blocks the
// whole data/ dir from the web, so the backups aren't downloadable.
function backup_dir() {
    $c = cfg();
    if (($c['db_driver'] ?? 'sqlite') !== 'sqlite') return null;   // only meaningful for SQLite
    $dir = dirname($c['sqlite_path']) . '/backups';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return is_dir($dir) ? $dir : null;
}

// Take a consistent snapshot now (unless a recent one exists and $force is false). Never throws to
// the caller — a backup failing must never break a guest request. Returns a small status array.
function do_backup($force = false) {
    $dir = backup_dir();
    if (!$dir) return ['ok' => false, 'reason' => 'not_sqlite'];
    $existing = glob($dir . '/jukebox-*.sqlite') ?: [];
    $latest = 0;
    foreach ($existing as $f) $latest = max($latest, (int)@filemtime($f));
    if (!$force && $latest && (time() - $latest) < BACKUP_MIN_INTERVAL_HOURS * 3600)
        return ['ok' => true, 'skipped' => true, 'age_min' => (int)((time() - $latest) / 60)];
    $target = $dir . '/jukebox-' . gmdate('Ymd-His') . '.sqlite';
    while (file_exists($target)) $target = $dir . '/jukebox-' . gmdate('Ymd-His') . '-' . mt_rand(100, 999) . '.sqlite';
    try {
        $pdo = db();
        try {
            // VACUUM INTO writes a clean, consistent snapshot in a single statement (SQLite >= 3.27).
            $pdo->exec("VACUUM INTO " . $pdo->quote($target));
        } catch (Exception $e) {
            // Older SQLite: fold the WAL back into the main file, then copy it.
            try { $pdo->exec("PRAGMA wal_checkpoint(TRUNCATE)"); } catch (Exception $e2) {}
            if (!@copy(cfg()['sqlite_path'], $target)) return ['ok' => false, 'reason' => 'copy_failed'];
        }
    } catch (Exception $e) {
        error_log('jukebox do_backup: ' . $e->getMessage());
        return ['ok' => false, 'reason' => 'exception'];
    }
    // Prune to the last BACKUP_KEEP snapshots.
    $files = glob($dir . '/jukebox-*.sqlite') ?: [];
    sort($files);
    foreach (array_slice($files, 0, max(0, count($files) - BACKUP_KEEP)) as $old) @unlink($old);
    return ['ok' => true, 'file' => basename($target), 'bytes' => (int)@filesize($target)];
}

// Cheap opportunistic trigger for busy endpoints — the freshness check makes it a near-instant no-op
// almost every call, so the site self-backups roughly once per interval whenever it's being used.
function maybe_auto_backup() {
    try { do_backup(false); } catch (Exception $e) { error_log('jukebox maybe_auto_backup: ' . $e->getMessage()); }
}

// ---- Durable analysis cache ------------------------------------------------------------------
// BPM/key/energy analysis is expensive (hours on-device) and used to vanish whenever the main DB was
// recreated. This sidecar SQLite file lives alongside the main DB but is NEVER recreated by
// init_schema, so it survives a main-DB wipe; on the next catalogue upload the values are backfilled
// onto the fresh song rows (matched by normalised artist+title). Included in server backups too.
function acache() {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $c = cfg();
    if (($c['db_driver'] ?? 'sqlite') === 'mysql') {
        $pdo = db();   // MySQL persists across app resets; keep the cache table in the main DB
    } else {
        $path = preg_replace('/\.sqlite$/i', '.analysis.sqlite', $c['sqlite_path']);
        if ($path === $c['sqlite_path']) $path .= '.analysis';   // path had no .sqlite suffix
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS analysis_cache (
        k VARCHAR(255) PRIMARY KEY,
        bpm REAL, energy REAL, music_key VARCHAR(16),
        updated_at VARCHAR(32) NOT NULL
    )");
    return $pdo;
}

// Stable identity for matching analysis to a song across DB rebuilds / re-scans: normalised
// artist+title (lowercase, alphanumerics only). Same spirit as the filename-normalisation that
// matched the Mac batch to the server catalogue at 100%.
function analysis_key($title, $artist) {
    return preg_replace('/[^a-z0-9]/', '', strtolower((string)$artist . (string)$title));
}

function analysis_cache_put($title, $artist, $bpm, $energy, $key) {
    $k = analysis_key($title, $artist);
    if ($k === '') return;
    try {
        $pdo = acache();
        $u = $pdo->prepare("UPDATE analysis_cache SET bpm=?, energy=?, music_key=?, updated_at=? WHERE k=?");
        $u->execute([$bpm, $energy, $key, now_utc(), $k]);
        if ($u->rowCount() === 0) {
            try {
                $pdo->prepare("INSERT INTO analysis_cache (k,bpm,energy,music_key,updated_at) VALUES (?,?,?,?,?)")
                    ->execute([$k, $bpm, $energy, $key, now_utc()]);
            } catch (Exception $e) { /* race: another writer inserted the same key — fine */ }
        }
    } catch (Exception $e) { error_log('jukebox analysis_cache_put: ' . $e->getMessage()); }
}

function analysis_cache_del($title, $artist) {
    $k = analysis_key($title, $artist);
    if ($k === '') return;
    try { acache()->prepare("DELETE FROM analysis_cache WHERE k=?")->execute([$k]); }
    catch (Exception $e) { /* ignore */ }
}

// Store a bridge-analysed BPM + energy (+ optional musical key) for a song. bpm clamped to a sane
// range, energy to 0..1. A negative bpm resets all three columns to NULL so the song is re-analysed.
// When $key is null (older callers) the existing key is left untouched. Also mirrors into the durable
// analysis cache so the work survives a future DB rebuild.
function set_bpm($songId, $bpm, $energy, $key = null) {
    $pdo = db();
    $meta = $pdo->prepare("SELECT title, artist, music_key FROM songs WHERE id = ?");
    $meta->execute([(int)$songId]);
    $song = $meta->fetch();
    if ((float)$bpm < 0) {
        $pdo->prepare("UPDATE songs SET bpm = NULL, energy = NULL, music_key = NULL WHERE id = ?")->execute([(int)$songId]);
        if ($song) analysis_cache_del($song['title'], $song['artist']);
        return;
    }
    $bpm = max(0.0, min(300.0, (float)$bpm));
    $energy = max(0.0, min(1.0, (float)$energy));
    if ($key === null) {
        $pdo->prepare("UPDATE songs SET bpm = ?, energy = ? WHERE id = ?")->execute([$bpm, $energy, (int)$songId]);
        $storedKey = $song['music_key'] ?? null;
    } else {
        $key = mb_substr(trim((string)$key), 0, 16);
        $pdo->prepare("UPDATE songs SET bpm = ?, energy = ?, music_key = ? WHERE id = ?")
            ->execute([$bpm, $energy, $key, (int)$songId]);
        $storedKey = $key;
    }
    if ($song) analysis_cache_put($song['title'], $song['artist'], $bpm, $energy, $storedKey);
}

// How many songs are cued (have votes in play, or DJ-forced) in the active pool.
function cued_count($st) {
    $q = db()->prepare("SELECT COUNT(*) FROM songs s
        WHERE (:pl = '__all__' OR s.playlist = :pl) AND s.active = 1 AND s.blocked = 0
          AND (s.forced_at IS NOT NULL OR EXISTS (SELECT 1 FROM votes v WHERE v.song_id = s.id))");
    $q->execute([':pl' => $st['active_playlist']]);
    return (int)$q->fetchColumn();
}

// ---- Song bank: held songs never auto-play and are hidden from guests; the DJ taps one to play it next ----
function bank_songs() {
    $rows = [];
    foreach (db()->query("SELECT id, title, artist, pa_ref, forced_at, last_played_at FROM songs
                           WHERE held = 1 AND active = 1 ORDER BY artist COLLATE NOCASE, title COLLATE NOCASE")->fetchAll() as $r)
        $rows[] = ['id' => (int)$r['id'], 'title' => $r['title'], 'artist' => $r['artist'], 'pa_ref' => $r['pa_ref'],
                   'next' => $r['forced_at'] !== null, 'played' => $r['last_played_at'] !== null];
    return $rows;
}

function set_held($songId, $on) {
    db()->prepare("UPDATE songs SET held = ?, forced_at = CASE WHEN ? = 0 THEN NULL ELSE forced_at END WHERE id = ?")
        ->execute([$on ? 1 : 0, $on ? 1 : 0, (int)$songId]);
}

// "Play this next": one song at a time, so a newer tap replaces any earlier pending force.
// $songId 0 just cancels. Forced songs beat opening/must-play/votes in claim_next() and skip
// the pool and replay-cooldown filters, so it really is the next song.
function set_play_next($songId) {
    $pdo = db();
    $pdo->exec("UPDATE songs SET forced_at = NULL WHERE forced_at IS NOT NULL");
    if ($songId) $pdo->prepare("UPDATE songs SET forced_at = ? WHERE id = ? AND active = 1")->execute([now_utc(), (int)$songId]);
}

// Guest usage for the app's Live screen. Never allowed to break voting: callers swallow errors.
// ponytail: last_seen rewritten at most every 30 s per guest, so polling doesn't hammer SQLite.
function touch_guest($guest, $voted = false) {
    if ($guest === '') return;
    try {
        $pdo = db(); $now = now_utc();
        $pdo->prepare("INSERT OR IGNORE INTO guests (guest_id, first_seen, last_seen, votes) VALUES (?,?,?,0)")->execute([$guest, $now, $now]);
        if ($voted) $pdo->prepare("UPDATE guests SET votes = votes + 1, last_seen = ? WHERE guest_id = ?")->execute([$now, $guest]);
        else $pdo->prepare("UPDATE guests SET last_seen = ? WHERE guest_id = ? AND last_seen < ?")
                 ->execute([$now, $guest, gmdate('Y-m-d H:i:s', time() - 30)]);
    } catch (Exception $e) { error_log('touch_guest: ' . $e->getMessage()); }
}

function live_stats($st) {
    $pdo = db();
    $g = $pdo->query("SELECT COUNT(*) AS total, COALESCE(SUM(votes),0) AS votes,
                        SUM(CASE WHEN votes > 0 THEN 1 ELSE 0 END) AS voters FROM guests")->fetch();
    $on = $pdo->prepare("SELECT COUNT(*) FROM guests WHERE last_seen >= ?");
    $on->execute([gmdate('Y-m-d H:i:s', time() - 90)]);
    $voting = (int)$pdo->query("SELECT COUNT(DISTINCT v.guest_id) FROM votes v JOIN songs s ON s.id = v.song_id WHERE s.active = 1")->fetchColumn();
    return [
        'guests_total' => (int)$g['total'],          // phones that opened the page this event
        'guests_now' => (int)$on->fetchColumn(),     // seen in the last 90 s
        'voters_total' => (int)$g['voters'],         // guests who voted at least once
        'voting_now' => $voting,                     // guests with a vote still waiting in the queue
        'votes_total' => (int)$g['votes'],
        'songs_played' => (int)$pdo->query("SELECT COUNT(*) FROM songs WHERE last_played_at IS NOT NULL")->fetchColumn(),
        'requests_waiting' => cued_count($st),
    ];
}

// The waiting queue in play order: play-next first, then votes + boosts, then oldest vote.
// Shared by the app's Live queue and the guest "your pick is #4" view so the two never disagree.
// ponytail: approximate in Journey mode and around must-plays (those reshuffle at pick time);
// guests are told "about", which is honest enough for a party.
function queue_rows($st, $limit = 200) {
    $stmt = db()->prepare(
        "SELECT s.id, s.title, s.artist, s.forced_at,
           (SELECT COUNT(*) FROM votes v WHERE v.song_id = s.id) AS votes,
           (SELECT COUNT(*) FROM boosts b WHERE b.song_id = s.id) AS boosts,
           (SELECT MIN(created_at) FROM votes v WHERE v.song_id = s.id) AS first_vote
         FROM songs s
         WHERE s.active = 1 AND s.opening_order IS NULL AND (:np IS NULL OR s.id <> :np)
           AND (s.forced_at IS NOT NULL
                OR EXISTS (SELECT 1 FROM votes v WHERE v.song_id = s.id)
                OR EXISTS (SELECT 1 FROM boosts b WHERE b.song_id = s.id))
         ORDER BY (s.forced_at IS NOT NULL) DESC, (votes + " . BOOST_WEIGHT . " * boosts) DESC, first_vote ASC
         LIMIT " . (int)$limit);
    $stmt->execute([':np' => $st['now_playing_song_id']]);
    return $stmt->fetchAll();
}

// song_id => [pos, eta minutes] for every waiting song. Unplayed opening songs go first.
// Song length = average gap between recent picks (play_log), 3.5 min until there's history.
function queue_eta($st) {
    $pdo = db();
    $ahead = (int)$pdo->query("SELECT COUNT(*) FROM songs WHERE opening_order IS NOT NULL
                                 AND last_played_at IS NULL AND active = 1")->fetchColumn();
    $t = $pdo->query("SELECT claimed_at FROM play_log ORDER BY id DESC LIMIT 11")->fetchAll(PDO::FETCH_COLUMN);
    $gaps = [];
    for ($i = 0; $i + 1 < count($t); $i++) {
        $g = (strtotime($t[$i] . ' UTC') - strtotime($t[$i + 1] . ' UTC')) / 60;
        if ($g >= 1.5 && $g <= 8) $gaps[] = $g;   // ignore skips and long pauses
    }
    $avg = $gaps ? array_sum($gaps) / count($gaps) : 3.5;
    $left = $t ? $avg - (time() - strtotime($t[0] . ' UTC')) / 60 : $avg;   // rest of the current song
    $left = max(0.5, min($avg, $left));
    $out = [];
    foreach (queue_rows($st) as $i => $r) {
        $pos = $ahead + $i + 1;
        $out[(int)$r['id']] = ['pos' => $pos, 'eta' => (int)round($left + ($pos - 1) * $avg)];
    }
    return $out;
}

// The songs this guest is waiting on, soonest first (whatever they've searched for).
function guest_picks($st, $guest) {
    if ($guest === '') return [];
    $q = db()->prepare("SELECT s.id, s.title, s.artist FROM votes v JOIN songs s ON s.id = v.song_id WHERE v.guest_id = ?");
    $q->execute([$guest]);
    $eta = queue_eta($st);
    $out = [];
    foreach ($q->fetchAll() as $r) {
        $e = $eta[(int)$r['id']] ?? null;
        if (!$e) continue;   // playing now / cooling down
        $out[] = ['id' => (int)$r['id'], 'title' => $r['title'], 'artist' => $r['artist']] + $e;
    }
    usort($out, fn($a, $b) => $a['pos'] <=> $b['pos']);
    return $out;
}

// ---- Song chips: quick filters on the guest page so nobody has to know what to type ----
// ponytail: line/slow dances are hand-picked title lists (BPM analysis can't tell a ballad from a
// double-time stomp); edit them here. Decades come from the "(2003)" in each file name.
const CHIP_LINE = ['kiss this', 'chattahoochee', 'save a horse', 'achy breaky heart', 'boys round here',
    'boot scootin boogie', 'brand new man', 'neon moon', 'redneck woman', 'sold', 'footloose',
    'blame it on your heart', 'body like a back road', 'any man of mine', 'man i feel like a woman',
    'copperhead road', 'fishin in the dark', 'elvira', 'i like it i love it', 'indian outlaw',
    'shouldve been a cowboy', 'honky tonk badonkadonk', 'fancy like', 'chicken fried', 'gone country',
    'old town road', 'watermelon crawl', 'cotton eye joe', 'country girl shake it for me',
    'good time', 'little bitty', 'swingin', 'rock this country', 'mercury blues', 'friends in low places'];
const CHIP_SLOW = ['in case you didnt know', 'lady', 'tennessee whiskey', '10000 hours', 'always gonna be',
    'speechless', 'cowboy take me away', 'breathe', 'holy', 'the good ones', 'i cross my heart', 'wanted',
    'i love the way you love me', 'i swear', 'head over boots', 'heaven', 'i will always love you',
    'islands in the stream', 'amazed', 'beautiful crazy', 'forever and ever amen', 'bless the broken road',
    'my wish', 'from this moment on', 'youre still the one', 'stand by your man', 'die a happy man',
    'its your love', 'remember when', 'then', 'when you say nothing at all', 'could i have this dance'];

function chip_title($t) {   // "Boot Scootin' Boogie (Album Version)" -> "boot scootin boogie"
    $t = preg_replace('/\s*[\(\[].*?[\)\]]/', '', $t);
    $t = str_replace(["'", '’', '‘'], '', strtolower($t));
    return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]/', ' ', $t)));
}

// song id => list of chip ids, for every song in the active pool.
function song_chips($st) {
    $line = array_flip(CHIP_LINE); $slow = array_flip(CHIP_SLOW);
    $q = db()->prepare("SELECT id, title, pa_ref FROM songs WHERE active = 1 AND held = 0 AND opening_order IS NULL
                          AND (:pl = '__all__' OR playlist = :pl)");
    $q->execute([':pl' => $st['active_playlist']]);
    $out = [];
    foreach ($q->fetchAll() as $r) {
        $c = [];
        $t = chip_title($r['title']);
        if (isset($line[$t])) $c[] = 'line';
        if (isset($slow[$t])) $c[] = 'slow';
        if (preg_match('/\((\d{4})\)\.\w+$/', rawurldecode((string)$r['pa_ref']), $m)) {
            $y = (int)$m[1];
            $c[] = $y >= 2020 ? '2020s' : ($y >= 2010 ? '2010s' : ($y >= 2000 ? '2000s' : ($y >= 1990 ? '90s' : 'classics')));
        }
        $out[(int)$r['id']] = $c;
    }
    return $out;
}

const CHIPS = ['popular' => 'Popular now', 'line' => 'Line dances', 'slow' => 'Slow dances',
               '2020s' => '2020s', '2010s' => '2010s', '2000s' => '2000s', '90s' => '90s', 'classics' => 'Classics'];

// Chips worth showing for this pool (a Disco night has no line dances), in display order.
function available_chips($tags) {
    $have = [];
    if (db()->query("SELECT 1 FROM votes v JOIN songs s ON s.id = v.song_id WHERE s.active = 1 AND s.held = 0 LIMIT 1")->fetchColumn())
        $have['popular'] = true;   // only once someone's voted
    foreach ($tags as $c) foreach ($c as $x) $have[$x] = true;
    $out = [];
    foreach (CHIPS as $id => $label) if (isset($have[$id])) $out[] = ['id' => $id, 'label' => $label];
    return $out;
}
