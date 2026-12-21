# Pro Wrenchers Auto Care — website

Static site + PHP contact form + Boost CMS client editor. Built by Muskoka Digital Boost.

- Staging (GitHub Pages, form disabled with a "please call" notice): https://muskoka-boost.github.io/pro-wrenchers/
- Production: cPanel (PHP required for `contact.php` and `/admin/`)

## Verified facts used
- 299 Atherley Rd, Orillia, ON L3V 1N7 · (705) 259-2101 · Google: 5.0 from 12 reviews (Google Business Profile checked Dec 2026)
- Services from prowrenchers.ca: oil changes/maintenance, brake service, diagnostics, engine repairs, foreign & domestic makes.
- Quote-only (no prices shown). Hours (confirmed by Muskoka Digital Boost, Dec 2026): Mon–Fri 8 AM–5 PM, Sat & Sun closed. Editable in /admin/.
- Social media: none found for this business (Dec 2026). Do not link "Pro Wrenching" (unrelated US channel).
- Reviews: Shawn G. (full text) and Amaan C. (excerpt, labelled) quoted verbatim from Google.

## Photo credits
- Logo and hero shop photo: the business's own (Google Business Profile, uploaded by owner). The "Opening soon" banner on the middle bay door was removed by cloning the matching panels from the identical right-hand door (`tools/remove_banner.py`), then `tools/build_hero.py` builds the hero sizes.
- Stock photos (Pexels License, free for commercial use, no attribution required), labelled "stock photo" on the page:
  - `undercarriage.webp`: Artem Podrez, https://www.pexels.com/photo/8985601/
  - `engine-hands.webp`: Anna Shvets, https://www.pexels.com/photo/4315573/
  - `oil-change.webp`: Daniel Andraski, https://www.pexels.com/photo/13065694/
- Rebuild crops with `python tools/build_images.py`.

## Go-live checklist (cPanel)
1. **Remove** `<meta name="robots" content="noindex,nofollow">` from `index.html` (staging only).
2. Copy `config.sample.php` → `config.php`; set `MAIL_TO` (owner's inbox) and `MAIL_FROM` (a real mailbox on the cPanel account). Until set, the form honestly returns "unavailable, please call".
3. Create the `MAIL_FROM` mailbox in cPanel → Email Accounts; check SPF/DKIM in Email Deliverability.
4. `admin/config.php`: fresh `setup_key` (`python -c "import secrets;print(secrets.token_urlsafe(24))"`). Never commit it.
5. Upload, extract, confirm the `.htaccess` files exist (root, `admin/`, `admin/data/`, `admin/lib/`).
6. AutoSSL, then visit `/admin/` and create the client login with the setup key. Confirm `https://<domain>/admin/data/user.php` returns nothing.
7. Send a test enquiry; check Junk.
8. After launch, client edits live only on the server — download the live `index.html` before pushing any future update.

## Tests
- `python tools/test_contact.py --php <php.exe>` — 17 backend tests (local SMTP sink, never real mail).
- `php tools/cms_engine_check.php` — CMS read/write round-trip for this page.
- `bash ../boost-cms/tests/http_test.sh http://127.0.0.1:8123/admin/ <copy> <key>` — 22 CMS security tests (run on a throwaway copy).
- `python tools/qa_shots.py <url> docs/qa` — device-emulated screenshots + overflow check at 360–1440px.
