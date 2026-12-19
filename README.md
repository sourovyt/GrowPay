# GrowPay

GrowPay is the payment gateway for SmmGrowit. Customers pay by bKash,
Nagad, Rocket, Upay or Bangla QR straight into the owner's own accounts,
and the balance is added automatically once the payment is verified.
No platform fee, no middleman holding the money.

## What this repo is

This is a slim, text-only deployment repo. It does not contain the full
app. At Docker build time it clones the upstream app at a pinned release
and applies a small GrowPay overlay:

- Upstream: [Profess0rPay](https://github.com/profess0r-null/profess0rpay)
  **v2.0.3**, commit `9170853a4062b3794051ee1fab93ae1d02fd7ede`
  (Profess0rPay began as a fork of PipraPay; thanks to both teams).
- `Dockerfile` clones that tag into the web root, verifies the commit,
  applies `docker/pp-functions-tls.patch`, and decodes the GrowPay logo
  from `docker/growpay-logo.png.b64` to `assets/images/growpay-logo.png`.
- `docker/growpay-init.php` runs on every boot: it writes `pp-config.php`
  from environment variables, and on first boot only (empty database) it
  imports `install/database.sql`, sets the brand name to GrowPay with the
  shipped logo, and creates the admin account from `ADMIN_*` env vars.
  Later boots never wipe data. Passwords are never printed. On every boot
  it also re-syncs the admin password from `ADMIN_PASSWORD` (when set)
  and clears login-throttle state; see "Resetting the admin password".
- `docker/pp-functions-tls.patch` teaches `connectDatabase()` to use TLS
  when `$db_ssl` is set, which managed MySQL such as TiDB Cloud requires.
  The stock web installer only supports port 3306 without TLS, which is
  why this env-based init exists instead.

## Licence

Profess0rPay is **AGPL-3.0**. The `LICENSE` file ships with the upstream
clone at build time, and this repo stays public so the source of the
running service remains available, as the AGPL requires. GrowPay branding
(name and logo) belongs to the SmmGrowit owner.

## Deploy: Render + TiDB Cloud (both free)

1. **Database (TiDB Cloud Starter, free, no card)**
   - Sign up at <https://tidbcloud.com> with Google.
   - Create a Starter instance, region Singapore.
   - Set the root password and keep it in a password manager.
     Never paste it in chat or commit it anywhere.
   - In the SQL editor run `CREATE DATABASE growpay;`
   - From the Connect tab note the host
     (looks like `gateway01.ap-southeast-1.prod.aws.tidbcloud.com`),
     port `4000`, and the user (looks like `xxxxxxxxxxxx.root`,
     keep the prefix).
2. **Render Blueprint**
   - Render Dashboard -> New -> Blueprint -> pick this repo.
   - Fill in the values Render asks for: `DB_HOST`, `DB_USER`,
     `DB_PASSWORD`, `DB_NAME` (`growpay`), `ADMIN_EMAIL`,
     `ADMIN_PASSWORD`, and `SITE_URL` (can set after first deploy,
     e.g. `https://growpay.onrender.com`).
   - `DB_PORT=4000`, `DB_SSL=true` and `BRAND_NAME=GrowPay` are preset
     in `render.yaml`. Real passwords only ever go in the Render
     dashboard, never in this repo.
   - Watch the logs for `[growpay] database initialised`.
3. **First login and setup**
   - Open `https://<your-service>.onrender.com/admin` and log in with
     the admin email/password from the env vars.
   - Delete `ADMIN_PASSWORD` from the Render env vars afterwards, or
     keep it only if it stays secret: while it is set, every redeploy
     re-syncs the admin password to that value (see below).
   - Add the bKash merchant number/QR (and Nagad etc.) under Gateways.
   - Pair the Profess0rPay Companion app on the owner's phone by QR
     from the admin panel.
   - Optional but recommended: in admin System Settings -> Cron Job,
     generate the cron secret and call `POST /cron` with it every
     5 minutes from a free scheduler such as cron-job.org
     (webhook retries, pending-payment expiry, cleanup).

## Resetting the admin password / locked out of sign-in

Too many failed sign-in attempts throttle the login for 15 minutes and
the page only shows a generic "Something Wrong!" toast. To reset:

1. In Render -> growpay -> Environment, set `ADMIN_PASSWORD` to a new
   strong password (or keep the current value if it was already right).
2. Save; Render redeploys. On boot the init script sets the admin
   account's password to `ADMIN_PASSWORD` and clears the login-throttle
   counters, so sign-in works immediately with that password.
3. After signing in, delete `ADMIN_PASSWORD` from the Render env vars
   if you do not want every future redeploy to re-sync the password to
   that value. If you keep it, treat it as the live admin password and
   keep it secret. Never paste it in chat or commit it to this repo.

## Automatic verification: SMS + notification, no duplicates

The Companion app on the owner's phone forwards incoming payment SMS
**and** bKash/Nagad app notifications to this server. Keep both on:

- Give the Companion app **both** SMS permission **and** notification
  access, set battery to unrestricted, and allow autostart, so Android
  does not kill it.
- At home with no mobile signal, the bKash app notification still
  arrives over WiFi and verifies the payment.
- When signal returns later, the delayed SMS for the same payment
  arrives too. The server checks the TrxID and rejects the second one
  as a duplicate, so balance is credited exactly once, whichever path
  arrives first.

## Free-tier warnings (read before relying on it)

- **Sleep:** free Render services sleep after about 15 minutes idle.
  The first page or payment after sleep waits roughly a minute while
  the service wakes. The Companion app retries, so verification is
  delayed, not lost.
- **Shared hours:** the 750 free instance-hours per month are shared
  across the whole Render workspace, including the SmmGrowit Mini App
  service. Do not add a keep-awake pinger without checking the hours.
- **Ephemeral disk:** files uploaded through the admin panel (extra
  logos, images) and logs vanish on restart/redeploy. The GrowPay logo
  is safe because it is baked into the image from this repo.
- **Database quota:** TiDB Starter is free with generous limits; if the
  monthly quota is exhausted, new connections are refused until reset.
- **Email:** SMTP ports are blocked on Render free, so email receipts
  may fail. Telegram payment alerts work fine.

## Upgrading upstream

Edit `UPSTREAM_TAG` and `UPSTREAM_COMMIT` in the `Dockerfile` together,
regenerate `docker/pp-functions-tls.patch` against the new tag if
`pp-functions.php` changed, and redeploy. The init script only imports
the schema on an empty database, so upgrades never wipe payments.
