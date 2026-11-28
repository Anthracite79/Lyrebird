<?php
// Host admin page: event name, active pool (a Poweramp folder or party mode), catalogue, settings, kill switches.
require __DIR__ . '/lib.php';
session_start();

const PARTY = '__all__';   // active_playlist value meaning "all folders"
$method = $_SERVER['REQUEST_METHOD'];
$err = '';

// Distinct folder names present in the catalogue (uploaded by the phone bridge, or manually).
function folders() {
    return db()->query("SELECT DISTINCT playlist FROM songs WHERE active = 1 ORDER BY playlist")
        ->fetchAll(PDO::FETCH_COLUMN);
}
function pool_label($v) { return $v === PARTY ? 'All folders (party mode)' : $v; }

// --- login ---
if ($method === 'POST' && ($_POST['action'] ?? '') === 'login') {
    if (hash_equals((string)cfg()['admin_password'], (string)($_POST['password'] ?? ''))) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['token'] = bin2hex(random_bytes(16));
    } else {
        $err = 'Wrong password.';
    }
}
if (($_GET['logout'] ?? '') === '1') { session_destroy(); header('Location: admin.php'); exit; }

$authed = !empty($_SESSION['admin']);
if ($authed && empty($_SESSION['token'])) $_SESSION['token'] = bin2hex(random_bytes(16));

function parse_catalogue($text) {
    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = strpos($line, "\t") !== false ? explode("\t", $line) : explode(',', $line);
        $title = trim($parts[0] ?? '');
        if ($title === '') continue;
        $out[] = [$title, trim($parts[1] ?? ''), trim($parts[2] ?? '')];
    }
    return $out;
}

// --- authed, state-changing actions (CSRF-checked, then redirect) ---
if ($authed && $method === 'POST' && ($_POST['action'] ?? '') !== 'login') {
    if (!hash_equals((string)($_SESSION['token'] ?? ''), (string)($_POST['token'] ?? ''))) {
        http_response_code(403); exit('Bad CSRF token.');
    }
    $pdo = db();
    $action = $_POST['action'] ?? '';
    $flash = '';

    if ($action === 'save_event') {
        $pdo->prepare("UPDATE settings SET event_name = ? WHERE id = 1")
            ->execute([mb_substr(trim($_POST['event_name'] ?? ''), 0, 120)]);
        $flash = 'Event name saved.';
    } elseif ($action === 'set_playlist') {
        $pl = $_POST['active_playlist'] ?? PARTY;
        if ($pl !== PARTY && !in_array($pl, folders(), true)) $pl = PARTY;
        $pdo->prepare("UPDATE settings SET active_playlist = ? WHERE id = 1")->execute([$pl]);
        $flash = 'Now live: ' . pool_label($pl) . '.';
    } elseif ($action === 'save_settings') {
        $lead = max(0, min(300, (int)($_POST['crossfade_lead_seconds'] ?? 60)));
        $cool = max(0, min(100000, (int)($_POST['replay_cooldown_minutes'] ?? 90)));
        $pdo->prepare("UPDATE settings SET crossfade_lead_seconds = ?, replay_cooldown_minutes = ? WHERE id = 1")
            ->execute([$lead, $cool]);
        $flash = 'Settings saved.';
    } elseif ($action === 'upload') {
        $pl = trim($_POST['folder'] ?? '');
        if ($pl !== '' && $pl !== PARTY) {
            $songs = parse_catalogue($_POST['catalogue'] ?? '');
            $pdo->beginTransaction();
            $ids = $pdo->prepare("SELECT id FROM songs WHERE playlist = ?");
            $ids->execute([$pl]);
            foreach ($ids->fetchAll() as $row) {
                $pdo->prepare("DELETE FROM votes WHERE song_id = ?")->execute([$row['id']]);
            }
            $pdo->prepare("DELETE FROM songs WHERE playlist = ?")->execute([$pl]);
            $ins = $pdo->prepare("INSERT INTO songs (playlist, title, artist, pa_ref, search_blob, created_at)
                                  VALUES (?,?,?,?,?,?)");
            $now = now_utc();
            foreach ($songs as $s) {
                $ins->execute([mb_substr($pl, 0, 120), mb_substr($s[0], 0, 255), mb_substr($s[1], 0, 255),
                               mb_substr($s[2], 0, 1024), search_blob($s[0], $s[1]), $now]);
            }
            $pdo->commit();
            $flash = count($songs) . ' songs loaded into folder "' . $pl . '".';
        } else {
            $flash = 'Enter a folder name first.';
        }
    } elseif ($action === 'pause') {
        $pdo->query("UPDATE settings SET paused = 1 - paused WHERE id = 1");
        $flash = 'Pause toggled.';
    } elseif ($action === 'skip') {
        // ponytail: the phone owns playback — to skip the audio *now*, also skip in Poweramp.
        $pdo->query("UPDATE settings SET now_playing_song_id = NULL WHERE id = 1");
        $flash = 'Current track cleared from rotation.';
    } elseif ($action === 'reset') {
        // Fresh event, same music library.
        $pdo->query("DELETE FROM votes");
        $pdo->query("DELETE FROM messages");
        $pdo->query("UPDATE songs SET last_played_at = NULL, play_count = 0, forced_at = NULL, blocked = 0");
        $pdo->query("UPDATE settings SET now_playing_song_id = NULL, now_playing_since = NULL, paused = 0 WHERE id = 1");
        $flash = 'Event reset — votes, shout-outs and play history cleared.';
    } elseif ($action === 'wipe') {
        // Nuke everything, including the song catalogue — a truly blank slate.
        $pdo->query("DELETE FROM votes");
        $pdo->query("DELETE FROM messages");
        $pdo->query("DELETE FROM songs");
        $pdo->query("UPDATE settings SET now_playing_song_id = NULL, now_playing_since = NULL, paused = 0, active_playlist = '__all__' WHERE id = 1");
        $flash = 'Everything wiped — catalogue is empty. Re-import from the bridge app.';
    } elseif ($action === 'play_next') {
        $pdo->prepare("UPDATE songs SET forced_at = ?, blocked = 0 WHERE id = ?")->execute([now_utc(), (int)($_POST['song_id'] ?? 0)]);
        $flash = 'Queued to play next.';
    } elseif ($action === 'block') {
        $pdo->prepare("UPDATE songs SET blocked = 1, forced_at = NULL WHERE id = ?")->execute([(int)($_POST['song_id'] ?? 0)]);
        $pdo->prepare("DELETE FROM votes WHERE song_id = ?")->execute([(int)($_POST['song_id'] ?? 0)]);
        $flash = 'Song blocked for tonight.';
    } elseif ($action === 'unblock') {
        $pdo->prepare("UPDATE songs SET blocked = 0 WHERE id = ?")->execute([(int)($_POST['song_id'] ?? 0)]);
        $flash = 'Song unblocked.';
    } elseif ($action === 'tts') {
        $pdo->query("UPDATE settings SET tts_enabled = 1 - tts_enabled WHERE id = 1");
        $flash = 'Read shout-outs aloud toggled.';
    }
    $_SESSION['flash'] = $flash;
    header('Location: admin.php'); exit;
}

// --- gather display data ---
$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
if ($authed) {
    $st = settings();
    $folderList = folders();
    $counts = [];
    foreach (db()->query("SELECT playlist, COUNT(*) c FROM songs WHERE active = 1 GROUP BY playlist") as $r) {
        $counts[$r['playlist']] = (int)$r['c'];
    }
    $totalSongs = array_sum($counts);
    $totalVotes = (int)db()->query("SELECT COUNT(*) FROM votes")->fetchColumn();
    $npTitle = '—';
    if ($st['now_playing_song_id']) {
        $s = db()->prepare("SELECT title, artist FROM songs WHERE id = ?");
        $s->execute([$st['now_playing_song_id']]);
        if ($r = $s->fetch()) $npTitle = $r['title'] . ' — ' . $r['artist'];
    }
    $phoneOnline = $st['phone_seen_at'] && (strtotime($st['phone_seen_at'] . ' UTC') > time() - 45);

    // DJ song search
    $find = trim($_GET['find'] ?? '');
    $results = [];
    if ($find !== '') {
        $params = [];
        $where = "1=1";
        foreach (explode(' ', search_blob($find, '')) as $i => $w) {
            if ($w === '') continue;
            $where .= " AND search_blob LIKE :q$i";
            $params[":q$i"] = "%$w%";
        }
        $q = db()->prepare("SELECT id, title, artist, playlist, blocked FROM songs WHERE $where ORDER BY title LIMIT 25");
        $q->execute($params);
        $results = $q->fetchAll();
    }
}
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
$tok = $_SESSION['token'] ?? '';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Jukebox Admin</title>
<style>
  :root { --bg:#1a1613; --card:#252019; --ink:#f3ece0; --muted:#a89a86; --amber:#e0a340; --line:#3a3229; --danger:#c0523f; }
  * { box-sizing:border-box; }
  body { margin:0; font:16px/1.5 system-ui,sans-serif; background:var(--bg); color:var(--ink); }
  .wrap { max-width:760px; margin:0 auto; padding:24px 18px 80px; }
  h1 { font-size:1.5rem; margin:0 0 4px; }
  h2 { font-size:1.05rem; margin:0 0 12px; color:var(--amber); letter-spacing:.02em; }
  .sub { color:var(--muted); margin:0 0 24px; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:18px; margin:0 0 16px; }
  label { display:block; font-size:.85rem; color:var(--muted); margin:0 0 4px; }
  input[type=text], input[type=password], input[type=number], textarea, select {
    width:100%; padding:11px 12px; background:#1c1813; border:1px solid var(--line);
    border-radius:8px; color:var(--ink); font:inherit; }
  textarea { min-height:150px; resize:vertical; font-family:ui-monospace,monospace; font-size:.85rem; }
  button, .btn { cursor:pointer; border:none; border-radius:8px; padding:11px 16px; font:inherit;
    font-weight:600; background:var(--amber); color:#1a1613; }
  button.ghost { background:transparent; border:1px solid var(--line); color:var(--ink); }
  button.danger { background:var(--danger); color:#fff; }
  .row { display:flex; gap:10px; flex-wrap:wrap; align-items:end; }
  .row > * { flex:1; min-width:120px; }
  .stats { display:flex; gap:18px; flex-wrap:wrap; color:var(--muted); font-size:.9rem; }
  .stats b { color:var(--ink); }
  .flash { background:#2e3a24; border:1px solid #4a5c38; color:#d6ecc0; padding:10px 14px; border-radius:8px; margin:0 0 16px; }
  .err { color:#f0a08e; margin:8px 0 0; }
  .dot { display:inline-block; width:9px; height:9px; border-radius:50%; vertical-align:middle; }
  .on { background:#6fbf5a; } .off { background:#8a7f6f; }
  .mt { margin-top:12px; }
  a { color:var(--amber); }
  small.hint { color:var(--muted); display:block; margin-top:6px; font-size:.8rem; }
  code { background:#1c1813; padding:1px 5px; border-radius:4px; }
</style>
</head>
<body>
<div class="wrap">
<?php if (!$authed): ?>
  <h1>Jukebox Admin</h1>
  <p class="sub">Enter the admin password.</p>
  <div class="card">
    <form method="post">
      <input type="hidden" name="action" value="login">
      <label>Password</label>
      <input type="password" name="password" autofocus>
      <div class="mt"><button type="submit">Sign in</button></div>
      <?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
    </form>
  </div>
<?php else: ?>
  <h1>Jukebox Admin</h1>
  <p class="sub">
    <span class="dot <?= $phoneOnline ? 'on' : 'off' ?>"></span>
    Jukebox phone <?= $phoneOnline ? 'connected' : 'not seen recently' ?>
    &nbsp;·&nbsp; <a href="admin.php?logout=1">Log out</a>
  </p>

  <?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>

  <div class="card">
    <div class="stats">
      <span>Now playing: <b><?= h($npTitle) ?></b></span>
      <span>Live pool: <b><?= h(pool_label($st['active_playlist'])) ?></b></span>
      <span>Songs: <b><?= $totalSongs ?></b></span>
      <span>Votes: <b><?= $totalVotes ?></b></span>
      <span>Status: <b><?= $st['paused'] ? 'PAUSED' : 'Open' ?></b></span>
    </div>
  </div>

  <div class="card">
    <h2>Event</h2>
    <form method="post">
      <input type="hidden" name="token" value="<?= h($tok) ?>">
      <input type="hidden" name="action" value="save_event">
      <label>Event name (shown to guests)</label>
      <div class="row">
        <input type="text" name="event_name" value="<?= h($st['event_name']) ?>" placeholder="e.g. Alex &amp; Sam's Wedding" style="flex:3;">
        <button type="submit" style="flex:0 0 auto;">Save</button>
      </div>
    </form>
  </div>

  <div class="card">
    <h2>What can guests choose from?</h2>
    <small class="hint">Pick one Poweramp folder for a themed night, or <b>party mode</b> (all folders, all genres) for a wedding.</small>
    <?php if (!$folderList): ?>
      <p class="mt" style="color:var(--muted)">No songs yet. Import your Poweramp folders from the bridge app, or add one manually below.</p>
    <?php endif; ?>
    <form method="post" class="row mt">
      <input type="hidden" name="token" value="<?= h($tok) ?>">
      <input type="hidden" name="action" value="set_playlist">
      <select name="active_playlist" style="flex:3;">
        <option value="<?= PARTY ?>" <?= $st['active_playlist'] === PARTY ? 'selected' : '' ?>>
          ★ All folders (party mode) — <?= $totalSongs ?> songs
        </option>
        <?php foreach ($folderList as $f): ?>
          <option value="<?= h($f) ?>" <?= $st['active_playlist'] === $f ? 'selected' : '' ?>>
            <?= h($f) ?> (<?= $counts[$f] ?? 0 ?> songs)
          </option>
        <?php endforeach; ?>
      </select>
      <button type="submit" style="flex:0 0 auto;">Set live</button>
    </form>
  </div>

  <div class="card">
    <h2>Catalogue</h2>
    <small class="hint">Normally the <b>bridge app imports every Poweramp folder automatically</b>. Use this only to add or replace a folder by hand — one song per line: <code>Title, Artist, pa_ref</code> (comma or tab separated). Replaces that folder.</small>
    <form method="post" style="margin-top:14px;">
      <input type="hidden" name="token" value="<?= h($tok) ?>">
      <input type="hidden" name="action" value="upload">
      <label>Folder name</label>
      <input type="text" name="folder" placeholder="e.g. Country Music">
      <label class="mt">Songs</label>
      <textarea name="catalogue" placeholder="Take Me Home, Country Roads, John Denver&#10;Jolene, Dolly Parton"></textarea>
      <div class="mt"><button type="submit" class="ghost">Replace folder</button></div>
    </form>
  </div>

  <div class="card">
    <h2>Playback settings</h2>
    <form method="post">
      <input type="hidden" name="token" value="<?= h($tok) ?>">
      <input type="hidden" name="action" value="save_settings">
      <div class="row">
        <div>
          <label>Crossfade lead (seconds)</label>
          <input type="number" name="crossfade_lead_seconds" min="0" max="120" value="<?= (int)$st['crossfade_lead_seconds'] ?>">
          <small class="hint">Set this to match your Poweramp crossfade length (e.g. 10). Bigger = songs cut shorter before the end.</small>
        </div>
        <div>
          <label>Replay cooldown (minutes, big = never)</label>
          <input type="number" name="replay_cooldown_minutes" min="0" max="100000" value="<?= (int)$st['replay_cooldown_minutes'] ?>">
        </div>
      </div>
      <div class="mt"><button type="submit">Save settings</button></div>
    </form>
  </div>

  <div class="card">
    <h2>DJ — find a song</h2>
    <small class="hint">Queue a track to <b>play next</b> (e.g. the first dance) or <b>block</b> one for the night.</small>
    <form method="get" class="row mt">
      <input type="text" name="find" value="<?= h($find) ?>" placeholder="search title or artist" style="flex:3;">
      <button type="submit" style="flex:0 0 auto;">Search</button>
    </form>
    <?php foreach ($results as $r): ?>
      <div class="row" style="align-items:center; border-top:1px solid var(--line); padding-top:10px; margin-top:10px;">
        <div style="flex:3; min-width:160px;">
          <b><?= h($r['title']) ?></b> — <?= h($r['artist']) ?>
          <span style="color:var(--muted); font-size:.8rem;">· <?= h($r['playlist']) ?></span>
          <?php if ($r['blocked']): ?><span style="color:var(--danger);">· BLOCKED</span><?php endif; ?>
        </div>
        <form method="post" style="flex:0 0 auto;"><input type="hidden" name="token" value="<?= h($tok) ?>">
          <input type="hidden" name="action" value="play_next"><input type="hidden" name="song_id" value="<?= (int)$r['id'] ?>">
          <button type="submit">Play next</button></form>
        <form method="post" style="flex:0 0 auto;"><input type="hidden" name="token" value="<?= h($tok) ?>">
          <input type="hidden" name="action" value="<?= $r['blocked'] ? 'unblock' : 'block' ?>"><input type="hidden" name="song_id" value="<?= (int)$r['id'] ?>">
          <button type="submit" class="ghost"><?= $r['blocked'] ? 'Unblock' : 'Block' ?></button></form>
      </div>
    <?php endforeach; ?>
    <?php if ($find !== '' && !$results): ?><p style="color:var(--muted)" class="mt">No matches.</p><?php endif; ?>
  </div>

  <div class="card">
    <h2>Controls</h2>
    <p class="sub" style="margin:0 0 12px;"><a href="display.php" target="_blank">↗ Open the TV / projector display screen</a></p>
    <div class="row">
      <form method="post"><input type="hidden" name="token" value="<?= h($tok) ?>"><input type="hidden" name="action" value="pause">
        <button type="submit" class="ghost"><?= $st['paused'] ? 'Resume voting' : 'Pause voting' ?></button></form>
      <form method="post"><input type="hidden" name="token" value="<?= h($tok) ?>"><input type="hidden" name="action" value="tts">
        <button type="submit" class="ghost"><?= $st['tts_enabled'] ? '🔊 Read-aloud: ON' : '🔇 Read-aloud: OFF' ?></button></form>
      <form method="post"><input type="hidden" name="token" value="<?= h($tok) ?>"><input type="hidden" name="action" value="skip">
        <button type="submit" class="ghost">Clear current track</button></form>
      <form method="post" onsubmit="return confirm('Clear votes, shout-outs and play history for a fresh event? (Keeps the song library.)');">
        <input type="hidden" name="token" value="<?= h($tok) ?>"><input type="hidden" name="action" value="reset">
        <button type="submit" class="danger">Reset for new event</button></form>
      <form method="post" onsubmit="return confirm('WIPE EVERYTHING including the song catalogue? You will need to re-import from the bridge.');">
        <input type="hidden" name="token" value="<?= h($tok) ?>"><input type="hidden" name="action" value="wipe">
        <button type="submit" class="danger">Full wipe</button></form>
    </div>
  </div>
<?php endif; ?>
</div>
</body>
</html>
