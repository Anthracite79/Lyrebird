# Journey Mode — Build Plan

**Status:** Design complete + partial server WIP in `jukebox/lib.php` (NOT deployed, NOT built). Guest page, admin API surface, Android app, and gap-fill logging still to do. **This plan is the source of truth — execute it top to bottom.**

**Goal (user's words):** the queue currently "expands its best songs first" — it plays the top ~4 most-voted songs straight up, which becomes obvious and kills the build. Add **two modes**:
- **Chart mode** (existing behaviour) — strict top-vote-always-next. Raw popularity. *Do not touch `peek_next()`; it is tested and it IS chart mode.*
- **Journey mode** (new) — the crowd's favourites are *distributed* across the night alongside lower-voted songs, creating peaks/valleys and bigger climactic moments "as the event unfolds."

---

## Research synthesis (the bits we're rolling in)

Fully researched — radio programming, DJ set design, wedding-DJ pacing, and competitor apps. Best-of picks:

1. **Radio "power/gold" spacing rules** (PowerGold/Selector/MusicMaster): the biggest hits are metered, never stacked; no two "power" songs back-to-back; same artist not in close range; avoid round-number turnover cadences (they create audible repetition patterns). -> Tier-1 spacing rule + same-artist penalty.
2. **DJ Journey arc** (SetFlow, DJ.Studio, HarmonySet, ZIPDJ): warm-up -> build -> peaks-with-valleys -> cool-down. "Bad DJs play every big song early." One main peak ~2/3 through, smaller highs earlier; valleys let the crowd breathe and anticipate. -> Popularity-arc (hold monsters back early, release late) + waves.
3. **Wedding pacing** (Elite DJ, GoodTime): "Don't use all the biggest songs in hour one. Save the fireworks for later." -> confirms the build-over-time bias.
4. **Party Bucket** epsilon-greedy (5-10% exploration) weighted lottery + diversity + fairness. -> Weighted lottery instead of deterministic argmax; +1 baseline so low-vote songs are never mathematically unreachable.
5. **TouchTunes** operator toggle to prevent stacking -> validates the two-mode design (Chart vs Journey).

**Constraint:** No BPM/energy/key metadata for these local, curated MP3s. We approximate "energy" with **vote-score** (popularity) + **event-time**. Folder (Country/Party) is a weak genre proxy, optional to use. True energy sequencing (BPM creep, harmonic mixing) is a documented FUTURE upgrade requiring per-song energy data (Spotify audio-features title/artist match, or on-device analysis) — out of scope here.

---

## The Journey algorithm (target design)

`pick_next_journey($st)` returns the next song row (with a `tier` key set: 1 = "big hit" pick, 0 = breather/lottery pick) or null. Order of operations:

1. **Forced override is absolute** (both modes): if any eligible candidate has `forced_at`, return the earliest-forced one, `tier = 1`. Same as chart mode — a DJ override always wins.
2. **Score & tier** every other eligible candidate: `score = vote_count + BOOST_WEIGHT * boost_count`. Sort desc. Top `ceil(count * JOURNEY_TIER1_RATIO)` (~ top quarter, min 1) = **Tier 1** (the big hits *right now*); the rest = **Tier 2**.
3. **Build-over-time gate (the climactic arc — the part the current WIP does NOT yet do, ADD THIS):**
   - Compute event progress `p in [0,1]`. Recommended: time-based from the first `play_log.claimed_at` of the current event, ramping over `JOURNEY_BUILD_MINUTES` (e.g. 90). Fallback if no time anchor: `min(1, play_log_count / JOURNEY_BUILD_PLAYS)` (e.g. 25).
   - `peakChance = JOURNEY_PEAK_MIN + (JOURNEY_PEAK_MAX - JOURNEY_PEAK_MIN) * p` (e.g. 0.20 -> 0.85). Probability that *this* pick may be a Tier-1 monster.
   - Early most picks are forced to Tier 2 (mid-tier crowd-pleasers spread out); late, Tier-1 monsters drop frequently -> the climax. This is "save the fireworks for later."
4. **Spacing rule (waves/valleys):** look at the last `JOURNEY_SPACING_GAP` rows of `play_log`. If they were *all* Tier 1, this pick MUST come from Tier 2 if one exists — so two big hits never land back-to-back. (WIP already does this.) Combine: `useTier1 = (spacing allows) AND (rand() < peakChance)`. If `useTier1`, pool = Tier 1 (fallback to all if empty); else pool = Tier 2 (fallback to all if empty). Never starve the queue.
5. **Weighted lottery within the pool:** weight = `score + 1`; halve (min 1) for any candidate whose `artist` matches the last 1-2 `play_log` artists. Draw via cumulative-weight roll. Set the winner's `tier` from which pool it came so `log_play` records it correctly.

**Constants (in `lib.php`, tune later):**
- JOURNEY_TIER1_RATIO   = 0.25   // top quarter of eligible = "big hits"      [DONE in WIP]
- JOURNEY_SPACING_GAP   = 1      // >= this many non-hit plays between hits    [DONE in WIP]
- JOURNEY_PEAK_MIN      = 0.20   // early-event chance a pick may be a monster [ADD]
- JOURNEY_PEAK_MAX      = 0.85   // late-event chance                          [ADD]
- JOURNEY_BUILD_MINUTES = 90     // ramp duration (time-based progress)        [ADD]
- JOURNEY_BUILD_PLAYS   = 25     // ramp fallback (play-count progress)        [ADD]

---

## Current WIP state — already in `jukebox/lib.php` (uncommitted, undeployed)

- DONE: Constants `JOURNEY_TIER1_RATIO`, `JOURNEY_SPACING_GAP` added (top of file).
- DONE: `play_log` table (`id, song_id, tier, claimed_at`) added to schema; trimmed to last 20 rows on insert.
- DONE: Migration adding `settings.queue_mode` VARCHAR(16) default 'chart'.
- DONE: `eligible_candidates($st)` — same WHERE as `peek_next()` but returns ALL candidates (keep in sync with peek_next if either changes).
- DONE: `pick_next_journey($st)` — forced override + tier split + spacing rule + weighted lottery + same-artist penalty. **MISSING: the build-over-time gate (step 3). ADD IT.**
- DONE: `log_play($songId, $tier)` — inserts + trims play_log.
- DONE: `claim_next($st)` — mode-aware: `journey ? pick_next_journey : peek_next`, then `mark_playing` + `log_play($id, tier ?? 1)`.
- NOT DONE: everything else. `peek_next()` untouched (correct).

**Verify the WIP still lints** (`php -l lib.php`) before continuing — the user interrupted mid-session.

---

## Remaining build steps

### 1. Server — `jukebox/lib.php`
- [ ] Add the 4 build-arc constants (above).
- [ ] Add the build-over-time gate to `pick_next_journey()` (step 3). Time anchor = earliest `play_log.claimed_at`; if empty, `p = 0`. Reset clears `play_log`, so `p` restarts each event.

### 2. Server — `jukebox/api.php`
- [ ] `a=admin_get`: add `'queue_mode' => $st['queue_mode']`.
- [ ] `a=admin_set`: handle `queue_mode` — update settings, validate value to 'chart'|'journey' (default 'chart' otherwise).
- [ ] `a=next` gap-fill path (~line 225): when `random_eligible()` is used, also call `log_play($song['id'], 0)` (a random fill is a "breather", tier 0). **This is where the user interrupted — NOT done.**
- [ ] `a=admin_reset_event` (~line 147): add a DELETE of `play_log` so a new event restarts the journey arc. (Currently clears votes/boosts/reactions/settings; play_log must join them.)

### 3. Android app — `MainActivity.kt` (Event & Voting card)
- [ ] Add a `modeBtn` toggle: **"Queue: Chart hits" / "Queue: Journey (build the night)"**. Tapping calls `adminSet(put("queue_mode", other))`. Add state `adminMode: String`.
- [ ] `loadAdmin()`: parse `queue_mode`, set `modeBtn.text`.
- [ ] `hint()` above it: "Chart = always plays the most-voted next. Journey = spreads the crowd's favourites into peaks across the night."
- [ ] Place near `pauseBtn`/`poolBtn`/`fillBtn`.
- [ ] Build `./gradlew assembleDebug`; install to your phone.

### 4. Guest page — `jukebox/index.php` / `a=now`
- [ ] **"Up next" is deterministic only in Chart mode.** In Journey mode the actual next is a lottery. Decision: relabel "up next" as "Coming up soon" (still ~true: the top vote is a Tier-1 that WILL play, maybe not immediately) and keep showing `peek_next()`'s pick. Add `'queue_mode' => $st['queue_mode']` to `a=now` so guest JS can relabel. Votable list unchanged (alphabetical browse). No guest-facing mode switch (DJ-only).

### 5. Optional (note, don't block)
- [ ] Folder/genre alternation in the lottery (Country vs Party) as a 2nd diversity axis — halve weight if same folder as last play. Validate it doesn't starve small pools.

---

## Testing plan (do before declaring done)

Fetch an **active song id fresh from `a=songs`** (never hardcode low ids — id 1 etc. are stale/inactive).

1. **Chart unchanged:** confirm strict descending order (A=5, B=3, C=1 -> A, B, C with cooldown). Prefer a local scratch SQLite + PHP CLI harness calling `peek_next`/`pick_next_journey` directly.
2. **Journey spacing:** seed ~10 songs w/ clear top-4; run ~15 claims; assert NO two tier-1 picks adjacent in play_log, top-4 spread out, low-vote songs occasionally appear.
3. **Journey build:** fresh event -> early picks skew Tier 2 (peakChance ~0.20); simulate time/plays to p~1 -> Tier-1 dominates. Lower JOURNEY_BUILD_PLAYS or fake claimed_at for the test.
4. **Forced override** in journey wins immediately.
5. **Reset event** clears play_log -> arc restarts.
6. **App:** toggle mode, confirm admin_get reflects it and playback follows.

**Never test against a live server.** Any test that mutates a live DB must restore its state. Prefer a **local scratch SQLite + PHP CLI harness** so production is never touched.

---


## One-paragraph summary for whoever picks this up

Two queue modes. **Chart** = untouched `peek_next()` (strict top-vote). **Journey** = new `pick_next_journey()`: split eligible songs into Tier-1 (top-quarter by vote-score) and Tier-2; a time-ramped `peakChance` (0.20->0.85 over ~90 min) decides whether this pick may be a Tier-1 monster (saves fireworks for late), a spacing rule forbids two Tier-1s back-to-back (waves/valleys), then a weighted lottery (weight = score+1, halved for a just-played artist) picks within the pool so it isn't deterministic and low-vote songs get woven in. Forced songs always win. `play_log` (last 20 picks) is the spacing/arc memory; reset-event clears it. Mode is a DJ-only toggle in the app's Event & Voting card, stored server-side as `settings.queue_mode`.

---

## ADDENDUM: BPM + energy (researched + de-risked 2026-07-15)

**Question:** can we get real BPM for the songs so Journey does true energy sequencing (BPM creep, energy arc) instead of only popularity-based pacing? **Answer: yes, proven.**

**Research findings:**
- **Spotify audio-features API is DEAD for new apps** (deprecated 2024-11-27, 403 for apps created since). Hosted proxies (Musicae/FreqBlog) are paid. Not viable.
- **BPM lookup APIs** (GetSongBPM/Tunebat) match by title+artist → unreliable for this library's messy names ("(radio edit)", "(2007 Remaster)", live cuts); GetSongBPM also requires a public backlink. Poor fit.
- **On-device / local audio analysis is the robust answer** — analyze the actual file: accurate, offline, no keys/attribution, no deprecation risk. Library = **TarsosDSP** (pure-Java, Android-compatible, proven onset/beat detection; its "not real-time" caveat is irrelevant for batch scan-time analysis). Its `core` module needs no javax.sound (feed it PCM floats we decode via MediaCodec).

**De-risk result (ran a numpy+ffmpeg spectral-flux→autocorrelation estimator on 6 real pulled files):** 5/6 within ~2% of known BPM (Dancing Queen 99↔101, Back in Black 92↔92, Thunderstruck 136↔134, Sweet Dreams 123↔126, Billie Jean 117↔117). Take On Me hit the half-tempo octave error (83↔169) — mature libs (TarsosDSP/librosa) correct this with a tempo-preference curve. **No files had a TBPM tag**, so tag-reading alone is not enough. Conclusion: audio analysis is accurate enough; build it.

**Two implementation paths (a genuine fork — user to choose):**
1. **Batch-on-computer (fast, ship now):** pull the library to the Mac (adb), run the ffmpeg+numpy analyzer (add octave-correction + an energy = RMS-loudness × spectral-flux score), produce a `{Artist - Title -> bpm, energy}` map, store on the server (`songs.bpm`, `songs.energy`, matched by title+artist which the server already has from the filename parse). Gets BPM-aware Journey working immediately; re-analysis is a MANUAL step when the library changes. ~40 min one-off (parallelizable to ~10).
2. **On-device (reusable):** bundle TarsosDSP `core` in the app; during scan, MediaCodec-decode a ~30s window per file → BPM + energy; cache per document-URI (incremental — only new files); upload with the catalogue. Self-contained + automatic on every re-scan, but a meaty Android build (decode pipeline + DSP lib + background progress job + first gradle dependency in the project). Adds `implementation` deps to app/build.gradle.kts (mavenCentral available; may need jitpack or a bundled JAR — TarsosDSP core coordinate/JAR to confirm).
3. **Hybrid (recommended):** batch now to ship BPM-aware Journey immediately + validate the experience, add on-device later for the reusable auto-scan workflow.

**How Journey uses BPM+energy (upgrades the arc from popularity-only):**
- Store `bpm` and `energy` per song (schema: `ALTER TABLE songs ADD COLUMN bpm REAL DEFAULT NULL`, `ADD COLUMN energy REAL DEFAULT NULL`).
- **Energy replaces/augments the vote-score in the tiering + build gate:** a song's "peak-worthiness" = blend of votes AND energy/BPM. Big hits that are ALSO high-energy → the true peaks; high-vote ballads → placed in valleys/cool-down, not stacked into the peak.
- **BPM creep:** within the weighted lottery, bias toward candidates whose BPM is close to (or a step above) the last played BPM during build phases, and downward during cool-down — the DJ "1–2 BPM per transition" technique. Add a soft weight term: `w *= bpm_proximity_bonus(last_bpm, cand_bpm, phase)`.
- **Fallback:** songs with NULL bpm/energy (unanalyzed) still work — fall back to vote-score-only weighting for them, so partial coverage degrades gracefully.
- Chart mode ignores bpm/energy entirely (unchanged).

**Test files pulled to /tmp/bpmtest, estimator at /tmp/bpm.py** (spectral-flux onset → autocorrelation, 70–180 BPM window, 40s from t=20s). Reusable for the batch path.

---

## DECISION (2026-07-15): On-device analysis, hand-rolled DSP (no TarsosDSP)

User chose **on-device only** (self-contained, reusable — phone analyses each song on scan, uploads bpm+energy). Implementation choice: **implement the proven spectral-flux→autocorrelation algorithm directly in Kotlin** rather than bundle TarsosDSP — same algorithm class already validated on the real files (5/6 within 2%), ZERO new gradle dependencies (fits the project's bare-framework ethos, avoids TarsosDSP's javax.sound/Android-packaging + FAIL_ON_PROJECT_REPOS repo headaches), and full control over octave-correction (log-normal tempo prior ~120 BPM to fix half/double errors like Take On Me).

Pipeline: `AudioAnalyzer.kt` — MediaExtractor+MediaCodec decode a ~20-30s window (seek ~20s in) → downmix mono → decimate to ~22050 Hz → frame 1024/hop 512 → hand-rolled radix-2 FFT → spectral-flux onset envelope (frame-rate ~43 Hz) → autocorrelation in the 70-180 BPM lag window → octave-corrected BPM. Energy = RMS loudness (+ mean flux) from the same PCM. Cache per SAF document-URI (incremental: only new/changed files re-analyse). Progress UI + resumable background job. Upload bpm+energy with the catalogue. Server: `songs.bpm REAL`, `songs.energy REAL`. Journey uses them per the addendum (energy-weighted tiers + BPM-creep bias); NULL bpm/energy falls back to vote-score-only.

Build stages: (1) analyzer + on-device validation vs Mac numbers on the 6 known songs; (2) cache + background job + progress + fold into scan; (3) server schema + upload + Journey uses bpm/energy. Currently at stage 1.
