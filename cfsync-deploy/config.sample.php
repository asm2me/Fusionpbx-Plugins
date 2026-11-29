<?php
/**
 * Copy this file to config.php and fill in real values.
 * config.php itself is NOT committed to any public repo — it holds secrets.
 */
return [
    // Hestia is called over its loopback address so the server's own
    // "Allowed IP addresses for API" whitelist (Server > Configure >
    // Security > System > API) only needs to list 127.0.0.1.
    'hestia_host' => '127.0.0.1',
    'hestia_port' => 8083,

    // Access key created under Server > Access Keys, scoped to
    // "update-dns-records" only (least privilege — no admin/*).
    'hestia_access_code' => 'REPLACE_ME',
    'hestia_secret_code' => 'REPLACE_ME',

    // The Hestia user that owns the DNS domains (usually "admin").
    'hestia_user' => 'admin',

    // bcrypt hash for this tool's own login screen.
    // Generate with: php -r "echo password_hash('your-password', PASSWORD_BCRYPT), \"\n\";"
    'app_password_hash' => 'REPLACE_ME',
];
