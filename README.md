<p align="center"><img src="brand/icon.png" width="128" alt="Lyrebird icon"></p>

<h1 align="center">Lyrebird</h1>
<p align="center"><b>A crowd-voted party jukebox: guests choose, the phone plays, the night flows.</b></p>
<p align="center">Free · Open source (MIT) · Android + PHP</p>

<p align="center"><img src="brand/screenshot.png" width="300" alt="Screenshot"></p>

Lyrebird turns any Android phone and a cheap web host into a jukebox the whole room controls. Guests scan a QR code, search the catalogue and vote. The phone plays the winners through its own crossfading player, pacing the night so it builds instead of lurching between songs.

## Who it's for

- **Weddings and private parties** without a DJ, or with a DJ who wants a hand.
- **Bands** filling the breaks between sets with music the crowd actually asked for.
- **Bars, clubs and social nights** that want requests without a queue at the booth.

## What it does

- **Guest voting page**: search, vote, react and boost, with no app install and no account.
- **Journey mode**: a selection engine borrowed from radio rotation and DJ set design. Energy builds through the night, big songs are spaced out, and popular requests come round fairly.
- **Opening songs and must-plays** so first dances and key moments land when they should.
- **Phone app**: a crossfading player with BPM, key and energy analysis of your library, offline fallback, and full event control.
- **Admin page** for event name, playlists, cooldowns and forced overrides.
- **Runs on cheap shared hosting**: PHP with SQLite or MySQL, and the schema creates itself.

## Why it's free

Party request apps charge per event or per month, and the music already lives on your phone. Lyrebird needs only the phone you own and any basic PHP host, so it costs nothing to run beyond hosting you probably already pay for. It's free because a good party shouldn't come with a licence fee.

## Run

```bash
# server
cd server
cp config.example.php config.php      # set your own admin password and API key
php -S localhost:8000

# android app
cd android/LyrebirdApp
./gradlew assembleDebug
```

In the app's settings, enter your server URL and the same API key. See `server/DEPLOY.md` for hosting, and `docs-journey-mode.md` for how the selection engine works.

## Licence

MIT. Use it, change it, sell it, ship it. See [LICENSE](LICENSE).
