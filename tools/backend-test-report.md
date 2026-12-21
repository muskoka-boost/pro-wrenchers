# PHP contact backend verification

## Executed result

Portable PHP: `C:/Users/Milkshake/AppData/Local/hermes/profiles/great-britain/cache/scratch/php83/php.exe`

Runtime output: `PHP 8.3.38 (cli) (built: Dec 15 2026 23:47:13) (NTS Visual C++ 2019 x64)`.
Both `php -l contact.php` and `php -l config.sample.php`: **No syntax errors detected**.

Command (from any directory):

```sh
python C:/Users/Milkshake/Projects/pro-wrenchers/tools/test_contact.py --php C:/Users/Milkshake/AppData/Local/hermes/profiles/great-britain/cache/scratch/php83/php.exe
```

Actual result: **Ran 17 tests in 1.129s — OK**.

| Test | Verified result |
| --- | --- |
| Missing config | 503, `ok:false`, phone fallback, no capture |
| Empty sample addresses | 503, no capture |
| GET | 405, Allow: POST |
| Valid POST | 200 JSON, exactly one local SMTP capture; To/From/Reply-To/Subject, MIME/body and envelope assertions passed |
| Invalid email | 422, no capture |
| Honeypot | 200 fake success, no capture |
| Too-fast timestamp (Unix seconds) | 200 fake success, no capture |
| CRLF in name | Normalized into body; no Bcc header or extra recipient |
| CRLF in email | 422, no capture |
| No-JS valid POST | 303 Location: thanks.html after one local capture |
| Missing required values | 422 for name/email/phone/message |
| Limits, bad phone, array input | 422, no capture |
| Per-IP hourly limit | First capture accepted, next 429 with Retry-After |
| SMTP rejection | Honest 503, `ok:false`, no capture |
| Unsafe configured sender | 503, no capture |
| No-JS unconfigured POST | 503 HTML telephone fallback, no redirect |
| Missing timestamp | Plain HTML compatibility; valid request captured |

Evidence: `tools/contact-sink-capture.json` contains the last test's real local SMTP envelope and raw DATA. Full runtime log from this run remains at `C:/Users/Milkshake/AppData/Local/hermes/profiles/great-britain/cache/scratch/pro-wrenchers-contact-ce9_nnr_/php.log`. Local servers were stopped by test teardown. Initial test-before-implementation run correctly failed with `404 != 503`; after implementation the fail-closed test passed.

## Safety and integration

- Test server runs with `-n` (no loaded php.ini), SMTP explicitly bound to 127.0.0.1 and the sink's ephemeral local port. All test mailboxes use reserved `example.test` addresses. Test config is written only in a scratch sandbox, never in the website directory.
- **No customer email was sent. No inbox delivery is claimed.** PHP mail transport acceptance and local capture are not production delivery verification.
- Production `config.php` is intentionally absent. `config.sample.php` has empty MAIL_TO/MAIL_FROM, and missing/invalid configuration always returns 503 before any spam-success branch.
- Parent integration must add `/config.php` to `.gitignore`; no `.gitignore` existed when checked. It is outside this subagent's permitted file ownership. Do not create or commit real config in staging.
- cPanel still needs a verified recipient and existing SPF/DKIM-enabled sender mailbox. Apache `.htaccess` access rules require on-host verification; the PHP built-in server does not enforce `.htaccess`.
- GitHub Pages cannot execute PHP; the frontend must suppress submission there and display call fallback. Hidden `ts` should be Unix **seconds**, and may be blank without JavaScript.
- Sending is synchronous. No background worker or customer confirmation email exists.
- No deployment or git commit performed. Frontend/CMS files were not modified.
