<?php
/**
 * Site editor settings. Copy this file to config.php and edit.
 * config.php is blocked from the web by .htaccess and prints nothing if run.
 */
return [
    // Shown in the editor header and lockout emails
    'site_name' => 'Client Business Name',

    // One-time key needed to create the login on first visit.
    // Set a long random value (20+ chars) before uploading, e.g. from a password manager.
    // You can leave it set afterwards: setup is disabled once a login exists.
    'setup_key' => 'CHANGE-ME-to-a-long-random-string',

    // Pages the client can edit: 'auto' = every .html file in the site root,
    // or a list like ['index.html', 'about.html', 'services/index.html']
    'pages' => 'auto',

    // Email alert when someone gets locked out (optional). mail_from should be a real
    // mailbox on this cPanel account so it isn't junked.
    'notify_email' => '',
    'mail_from' => '',

    // Where uploaded images go (relative to the site root)
    'upload_dir' => 'uploads/cms',
    'max_upload_mb' => 10,
    'max_image_px' => 2200,      // longest side; larger photos are scaled down

    // Login protection
    'ip_max_fails' => 5,          // failed tries from one IP before it is locked
    'ip_lock_minutes' => 15,      // doubles on each repeat lockout (max 24 h)
    'account_max_fails' => 20,    // failed tries from ALL IPs in an hour before the login itself pauses
    'account_lock_minutes' => 15,
    'session_idle_minutes' => 30, // signed out after this long with no activity
    'session_max_hours' => 12,
    'force_https' => true,

    // Only set this if the site is behind Cloudflare or another proxy, e.g. 'CF-Connecting-IP'
    'trusted_proxy_header' => '',

    // Where buttons in newly added content blocks point by default (the client can change each one)
    'block_button_link' => '#contact',

    'revisions_keep' => 30,
    'timezone' => 'America/Toronto',

    // Advanced: site folder and public URL relative to this admin folder
    // 'site_root' => __DIR__ . '/..',
    // 'site_url' => '../',
];
