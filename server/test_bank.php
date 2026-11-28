<?php
// Self-check for the Song bank (held songs) + play-next + guest stats. Local only, not uploaded.
// Run: php test_bank.php
$tmp = sys_get_temp_dir() . '/bank_test_' . getmypid() . '.sqlite';
@unlink($tmp);
putenv("JUKEBOX_SQLITE=$tmp");
require __DIR__ . '/lib.php';
function ok($c, $m) { echo ($c ? "  ok  " : " FAIL ") . "$m\n"; if (!$c) { global $fail; $fail = true; } }

$pdo = db();
$ins = $pdo->prepare("INSERT INTO songs (playlist,title,artist,pa_ref,active,created_at) VALUES (?,?,?,?,1,?)");
for ($i = 1; $i <= 6; $i++) $ins->execute(['Country', "S$i", "A$i", "ref$i", now_utc()]);
$ins->execute(['Party', 'First Dance', 'Couple', 'ref7', now_utc()]);           // id 7, outside the active pool
$pdo->exec("UPDATE settings SET active_playlist='Country', replay_cooldown_minutes=0, fill_random=1");
set_held(1, true); set_held(7, true);
$vote = $pdo->prepare("INSERT INTO votes (song_id,guest_id,created_at) VALUES (?,?,?)");
foreach ([1, 1, 1, 2] as $k => $id) $vote->execute([$id, "g$k", now_utc()]);  // the held song has the MOST votes

foreach (['chart', 'journey'] as $mode) {
    $pdo->exec("UPDATE settings SET queue_mode='$mode'");
    $hit = false;
    for ($n = 0; $n < 200; $n++) {
        $pdo->exec("UPDATE songs SET last_played_at=NULL"); $pdo->exec("DELETE FROM play_log");
        $s = claim_next(settings()) ?: random_eligible(settings());
        if ($s && in_array((int)$s['id'], [1, 7], true)) $hit = true;
        $vote->execute([1, "r$mode$n", now_utc()]);   // keep the held song topping the votes
    }
    ok(!$hit, "$mode: held songs never auto-play over 200 claims (incl. gap-fill)");
}

// Play next beats a pending opening song and the must-play guarantee, even outside the pool.
$pdo->exec("UPDATE songs SET last_played_at=NULL");
set_opening_song(3, 1); set_must_play(4, true);
$pdo->exec("UPDATE settings SET must_play_force_next=1");
set_play_next(1); set_play_next(7);   // newer tap replaces the earlier one
$s = claim_next(settings());
ok($s && (int)$s['id'] === 7, "tapped bank song (other pool) plays next, ahead of opening + must-play");
ok((int)$pdo->query("SELECT COUNT(*) FROM songs WHERE forced_at IS NOT NULL")->fetchColumn() === 0, "only one play-next at a time");
ok((int)$pdo->query("SELECT held FROM songs WHERE id=7")->fetchColumn() === 1, "stays in the bank after playing");
$names = array_map(fn($r) => $r['id'], db()->query("SELECT id FROM songs WHERE held=1")->fetchAll());
ok(count(bank_songs()) === 2, "bank lists both held songs");

// Guest stats survive votes being cleared on play.
touch_guest('gA'); touch_guest('gA', true); touch_guest('gB');
$pdo->exec("DELETE FROM votes");
$st = live_stats(settings());
ok($st['guests_total'] === 2 && $st['votes_total'] === 1 && $st['voters_total'] === 1, "stats: 2 guests, 1 voter, 1 vote after votes cleared");
ok($st['guests_now'] === 2, "both guests count as on the page now");

// "Your pick is #N": positions follow the app's queue order; play-next jumps to #1.
$pdo->exec("UPDATE songs SET forced_at=NULL, last_played_at=NULL, opening_order=NULL");
$pdo->exec("UPDATE settings SET now_playing_song_id=NULL");
foreach ([[3, 'x1'], [3, 'x2'], [4, 'x1']] as [$id, $g]) $vote->execute([$id, $g, now_utc()]);
$picks = guest_picks(settings(), 'x1');
ok(array_column($picks, 'pos') === [1, 2] && $picks[0]['id'] === 3, "guest x1 sees song 3 at #1, song 4 at #2");
set_play_next(5);
$picks = guest_picks(settings(), 'x1');
ok($picks[0]['pos'] === 2 && $picks[0]['eta'] >= 1, "play-next pushes the guest's pick to #2 with a later ETA");

// Song chips: messy titles still match the hand-picked lists; decades come from the file name.
ok(chip_title("Boot Scootin' Boogie (Album Version)") === 'boot scootin boogie', "chip titles ignore apostrophes and (versions)");
$pdo->exec("UPDATE songs SET title='Neon Moon', pa_ref='x/Brooks%20%26%20Dunn%20-%20Neon%20Moon%20(1991).mp3' WHERE id=2");
$t = song_chips(settings());
ok($t[2] === ['line', '90s'], "Neon Moon (1991) is a line dance from the 90s");
$pdo->exec("UPDATE settings SET band_on=1");
ok((int)settings()['band_on'] === 1, "band state saves");

@unlink($tmp);
echo empty($fail) ? "ALL PASS\n" : "SOME FAILED\n";
exit(empty($fail) ? 0 : 1);
