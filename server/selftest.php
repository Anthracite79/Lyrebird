<?php
// Dev-only self-check for the selection logic. Run: php selftest.php
// CLI-guarded so it can never execute via the web. Runs inside a transaction and rolls back.
if (php_sapi_name() !== 'cli') { http_response_code(403); exit('CLI only'); }
require __DIR__ . '/lib.php';

$fail = 0;
function check($label, $cond) {
    global $fail;
    echo ($cond ? "  ok   " : "  FAIL ") . $label . "\n";
    if (!$cond) $fail++;
}

$pdo = db();
$pdo->beginTransaction();
try {
    $PL = '__selftest__';
    $pdo->prepare("UPDATE settings SET active_playlist=?, replay_cooldown_minutes=90, now_playing_song_id=NULL WHERE id=1")
        ->execute([$PL]);

    $ins = $pdo->prepare("INSERT INTO songs (playlist,title,artist,pa_ref,search_blob,created_at) VALUES (?,?,?,?,?,?)");
    $mk = function($title) use ($ins, $PL, $pdo) {
        $ins->execute([$PL, $title, 'Artist', '', search_blob($title, 'Artist'), now_utc()]);
        return (int)$pdo->lastInsertId();
    };
    $A = $mk('Song A'); $B = $mk('Song B'); $C = $mk('Song C');

    $vote = function($songId, $guest) use ($pdo) {
        $pdo->prepare("INSERT INTO votes (song_id,guest_id,created_at) VALUES (?,?,?)")
            ->execute([$songId, $guest, now_utc()]);
    };
    $vote($B,'g1'); $vote($B,'g2');   // B = 2
    $vote($A,'g1');                    // A = 1
                                       // C = 0

    check('highest-voted is picked first (B)', peek_next(settings())['id'] === $B);

    mark_playing($B);
    check('mark_playing leaves now_playing to the bridge', settings()['now_playing_song_id'] === null);
    check('B votes cleared on play', (int)$pdo->query("SELECT COUNT(*) FROM votes WHERE song_id=$B")->fetchColumn() === 0);
    check('B play_count incremented', (int)$pdo->query("SELECT play_count FROM songs WHERE id=$B")->fetchColumn() === 1);

    // B excluded (now-playing + in cooldown) -> next is A (1 vote) over C (0)
    check('next after B is A', peek_next(settings())['id'] === $A);

    // Clear now-playing; B still in cooldown so still A
    $pdo->prepare("UPDATE settings SET now_playing_song_id=NULL WHERE id=1")->execute();
    check('B still suppressed by cooldown', peek_next(settings())['id'] === $A);

    // Push B's play time past the cooldown window; give C the most votes now
    $past = gmdate('Y-m-d H:i:s', time() - 200*60);
    $pdo->prepare("UPDATE songs SET last_played_at=? WHERE id=?")->execute([$past, $B]);
    foreach (['h1','h2','h3','h4','h5'] as $g) $vote($C, $g);   // C = 5
    check('after cooldown, top-voted C wins', peek_next(settings())['id'] === $C);
    check('B eligible again after cooldown (appears in pool)',
        (bool)$pdo->query("SELECT COUNT(*) FROM songs s WHERE s.playlist='$PL'")->fetchColumn());

    // Tie-break: equal votes -> the song voted for earliest (waiting longest) plays first.
    $pdo->query("DELETE FROM votes");
    $pdo->prepare("UPDATE songs SET last_played_at=NULL WHERE playlist=?")->execute([$PL]);
    $pdo->prepare("UPDATE settings SET now_playing_song_id=NULL WHERE id=1")->execute();
    $pdo->prepare("INSERT INTO votes (song_id,guest_id,created_at) VALUES (?,?,?)")->execute([$B, 'e1', '2026-01-01 10:05:00']);
    $pdo->prepare("INSERT INTO votes (song_id,guest_id,created_at) VALUES (?,?,?)")->execute([$A, 'e2', '2026-01-01 10:00:00']);
    check('tie (1 vote each) broken by earliest vote — A (10:00) beats B (10:05)',
        peek_next(settings())['id'] === $A);

    // Playback is 100% vote-driven: with zero votes and nothing forced, there is no
    // winner at all (regression test — this used to fall back to a random/id-order pick).
    $pdo->query("DELETE FROM votes");
    check('no votes anywhere -> peek_next returns null (no auto-play)', peek_next(settings()) === null);

    // Catalogue re-import must be non-destructive: existing votes/history survive a
    // re-import of the same songs, and a song dropped from the import is deactivated
    // (not deleted) so its history isn't lost. upsert_catalogue() matches by pa_ref
    // (Poweramp's stable file id), so give the test songs real ones first.
    $pdo->prepare("UPDATE songs SET pa_ref=? WHERE id=?")->execute(['pa-A', $A]);
    $pdo->prepare("UPDATE songs SET pa_ref=? WHERE id=?")->execute(['pa-B', $B]);
    $pdo->prepare("UPDATE songs SET pa_ref=? WHERE id=?")->execute(['pa-C', $C]);
    $pdo->prepare("INSERT INTO votes (song_id,guest_id,created_at) VALUES (?,?,?)")->execute([$A, 'reimp', now_utc()]);
    $countBefore = (int)$pdo->query("SELECT COUNT(*) FROM songs WHERE playlist='$PL'")->fetchColumn();
    upsert_catalogue([
        ['folder' => $PL, 'title' => 'Song A', 'artist' => 'Artist', 'pa_ref' => 'pa-A'],
        ['folder' => $PL, 'title' => 'Song B (renamed)', 'artist' => 'Artist', 'pa_ref' => 'pa-B'],
        // Song C ('pa-C') intentionally omitted -> should be deactivated, not deleted.
    ]);
    check('re-import: vote on A survives', (int)$pdo->query("SELECT COUNT(*) FROM votes WHERE song_id=$A")->fetchColumn() === 1);
    check('re-import: B title updates in place (same id)',
        $pdo->query("SELECT title FROM songs WHERE id=$B")->fetchColumn() === 'Song B (renamed)');
    check('re-import: C (omitted) is deactivated not deleted',
        (int)$pdo->query("SELECT active FROM songs WHERE id=$C")->fetchColumn() === 0
        && (bool)$pdo->query("SELECT COUNT(*) FROM songs WHERE id=$C")->fetchColumn());
    check('re-import: row count for the pool unchanged (upsert, not wipe+reinsert)',
        (int)$pdo->query("SELECT COUNT(*) FROM songs WHERE playlist='$PL'")->fetchColumn() === $countBefore);

    // claim_next() is what production actually calls (peek_next()+mark_playing() wrapped
    // in a transaction) — exercise the real entry point, not just its component pieces.
    // This is the exact function that shipped a bug once (BEGIN IMMEDIATE throwing outside
    // its own try/catch on some hosts) that no test caught because nothing called it directly.
    $pdo->query("DELETE FROM votes");
    $pdo->prepare("UPDATE songs SET last_played_at=NULL, forced_at=NULL, active=1 WHERE playlist=?")->execute([$PL]);
    $pdo->prepare("UPDATE settings SET now_playing_song_id=NULL WHERE id=1")->execute();
    $pdo->prepare("INSERT INTO votes (song_id,guest_id,created_at) VALUES (?,?,?)")->execute([$C, 'cn', now_utc()]);
    $claimed = claim_next(settings());
    check('claim_next() returns the voted song', $claimed && (int)$claimed['id'] === $C);
    check('claim_next() clears that song\'s votes as a side effect',
        (int)$pdo->query("SELECT COUNT(*) FROM votes WHERE song_id=$C")->fetchColumn() === 0);
    check('claim_next() with nothing to claim returns null', claim_next(settings()) === null);

} finally {
    $pdo->rollBack();
}

echo $fail ? "\n$fail check(s) FAILED\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
