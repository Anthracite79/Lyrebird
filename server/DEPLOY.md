# Deploying the jukebox to shared hosting

The whole app is the `jukebox/` folder. It runs on **SQLite by default — no database
setup needed**. Flip to MySQL only if you ever want to (one line in `config.php`).

## 1. Upload

Put the `jukebox/` folder into your site, e.g. `public_html/jukebox/`, so it's reachable at:

```
https://YOURDOMAIN/jukebox/
```

Upload via **cPanel → File Manager** (drag the folder in, or upload a zip and Extract),
or via FTP/SFTP. Upload everything *except* your local `config.php` and the `data/`
contents — you'll create a fresh config on the server in the next step.

## 2. Create config.php on the server

Copy `config.example.php` to `config.php` (File Manager → right-click → Copy), then edit it:

```php
'db_driver'      => 'sqlite',          // leave as sqlite
'admin_password' => 'CHOOSE_ONE',      // e.g. 2eb9f16dfb4a
'api_key'        => 'PASTE_LONG_RANDOM',// e.g. 7c9afcecdfb15e26c01ead9df04880c30f79ee909f654cb3
```

(Those two suggested values were generated for you — use them or your own. The
`api_key` is the shared secret the phone bridge will send.)

## 3. Make the data folder writable

The SQLite file lives in `jukebox/data/`. It must be writable by PHP:

- In File Manager, select the `data` folder → **Permissions** → set to `755` (or `775`).
- The `data/.htaccess` file (already included) blocks the database from being downloaded
  over the web. Leave it in place.

That's it. Visit `https://YOURDOMAIN/jukebox/admin.php` — the database and tables
create themselves on first load.

## 4. HTTPS

shared hosting issues free SSL (AutoSSL/Let's Encrypt) automatically. Confirm the site loads on
`https://` — the guest page uses `localStorage` and works best over HTTPS. If SSL isn't
active yet, enable it in cPanel → SSL/TLS Status → Run AutoSSL.

## 5. First run at an event

1. Go to `/jukebox/admin.php`, log in.
2. Set the **Event name** (guests see this).
3. Paste each Poweramp folder's songs into **Upload catalogue** (Country / Disco).
   One per line: `Title, Artist` (the third `pa_ref` column is filled in later, when the
   phone bridge is built).
4. Pick the **Active playlist**.
5. Point the QR code at `https://YOURDOMAIN/jukebox/` and print it for the tables.
6. **Reset for new event** before each night wipes votes + play history.

## If you ever want MySQL instead

cPanel → MySQL Databases → create a database + user (give the user all privileges on it).
Then in `config.php` set `'db_driver' => 'mysql'` and fill the `mysql` block with those
credentials. Nothing else changes — the tables auto-create the same way.

## Security checklist

- [ ] Changed `admin_password` and `api_key` from the examples.
- [ ] `data/` is writable and its `.htaccess` is present.
- [ ] Site loads over `https://`.
- [ ] Don't commit/share `config.php` — it holds your secrets.
