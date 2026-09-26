# StreamOverlay — OBS Overlay Store for YouTube & Twitch

A self-contained **PHP + MySQL** website for selling and delivering **OBS overlays,
scripts and stream tools** to YouTube & Twitch creators. There are no on-site
purchases — the admin issues an **API key**, the user activates it and gets a single
**OBS Browser Source URL**.

Rethemed with a modern **YouTube × Twitch** UI (purple → red), env-driven config,
and **one-click Railway deploy** via a Dockerfile. Speed-optimised with OPcache +
JIT, gzip, long-lived asset caching, cache-busted CSS and async web fonts.

---

## 🚀 Deploy on Railway from GitHub (recommended)

### 1) Push this project to GitHub
```bash
cd streamoverlay
git init
git add .
git commit -m "StreamOverlay"
git branch -M main
git remote add origin https://github.com/<you>/<repo>.git
git push -u origin main
```
> `.gitignore` already keeps your `.env` and secrets out of Git.

### 2) Create the Railway project
1. Go to **railway.app → New Project → Deploy from GitHub repo** and pick this repo.
2. Railway auto-detects the **Dockerfile** and builds it (see `railway.json`).

### 3) Add a MySQL database
- In the same project: **New → Database → Add MySQL**.

### 4) Connect the app to the database (Variables)
Open your **web service → Variables** and add these. The `${{MySQL.*}}` values are
Railway *reference variables* that pull straight from the MySQL plugin:

| Variable | Value |
|---|---|
| `MYSQLHOST` | `${{MySQL.MYSQLHOST}}` |
| `MYSQLPORT` | `${{MySQL.MYSQLPORT}}` |
| `MYSQLDATABASE` | `${{MySQL.MYSQLDATABASE}}` |
| `MYSQLUSER` | `${{MySQL.MYSQLUSER}}` |
| `MYSQLPASSWORD` | `${{MySQL.MYSQLPASSWORD}}` |
| `APP_SECRET` | a long random string |
| `SEED_ADMIN_EMAIL` | your admin email |
| `SEED_ADMIN_PASSWORD` | a strong admin password |
| `SITE_NAME` | `StreamOverlay` (or your brand) |

> Alternatively, set a single `MYSQL_URL=${{MySQL.MYSQL_URL}}` — the app parses it.

### 5) Generate a domain
- **Settings → Networking → Generate Domain**. Railway sets `PORT` automatically and
  the container binds Apache to it.
- Optional: set `SITE_URL=https://<your-domain>` in Variables for absolute links.

### 6) Done
- On boot the container **waits for MySQL, creates all tables and seeds the admin +
  sample products** (`docker/entrypoint.sh` → `install-cli.php`). No manual installer.
- Visit `https://<your-domain>/` for the store and `…/admin/login.php` for the admin
  panel. **Log in and change the seeded admin password immediately.**

---

## 🖥️ Run locally with Docker
```bash
cp .env.example .env      # edit DB + admin values
docker build -t streamoverlay .
docker run --rm -p 8080:8080 --env-file .env -e PORT=8080 streamoverlay
# open http://localhost:8080
```

## 🧪 Run locally without Docker
Needs PHP 8.1+ (`pdo_mysql`) and a MySQL/MariaDB you can reach.
```bash
cp .env.example .env      # set MYSQL* + admin values
php install-cli.php       # create tables + seed
php -S localhost:8080     # open http://localhost:8080
```

---

## ⚙️ Environment variables

| Name | Purpose | Default |
|---|---|---|
| `MYSQL_URL` / `DATABASE_URL` | full `mysql://user:pass@host:port/db` (optional) | — |
| `MYSQLHOST` / `DB_HOST` | database host | `127.0.0.1` |
| `MYSQLPORT` / `DB_PORT` | database port | `3306` |
| `MYSQLDATABASE` / `DB_NAME` | database name | `streamoverlay` |
| `MYSQLUSER` / `DB_USER` | database user | `root` |
| `MYSQLPASSWORD` / `DB_PASS` | database password | empty |
| `SITE_NAME` | brand shown in the UI | `StreamOverlay` |
| `SITE_TAGLINE` | hero tagline | Premium OBS Overlays for YouTube & Twitch |
| `SITE_URL` | absolute base URL (recommended in prod) | auto-detect |
| `APP_SECRET` | app secret — **change it** | placeholder |
| `SEED_ADMIN_EMAIL` / `SEED_ADMIN_PASSWORD` / `SEED_ADMIN_NAME` | first admin | placeholders |
| `APP_TZ` | timezone | `UTC` |
| `DB_WAIT_TRIES` / `DB_WAIT_DELAY` | boot DB wait loop | `30` / `2s` |
| `STUN_URLS` | comma-separated STUN servers for the Live Studio | Google STUN |
| `TURN_URLS` | optional TURN server(s) for cross-network OBS | — |
| `TURN_USERNAME` / `TURN_CREDENTIAL` | TURN auth (if `TURN_URLS` set) | — |

> The browser **Live Studio** works with **no extra services** using STUN. Add a
> TURN server only if your OBS/viewer is on a *different* network than the studio.

---

## 🎥 Live Studio (browser) — any camera → OBS

A zero-infrastructure live pipeline that runs entirely in the browser:

1. **Capture** any camera — laptop/USB webcam, a **DJI Osmo Action in USB webcam
   mode**, or a **phone** (open the phone link, or screen-mirror DJI Mimo into it).
2. **Edit live** in `studio-live.php`: background **blur / replace / colour**
   (AI person segmentation), brightness/contrast/saturation, zoom, mirror, name
   banner, clock and logo overlays, plus mic mute/gain.
3. **Mirror the edited video to OBS** — add `obs.php?t=OBS_TOKEN` as a **Browser
   Source**. The picture arrives over **WebRTC**; the URL never changes.

Signalling uses `camera-signal.php` (short polling on plain PHP + MySQL), so it
deploys on Railway with the app — **no media server required**. For lowest latency
keep OBS on the same PC/LAN as the studio. Publisher links are secured by a
`publish_token`; the OBS/viewer link uses the read-only `obs_token`.

> **DJI Mimo RTMP / hardware encoders (advanced):** true RTMP/SRT ingest needs the
> optional companion media server in `deploy/camera` (MediaMTX + worker). Most users
> should prefer the browser Live Studio above.

---

## ⚡ Performance
- **OPcache + JIT** (`docker/php.ini`) caches compiled PHP in RAM.
- **gzip/DEFLATE** + **1-year immutable caching** for CSS/JS/images (`.htaccess`).
- CSS is **cache-busted** with `?v=<mtime>` so long caching is always safe.
- Web fonts load **async** (non-blocking) with a `<noscript>` fallback.
- Inline SVG **favicon** and a single small stylesheet → minimal requests.

## 🔐 Security notes
- No secrets in Git — everything sensitive comes from environment variables.
- `install.php` is deleted from the Docker image; boot migration replaces it.
- `config.php`, dotfiles, `inc/` and `lib/` are blocked from the web.
- Change `APP_SECRET` and the seeded admin password before going live.

> ℹ️ Railway containers have an **ephemeral filesystem** — the database is persistent
> (MySQL plugin), but any locally written files are reset on redeploy. This app stores
> its data in MySQL, so normal use is unaffected.

---

## 📂 File map
```
config.php            env-driven configuration
install-cli.php       boot migration + seed (run automatically)
Dockerfile            PHP 8.2 + Apache image for Railway
railway.json          tells Railway to build the Dockerfile
docker/               entrypoint, Apache vhost, php.ini (OPcache/JIT)
.htaccess             gzip + caching + security headers
.env.example          copy to .env for local dev
index.php             storefront            product.php  product page
register/login/logout auth
dashboard.php         user dashboard        overlay.php  per-overlay manager
view.php              OBS Browser Source page (chat overlay)
studio-live.php        Browser Live Studio (publisher/editor)
phone.php             Phone / DJI Mimo publisher (token link)
obs.php / live.php    WebRTC viewer (OBS Browser Source / public)
camera-signal.php     WebRTC signalling relay (PHP+MySQL polling)
camera*.php           Live Camera Studio settings + RTMP (advanced)
inc/                  db, helpers/auth, layout (blocked from web)
lib/                  Overlay + Camera + YouTube logic (blocked from web)
admin/                separate admin panel
assets/               app.css (theme), renderer, editor, preview
docs/                 extra deployment / feature notes
```
