<p align="center">
  <img src="assets/logo.png" width="112" alt="Page Snap logo">
</p>

<h1 align="center">Page Snap Server</h1>

<p align="center">A tiny self-hosted server for your Page Snap scans and files — browse them privately, share expiring links and link phones by QR code.</p>

<p align="center"><strong>PHP 8.1+ · SQLite · one folder · no Composer · cPanel friendly · light &amp; dark</strong></p>

<p align="center">Made with love by <strong>Bluedot Technology Ltd.</strong></p>

---

## Contents

- [Features](#features) · [Quick start](#quick-start) · [Admin account & sign-in security](#admin-account--sign-in-security) · [Linking phones](#linking-phones-qr-code) · [Share links](#private-expiring-share-links) · [Settings](#settings) · [Phone API](#phone-api--page-snap-pc-sync-protocol-v1) · [Deployment](#deployment) · [Project structure](#project-structure) · [Configuration](#configuration) · [Security model](#security-model) · [Development & tests](#development--tests) · [Troubleshooting](#troubleshooting) · [Credits](#credits)

## Features

- **Browse files** in a private library with folders, web upload (picker or drag & drop with a progress bar), previews and OCR text.
- **Share private, expiring links** — a file stays private until you create a link that expires after a set time, optionally after a download limit, and can be revoked at any moment.
- **Link phones by QR code** — the Page Snap app's PC Sync scans a pairing QR and starts sending new scans to the server automatically. Any number of phones can be linked; every phone is **tagged** so uploads show where they came from, but there is **no per-phone separation** — all phones write into the same library.
- **Codes page** — barcodes and QR codes scanned on linked phones are saved with the phone they came from.
- **Admin account with an email and a password**, protected by a persistent, escalating brute-force guard.
- **Security check that tests itself** — the server asks its own web address for the database, an uploaded file, app code, tests and config, and warns on every admin page if anything is reachable.
- **Seamless navigation** — the admin interface is a single-page app using the browser's History API: moving between Files, Shares, Phones, Codes and Settings never reloads the page. Back/forward buttons, refresh and deep links work as expected (the server always answers with the app shell).
- **Light, dark and system themes**, shadcn/ui-style design, responsive down to phones. The sticky top bar holds the library size, theme switch and sign-out, and the Bluedot Technology credit is centred in the page footer.
- **SQLite, plain PHP, no Composer, no external CDN** — font, icons and QR generation are all served locally, so it works on a LAN without internet.
- **Single-folder install** — upload the folder as-is; `.htaccess` (Apache/LiteSpeed), `nginx.conf.example` (nginx) and `router.php` (built-in server) keep `app/`, `data/`, `tests/` and `frontend/` private.

## Requirements

- PHP **8.1+** with `pdo_sqlite`, `fileinfo` and `mbstring` (all enabled in a default PHP build).
- For the active security check over real HTTP: `curl` or `allow_url_fopen` (both are standard; the built-in server verifies in-process instead).
- No Composer, no database server.
- Node.js **18+** only if you want to rebuild the admin interface from `frontend/`. Hosting never needs Node — the built bundle is committed in `assets/ui/`.

## Quick start

```bash
cd server_app
php -S 0.0.0.0:8080 router.php
```

Open `http://localhost:8080` (or `http://<this-computer's-LAN-IP>:8080`) and create the admin account. That's the whole install.

> **`router.php` is required.** Without it PHP's built-in server would hand out every file in the folder, including `data/database.sqlite`.

> **Upload size.** PHP's defaults (`upload_max_filesize = 2M`, `post_max_size = 8M`) are too small for scanned PDFs. In `php.ini` set e.g. `upload_max_filesize = 110M`, `post_max_size = 115M`, `max_file_uploads = 40`, or raise them per run with `php -d upload_max_filesize=110M -d post_max_size=115M -S 0.0.0.0:8080 router.php`.

On a web host (cPanel, Apache, nginx) skip the command and [upload the folder](#deployment).

## Admin account & sign-in security

**First run.** The setup screen asks for an **admin email** and a **password** (at least 8 characters, entered twice). The email identifies you at sign-in; the password is stored only as a secure hash (`password_hash`) in the local SQLite database. Nothing is sent anywhere.

**Signing in.** The login screen asks for the email and password. Wrong email and wrong password get the same generic answer (`Incorrect email or password.`), and the password hash is checked even when the email is wrong so the response time does not reveal which part was wrong.

**Brute-force guard.** Failed sign-ins are counted server-side in SQLite (`auth_throttle`), so clearing cookies, using a private window or changing IP addresses does not reset them:

- Every failure counts against **two buckets**: the client IP (`ip:<address>`) and the admin account (`account:admin`).
- The first **5** failures are answered with `401`. The **5th** failure locks sign-in: **30 seconds** at first, then the lockout **doubles** with every further failure (`60 s`, `120 s`, `240 s`, …) up to **1 hour**.
- While locked, every attempt gets `429 Too Many Requests` with a `Retry-After` header, even if the password is right. The login screen shows a live countdown and disables the button.
- Failures older than **15 minutes** are forgotten once the lock has expired, so the counter starts fresh after a quiet period.
- A **successful sign-in clears both buckets**.
- The same guard protects email and password changes in Settings (they require the current password).

**Account changes.** Settings → **Admin account** shows the admin email and has two separate forms — *Change email* and *Change password* — each requiring the current password. Changing the password signs out every other browser session (sessions are tied to a fingerprint of the password hash); the current session stays signed in.

**Upgrading from a password-only install.** Installations created before admin emails existed keep working: the login screen asks only for the password, and a yellow banner reminds you to add an email in Settings → Admin account. After an email is set, sign-in requires it again.

**Locked out or forgot the password?** The guard is deliberately strict: because every failure counts against the single admin account, an attacker hammering the login can lock you out for up to an hour. To recover, open the database once with the `sqlite3` CLI (or any SQLite tool):

```sql
-- forget all failed attempts and lockouts
DELETE FROM auth_throttle;
-- forgetting the password: remove the hash, then reopen the site to run setup again
DELETE FROM settings WHERE key = 'admin_password_hash';
```

The throttle buckets use the direct client address (`REMOTE_ADDR`). Behind a reverse proxy every request appears to come from the proxy, which makes the guard stricter (shared IP bucket) — the account bucket still protects the login either way.

## Linking phones (QR code)

1. In the web UI open **Phones → Link a phone**, give the phone a tag (e.g. `Rahim's Pixel`) and press **Create pairing QR**.
2. In the Page Snap app open **PC Sync** and tap **Scan the PC QR code**, then scan the QR shown on the server page. The app validates it with an authenticated `GET /api/v1/ping` and saves the server; the dialog flips to **Phone linked** on its own (it polls the server every 2.5 seconds, no page reload).
3. New captures are uploaded as PDF into the **Phone Uploads** folder, tagged with the phone's name. The app's own library folders (Personal, Business, Certificates, Warranty, Receipts, Others and any custom folders) are mirrored as sub folders inside it, so scans stay sorted like on the phone. Existing scans can be sent from the app's PC Sync screen too.

How it works:

- The QR contains exactly the payload the app already expects from the Page Snap PC app (`{"app":"pagesnap-pc","v":1,"pcId":"…","name":"…","host":"192.168.1.5","port":8080,"token":"…"}`), so **no app changes are needed**. The phone dials `http://<host>:<port>` and sends the token as `Authorization: Bearer <token>`. When the server runs in a sub folder (like `/pc_app` under WAMP or `/pagesnap` in cPanel's `public_html`) the payload also carries the optional `upload` and `code` path overrides the app understands; its ping URL is always `http://<host>:<port>/api/v1/ping` at the host root, so sub-folder installs need the one-line root rewrite shown under [Deployment](#deployment). A (sub)domain whose document root is the app folder needs nothing extra.
- **One pairing per phone.** Each phone gets its own token and tag, so uploads can be attributed to it. Link as many phones as you like; they all share the same library — the tag is only a label shown on files, there is no per-phone data separation.
- **Which address goes in the QR?** In order: the *Public base URL* from Settings, the address you opened the page with, or the detected LAN address. The QR dialog lets you edit host and port and **redraws the QR live** — use the computer's Wi-Fi/LAN address (e.g. `192.168.1.5`) when the server runs on `localhost`, and make sure the phone is on the same network and any firewall allows the port. The dialog warns when the address is local-only. The phone app speaks plain `http://`, so serve this over HTTP on the LAN for linking.
- **Revoking** a phone invalidates its token immediately (the app shows “pairing code is out of date”). **Restore** re-enables the same pairing; **Show QR** shows its QR again for re-linking.
- **Removing** a phone deletes the pairing; files it uploaded stay in the library with their tag.
- **Manual link**: the QR dialog's “Link manually instead” section shows the address, port and pairing code for the app's manual entry screen.
- **Codes**: if you switch on the “Barcode to *Server name*” pill in the app's code scanner while a phone is linked, every scanned barcode/QR text is saved on the server and listed on the **Codes** page, tagged with the phone. (The server can't type into a window like the PC app, so it stores the codes instead.)

## Private expiring share links

- Create a link from the **link** icon on any file row or from a file's page: pick an expiry (1 hour, 6 hours, 24 hours, 7 days, 30 days or a custom duration), an optional **download limit** and an internal **note**.
- The share URL is `http://<server>/s/<32 hex chars>`. Anyone with it can open a small page with a preview and download the file — no login needed. Everything else stays behind the admin login.
- A link stops working automatically when it **expires**, when its **download limit** is reached, or when you **revoke** it (410 page with a clear reason). Deleting the file removes its links. Previews don't count as downloads; the download button does.
- Share links use the *Public base URL* from Settings when set, otherwise the address you opened the page with. Set a base URL if you always want links to carry your LAN address or a hostname.
- **Shares** lists every link with its status (Active / Expired / Revoked / Limit reached), download count, copy and revoke buttons, a banner with the fresh link right after creation, and **Clear inactive** to tidy up finished links.
- Public share pages are small server-rendered pages (they work without the admin app), styled with the same design, logo and light/dark themes, and sent with `noindex`, `no-store` and `no-referrer` headers.

## Files

- **Upload** with the button or by dragging and dropping files onto the Files page; uploads go into the folder you are viewing (the current folder's name is shown in the dialog hints) and show a progress panel.
- **Folders**: create, open via breadcrumbs, move files between them, delete empty folders.
- **Rows**: click a name for the details page (preview, metadata, SHA-256, OCR text, share links). The `⋯` menu has Rename, Move to…, Delete; the row also has Share and Download buttons.
- **Search** (top right) matches file names and phone tags across the whole library as you type; clicking “N files” on a phone card lists everything that phone uploaded.
- **Allowed types** are documents, images, text, archives, audio and video (pdf, jpg/jpeg, png, webp, gif, bmp, tif/tiff, heic/heif, txt, md, csv, json, log, rtf, doc/docx/odt, xls/xlsx/ods, ppt/pptx/odp, zip/7z/rar/tar/gz, mp3/wav/m4a/ogg/flac, mp4/mov/webm/mkv). Images, PDFs, text, audio and video preview in the browser; everything else is download-only. Files are served with safe content types and `X-Content-Type-Options: nosniff`; HTML, SVG and scripts are not accepted.
- **OCR text** sent by the phone is stored with the file and shown on its page (with copy and `.txt` download).
- Names are de-duplicated in a folder (`scan.pdf`, `scan (2).pdf`, …). Uploaded file names are stripped of paths and control characters.

## Settings

- **Server name** — shown in the app when linking, in the “Barcode to …” pill and in the sidebar.
- **Public base URL** (optional) — used for share links and pairing QR codes, e.g. `http://192.168.1.5:8080`.
- **Phone upload folder** — where scans from phones are stored (default `Phone Uploads`; nested paths allowed, created automatically; empty = top level).
- **Security check** — the server asks its own web address for everything that must stay private and shows, path by path, whether the web server refused it: the SQLite database, a real uploaded file (or the uploads folder while the library is empty), application code, the test suite and `config.php` when present. It runs automatically on admin pages (the result is reused for two minutes) and on demand with **Run check again**. If anything can be reached, a red warning banner appears on every admin page until a fresh check passes. This matters most on nginx, which ignores `.htaccess`.
- **Admin account** — the admin email, *Change email* and *Change password* (each needs the current password; see [Admin account & sign-in security](#admin-account--sign-in-security)).
- **Server info** — server ID, detected address, library size, upload limit, data folder and version.
- **About** — the Page Snap logo, “Made with love by Bluedot Technology Ltd.” and “Made for the Page Snap app.”

## Phone API — Page Snap PC Sync protocol v1

This is the same wire protocol as `pc_app/PROTOCOL.md` (the mobile app's PC Sync feature), so the existing app can link to this server without modification. Every `/api/v1/*` call needs `Authorization: Bearer <phone token>`; an unknown or revoked token gets `401` with a JSON error. Each authenticated call also refreshes the phone's “last seen” time.

| Endpoint | Description |
| --- | --- |
| `GET /api/v1/ping` | `200 {"app":"pagesnap-pc","v":1,"pcId":"…","name":"…","features":["scans","keys"],"port":8080}` |
| `POST /api/v1/upload` | `multipart/form-data`: `file` (required, allowed type), `scanId` (identifies the scan), `ocr` (stored as OCR text), `folder` (the phone's library folder name, mirrored under the phone upload folder), `device` (ignored). `201 {"ok":true,"saved":"<name>","id":1,"folder":"Phone Uploads/Personal"}`. `folder` is optional: without it the scan lands in the phone upload folder itself. A re-sent `scanId` with new pages, OCR text or a different folder replaces the stored copy in place and answers `200 {"ok":true,"updated":true,"saved":…,"id":…,"folder":…}` (the id and its share links stay valid); an identical re-send is `200 {"ok":true,"duplicate":true}`. `413` too large, `415` unsupported type, `400` missing file. |
| `POST /api/v1/code` | JSON `{"text":"…","format":"QR_CODE","ts":…}`. Stored under **Codes**; the same text within 600 ms from the same phone is treated as a duplicate. `200 {"ok":true,"typed":false,"reason":"Saved to the server"}`. |

Errors are JSON `{"ok":false,"error":"message"}` with a matching HTTP status.

The admin interface talks to its own JSON API under `/api/admin/*` on the same origin, authenticated by the session cookie, with `X-CSRF-Token` required on every state-changing call. Both APIs are served by `index.php`.

## Deployment

The folder you upload is the web root. `index.php` is the single PHP entry point and `assets/` is the only folder served as static files. Everything else — `app/`, `data/`, `tests/`, `frontend/`, `config.php`, `README.md`, `router.php`, dotfiles — is refused or routed to `index.php`, which answers 404. No document-root changes, symlinks or aliases are needed, so it works on shared hosting the way cPanel expects. The rules ship in three flavours because each web server reads its own:

| Web server | Rule file | What it does |
| --- | --- | --- |
| Apache 2.4 / LiteSpeed (cPanel) | `.htaccess` in the app root, plus `.htaccess` in `app/`, `data/`, `tests/` | Routes to `index.php`, serves `assets/`, returns 403 for `app/`, `data/`, `tests/`, `frontend/` and dotfiles; the second layer inside each private folder is `Require all denied`. |
| nginx + PHP-FPM | `nginx.conf.example` | nginx ignores `.htaccess`; the example has the same policy written as `deny all` blocks and an `index.php`-only front. |
| PHP built-in server | `router.php` | Whitelist of `assets/` files only; must be passed on the command line. |

Because rules can be missing, wrong or overwritten, the app also **checks itself**: Settings → **Security check** probes the database, an uploaded file, app code, tests and `config.php` through the real web server and raises a warning banner on every admin page if anything can be downloaded.

### cPanel / shared hosting (Apache or LiteSpeed)

1. Zip the `server_app` folder (or upload the files with File Manager / FTP) and extract it into your site's document root:
   - `public_html` — the main domain, `https://example.com/`
   - `public_html/snap` — a subdomain whose document root is that folder, `https://snap.example.com/`
   - `public_html/pagesnap` — a sub folder, `https://example.com/pagesnap/`

   The folder may be renamed; nothing is hard-coded. If the zip adds an extra `server_app/` level, that still works — just visit `/server_app/` (or move the files up).
2. **Keep hidden files.** `.htaccess`, `app/.htaccess`, `data/.htaccess` and `tests/.htaccess` are part of the protection. cPanel's File Manager Extract keeps them; with FTP enable *Force showing hidden files* (FileZilla: Server → Force showing hidden files). Make sure `assets/ui/` (the built admin interface) came along too. If anything is missing, Settings → Security check will say so.
3. Pick **PHP 8.1 or newer** in *MultiPHP Manager* and raise *upload_max_filesize* (e.g. `110M`) and *post_max_size* (`115M`) in *MultiPHP INI Editor* for scanned PDFs.
4. Open the URL. The first visit asks for the admin email and password. Then open **Settings → Security check**: every path should say **Blocked**.
5. The PHP user (your cPanel account) owns the files, so `data/` is writable out of the box. No extra permission step is needed.

**Phones and sub-folder installs.** The Page Snap app always calls `/api/v1/ping` at the host root. With the app in `public_html` or in a subdomain's own document root this is automatic. If you install it in a sub folder such as `public_html/pagesnap`, add this to `public_html/.htaccess` (replace `pagesnap` with your folder) so the ping reaches the app:

```apache
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^api/v1/(.*)$ pagesnap/index.php [L,QSA]
</IfModule>
```

Only `/api/v1/...` on that domain is affected. A dedicated subdomain avoids the extra rule entirely and is the simplest choice.

### Apache (own vhost)

Point `DocumentRoot` at the app folder, enable `mod_rewrite` and let `.htaccess` override (`AllowOverride All`, or at least `FileInfo Options`). The shipped `.htaccess` does the rest: `assets/` is served directly, every other URL goes to `index.php`, `app/`, `data/`, `tests/`, `frontend/` and dotfiles are refused, and the `Authorization` header is passed to PHP under FastCGI.

### Nginx + PHP-FPM

nginx **ignores `.htaccess` completely**. A plain "nginx + PHP" vhost would serve `data/database.sqlite` to anyone, so do not use one. Start from the ready-to-edit server block in [`nginx.conf.example`](nginx.conf.example), which contains:

- `location ^~ /app/`, `/data/`, `/tests/`, `/frontend/` → `deny all`, plus `deny` for `config.php`, `config.example.php`, `router.php`, `README.md`, `nginx.conf.example` and dotfiles;
- `assets/` as the only static folder (`try_files $uri =404`);
- `location = /index.php` as the only PHP-FPM entry point, with `HTTP_AUTHORIZATION` passed through for the phone API;
- `location / { rewrite ^ /index.php last; }`, so nothing else is ever read from disk — even if a deny rule is missed, a file in the app root cannot leak;
- `client_max_body_size 110m;`, `fastcgi_read_timeout 300s;` and a `/.well-known/` exception so Let's Encrypt / AutoSSL validation keeps working.

Copy it into your `sites-available`, adjust `server_name`, `root` (the app folder), `listen` and `fastcgi_pass`, then reload nginx. Keep PHP's `upload_max_filesize` / `post_max_size` at least as large as `client_max_body_size`. The example serves the app at the root of its own (sub)domain. After any change run **Settings → Security check**: it asks nginx for the database, an upload, app code and tests over real HTTP and flags anything that is still reachable. (A sub-path install needs the prefix added to `root`/`rewrite` and the host-root `/api/v1/` rewrite for phones, like the cPanel case above.)

### PHP built-in server

```bash
php -S 0.0.0.0:8080 router.php
```

`router.php` makes the built-in server serve only real files under `assets/`; everything else goes to `index.php`. Without it, `php -S` serves the whole folder including `data/database.sqlite`. Fine for a trusted home/office LAN: it is single-process, so one slow upload blocks other requests. The Security check verifies the router's policy in-process there (a single-process server cannot send a request to itself).

### WAMP on Windows — `http://localhost/pc_app`

The app works from a sub folder: it detects the URL path it is served from (the front controller's script name) and prefixes every link, form action, asset, redirect, share URL, API call and client-side route accordingly.

1. **Junction the app folder into `www`.** A Windows `.lnk` shortcut is not a directory and Apache answers 404 for it; use a directory junction instead (no admin needed, Explorer still shows it as a shortcut):

   ```bat
   cmd /c mklink /J D:\wamp64\www\pc_app E:\document-scanner\server_app
   ```

2. **Route the phone API at the host root.** The Page Snap app always calls `/api/v1/*` at the host root (`ping` has no path override), so `D:\wamp64\www\.htaccess` contains:

   ```apache
   <IfModule mod_rewrite.c>
       RewriteEngine On
       RewriteRule ^api/v1/(.*)$ pc_app/index.php [L,QSA]
   </IfModule>
   ```

   Only `/api/v1/…` on `localhost` is touched; other projects in `www` are unaffected.
3. **Open `http://localhost/pc_app`.** The admin interface loads from `/pc_app/` and navigates client-side; share links look like `http://localhost/pc_app/s/<token>`, the session cookie is scoped to `/pc_app`, and the pairing QR advertises `http://<LAN-IP>:80` with the `/pc_app` upload/code paths. The app's `.htaccess` is read inside the junction, so `http://localhost/pc_app/data/database.sqlite` is 403 and `http://localhost/pc_app/app/helpers.php` is 403, while the runtime data stays in `E:\document-scanner\server_app\data`. Settings → Security check probes `http://localhost/pc_app/...` through Apache.

WAMP's PHP 8.2 already has `pdo_sqlite`, `sqlite3`, `fileinfo`, `mbstring`, `curl` and `post_max_size=128M`, `upload_max_filesize=200M`, so no `php.ini` changes are needed.

> **File permissions when Apache runs as a service.** WAMP's `wampapache64` service runs as `LocalSystem`, so files it creates in `data\` (the database, uploads) are owned by that account and a normal (non-elevated) user may not be able to delete them from Explorer. The server itself can always read/write/delete them. To manage and back them up from your own account, give yourself Modify rights on the data folder once (from an elevated prompt):
>
> ```bat
> icacls "E:\document-scanner\server_app\data" /grant "%USERNAME%:(OI)(CI)M" /T
> ```

### Updating the app

Upload the new files over the old ones but keep `data/` and `config.php`. Re-upload the hidden `.htaccess` files and the whole `assets/ui/` folder too (some zip tools and FTP clients skip dotfiles), then run **Settings → Security check** once — it is the quickest way to notice that a rule went missing. Database changes are applied automatically on the first request after an update (the schema version is stored in `settings`).

### Rebuilding the admin interface

The interface source is in `frontend/` (JavaScript, built with Vite). The compiled, hashed bundle and its manifest are committed under `assets/ui/`; the server reads `assets/ui/.vite/manifest.json`, so hosting never runs Node.js. After editing anything in `frontend/src/`:

```bash
cd frontend
npm install
npm run build
```

The new bundle is written to `assets/ui/` (the old hashed file is replaced). Upload `assets/ui/` with the rest of the app.

## Project structure

```text
server_app/                  web root — upload this whole folder as-is
├─ index.php                 front controller: /api/admin/*, /api/*, share pages, SPA shell
├─ .htaccess                 Apache/LiteSpeed: routing + private-folder blocks
├─ nginx.conf.example        ready-to-edit nginx + PHP-FPM server block
├─ router.php                router for PHP's built-in server (required)
├─ assets/                   the only static folder
│  ├─ app.css                design system: tokens, components, light/dark, responsive
│  ├─ theme.js               applies the stored theme before first paint
│  ├─ guest.js               theme + dismiss helpers for the server-rendered public pages
│  ├─ logo.png               Page Snap logo (512 px)
│  ├─ logo-192.png           logo / favicon (192 px)
│  ├─ apple-touch-icon.png   touch icon (180 px)
│  ├─ fonts/                 Geist variable font (latin) + OFL license
│  └─ ui/                    built admin interface: app.<hash>.js + .vite/manifest.json
├─ frontend/                 admin interface source (not served; denied by the rules)
│  ├─ package.json           dependencies + scripts (npm run build)
│  ├─ vite.config.js         builds into ../assets/ui
│  └─ src/
│     ├─ main.jsx            history-mode router, session guards, app shell/layout
│     ├─ auth.jsx            session context, setup and login screens
│     ├─ api.js              fetch wrapper: mount path, CSRF header, JSON errors
│     ├─ ui.jsx              icons, logo, credit, toasts, dialogs, menus, theme, time
│     ├─ dialogs.jsx         share/rename/move/delete/revoke/confirm dialogs
│     ├─ icons.json          inline SVG icon paths
│     └─ pages/              Files, Shares, Phones (QR pairing), Codes, Settings
├─ app/                      PHP code + server-rendered public views (.htaccess: deny all)
│  ├─ bootstrap.php          config, error handling, requires
│  ├─ helpers.php            escaping, time, URL, mount-path and asset helpers
│  ├─ icons.php              inline SVG icons + brand mark + credit line
│  ├─ db.php                 SQLite connection, schema + migrations, settings
│  ├─ library.php            files + folders + streaming
│  ├─ shares.php             expiring share links
│  ├─ phones.php             linked phones + scanned codes
│  ├─ auth.php               admin email/password, sessions, brute-force guard
│  ├─ security.php           active security check (probes the web server)
│  ├─ builtin_router.php     static-file policy shared by router.php + the check
│  ├─ api.php                phone API (Page Snap PC Sync v1)
│  ├─ admin_api.php          JSON API for the admin interface
│  ├─ web.php                sessions/CSRF, share pages, file streams, SPA shell
│  └─ views/                 app_shell, layout_guest, share_page, share_gone, error
├─ data/                     runtime data (.htaccess: deny all, git-ignored)
│  ├─ database.sqlite        SQLite database (WAL)
│  ├─ files/                 uploaded file contents (opaque names)
│  └─ error.log              PHP errors, if any
├─ tests/smoke_test.php      end-to-end HTTP test (php tests/smoke_test.php, CLI only)
├─ config.example.php        optional overrides → copy to config.php
└─ README.md
```

## Configuration

Everything is optional; defaults work out of the box.

| Where | Setting | Default | Meaning |
| --- | --- | --- | --- |
| `config.php` | `data_dir` | `server_app/data` | Database + uploaded files + log |
| `config.php` | `max_upload_mb` | `100` | Largest single upload (browser or phone) |
| `config.php` | `debug` | `false` | Show PHP error details in responses |
| env | `PAGESNAP_DATA` | — | Overrides `data_dir` |
| env | `PAGESNAP_MAX_UPLOAD_MB` | `100` | Overrides `max_upload_mb` |
| env | `PAGESNAP_DEBUG` | — | `1` enables debug |

Copy `config.example.php` to `config.php` to change them. The web UI settings (server name, public base URL, phone upload folder, admin email, password hash, latest security-check result) are stored in the SQLite database.

`data_dir` defaults to `server_app/data`, which the web-server rules block and the Security check verifies. For defence in depth you can move it outside the web root, e.g. `'data_dir' => dirname(__DIR__) . '/pagesnap-data'` (a sibling of `public_html`): the check then reports the database and uploads as protected by location, because the web server cannot reach them at all. `config.php` itself stays in the app folder and is blocked by the same rules.

- **Backup:** copy the `data/` folder (database + `files/`). Stop the server or use `sqlite3 database.sqlite ".backup backup.sqlite"` for a consistent snapshot of the database.
- **Reset:** delete `data/database.sqlite` and `data/files/` (the server recreates everything and asks for a new admin email + password).
- **Forget the admin password:** stop the server, delete the `admin_password_hash` row from `settings` (see [Admin account & sign-in security](#admin-account--sign-in-security)), then reopen the site to run setup again.
- **Clear a sign-in lockout:** run `DELETE FROM auth_throttle;` against the database.

## Security model

- **Admin account:** one admin, identified by email and protected by a password hashed with `password_hash()` (bcrypt/argon). Sign-in failures are generic and always verify the password hash so timing does not reveal which field was wrong. Changing the password signs out other sessions.
- **Brute-force guard:** persistent server-side counters in SQLite per client IP and per admin account; 5 free attempts, then an exponentially growing lockout (30 s doubling to 1 h) with `429` + `Retry-After`, shown as a live countdown in the login screen. Successful sign-in clears the counters. Email and password changes re-check the current password through the same guard.
- **Sessions & CSRF:** PHP session cookie is `HttpOnly`, `SameSite=Lax`, scoped to the app's mount path, regenerated on sign-in, and tied to a fingerprint of the password hash. Every state-changing API call must send the session's `X-CSRF-Token` (setup and login included); a missing or wrong token is rejected with `419`.
- **Admin API:** all data is served as JSON under `/api/admin/*`; guests get `401`. The interface never sends credentials anywhere else and the boot data is a non-executable JSON block, so the strict Content-Security-Policy stays `script-src 'self'`.
- **Private data:** uploaded files and the SQLite database live in `data/` (or wherever `data_dir` points) under random stored names. `index.php` never routes to them; they are only streamed through authenticated routes (`/files/<id>/download|view|ocr`) or a valid share token after checking the session or share state. The web server is told to refuse `app/`, `data/`, `tests/`, `frontend/`, root files and dotfiles — `.htaccess` on Apache/LiteSpeed, `nginx.conf.example` on nginx, `router.php` on the built-in server. Because misconfiguration is easy (nginx ignores `.htaccess` entirely) the **Security check** actively asks the web server for those files and warns on every admin page if any of them can be reached. The smoke test refuses to run from the web, so probing it can never execute it.
- **Uploads:** extension allowlist; opaque random storage names; original names sanitized of paths/control characters; served with safe content types and `X-Content-Type-Options: nosniff`; HTML, SVG and scripts are rejected. Files are only streamed after an admin login or a valid share token.
- **Share tokens and phone tokens** are 128-bit random hex strings; share tokens are unguessable and can expire, be limited and be revoked. Phone tokens can be revoked, restored or deleted. Public share pages send `X-Robots-Tag: noindex`, `Cache-Control: no-store`, `Referrer-Policy: no-referrer` and `X-Frame-Options: DENY`.
- **HTML security headers:** self-only Content-Security-Policy (`default-src 'self'`, `img-src 'self' data: blob:`, `frame-src 'self'`, `frame-ancestors 'none'`, …), `X-Frame-Options: DENY`, `nosniff`, `no-referrer`, restrictive `Permissions-Policy`. All assets are local; there is no CDN and no telemetry.
- **Network exposure:** intended for a private network or behind your own reverse proxy. There is no built-in HTTPS termination — put it behind Caddy/nginx/Traefik if you expose it beyond the LAN. Phone linking uses plain `http://` (as the app requires); use share links over HTTPS if you publish them.

## Development & tests

```bash
php tests/smoke_test.php
```

The test starts the built-in server on a free local port with a temporary data folder and drives real HTTP (223 checks). It covers the app shell and history routes, setup with email validation, login with email + password, the brute-force guard (per-IP and per-account counters, 30 s lock, doubling to 60 s, recovery), email/password changes, the legacy password-only fallback, folders, uploads (suffixes, unsupported types, traversal names, CSRF), file details/preview/download/OCR streams, expiring share links (limits, revoke, expiry, clear), the phone API (ping, upload, dedupe, codes, unicode names), phone lifecycle, settings, the active security check (classification unit tests, real in-process results, banner data, upload probe), the private public surface (`data/`, `app/`, `tests/`, `frontend/`, config, README, router, dotfiles, encoded traversal all 404 while `assets/` is served) and the logo/credit output. It cleans up after itself and exits non-zero if any check fails. Started from a browser it refuses and never executes.

For manual acceptance testing of the interface, run the built-in server (or WAMP) with a temporary data folder, e.g. `PAGESNAP_DATA=/tmp/pagesnap-dev php -S 127.0.0.1:8080 router.php`, and walk through setup → upload → share → link a phone → sign out/in.

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| Phone says it cannot reach the server after scanning the QR | Phone and server must be on the same Wi-Fi; the QR address must be the computer's LAN IP (edit host/port in the QR dialog); allow the port in the firewall; the app uses `http://`, not `https://`. |
| App shows “pairing code is out of date” | The phone was revoked or removed on the server. Restore it (or create a new pairing) and scan its QR again. |
| Upload fails with 413 / “larger than the server allows” | Raise `upload_max_filesize`, `post_max_size` (php.ini or `-d`) and `max_upload_mb` in `config.php`; for nginx also `client_max_body_size`. |
| Share link contains `localhost` | Set **Settings → Public base URL** to the LAN address/hostname you want links to use (include the sub-path too when running under WAMP, e.g. `http://192.168.1.5/pc_app`). |
| Sign-in says “Too many sign-in attempts” | The brute-force guard locked sign-in (30 s at first, doubling up to 1 h). Wait for the countdown, or clear it in the database with `DELETE FROM auth_throttle;`. |
| Wrong password / email / 404 after setting the wrong URL | Remember the admin email is the one shown in Settings → Admin account (stored lowercase). |
| Settings → Security check shows **Reachable** (and a red banner sits on every admin page) | A private path is downloadable. Apache/LiteSpeed: the hidden `.htaccess` files did not arrive — re-upload `.htaccess`, `app/.htaccess`, `data/.htaccess`, `tests/.htaccess` (and restore the shipped root one if another app overwrote it). nginx: add the deny blocks and routing from `nginx.conf.example`. Built-in server: always start it with `router.php`. Then press **Run check again**. |
| Security check says **Not verified** | PHP could not get a usable HTTP answer from the server's own address (it uses cURL, or `allow_url_fopen`; a redirect or proxy answer counts as unexpected). It is only a convenience: open each listed path in a browser — every one must answer 403, 404 or the app's “Page not found” page, never file contents. |
| Admin page is blank or unstyled after uploading manually | `assets/ui/` (the built `app.<hash>.js` and `.vite/manifest.json`) or `assets/app.css` did not get uploaded. Re-upload `assets/ui/`, or run `cd frontend && npm install && npm run build`. |
| Refreshing `/files` or opening a deep link gives 404 (Apache) | `mod_rewrite` is off or `.htaccess` overrides are disabled (`AllowOverride None`); ask the host or enable them. On nginx a plain `try_files` vhost is not enough — use `nginx.conf.example`. |
| HTTP 500 on every page after uploading (Apache/LiteSpeed) | Your host does not allow `Options` in `.htaccess`. Delete the `<IfModule mod_autoindex.c>` and `<IfModule mod_negotiation.c>` blocks from the root `.htaccess`; the `Require all denied` guards and the rewrite rules keep working. |
| `localhost/pc_app` gives 404 / 403 under WAMP | Make sure `www\pc_app` is a directory junction (not a `.lnk` shortcut) to `server_app` (the folder that contains `index.php`), and that `www\.htaccess` contains the `/api/v1/` rule above. |
| Phone links fail under WAMP with “status 404” | The app pings `http://<host>:<port>/api/v1/ping` at the host root — the `www\.htaccess` rewrite must exist, and the QR host must be the PC's LAN address (WAMP listens on port 80). |
| Times look shifted | Times are stored in UTC and shown in the browser's local timezone and locale. |
| Something fails silently | Check `data/error.log`; set `PAGESNAP_DEBUG=1` for details in responses (never on a shared server). |

## Credits

<p>
  <img src="assets/logo-192.png" width="48" alt="" align="left" hspace="10" vspace="2">
  <strong>Page Snap Server</strong> — made with love by <strong>Bluedot Technology Ltd.</strong><br>
  Made for the Page Snap app.
</p>

<br clear="left">

Bundled third-party components keep their own licenses — see `assets/fonts/OFL-Geist.txt` and the packages listed in `frontend/package.json`.

---

<p align="center">Page Snap Server 1.0.0 — made with love by Bluedot Technology Ltd.</p>
