# Deployment checklist: going live

For the person who puts the site on a live server. Work through the list from top to bottom and tick each item.
When you are done, the admin panel's **Settings → System check** tab should show no red "Fix before launch" items.
Email and WhatsApp delivery is the one exception: it stays amber until Phase 13.

> The admin folder name (`booking@1937admin`) is part of the security. Never link to it, never put it in `robots.txt`,
> and share the admin URL only with staff. You can rename the folder; if you do, update `ADMIN_DIR` in `config/config.php`.

---

## 1. Server requirements

| Item | Needed |
|---|---|
| Web server | Apache 2.4 with `mod_rewrite`, `mod_headers` and `AllowOverride All` for the site folder, so `.htaccess` files are used. |
| PHP | 8.1 or newer (tested on 8.2.12), with extensions `pdo_mysql`, `gd`, `fileinfo`, `mbstring`, `openssl` and `curl` (curl is only for the address search proxy). |
| Database | MariaDB 10.4+ or MySQL 8.0+ (InnoDB, utf8mb4) |
| HTTPS | A valid TLS certificate (for example Let's Encrypt). The site must only be used over HTTPS. |

**Check that `.htaccess` is really used.** After uploading the files, open `https://your-site/config/config.php`
in a browser. It must answer **403 Forbidden**. If you see a blank page or PHP code instead, `AllowOverride` is off:
fix that before going any further.

## 2. php.ini (live server)

```ini
display_errors = Off
log_errors = On
expose_php = Off
upload_max_filesize = 4M        ; the app accepts images up to 3 MB
post_max_size = 8M
max_file_uploads = 10
session.cookie_httponly = 1
session.use_strict_mode = 1
memory_limit = 256M             ; GD needs room to re-encode large photos
date.timezone = Asia/Kolkata
```

## 3. Apache settings (`httpd.conf` / virtual host)

```apache
ServerTokens Prod            # hide the Apache/PHP version
ServerSignature Off
TraceEnable Off              # Apache answers TRACE before .htaccess is read, so it can only be switched off here

<VirtualHost *:80>
    ServerName www.example.com
    Redirect permanent / https://www.example.com/      # every http:// request → https://
</VirtualHost>
```

**Behind a load balancer or proxy that ends TLS?** Then PHP sees plain HTTP. Let a *trusted* proxy mark HTTPS, for
example `SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on`. Without this, secure cookies and HSTS stay off.

**Installed in a folder other than `/booking_app`?** Change these together:
- `BASE_URL` in `config/config.php`;
- the `ErrorDocument 404 /booking_app/404.php` line in the root `.htaccess`;
- the `RedirectMatch 404 ^/booking_app/\.github` line in the root `.htaccess`.

## 4. config/config.php

Edit only section 1 of the file:

| Constant | Live value |
|---|---|
| `APP_ENV` | `'production'` — turns error display off. |
| `DB_HOST`, `DB_NAME` | Your database server and database name. |
| `DB_USER`, `DB_PASS` | A **dedicated** database user with a long random password. Never `root`. |
| `BASE_URL` | URL path of the site, `''` when it is the domain root. |
| `APP_ORIGIN` | `'https://www.example.com'`. Password-reset links are built from this. |
| `ADMIN_DIR` | The admin folder name, if you renamed it. |

Create the database user with only the rights the app needs:

```sql
CREATE DATABASE booking_app CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'booking_app'@'localhost' IDENTIFIED BY '<long random password>';
GRANT SELECT, INSERT, UPDATE, DELETE, LOCK TABLES ON booking_app.* TO 'booking_app'@'localhost';
-- Importing schema.sql needs CREATE, ALTER, INDEX, REFERENCES once. Use an admin account for the import,
-- or grant those rights temporarily and revoke them afterwards.
```

> **Old credentials:** an earlier project's production database password (`snajorgin_db`) was stored in plain text in
> `config.php` before Phase 2. It has been removed from the file, but **change that password on the old server**.

## 5. Database

```bash
mysql -u <admin> -p booking_app < booking@1937admin/database/schema.sql
mysql -u <admin> -p booking_app < booking@1937admin/database/seed.sql
```

Both scripts are safe to run again: they never delete or overwrite data. Then:

1. Log in at `https://your-site/booking@1937admin/` with the seed account `admin@bookingapp.local` / `Admin@12345`.
   You are forced to choose a new password straight away.
2. Under **Profile**, change that account's email to a real mailbox (it receives the password-reset links), or create
   your own super admin under **Staff** and deactivate the seed account.
3. Under **Settings → General**, set the site name, email, phone and logo.
4. Under **Settings → Booking rules**, check the slot interval, buffer, lead time, booking window, cancellation
   cut-off and auto-confirm.
5. Under **Content → Pages**, have a lawyer review and rewrite **Terms, Privacy, Safety & Code of Conduct and FAQ**.
   The seed pages are starter text, and the System check warns while they still say "Starter text".
6. Add company branches (**Locations**), categories and card images, services and prices.

## 6. Files and folders

| Path | Requirement |
|---|---|
| `uploads/`, `uploads/providers/`, `uploads/private/` | Writable by the web-server user. |
| `logs/` | Writable by the web-server user. |
| Everything else | Read-only for the web-server user (for example owner `deploy`, group `www-data`, folders 755, files 644). |
| `tests/`, `docs/`, `CLAUDE.md` | You may leave them out of the upload. If they are uploaded, `.htaccess` denies them (the tests check this). |
| `.github/`, `.vscode/`, `*.sql` backups | Do not upload. |

After uploading, open these in a browser. **Each must answer 403 or 404:**
`/config/config.php`, `/logs/php-error.log`, `/docs/PROGRESS.md`, `/CLAUDE.md`, `/tests/audit-test.php`,
`/booking@1937admin/database/schema.sql`, `/booking@1937admin/include/auth.php`, `/uploads/private/`.

## 7. Backups and logs

- **Database:** nightly `mysqldump --single-transaction booking_app | gzip > backup-$(date +%F).sql.gz`, kept for at least
  30 days and stored **off the server** in encrypted storage. The dump contains customers' personal data and addresses.
- **Files:** back up `uploads/` nightly. `uploads/private/` holds provider ID documents, so encrypt that copy and limit
  who can open it.
- **Test a restore** once before launch, then every few months.
- **Log rotation:** `logs/php-error.log` and `logs/mail.log` grow forever. Rotate them weekly, for example with
  logrotate: `weekly`, `rotate 8`, `compress`, `copytruncate`. Read `php-error.log` after every update.
- The app deletes login attempts older than 30 days, and password-reset tokens 7 days after they expire, on its own.

## 8. Before launch: final checks

1. **Settings → System check**: everything green, except "Email & WhatsApp delivery" until Phase 13.
2. Register a test customer. Make a booking, confirm it in the admin panel, record a payment, cancel, refund.
   Then block the customer and delete the test data.
3. Open the site on a phone. Then open `https://your-site/` in an SSL checker: expect grade A, and HSTS present.
4. Check the response headers on any page (browser DevTools → Network). Expect `Content-Security-Policy`,
   `Strict-Transport-Security`, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`,
   and no `X-Powered-By`.
5. Optional, on a **staging copy** with Apache running: point the HTTP tests at that copy and run them
   (`php tests/audit-test.php`, then the others). They create and remove their own `zz-…` data. Never run them
   against the live database.

## 9. Still to do before / after launch (owner decisions)

- **Phase 13:** connect the email and WhatsApp provider. Until then, password-reset and booking messages are only
  written to `logs/mail.log` and **nobody receives them**. Do not open registration to the public before this is done.
- Legal review of the CMS pages (see section 5) and of local licensing for the service.
- Decide the open items in `CLAUDE.md` §14 (online payments, provider portal, maps provider).
- Change the old `snajorgin_db` database password (see section 4).

## 10. Updating the live site later

1. Back up the database and `uploads/`.
2. Upload the changed files. Never overwrite `config/config.php` or `uploads/`.
3. Run `schema.sql` again if it changed. It only adds what is missing.
4. Check **Settings → System check** and `logs/php-error.log`.
