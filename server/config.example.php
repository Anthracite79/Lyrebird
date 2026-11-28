<?php
// Copy this file to config.php and fill in. config.php holds secrets — do not commit it.
return [
    // 'sqlite' for local dev, 'mysql' on shared hosting.
    'db_driver' => 'sqlite',

    // SQLite: a file path outside the web root if you can, else the data/ folder (protected by .htaccess).
    'sqlite_path' => __DIR__ . '/data/jukebox.sqlite',

    // MySQL (shared hosting): create a database + user in cPanel, paste them here.
    'mysql' => [
        'host' => 'localhost',
        'name' => 'REPLACE_DB_NAME',
        'user' => 'REPLACE_DB_USER',
        'pass' => 'REPLACE_DB_PASS',
    ],

    // Admin page password. Change it. (Party-grade auth — see login note in admin.php.)
    'admin_password' => 'change-me',

    // Shared secret the phone bridge sends in the X-Api-Key header. Make it long and random.
    'api_key' => 'change-this-to-a-long-random-string',
];
