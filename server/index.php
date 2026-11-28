<?php
// Guest page. Server-renders the event name for instant paint; the rest is JS against api.php.
require __DIR__ . '/lib.php';
$st = settings();
$event = 'Request the music';   // fixed header — no per-event name shown to guests
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
<meta name="theme-color" content="#17130f">
<title><?= h($event) ?></title>
<style>
  :root {
    /* Stage — the house tobacco & amber (default). Themes below just swap these vars. */
    --bg:#17130f; --bg2:#241a10; --card:#271f16; --card2:#2f261b;
    --ink:#f5eee2; --muted:#b0a08a;
    --amber:#e6a94a; --amber2:#ff5d3b; --amber-ink:#1a1309; --line:#3a2f22; --shadow:rgba(0,0,0,.45);
  }
  :root[data-theme="midnight"]{ --bg:#0b1020; --bg2:#111d3e; --card:#151d33; --card2:#1d284a; --ink:#eaf1ff; --muted:#93a3c4; --amber:#48d6e6; --amber2:#5a8cff; --amber-ink:#03121a; --line:#28334f; }
  :root[data-theme="neon"]{ --bg:#0d0812; --bg2:#1c0d2e; --card:#1c1226; --card2:#281838; --ink:#f7ecff; --muted:#ab93c4; --amber:#ef54be; --amber2:#8b5cf6; --amber-ink:#16041a; --line:#37264e; }
  :root[data-theme="sunset"]{ --bg:#160c13; --bg2:#2c111b; --card:#29171f; --card2:#361f29; --ink:#ffeef0; --muted:#c79aa2; --amber:#ff6f6b; --amber2:#ffb04d; --amber-ink:#2a0a10; --line:#472830; }
  :root[data-theme="emerald"]{ --bg:#08130f; --bg2:#0b2418; --card:#12241c; --card2:#173125; --ink:#e9fff4; --muted:#93bca8; --amber:#34d399; --amber2:#a3e635; --amber-ink:#04140d; --line:#214537; }
  :root[data-theme="mono"]{ --bg:#0e0e10; --bg2:#1c1c20; --card:#1b1b1e; --card2:#242428; --ink:#f4f4f5; --muted:#a1a1aa; --amber:#fafafa; --amber2:#c4c4cc; --amber-ink:#111112; --line:#30303699; }
  * { box-sizing:border-box; -webkit-tap-highlight-color:transparent; }
  html,body { margin:0; }
  body {
    background:var(--bg); color:var(--ink);
    background-image:radial-gradient(130% 75% at 50% -12%, var(--bg2), var(--bg) 62%);
    background-attachment:fixed;
    font:16px/1.45 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;
    padding-bottom:40px; transition:background-color .35s, color .35s;
  }
  .top {
    position:sticky; top:0; z-index:10; background:var(--bg);
    background-image:linear-gradient(180deg, var(--bg2), var(--bg) 92%);
    border-bottom:1px solid var(--line); padding:16px 16px 13px; transition:background .35s, border-color .35s;
  }
  .titlerow { display:flex; align-items:center; gap:10px; }
  .event { flex:1; min-width:0; font:600 1.4rem/1.12 Georgia,'Times New Roman',serif; color:var(--amber);
    margin:0; letter-spacing:.01em; text-shadow:0 1px 14px color-mix(in srgb, var(--amber) 35%, transparent); }
  /* Theme switcher — a live swatch of the current palette; tap to cycle. */
  .themebtn { flex:0 0 auto; width:38px; height:38px; border-radius:50%; cursor:pointer; padding:0;
    border:2px solid color-mix(in srgb, var(--ink) 22%, transparent);
    background:conic-gradient(from 210deg, var(--amber), var(--amber2), var(--amber));
    box-shadow:0 2px 10px var(--shadow), inset 0 0 0 3px var(--bg); transition:transform .15s; }
  .themebtn:active { transform:scale(.88) rotate(20deg); }
  /* animated equaliser next to NOW PLAYING when a track is on */
  .eq[hidden] { display:none; }
  .eq { display:inline-flex; gap:2px; height:11px; align-items:flex-end; margin-left:7px; vertical-align:-1px; }
  .eq i { width:3px; height:35%; background:var(--amber); border-radius:2px; animation:eqbar .9s ease-in-out infinite; }
  .eq i:nth-child(2){ animation-delay:.25s } .eq i:nth-child(3){ animation-delay:.5s } .eq i:nth-child(4){ animation-delay:.12s }
  @keyframes eqbar { 0%,100%{ height:25% } 50%{ height:100% } }
  .npbar { position:relative; display:flex; align-items:center; gap:13px; margin:12px 0 0;
    padding:12px; border:1px solid var(--line); border-radius:16px; overflow:hidden; background:var(--card);
    min-height:64px; box-shadow:0 6px 22px -12px var(--shadow); }
  .npbg { position:absolute; inset:0; background-size:cover; background-position:center;
    filter:blur(28px) brightness(.4) saturate(1.4); opacity:.8; transform:scale(1.3); z-index:0; transition:background-image .5s; }
  .npbar > :not(.npbg) { position:relative; z-index:1; }
  .npart { width:60px; height:60px; border-radius:10px; object-fit:cover; flex:0 0 auto;
    box-shadow:0 4px 14px rgba(0,0,0,.55); background:
      radial-gradient(circle at 50% 50%, color-mix(in srgb,var(--amber) 22%, var(--card2)) 0 18%, var(--card2) 20%),
      linear-gradient(135deg, var(--card2), var(--bg)); }
  .npinfo { flex:1; min-width:0; }
  .nplabel { display:flex; align-items:center; font-size:.64rem; letter-spacing:.22em; text-transform:uppercase; color:var(--amber); font-weight:700; }
  .nptitle { font-weight:700; font-size:1rem; line-height:1.2; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .npartist { color:var(--muted); font-size:.84rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .search { margin:12px 0 0; }
  .search input {
    width:100%; padding:14px 44px 14px 16px; font-size:1.05rem; border-radius:13px;
    border:1px solid var(--line); background:color-mix(in srgb, var(--bg) 70%, #000); color:var(--ink);
    outline:none; transition:border-color .2s, box-shadow .2s;
    background-image:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='20' height='20' fill='none' stroke='%23b0a08a' stroke-width='2' stroke-linecap='round'><circle cx='9' cy='9' r='6.5'/><path d='M14 14l4 4'/></svg>");
    background-repeat:no-repeat; background-position:right 14px center;
  }
  .search input:focus { border-color:var(--amber); box-shadow:0 0 0 3px color-mix(in srgb, var(--amber) 22%, transparent); }
  .search input::placeholder { color:var(--muted); opacity:.7; }
  /* Song chips: one-tap filters under the search box */
  .chips { display:flex; gap:8px; overflow-x:auto; margin:11px -16px 0; padding:0 16px 2px;
    scrollbar-width:none; -webkit-overflow-scrolling:touch; }
  .chips::-webkit-scrollbar { display:none; }
  .chip { flex:0 0 auto; padding:9px 15px; border-radius:99px; font:inherit; font-size:.88rem; font-weight:600;
    border:1px solid var(--line); background:color-mix(in srgb, var(--bg) 60%, var(--card)); color:var(--ink);
    cursor:pointer; transition:background .12s, color .12s, border-color .12s, transform .06s; }
  .chip:active { transform:scale(.96); }
  .chip.on { background:var(--amber); color:var(--amber-ink); border-color:var(--amber); }
  .hint { text-align:center; color:var(--muted); font-size:.8rem; margin:10px 16px 0; }
  .list { padding:10px 12px 0; display:flex; flex-direction:column; gap:8px; max-width:640px; margin:0 auto; }
  .song {
    display:flex; align-items:center; gap:12px; width:100%; text-align:left;
    background:var(--card); background-image:linear-gradient(180deg, var(--card2), var(--card));
    border:1px solid var(--line); border-radius:15px;
    padding:13px 13px; color:var(--ink); font:inherit; cursor:pointer;
    transition:background .12s, border-color .12s, transform .06s, box-shadow .12s;
  }
  .song:active { transform:scale(.99); }
  .song.voted { border-color:var(--amber); box-shadow:0 0 0 1px var(--amber), 0 8px 20px -12px color-mix(in srgb,var(--amber) 60%, transparent); }
  .song .meta { flex:1; min-width:0; }
  .song .title { font-weight:600; font-size:1.02rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .song .artist { color:var(--muted); font-size:.85rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-top:1px; }
  .vote {
    flex:0 0 auto; display:flex; flex-direction:column; align-items:center; justify-content:center;
    min-width:56px; padding:7px 8px; border-radius:12px; border:1.5px solid color-mix(in srgb,var(--amber) 45%, var(--line));
    background:color-mix(in srgb, var(--amber) 9%, var(--bg)); color:var(--amber);
    transition:background .12s, color .12s, border-color .12s;
  }
  .voted .vote { background:linear-gradient(180deg, var(--amber), color-mix(in srgb,var(--amber) 82%, #000));
    color:var(--amber-ink); border-color:var(--amber); }
  .vote .arrow { font-size:1.02rem; line-height:1; }
  .vote .count { font-size:1.05rem; font-weight:800; line-height:1.2; }
  /* "Your picks": where this guest's songs sit in the queue */
  .mine { max-width:640px; margin:10px auto 0; padding:0 12px; }
  .mine h2 { font-size:.78rem; font-weight:800; color:var(--muted); margin:0 2px 6px; }
  .pick { display:flex; align-items:center; gap:12px; padding:10px 13px; margin-bottom:6px; border-radius:13px;
    background:color-mix(in srgb,var(--amber) 12%, var(--card)); border:1px solid color-mix(in srgb,var(--amber) 40%, var(--line)); }
  .pick .pos { flex:0 0 auto; min-width:34px; font-weight:800; font-size:1.05rem; color:var(--amber); }
  .pick .meta { flex:1; min-width:0; }
  .pick .title { font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .pick .artist { color:var(--muted); font-size:.82rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .pick .eta { flex:0 0 auto; font-size:.85rem; font-weight:700; color:var(--amber); text-align:right; }
  .empty { text-align:center; color:var(--muted); padding:48px 20px; }
  .paused { text-align:center; background:color-mix(in srgb,var(--amber) 16%, var(--card));
    color:var(--amber); border:1px solid color-mix(in srgb,var(--amber) 40%, var(--line));
    border-radius:12px; padding:12px; margin:12px; font-weight:600; }
  /* live reactions + hype meter */
  .npreact { display:flex; align-items:center; gap:8px; margin:11px 0 0; }
  .rbtn { flex:0 0 auto; font-size:1.2rem; line-height:1; padding:9px 11px; border-radius:12px;
    border:1px solid var(--line); background:color-mix(in srgb, var(--bg) 60%, var(--card)); cursor:pointer; transition:transform .08s; }
  .rbtn:active { transform:scale(1.3); }
  .hype { flex:1; height:12px; border-radius:99px; background:color-mix(in srgb,var(--bg) 70%,#000); border:1px solid var(--line); overflow:hidden; }
  .hype > i { display:block; height:100%; width:0; border-radius:99px;
    background:linear-gradient(90deg,var(--amber),var(--amber2)); transition:width .6s ease;
    box-shadow:0 0 12px color-mix(in srgb,var(--amber2) 60%, transparent); }
  .floats { position:fixed; inset:0; pointer-events:none; overflow:hidden; z-index:15; }
  .floats .f { position:absolute; bottom:90px; font-size:1.7rem; will-change:transform,opacity;
    animation:floatup 2.6s ease-out forwards; }
  @keyframes floatup {
    0% { transform:translateY(0) scale(.6); opacity:0; }
    12% { opacity:1; }
    100% { transform:translateY(-64vh) scale(1.25); opacity:0; }
  }
  .conf { position:absolute; top:-14px; width:9px; height:15px; border-radius:2px;
    will-change:transform; animation:conffall linear forwards; }
  @keyframes conffall { to { transform:translateY(108vh) rotate(600deg); opacity:.85; } }
  /* boost button on each row */
  .boost { flex:0 0 auto; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:3px;
    min-width:52px; padding:6px 6px; border-radius:12px; border:1.5px solid var(--line);
    background:color-mix(in srgb, var(--bg) 60%, var(--card)); color:var(--muted);
    cursor:pointer; opacity:.55; transition:opacity .12s, transform .05s, box-shadow .12s, color .12s, border-color .12s; }
  .boost .bicon { width:17px; height:17px; background:currentColor; display:block;
    -webkit-mask:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'><polygon points='13 2 3 14 12 14 11 22 21 10 12 10 13 2'/></svg>") center/contain no-repeat;
    mask:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'><polygon points='13 2 3 14 12 14 11 22 21 10 12 10 13 2'/></svg>") center/contain no-repeat; }
  .boost .blabel { font-size:.55rem; font-weight:800; letter-spacing:.09em; line-height:1; }
  .boost.ready { opacity:1; color:var(--amber2); border-color:var(--amber2);
    box-shadow:0 0 0 1px color-mix(in srgb,var(--amber2) 45%, transparent), 0 0 18px -7px var(--amber2); }
  .boost:active { transform:scale(.9); }
  .song.boosted { border-color:var(--amber2); box-shadow:0 0 0 1px var(--amber2); }
  .toast {
    position:fixed; left:50%; bottom:24px; transform:translateX(-50%) translateY(20px) scale(.9);
    background:var(--amber); color:var(--amber-ink); font-weight:800; font-size:1.08rem; padding:15px 24px;
    max-width:88vw; text-align:center; border-radius:99px; box-shadow:0 8px 28px rgba(0,0,0,.5); opacity:0; pointer-events:none;
    transition:opacity .18s, transform .18s; z-index:30;
  }
  .toast.show { opacity:1; transform:translateX(-50%) translateY(0) scale(1); }
  .toast.remove { background:var(--card2); color:var(--ink); border:1px solid var(--line); }
  /* Unmissable confirmation pulse on the tapped song — for guests who are, let's say, distracted */
  .song.flash { animation:voteFlash .55s cubic-bezier(.34,1.56,.64,1); }
  @keyframes voteFlash {
    0%   { transform:scale(1);    box-shadow:0 0 0 0 color-mix(in srgb,var(--amber) 85%, transparent); }
    35%  { transform:scale(1.04); box-shadow:0 0 0 12px color-mix(in srgb,var(--amber) 0%, transparent); }
    100% { transform:scale(1);    box-shadow:0 0 0 12px color-mix(in srgb,var(--amber) 0%, transparent); }
  }
  /* Removal gets its own equally obvious pulse (muted, shrinking) — without this the "on" flash
     is unmistakable but taking a vote back just quietly reverts the border, which reads as
     nothing happened. */
  .song.flash-remove { animation:voteFlashRemove .45s ease-out; }
  @keyframes voteFlashRemove {
    0%   { transform:scale(1);    box-shadow:0 0 0 0 rgba(176,160,138,.65); background:var(--card2); }
    40%  { transform:scale(.965); box-shadow:0 0 0 10px rgba(176,160,138,0); }
    100% { transform:scale(1);    box-shadow:0 0 0 10px rgba(176,160,138,0); }
  }
  .vote .arrow.check { color:inherit; font-weight:900; }
</style>
</head>
<body>
  <div class="top">
    <div class="titlerow">
      <h1 class="event" id="event"><?= h($event) ?></h1>
      <button class="themebtn" id="themebtn" type="button" aria-label="Change colour theme"></button>
    </div>
    <div class="npbar">
      <div class="npbg" id="npbg"></div>
      <img class="npart" id="npart" alt="">
      <div class="npinfo">
        <div class="nplabel">Now Playing<span class="eq" id="eq" hidden><i></i><i></i><i></i><i></i></span></div>
        <div class="nptitle" id="nptitle">Waiting for the first song…</div>
        <div class="npartist" id="npartist"></div>
      </div>
    </div>
    <div class="search"><input id="q" type="search" inputmode="search" autocomplete="off"
      placeholder="Search a song or artist…" aria-label="Search songs"></div>
    <div class="chips" id="chips"></div>
  </div>
  <div class="floats" id="floats"></div>
  <p class="hint">Tap a song to vote · ⚡ Boost jumps it up the queue</p>
  <div class="paused" id="band" hidden>The band's playing live. Vote now and your songs play at the break.</div>
  <div class="paused" id="paused" hidden>Voting is paused by the DJ right now.</div>
  <div class="paused" id="offline" hidden>📴 The jukebox isn't connected right now — voting will reopen when it's back.</div>
  <div class="mine" id="mine" hidden></div>
  <div class="list" id="list"></div>
  <div class="empty" id="empty" hidden>No songs match — try a different word.</div>

  <div class="toast" id="toast"></div>

<script>
// All dynamic content is inserted via textContent / DOM nodes — no innerHTML, no XSS surface.
const guest = (() => {
  let g = localStorage.getItem('jukebox_guest');
  if (!g) { g = (crypto.randomUUID ? crypto.randomUUID() : String(Math.random()).slice(2) + Date.now());
            localStorage.setItem('jukebox_guest', g); }
  return g;
})();

// ---- colour themes (persisted per guest) ----
const THEMES = [
  { id:'',         name:'Stage',    chrome:'#17130f' },
  { id:'midnight', name:'Midnight', chrome:'#0b1020' },
  { id:'neon',     name:'Neon',     chrome:'#0d0812' },
  { id:'sunset',   name:'Sunset',   chrome:'#160c13' },
  { id:'emerald',  name:'Emerald',  chrome:'#08130f' },
  { id:'mono',     name:'Mono',     chrome:'#0e0e10' },
];
function applyTheme(id) {
  const t = THEMES.find(x => x.id === id) || THEMES[0];
  if (t.id) document.documentElement.setAttribute('data-theme', t.id);
  else document.documentElement.removeAttribute('data-theme');
  document.querySelector('meta[name=theme-color]').setAttribute('content', t.chrome);
  localStorage.setItem('jukebox_theme', t.id);
}
applyTheme(localStorage.getItem('jukebox_theme') || '');
document.getElementById('themebtn').addEventListener('click', () => {
  const cur = localStorage.getItem('jukebox_theme') || '';
  const next = THEMES[(THEMES.findIndex(x => x.id === cur) + 1) % THEMES.length];
  applyTheme(next.id);
  vibrate(15); toast('🎨 ' + next.name);
});

let songs = [];
let query = '';
let chip = '';          // active song chip ('' = all songs)
let bandOn = false;
const chipsEl = document.getElementById('chips');
let chipsSig = '';
function renderChips(list) {
  list = list || [];
  if (chip && !list.some(c => c.id === chip)) chip = '';   // pool changed under us
  const sig = JSON.stringify(list) + chip;
  if (sig === chipsSig) return;
  chipsSig = sig;
  chipsEl.replaceChildren(...list.map(c => {
    const b = el('button', 'chip' + (c.id === chip ? ' on' : ''), c.label);
    b.type = 'button';
    b.setAttribute('aria-pressed', c.id === chip ? 'true' : 'false');
    b.onclick = () => { chip = chip === c.id ? '' : c.id; vibrate(12); renderChips(list); load(); };
    return b;
  }));
}
function updateBand() {
  document.getElementById('band').hidden = !bandOn;
  if (bandOn) setNow(null);
}
let voting = false;   // suppress poll re-render briefly after a tap so it doesn't jump under the finger
let boostUsed = false;    // this guest's one boost for the event, already spent?
let lastReact = {};       // last-seen reaction counts, so we only float the NEW ones
let lastPick = 0;         // last now-playing id we already celebrated
let votesUsed = 0, voteLimit = 5;   // each guest holds at most voteLimit active votes
// Remember which songs THIS guest voted for (survives the server clearing votes on play), so we
// can throw confetti when one of them starts.
const myVotes = new Set(JSON.parse(localStorage.getItem('jukebox_myvotes') || '[]'));
function saveVotes() { localStorage.setItem('jukebox_myvotes', JSON.stringify([...myVotes])); }
const listEl = document.getElementById('list');
const emptyEl = document.getElementById('empty');
const pausedEl = document.getElementById('paused');
const offlineEl = document.getElementById('offline');
let connected = true;   // is the jukebox phone live? guests can only vote while it is
function updateConnected() { offlineEl.hidden = connected; }
const toastEl = document.getElementById('toast');
const floatsEl = document.getElementById('floats');
const hintEl = document.querySelector('.hint');

function updateVotesInfo() {
  const left = Math.max(0, voteLimit - votesUsed);
  hintEl.textContent = `${left} of ${voteLimit} votes left · ⚡ Boost jumps the queue`;
}

function toast(msg, kind) {
  toastEl.textContent = msg;
  toastEl.classList.toggle('remove', kind === 'remove');
  toastEl.classList.add('show');
  clearTimeout(toast._t); toast._t = setTimeout(() => toastEl.classList.remove('show'), 2200);
}

// Haptic buzz so a vote/boost is felt, not just seen — useful in a loud, dim, distracted room.
// Silently does nothing on devices/browsers without vibration support (e.g. iOS Safari).
function vibrate(pattern) { try { navigator.vibrate && navigator.vibrate(pattern); } catch (e) {} }

function truncate(s, n) { return s.length > n ? s.slice(0, n - 1) + '…' : s; }

// Spell a leading number out so "The 4 Seasons" files under F (four), not jammed at the top.
function numToWords(n) {
  n = parseInt(n, 10); if (isNaN(n)) return '';
  const ones = ['zero','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen'];
  const tens = ['','','twenty','thirty','forty','fifty','sixty','seventy','eighty','ninety'];
  if (n < 20) return ones[n];
  if (n < 100) return tens[(n/10)|0] + (n%10 ? ' ' + ones[n%10] : '');
  if (n < 1000) return ones[(n/100)|0] + ' hundred' + (n%100 ? ' ' + numToWords(n%100) : '');
  return numToWords((n/1000)|0) + ' thousand' + (n%1000 ? ' ' + numToWords(n%1000) : '');
}
// Proper alphabetical by artist (ignore a leading "The/A/An", spell leading numbers, case- and
// accent-insensitive), then by title. Same order regardless of folder — in party mode all genres interleave A–Z.
function artistKey(s) {
  let k = (s.artist || '').toLowerCase().replace(/^(the|a|an)\s+/, '').trim();
  const m = k.match(/^(\d+)(.*)$/);
  if (m) k = numToWords(m[1]) + m[2];
  return k;
}
function sortSongs(arr) {
  if (chip === 'popular') return arr.slice().sort((a, b) => b.votes - a.votes || a.title.localeCompare(b.title));
  return arr.slice().sort((a, b) =>
    artistKey(a).localeCompare(artistKey(b), undefined, { sensitivity: 'base' }) ||
    (a.title || '').localeCompare(b.title || '', undefined, { sensitivity: 'base', numeric: true }));
}

function el(tag, cls, text) {
  const e = document.createElement(tag);
  if (cls) e.className = cls;
  if (text != null) e.textContent = text;
  return e;
}

let lastSig = '';
let flashId = null;     // song id to play the confirmation pulse on for its next render
let flashKind = 'add';  // 'add' (amber glow) or 'remove' (muted shrink)
function render() {
  const rows = sortSongs(songs);
  const ready = boostUsed ? 0 : 1;
  // Skip rebuilding (and jumping scroll to the top) when nothing has actually changed — the
  // list refreshes every 5s, and with 1000+ songs a needless rebuild is jarring mid-scroll.
  const sig = query + chip + '|' + ready + '|' + rows.map(s => s.id + ':' + s.votes + ':' + (s.voted ? 1 : 0) + ':' + (s.boosted ? 1 : 0)).join(',');
  if (sig === lastSig) return;
  const sameQuery = lastSig.startsWith(query + chip + '|');
  lastSig = sig;
  emptyEl.hidden = rows.length > 0;
  emptyEl.textContent = chip === 'popular' && !query ? 'No votes yet. Be the first!' : 'No songs match — try a different word.';
  const y = window.scrollY;
  const frag = document.createDocumentFragment();
  for (const s of rows) {
    const flashing = s.id === flashId;
    const flashClass = flashing ? (flashKind === 'remove' ? ' flash-remove' : ' flash') : '';
    const row = el('div', 'song' + (s.voted ? ' voted' : '') + (s.boosted ? ' boosted' : '') + flashClass);
    const meta = el('div', 'meta');
    meta.appendChild(el('div', 'title', s.title));
    meta.appendChild(el('div', 'artist', s.artist));
    const boost = el('button', 'boost' + (ready ? ' ready' : ''));
    boost.type = 'button';
    boost.setAttribute('aria-label', 'Boost — jump the queue');
    boost.appendChild(el('span', 'bicon'));
    boost.appendChild(el('span', 'blabel', 'BOOST'));
    boost.onclick = (e) => { e.stopPropagation(); boostSong(s); };
    const vote = el('div', 'vote');
    vote.appendChild(el('span', 'arrow' + (s.voted ? ' check' : ''), s.voted ? '✓' : '▲'));
    vote.appendChild(el('span', 'count', s.votes));
    row.appendChild(meta); row.appendChild(boost); row.appendChild(vote);
    row.onclick = () => castVote(s);
    frag.appendChild(row);
  }
  listEl.replaceChildren(frag);
  window.scrollTo(0, sameQuery ? y : 0);   // keep place on refresh; jump to top on a new search
}

// "Your picks": each song this guest voted for, its place in the queue and roughly when it plays.
const mineEl = document.getElementById('mine');
function etaText(p) { return p.pos === 1 ? 'Up next' : (p.eta <= 1 ? 'about 1 min' : `about ${p.eta} min`); }
let mineSig = '';
function renderMine(picks) {
  const sig = JSON.stringify(picks || []);
  if (sig === mineSig) return;
  mineSig = sig;
  mineEl.hidden = !picks || !picks.length;
  if (mineEl.hidden) return;
  const frag = document.createDocumentFragment();
  frag.appendChild(el('h2', '', picks.length === 1 ? 'Your pick' : 'Your picks'));
  for (const p of picks) {
    const row = el('div', 'pick');
    row.appendChild(el('div', 'pos', '#' + p.pos));
    const meta = el('div', 'meta');
    meta.appendChild(el('div', 'title', p.title));
    meta.appendChild(el('div', 'artist', p.artist));
    row.appendChild(meta);
    row.appendChild(el('div', 'eta', etaText(p)));
    frag.appendChild(row);
  }
  mineEl.replaceChildren(frag);
}

async function castVote(s) {
  if (!connected) {
    vibrate(60);
    toast('📴 The jukebox isn\'t connected — voting will reopen when it\'s back', 'remove');
    return;
  }
  if (!s.voted && votesUsed >= voteLimit) {
    vibrate(80);
    toast(`All ${voteLimit} votes used — they come back as songs play`, 'remove');
    return;
  }
  const wasVoted = s.voted;
  s.voted = !s.voted; s.votes += s.voted ? 1 : -1;   // optimistic
  votesUsed += s.voted ? 1 : -1;
  if (s.voted) myVotes.add(s.id); else myVotes.delete(s.id);
  saveVotes(); updateVotesInfo();
  voting = true;
  // Immediate, unmissable confirmation — buzz + pulse + big toast, all before the network call
  // even starts, so a vote never feels like it "might not have registered".
  flashKind = wasVoted ? 'remove' : 'add';
  flashId = s.id;
  setTimeout(() => { flashId = null; }, 700);
  if (!wasVoted) {
    vibrate(35);
    toast(`✓ Voted for "${truncate(s.title, 34)}"`);
  } else {
    vibrate(30);
    toast(`Vote removed from "${truncate(s.title, 34)}"`, 'remove');
  }
  render();
  try {
    const r = await fetch('api.php?a=vote', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ song_id: s.id, guest })
    });
    const d = await r.json();
    if (r.ok && typeof d.votes === 'number') {
      s.votes = d.votes; s.voted = d.voted;
      if (typeof d.votes_used === 'number') votesUsed = d.votes_used;
      if (d.voted && d.pos) setTimeout(() => toast(`"${truncate(s.title, 28)}" is #${d.pos} · ${etaText(d).toLowerCase()}`), 1200);
      load();
    } else if (d.error === 'vote_limit') {   // server said no — undo the optimistic add
      s.voted = false; s.votes = Math.max(0, s.votes - 1); votesUsed = Math.max(0, votesUsed - 1);
      myVotes.delete(s.id); saveVotes();
      toast(`All ${voteLimit} votes used — they come back as songs play`);
    } else if (d.error === 'paused') { toast('Voting is paused'); await load(); }
    else if (d.error === 'offline') { connected = false; updateConnected(); toast('📴 Jukebox offline — vote not counted', 'remove'); await load(); }
  } catch (e) { /* keep optimistic state; next poll reconciles */ }
  setTimeout(() => { voting = false; }, 400);
  updateVotesInfo(); render();
}

async function boostSong(s) {
  if (!connected) { vibrate(60); toast('📴 The jukebox isn\'t connected — try again when it\'s back', 'remove'); return; }
  if (boostUsed) { toast('⚡ You\'ve already used your one boost tonight'); return; }
  boostUsed = true; vibrate([25, 40, 60]); render();   // optimistic lock so it can't be double-tapped
  try {
    const r = await fetch('api.php?a=boost', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ song_id: s.id, guest })
    });
    const d = await r.json();
    if (r.ok && d.ok) { s.boosted = true; burst('⚡'); toast('⚡ Boosted — jumping the queue!'); }
    else if (d.error === 'offline') { boostUsed = false; connected = false; updateConnected(); toast('📴 Jukebox offline — try again when it\'s back', 'remove'); }
    else if (d.error === 'already_used') { toast('⚡ You\'ve already used your one boost tonight'); }
    else if (d.error === 'paused') { boostUsed = false; toast('Voting is paused'); }
    else { boostUsed = false; toast('Could not boost'); }
  } catch (e) { /* keep optimistic lock; next poll reconciles */ }
  render();
}

function spawnFloat(emoji) {
  const f = el('span', 'f', emoji);
  f.style.left = (8 + Math.random() * 84) + 'vw';
  f.style.animationDelay = (Math.random() * 0.25) + 's';
  floatsEl.appendChild(f);
  setTimeout(() => f.remove(), 3000);
}

function burst(emoji) { for (let i = 0; i < 8; i++) setTimeout(() => spawnFloat(emoji), i * 60); }

function confetti() {
  const colors = ['#e6a94a', '#ff5d3b', '#f5eee2', '#7ad0a0', '#6aa8ff'];
  for (let i = 0; i < 44; i++) {
    const c = el('span', 'conf');
    c.style.left = Math.random() * 100 + 'vw';
    c.style.background = colors[i % colors.length];
    c.style.animationDuration = (1.6 + Math.random() * 1.4) + 's';
    c.style.transform = 'rotate(' + (Math.random() * 360) + 'deg)';
    floatsEl.appendChild(c);
    setTimeout(() => c.remove(), 3200);
  }
}

function celebrate(title) {
  confetti();
  toast('🎉 Your pick — ' + title + ' — is playing!');
}

let npArtUrl = null;
function setNow(np) {
  const art = document.getElementById('npart'), bg = document.getElementById('npbg');
  const title = document.getElementById('nptitle'), artist = document.getElementById('npartist');
  document.getElementById('eq').hidden = !np || bandOn;
  if (!np || bandOn) {
    title.textContent = bandOn ? 'The band is on stage' : 'Waiting for the first song…';
    artist.textContent = bandOn ? 'Your votes play at the break' : '';
    art.removeAttribute('src'); bg.style.backgroundImage = ''; npArtUrl = null;
    return;
  }
  title.textContent = np.title; artist.textContent = np.artist;
  if (np.artwork && np.artwork !== npArtUrl) {
    npArtUrl = np.artwork; art.src = np.artwork; bg.style.backgroundImage = 'url("' + np.artwork + '")';
  } else if (!np.artwork) {
    art.removeAttribute('src'); bg.style.backgroundImage = ''; npArtUrl = null;
  }
}

async function load() {
  try {
    const r = await fetch('api.php?a=songs&guest=' + encodeURIComponent(guest) + '&q=' + encodeURIComponent(query) + '&chip=' + encodeURIComponent(chip));
    const d = await r.json();
    pausedEl.hidden = !d.paused;
    if (typeof d.connected !== 'undefined') { connected = d.connected !== 0; updateConnected(); }
    boostUsed = !!d.boost_used;
    voteLimit = d.vote_limit || 5;
    if (!voting) { votesUsed = d.votes_used || 0; updateVotesInfo(); }
    if (!voting) { songs = d.songs || []; render(); }
    renderMine(d.mine);
    renderChips(d.chips);
    if (typeof d.band_on !== 'undefined' && !!d.band_on !== bandOn) { bandOn = !!d.band_on; updateBand(); }
  } catch (e) {}
}

async function loadNow() {
  try {
    const d = await (await fetch('api.php?a=now')).json();
    if (typeof d.connected !== 'undefined') { connected = d.connected !== 0; updateConnected(); }
    const np = d.now_playing;
    if (typeof d.band_on !== 'undefined') bandOn = !!d.band_on;
    updateBand();
    setNow(np);
    // A song YOU voted for just started — throw confetti.
    if (np && np.id && np.id !== lastPick && myVotes.has(np.id)) {
      lastPick = np.id; myVotes.delete(np.id); saveVotes(); celebrate(np.title);
    }
  } catch (e) {}
}

let searchTimer;
document.getElementById('q').addEventListener('input', e => {
  query = e.target.value;
  clearTimeout(searchTimer);
  searchTimer = setTimeout(load, 200);   // server-side search (scales to party mode)
});

load(); loadNow();
setInterval(load, 5000);
setInterval(loadNow, 3000);
</script>
</body>
</html>
