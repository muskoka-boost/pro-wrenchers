<?php
// Copy to config.php on cPanel only. Never commit config.php or use real addresses in tests.
// No mailbox has been verified: empty addresses intentionally disable sending (HTTP 503).
// MAIL_TO: verified business quote inbox. MAIL_FROM: existing cPanel-hosted mailbox
// with SPF/DKIM configured; preserve any Microsoft 365 MX/autodiscover records.
// mail() acceptance is not proof of inbox delivery. Verify production delivery separately.
// config.php must be gitignored and denied by .htaccess. Tests use a separate scratch copy.
// PHP 7.4+ required. No background sending or customer confirmation emails.
return [
    'MAIL_TO' => '',
    'MAIL_FROM' => '',
    'MAIL_FROM_NAME' => 'Pro Wrenchers',
    'SUBJECT_PREFIX' => 'Pro Wrenchers quote request',
    'RATE_LIMIT_PER_HOUR' => 5,
];
