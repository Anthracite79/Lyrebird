<?php
// Self-check for Journey Mode selection (pick_next_journey): spacing, build-arc, forced override.
// Runs against a throwaway SQLite DB via the JUKEBOX_SQLITE env seam. Run: php test_journey.php
$tmp = sys_get_temp_dir() . '/journey_test_' . getmypid() . '.sqlite';
@unlink($tmp);
putenv("JUKEBOX_SQLITE=$tmp");
require __DIR__ . '/lib.php';

function ok($cond, $msg) { echo ($cond ? "  ok  " : " FAIL ") . $msg . "\n"; if (!$cond) { global $fail; $fail = true; } }

$pdo = db();  // triggers init_schema on the temp DB
// Seed: 12 songs, vote counts 12,11,...,1 (distinct scores; Tier 1 = top 3 of 12).
$ins = $pdo->prepare("INSERT INTO songs (playlist,title,artist,pa_ref,active,created_at) VALUES ('p',?,?,?,1,?)");
for ($i = 1; $i <= 12; $i++) $ins->execute(["S$i", "A$i", "ref$i", now_utc()]);
$vote = $pdo->prepare("INSERT INTO votes (song_id,guest_id,created_at) VALUES (?,?,?)");
for ($id = 1; $id <= 12; $id++)
    for ($v = 0; $v < 13 - $id; $v++) $vote->execute([$id, "g{$id}_{$v}", now_utc()]);

$pdo->exec("UPDATE settings SET queue_mode='journey', active_playlist='__all__', replay_cooldown_minutes=0");
$st = settings();

$sample = pick_next_journey($st);
ok($sample !== null, "picks a song from a voted field");

// --- Spacing: two Tier-1 hits never land back-to-back (at full release) ---
$pdo->exec("DELETE FROM play_log");
for ($i = 0; $i < JOURNEY_BUILD_PLAYS; $i++) log_play(99, 0);  // progress=1 => peakChance=MAX
$seq = [];
for ($n = 0; $n < 60; $n++) {
    $pdo->exec("UPDATE songs SET last_played_at=NULL");   // keep whole field eligible
    $s = pick_next_journey($st);
    if (!$s) break;
    $seq[] = (int)$s['tier'];
    log_play($s['id'], (int)$s['tier']);
    if ($pdo->query("SELECT COUNT(*) FROM play_log")->fetchColumn() < JOURNEY_BUILD_PLAYS) log_play(99, 0);
}
$backToBack = 0;
for ($i = 1; $i < count($seq); $i++) if ($seq[$i] === 1 && $seq[$i-1] === 1) $backToBack++;
ok($backToBack === 0, "no two Tier-1 hits back-to-back over " . count($seq) . " picks (found $backToBack)");
ok(in_array(1, $seq, true), "Tier-1 hits DO get played at peak (arc releases them)");

// --- Build arc: early in the night, hits are mostly held back ---
$trials = 400;
$earlyTier1 = 0;
for ($n = 0; $n < $trials; $n++) {
    $pdo->exec("DELETE FROM play_log");            // progress=0 => peakChance=MIN
    $pdo->exec("UPDATE songs SET last_played_at=NULL");
    $s = pick_next_journey($st);
    if ((int)$s['tier'] === 1) $earlyTier1++;
}
$earlyRate = $earlyTier1 / $trials;
ok($earlyRate < 0.35, sprintf("early-night Tier-1 rate is low: %.0f%% (held back)", $earlyRate * 100));

// --- Late in the night, hits release far more often than early ---
$lateTier1 = 0;
for ($n = 0; $n < $trials; $n++) {
    $pdo->exec("DELETE FROM play_log");
    for ($i = 0; $i < JOURNEY_BUILD_PLAYS; $i++) log_play(99, 0);  // progress=1 => peakChance=MAX
    $pdo->exec("UPDATE songs SET last_played_at=NULL");
    $s = pick_next_journey($st);
    if ((int)$s['tier'] === 1) $lateTier1++;
}
$lateRate = $lateTier1 / $trials;
ok($lateRate > $earlyRate, sprintf("late-night Tier-1 rate (%.0f%%) exceeds early (%.0f%%)", $lateRate * 100, $earlyRate * 100));

// --- Forced override always wins immediately, regardless of arc ---
$pdo->exec("DELETE FROM play_log");
$pdo->prepare("UPDATE songs SET forced_at=? WHERE id=12")->execute([now_utc()]);  // lowest-voted, DJ-forced
$s = pick_next_journey($st);
ok($s && (int)$s['id'] === 12 && (int)$s['tier'] === 1, "DJ-forced song wins immediately even if lowest-voted");
$pdo->exec("UPDATE songs SET forced_at=NULL");

// --- Energy shaping: equal votes, differing energy => early favours calm, late favours bangers ---
$pdo->exec("DELETE FROM votes");
$pdo->exec("UPDATE songs SET forced_at=NULL");
$revote = $pdo->prepare("INSERT INTO votes (song_id,guest_id,created_at) VALUES (?,?,?)");
for ($id = 1; $id <= 12; $id++) {
    for ($v = 0; $v < 5; $v++) $revote->execute([$id, "eg{$id}_{$v}", now_utc()]);   // equal votes
    $pdo->prepare("UPDATE songs SET energy=? WHERE id=?")->execute([$id <= 6 ? 0.9 : 0.1, $id]);
}
$st = settings();
$avgPickEnergy = function ($atPeak) use ($st, $pdo) {
    $sum = 0.0; $n = 300;
    for ($i = 0; $i < $n; $i++) {
        $pdo->exec("DELETE FROM play_log");
        if ($atPeak) for ($k = 0; $k < JOURNEY_BUILD_PLAYS; $k++) log_play(99, 0);
        $pdo->exec("UPDATE songs SET last_played_at=NULL");
        $sum += (float)pick_next_journey($st)['energy'];
    }
    return $sum / $n;
};
$earlyE = $avgPickEnergy(false);
$lateE  = $avgPickEnergy(true);
ok($lateE > $earlyE, sprintf("late-night avg pick energy (%.2f) exceeds early (%.2f)", $lateE, $earlyE));

// --- Harmonic compatibility: exact music-theory relationships ---
ok(harmonic_compat(parse_key("C major"), parse_key("C major")) === 1.0, "same key = perfect (1.0)");
ok(harmonic_compat(parse_key("C major"), parse_key("A minor")) === 0.9, "relative major/minor = 0.9");
ok(harmonic_compat(parse_key("C major"), parse_key("G major")) === 0.8, "perfect fifth up = 0.8");
ok(harmonic_compat(parse_key("C major"), parse_key("F major")) === 0.8, "perfect fourth (fifth down) = 0.8");
ok(harmonic_compat(parse_key("C major"), parse_key("C minor")) === 0.5, "parallel major/minor = 0.5");
ok(harmonic_compat(parse_key("C major"), parse_key("F# major")) === 0.0, "tritone = clash (0.0)");
ok(harmonic_compat(parse_key("C major"), null) === null, "unanalysed candidate = no preference (null)");

// --- Harmonic mixing biases the lottery toward smooth transitions (equal votes/energy) ---
$pdo->exec("DELETE FROM votes");
$pdo->exec("UPDATE songs SET energy=0.5, forced_at=NULL");   // neutralise energy tilt
// now-playing is C major (song 1, excluded from candidates); 2-7 compatible (C major), 8-12 clash (F# major)
for ($id = 2; $id <= 12; $id++) {
    for ($v = 0; $v < 5; $v++) $revote->execute([$id, "hg{$id}_{$v}", now_utc()]);
    $pdo->prepare("UPDATE songs SET music_key=? WHERE id=?")->execute([$id <= 7 ? 'C major' : 'F# major', $id]);
}
$pdo->prepare("UPDATE songs SET music_key='C major' WHERE id=1")->execute();
$pdo->prepare("UPDATE settings SET now_playing_song_id=1 WHERE id=1")->execute();
$st = settings();
$compatHits = 0; $N = 600;
for ($n = 0; $n < $N; $n++) {
    $pdo->exec("DELETE FROM play_log");
    for ($k = 0; $k < JOURNEY_BUILD_PLAYS; $k++) log_play(99, 0);   // progress=1 → energy tilt zero
    $pdo->exec("UPDATE songs SET last_played_at=NULL");
    $s = pick_next_journey($st);
    if ($s && $s['music_key'] === 'C major') $compatHits++;
}
$rate = $compatHits / $N;
$baseline = 6 / 11;   // 6 of 11 candidates are compatible — random would pick this fraction
ok($rate > $baseline + 0.07, sprintf("harmonic-compatible pick rate %.0f%% beats the %.0f%% baseline", $rate * 100, $baseline * 100));

// --- Tempo compatibility: BPM proximity with half/double-time folding ---
ok(tempo_compat(120, 120) === 1.0, "identical BPM = perfect (1.0)");
ok(tempo_compat(120, 60) === 1.0, "double-time (120 vs 60) folds to a match");
ok(tempo_compat(128, 130) > 0.9, "very close BPM ~ near-perfect");
ok(tempo_compat(120, 180) === 0.0, "50% tempo gap = clash (0.0)");
ok(tempo_compat(120, 0) === null, "unknown BPM = no preference (null)");

// --- Reading the room: a hot floor (live reactions) advances the arc, releasing anthems early ---
$pdo->exec("DELETE FROM votes");
$pdo->exec("UPDATE songs SET music_key=NULL, bpm=NULL, energy=0.5, forced_at=NULL");   // isolate hype
$pdo->prepare("UPDATE settings SET now_playing_song_id=NULL WHERE id=1")->execute();
for ($id = 1; $id <= 12; $id++)
    for ($v = 0; $v < 13 - $id; $v++) $revote->execute([$id, "hy{$id}_{$v}", now_utc()]);
$st = settings();
$rx = $pdo->prepare("INSERT INTO reactions (emoji, created_at) VALUES ('X', ?)");
for ($i = 0; $i < 12; $i++) $rx->execute([now_utc()]);   // ~100% hype in the live window
$hot = 0; $N = 500;   // larger sample so this statistical check doesn't flake near its threshold
for ($n = 0; $n < $N; $n++) {
    $pdo->exec("DELETE FROM play_log");                  // clock-progress = 0 (start of night)
    $pdo->exec("UPDATE songs SET last_played_at=NULL");
    if ((int)pick_next_journey($st)['tier'] === 1) $hot++;
}
$hotRate = $hot / $N;
// Cold baseline is ~7%; a hot floor should clearly beat it. 0.11 is safely above cold yet robust to
// sampling noise (the true rate hovers ~0.15-0.18, occasionally dipping to ~0.14 at N=200).
ok($hotRate > 0.11, sprintf("hot floor releases anthems even at clock-zero: Tier-1 %.0f%% (vs ~7%% cold)", $hotRate * 100));
$pdo->exec("DELETE FROM reactions");

// --- Anti-starvation: a long-waiting song is never buried, even low-vote + low-energy ---
$pdo->exec("DELETE FROM votes");
$pdo->exec("DELETE FROM reactions");
$pdo->exec("UPDATE songs SET music_key=NULL, bpm=NULL, energy=0.5, forced_at=NULL");
$pdo->prepare("UPDATE settings SET now_playing_song_id=NULL WHERE id=1")->execute();
// everyone gets 1 recent vote; song 1 also low energy but its single vote is 30 min old (overdue)
$old = gmdate('Y-m-d H:i:s', time() - 1800);
for ($id = 1; $id <= 12; $id++)
    $revote->execute([$id, "st{$id}", $id === 1 ? $old : now_utc()]);
$pdo->prepare("UPDATE songs SET energy=0.1 WHERE id=1")->execute();   // also energy-penalised
$st = settings();
$starveHits = 0; $N = 400;
for ($n = 0; $n < $N; $n++) {
    $pdo->exec("DELETE FROM play_log");
    for ($k = 0; $k < JOURNEY_BUILD_PLAYS; $k++) log_play(99, 0);   // late night: energy tilt fights song 1
    $pdo->exec("UPDATE songs SET last_played_at=NULL");
    if ((int)pick_next_journey($st)['id'] === 1) $starveHits++;
}
$starveRate = $starveHits / $N;
ok($starveRate > 1.5 * (1 / 12), sprintf("overdue song beats the 8%% equal-share baseline: picked %.0f%%", $starveRate * 100));

// --- Opening songs: play first, in order, ahead of votes; forced overrides; reset re-arms ---
$pdo->exec("DELETE FROM votes"); $pdo->exec("DELETE FROM play_log"); $pdo->exec("DELETE FROM reactions");
$pdo->exec("UPDATE songs SET opening_order=NULL, forced_at=NULL, last_played_at=NULL");
$pdo->prepare("UPDATE settings SET now_playing_song_id=NULL, queue_mode='chart' WHERE id=1")->execute();
$st = settings();

set_opening_song(3, 1);   // song 3 = first dance
set_opening_song(1, 2);   // song 1 = father-daughter
set_opening_song(2, 3);   // song 2 = last opener
$slots = opening_songs();
ok($slots[1]['id'] === 3 && $slots[2]['id'] === 1 && $slots[3]['id'] === 2, "opening slots assigned in order");

// re-assigning song 3 to slot 2 should vacate slot 1 (a song holds only one slot)
set_opening_song(3, 2);
$slots = opening_songs();
ok(!isset($slots[1]) && $slots[2]['id'] === 3, "reassigning a song to a new slot vacates its old slot");
set_opening_song(3, 1); set_opening_song(1, 2); set_opening_song(2, 3);   // restore 1,2,3 order

// zero votes anywhere in the library — normal chart/journey would return null — opening still plays
$s1 = claim_next($st);
ok($s1 && (int)$s1['id'] === 3, "opening song 1 (song 3) plays first with zero votes cast");
$s2 = claim_next($st);
ok($s2 && (int)$s2['id'] === 1, "opening song 2 plays next, in order");
// forced override: even mid-opening-set, an explicit DJ force wins
$pdo->prepare("UPDATE songs SET forced_at=? WHERE id=5")->execute([now_utc()]);
$sf = claim_next($st);
ok($sf && (int)$sf['id'] === 5, "a forced song overrides a pending opening pick");
$pdo->prepare("UPDATE songs SET forced_at=NULL, last_played_at=NULL WHERE id=5")->execute([]);   // undo the force + its play-mark
$s3 = claim_next($st);
ok($s3 && (int)$s3['id'] === 2, "opening set resumes at slot 3 after the forced interruption");
$after = claim_next($st);
ok($after === null, "with all 3 opening songs played and zero votes, claim_next falls through to null (not a random pick)");

// a fresh-event reset (last_played_at -> NULL) re-arms the opening set for the next event
$pdo->exec("UPDATE songs SET last_played_at=NULL WHERE id IN (1,2,3)");
$again = claim_next($st);
ok($again && (int)$again['id'] === 3, "a new-event reset re-arms the opening set from slot 1");
clear_opening_slot(1); clear_opening_slot(2); clear_opening_slot(3);
$pdo->exec("UPDATE songs SET last_played_at=NULL");

// --- Opening-slot songs never leak into the normal votable/pickable pool, even with real votes ---
$pdo->exec("DELETE FROM votes"); $pdo->exec("DELETE FROM play_log"); $pdo->exec("DELETE FROM reactions");
$pdo->exec("UPDATE songs SET opening_order=NULL, forced_at=NULL, last_played_at=NULL");
$pdo->prepare("UPDATE settings SET now_playing_song_id=NULL, queue_mode='chart' WHERE id=1")->execute();
$st = settings();
set_opening_song(3, 1);   // song 3 = first dance, heavily "voted" below to try to tempt normal picking
for ($v = 0; $v < 20; $v++) $revote->execute([3, "leak{$v}", now_utc()]);
for ($v = 0; $v < 2; $v++)  $revote->execute([7, "leak_other{$v}", now_utc()]);   // a normal, lightly-voted song
$picked = peek_next($st);
ok($picked && (int)$picked['id'] === 7, "an opening-slot song with 20 votes is skipped by peek_next in favour of a normal song with 2");
$cands = eligible_candidates($st);
ok(!in_array(3, array_map(fn($c) => (int)$c['id'], $cands), true), "an opening-slot song never appears in Journey's eligible_candidates");
clear_opening_slot(1); $pdo->exec("DELETE FROM votes");

// --- Reset: replays the opening set without touching the rest of the event ---
$pdo->exec("UPDATE songs SET last_played_at=NULL, opening_order=NULL");
set_opening_song(3, 1); set_opening_song(1, 2);
$pdo->prepare("UPDATE songs SET last_played_at=? WHERE id=99")->execute([now_utc()]);   // an unrelated song's cooldown
claim_next($st); claim_next($st);   // play through both opening picks
ok(next_opening_song() === null, "both opening picks played (sanity check before reset)");
reset_opening_played();
$slots = opening_songs();
ok(!$slots[1]['played'] && !$slots[2]['played'], "reset_opening_played() clears played state for both slots");
$other = $pdo->query("SELECT last_played_at FROM songs WHERE id=99")->fetchColumn();
ok($other !== null, "reset_opening_played() does NOT touch an unrelated song's cooldown");
$again = claim_next($st);
ok($again && (int)$again['id'] === 3, "after reset, opening slot 1 plays again from the top");
clear_opening_slot(1); clear_opening_slot(2);
$pdo->exec("UPDATE songs SET last_played_at=NULL");

// --- Must-play: guaranteed airtime with zero votes, cadence-gated ---
$pdo->exec("DELETE FROM votes"); $pdo->exec("DELETE FROM play_log"); $pdo->exec("DELETE FROM reactions");
$pdo->exec("UPDATE songs SET opening_order=NULL, forced_at=NULL, last_played_at=NULL, must_play=0");
$pdo->prepare("UPDATE settings SET now_playing_song_id=NULL, queue_mode='chart', must_play_every_n=4, must_play_force_next=0 WHERE id=1")->execute();
$st = settings();
set_must_play(5, true);   // zero votes, ever
$playedIds = [];
for ($n = 0; $n < 5; $n++) {
    $pdo->exec("UPDATE songs SET last_played_at=NULL WHERE id != 5");   // keep song 6 replayable; leave song 5's played-state alone
    $revote->execute([6, "mp{$n}", now_utc()]);   // mark_playing() clears votes on each win, so re-vote every round
    $s = claim_next($st);
    if ($s) $playedIds[] = (int)$s['id'];
}
ok(!in_array(5, array_slice($playedIds, 0, 4), true), "the must-play song does NOT jump the very first few claims (cadence, not instant)");
ok(in_array(5, $playedIds, true), "a must-play song with zero votes gets picked within every_n=4 claims");
$again = claim_next($st);
ok($again === null || (int)$again['id'] !== 5, "once played, a must-play song is never picked again without an explicit reset");

// --- Must-play: winning organically (real votes) still counts toward the cadence ---
$pdo->exec("DELETE FROM votes"); $pdo->exec("DELETE FROM play_log");
$pdo->exec("UPDATE songs SET last_played_at=NULL, must_play=0, forced_at=NULL");
set_must_play(5, true);
for ($v = 0; $v < 10; $v++) $revote->execute([5, "organic{$v}", now_utc()]);   // wins on real votes alone
$pdo->prepare("UPDATE settings SET must_play_every_n=4, must_play_force_next=0, now_playing_song_id=NULL WHERE id=1")->execute();
$st = settings();
$s = claim_next($st);
ok($s && (int)$s['id'] === 5, "a must-play song with strong real votes can still win organically, guarantee never needed");
$lastWasMustPlay = (int)$pdo->query("SELECT was_must_play FROM play_log ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($lastWasMustPlay === 1, "an organic must-play win is still stamped was_must_play=1, so it counts toward the cadence");

// --- Must-play: the matched candidate (not an arbitrary one) fills a guaranteed slot ---
$pdo->exec("DELETE FROM votes"); $pdo->exec("DELETE FROM play_log");
$pdo->exec("UPDATE songs SET last_played_at=NULL, must_play=0, forced_at=NULL");
$pdo->prepare("UPDATE songs SET music_key='C major', bpm=120 WHERE id=1")->execute();               // now playing
$pdo->prepare("UPDATE songs SET music_key='C major', bpm=120, must_play=1 WHERE id=2")->execute();  // perfect match
$pdo->prepare("UPDATE songs SET music_key='F# major', bpm=180, must_play=1 WHERE id=3")->execute(); // clash
$pdo->prepare("UPDATE settings SET now_playing_song_id=1, must_play_force_next=1 WHERE id=1")->execute();
$st = settings();
$picked = claim_next($st);
ok($picked && (int)$picked['id'] === 2, "a guaranteed slot picks the harmonically/tempo-compatible must-play candidate, not an arbitrary one");
$pdo->prepare("UPDATE settings SET now_playing_song_id=NULL WHERE id=1")->execute();
$pdo->exec("UPDATE songs SET music_key=NULL, bpm=NULL, must_play=0, last_played_at=NULL WHERE id IN (1,2,3)");

// --- Must-play: manual reset clears only the pool, leaves everything else alone ---
$pdo->exec("DELETE FROM votes"); $pdo->exec("DELETE FROM play_log");
$pdo->exec("UPDATE songs SET last_played_at=NULL, must_play=0, forced_at=NULL");
set_must_play(5, true); set_must_play(6, true);
$pdo->prepare("UPDATE songs SET last_played_at=? WHERE id=7")->execute([now_utc()]);   // an unrelated song's cooldown
$pdo->prepare("UPDATE settings SET must_play_force_next=1, now_playing_song_id=NULL WHERE id=1")->execute();
$st = settings();
claim_next($st);
$pdo->prepare("UPDATE settings SET must_play_force_next=1 WHERE id=1")->execute();
$st = settings();
claim_next($st);
$remaining = array_filter(must_play_songs(), fn($s) => !$s['played']);
ok(count($remaining) === 0, "both must-play picks played (sanity check before reset)");
reset_must_play_played();
$after = must_play_songs();
ok(!$after[0]['played'] && !$after[1]['played'], "reset_must_play_played() clears played state for the whole pool");
$other = $pdo->query("SELECT last_played_at FROM songs WHERE id=7")->fetchColumn();
ok($other !== null, "reset_must_play_played() does NOT touch an unrelated song's cooldown");
$pdo->exec("UPDATE songs SET must_play=0, last_played_at=NULL WHERE id IN (5,6,7)");

// --- Must-play: bulk-tagging a folder tags exactly that folder, nothing else ---
$pdo->exec("UPDATE songs SET playlist='p'"); // normalise first (test songs default to 'p')
$pdo->exec("UPDATE songs SET playlist='groom' WHERE id IN (8,9,10)");
$n = tag_playlist_must_play('groom');
ok($n === 3, "bulk-tagging a playlist tags exactly the songs in that folder");
$tagged = array_map(fn($s) => $s['id'], must_play_songs());
ok(in_array(8, $tagged, true) && in_array(9, $tagged, true) && in_array(10, $tagged, true) && !in_array(11, $tagged, true),
   "bulk tag only affects songs in that playlist, not others");
$pdo->exec("UPDATE songs SET must_play=0, playlist='p' WHERE id IN (8,9,10)");

// --- Must-play: an exhausted pool falls through cleanly, never stalls or forces a null pick ---
$pdo->exec("DELETE FROM votes"); $pdo->exec("DELETE FROM play_log");
$pdo->exec("UPDATE songs SET must_play=0, last_played_at=NULL, forced_at=NULL");
set_must_play(5, true);
$pdo->prepare("UPDATE songs SET last_played_at=? WHERE id=5")->execute([now_utc()]);   // already played — pool "exhausted"
for ($v = 0; $v < 2; $v++) $revote->execute([6, "ex{$v}", now_utc()]);
$pdo->prepare("UPDATE settings SET must_play_force_next=1, now_playing_song_id=NULL WHERE id=1")->execute();
$st = settings();
$picked = claim_next($st);
ok($picked && (int)$picked['id'] === 6, "an exhausted must-play pool falls through to a normal pick instead of stalling");
$flagAfter = (int)$pdo->query("SELECT must_play_force_next FROM settings WHERE id=1")->fetchColumn();
ok($flagAfter === 0, "the one-shot override is consumed even when the pool has nothing to offer");
$pdo->exec("UPDATE songs SET must_play=0, last_played_at=NULL");
$pdo->exec("DELETE FROM votes");

// --- Durable analysis cache: survives a full DB rebuild + backfills on re-upload ---
$pdo->exec("DELETE FROM songs"); $pdo->exec("DELETE FROM votes"); $pdo->exec("DELETE FROM play_log");
$pdo->prepare("INSERT INTO songs (playlist,title,artist,pa_ref,search_blob,active,created_at) VALUES ('p','Test Song','Test Artist','ref-cache',?,1,?)")
    ->execute([search_blob('Test Song', 'Test Artist'), now_utc()]);
$sid = (int)$pdo->lastInsertId();
set_bpm($sid, 128.0, 0.77, 'A minor');   // writes the durable sidecar cache
$got = $pdo->query("SELECT bpm, music_key FROM songs WHERE id=$sid")->fetch();
ok(abs((float)$got['bpm'] - 128.0) < 0.01 && $got['music_key'] === 'A minor', "set_bpm stores analysis on the song");
$pdo->exec("DELETE FROM songs");   // simulate a DB rebuild — analysis gone from the songs table
ok((int)$pdo->query("SELECT COUNT(*) FROM songs")->fetchColumn() === 0, "songs table wiped (DB-rebuild sim)");
$res = upsert_catalogue([['folder' => 'p', 'title' => 'Test Song', 'artist' => 'Test Artist', 'pa_ref' => 'ref-cache']]);
$after = $pdo->query("SELECT bpm, energy, music_key, active FROM songs WHERE pa_ref='ref-cache'")->fetch();
ok((int)$after['active'] === 1, "re-uploaded song is active=1 (INSERT column alignment correct)");
ok($after['bpm'] !== null && abs((float)$after['bpm'] - 128.0) < 0.01 && $after['music_key'] === 'A minor',
   "analysis restored from the durable cache after a DB rebuild (bpm {$after['bpm']}, key {$after['music_key']})");
ok(($res['analysis_restored'] ?? 0) >= 1, "upsert reports analysis_restored >= 1");
// a song WITH fresh analysis is never clobbered by the cache
$pdo->prepare("UPDATE songs SET bpm=90, energy=0.4, music_key='C major' WHERE pa_ref='ref-cache'")->execute();
upsert_catalogue([['folder' => 'p', 'title' => 'Test Song', 'artist' => 'Test Artist', 'pa_ref' => 'ref-cache']]);
$fresh = $pdo->query("SELECT bpm FROM songs WHERE pa_ref='ref-cache'")->fetch();
ok(abs((float)$fresh['bpm'] - 90.0) < 0.01, "re-upload does NOT clobber a song's existing (fresher) analysis");

// --- Server-side backup: do_backup writes a consistent snapshot file ---
$bk = do_backup(true);
ok(!empty($bk['ok']) && !empty($bk['file']), "do_backup(true) creates a snapshot (" . ($bk['file'] ?? '?') . ")");
$bkPath = dirname($tmp) . '/backups/' . ($bk['file'] ?? 'none');
ok(is_file($bkPath) && filesize($bkPath) > 0, "backup file exists on disk and is non-empty");
$bk2 = do_backup(false);
ok(!empty($bk2['skipped']), "a second immediate backup is skipped by the freshness gate");

// cleanup this test's sidecar + backups
@unlink(preg_replace('/\.sqlite$/', '.analysis.sqlite', $tmp));
foreach (glob(dirname($tmp) . '/backups/jukebox-*.sqlite') as $f) @unlink($f);
@rmdir(dirname($tmp) . '/backups');

@unlink($tmp);
echo (isset($fail) ? "\nSOME CHECKS FAILED\n" : "\nALL CHECKS PASSED\n");
exit(isset($fail) ? 1 : 0);
