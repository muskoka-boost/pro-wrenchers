<?php
/** Authentication: single designated account, bcrypt/argon2 hashes, lockout. */
defined('BCMS') || exit;

final class BcmsAuth
{
    public static function user(): ?array
    {
        $u = bcms_data_get('user', null);
        return (is_array($u) && !empty($u['username']) && !empty($u['hash'])) ? $u : null;
    }

    public static function algo()
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }

    public static function passwordProblem(string $pw, string $username): ?string
    {
        if (strlen($pw) < 10) return 'Use at least 10 characters.';
        if (strlen($pw) > 200) return 'That password is too long.';
        if (strcasecmp($pw, $username) === 0) return 'The password can\'t be the same as the username.';
        $common = ['password123','1234567890','qwertyuiop','password1!','letmein123','welcome123','admin12345'];
        if (in_array(strtolower($pw), $common, true)) return 'That password is too common.';
        return null;
    }

    public static function createUser(string $username, string $pw): void
    {
        bcms_data_put('user', [
            'username' => $username,
            'hash' => password_hash($pw, self::algo()),
            'pw_ver' => bin2hex(random_bytes(8)),
            'created' => date('c'),
            'changed' => date('c'),
        ]);
    }

    public static function setPassword(string $pw): void
    {
        $u = self::user();
        $u['hash'] = password_hash($pw, self::algo());
        $u['pw_ver'] = bin2hex(random_bytes(8));     // signs out every other session
        $u['changed'] = date('c');
        bcms_data_put('user', $u);
        $_SESSION['pw_ver'] = $u['pw_ver'];
    }

    public static function verifyCurrent(string $pw): bool
    {
        $u = self::user();
        return $u && password_verify($pw, $u['hash']);
    }

    private static function ipKey(): string { return substr(hash('sha256', 'bcms|' . bcms_ip()), 0, 24); }

    /** Seconds remaining if locked, else 0. */
    public static function lockedFor(): int
    {
        $t = bcms_data_get('throttle', []);
        $now = time();
        $ip = $t['ip'][self::ipKey()]['until'] ?? 0;
        $ac = $t['acct']['until'] ?? 0;
        return max(0, max($ip, $ac) - $now);
    }

    /** @return array [status ('ok'|'bad'|'locked'), secondsLocked] */
    public static function attempt(string $username, string $pw): array
    {
        $cfg = bcms_config();
        $wait = self::lockedFor();
        if ($wait > 0) { bcms_log('login_blocked_locked', ['user' => $username]); return ['locked', $wait]; }

        $u = self::user();
        $dummy = '$2y$10$.vGA1O9wmRjrwAVXD98HNOgsNpDczlqm3Jq7KnEd1rVAGv3Fykk1a';   // equalise timing
        $okUser = $u && hash_equals(strtolower($u['username']), strtolower($username));
        $okPw = password_verify($pw, $okUser ? $u['hash'] : $dummy);

        if ($okUser && $okPw) {
            bcms_data_update('throttle', function (&$t) { unset($t['ip'][self::ipKey()]); $t['acct'] = ['fails' => 0, 'until' => 0]; });
            if (password_needs_rehash($u['hash'], self::algo())) { $u['hash'] = password_hash($pw, self::algo()); bcms_data_put('user', $u); }
            session_regenerate_id(true);
            $_SESSION = [
                'uid' => $u['username'], 'pw_ver' => $u['pw_ver'], 'login_at' => time(), 'seen' => time(),
                'ua' => hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''), 'csrf' => bin2hex(random_bytes(32)),
            ];
            bcms_log('login_ok', ['user' => $u['username']]);
            return ['ok', 0];
        }

        $now = time();
        $lockedNow = bcms_data_update('throttle', function (&$t) use ($cfg, $now) {
            $k = self::ipKey();
            $r = $t['ip'][$k] ?? ['fails' => 0, 'first' => $now, 'until' => 0, 'strikes' => 0, 'last' => 0];
            if ($now - ($r['last'] ?? 0) > 86400) $r['strikes'] = 0;                 // forgive after a quiet day
            if ($now - ($r['first'] ?? $now) > 3600) { $r['fails'] = 0; $r['first'] = $now; }
            $r['fails']++; $r['last'] = $now;
            $locked = 0;
            if ($r['fails'] >= $cfg['ip_max_fails']) {
                $mins = min(1440, $cfg['ip_lock_minutes'] * (2 ** $r['strikes']));  // 15, 30, 60 ... max 24h
                $r['until'] = $now + $mins * 60; $r['strikes']++; $r['fails'] = 0; $r['first'] = $now;
                $locked = $mins;
            }
            $t['ip'][$k] = $r;
            $a = $t['acct'] ?? ['fails' => 0, 'until' => 0, 'first' => $now];
            if ($now - ($a['first'] ?? $now) > 3600) { $a['fails'] = 0; $a['first'] = $now; }
            $a['fails']++;
            if ($a['fails'] >= $cfg['account_max_fails']) {
                $a['until'] = $now + $cfg['account_lock_minutes'] * 60; $a['fails'] = 0; $a['first'] = $now;
                $locked = max($locked, -1);
            }
            $t['acct'] = $a;
            // prune stale IP records
            foreach ($t['ip'] as $kk => $rr) if ($now - ($rr['last'] ?? 0) > 172800) unset($t['ip'][$kk]);
            return $locked;
        });
        bcms_log('login_fail', ['user' => mb_substr($username, 0, 60)]);
        if ($lockedNow !== 0) {
            bcms_log('lockout', ['minutes' => $lockedNow === -1 ? $cfg['account_lock_minutes'] . ' (account-wide)' : $lockedNow]);
            self::notify('Login lockout on ' . $cfg['site_name'] . ' editor',
                "Too many failed sign-in attempts on the website editor.\n\nIP: " . bcms_ip() . "\nTime: " . date('Y-m-d H:i:s') .
                "\nUsername tried: " . mb_substr($username, 0, 60) . "\n\nIf this wasn't you, no action is needed: the login is locked temporarily.");
        }
        usleep(random_int(400000, 900000));
        $wait = self::lockedFor();
        return $wait > 0 ? ['locked', $wait] : ['bad', 0];
    }

    public static function notify(string $subject, string $body): void
    {
        $cfg = bcms_config();
        if (!$cfg['notify_email'] || !function_exists('mail')) return;
        $to = filter_var($cfg['notify_email'], FILTER_VALIDATE_EMAIL);
        if (!$to) return;
        $headers = ['Content-Type' => 'text/plain; charset=utf-8'];
        if ($cfg['mail_from'] && filter_var($cfg['mail_from'], FILTER_VALIDATE_EMAIL)) $headers['From'] = $cfg['mail_from'];
        @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    }

    /** Validate the current session. Returns username or null. */
    public static function check(): ?string
    {
        if (empty($_SESSION['uid'])) return null;
        $cfg = bcms_config();
        $u = self::user();
        $now = time();
        $bad = !$u
            || !hash_equals($u['username'], (string)$_SESSION['uid'])
            || !hash_equals($u['pw_ver'], (string)($_SESSION['pw_ver'] ?? ''))
            || !hash_equals((string)($_SESSION['ua'] ?? ''), hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''))
            || $now - ($_SESSION['seen'] ?? 0) > $cfg['session_idle_minutes'] * 60
            || $now - ($_SESSION['login_at'] ?? 0) > $cfg['session_max_hours'] * 3600;
        if ($bad) {
            $expired = !empty($_SESSION['uid']);
            self::logout();
            if ($expired) { bcms_session_start(); bcms_flash('You were signed out. Please sign in again.', 'info'); }
            return null;
        }
        $_SESSION['seen'] = $now;
        if ($now - ($_SESSION['rotated'] ?? $_SESSION['login_at']) > 900) { session_regenerate_id(true); $_SESSION['rotated'] = $now; }
        return $u['username'];
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
        }
        @session_destroy();
    }
}
