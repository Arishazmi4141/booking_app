# PROGRESS.md — Development Tracker

> Updated at the end of every work session. Project rules and specs: [../CLAUDE.md](../CLAUDE.md).

## Current phase
**Phase 12 — Security hardening, integration testing, cleanup, deployment checklist: ✅ complete.** Next: **Phase 13 (Email + WhatsApp delivery through the owner's third-party integration)** — waiting for approval and the provider's details.

## Phase status
| Phase | Title | Status |
|---|---|---|
| 0 | Project inspection + CLAUDE.md | ✅ Complete (2026-12-17) |
| 1 | Planning & approval | ✅ Approved (2026-12-17) — open decisions in CLAUDE.md §14 use defaults |
| 2 | Cleanup & foundation | ✅ Complete (2026-12-17) |
| 3 | Database schema + seed | ✅ Complete (2026-12-17) |
| 4 | Design system & layouts | ✅ Complete (2026-12-17) |
| 5 | Admin core (auth, staff/roles, settings, categories, services, locations) | ✅ Complete (2026-12-17) |
| 6 | Provider management + application form | ✅ Complete (2026-12-17) |
| 7 | Customer auth & account | ✅ Complete (2026-12-17) |
| 8 | Customer browsing pages | ✅ Complete (2026-12-17) |
| 9 | Booking engine + customer booking management | ✅ Complete (2026-12-17) |
| 10 | Admin booking management + notifications | ✅ Complete (2026-12-17) |
| 11 | Payments, reports, dashboard, CMS, safety reports | ✅ Complete (2026-12-17) |
| 12 | Security hardening + integration testing | ✅ Complete (2026-12-17) |
| 13 | Email + WhatsApp via owner's third-party integration (last) | ⬜ Next — needs the owner's provider details |

## Completed work

### 2026-12-17 — Phase 12: Security hardening, integration testing, cleanup
**Browser-side protection**
- **Content-Security-Policy** on every PHP page. Scripts are allowed only from this site or with a fresh per-response
  nonce, so an injected `<script>` or `onclick=` never runs.
  - Also set: `object-src 'none'`, and `base-uri`, `form-action` and `frame-ancestors` limited to `'self'`.
  - Only two outside hosts are allowed: OpenStreetMap map tiles and Nominatim (address search).
  - The three inline config scripts (`window.PAGE` and the admin sidebar snippets) carry the nonce.
- New headers: `Permissions-Policy` (`payment=()` added), `Cross-Origin-Opener-Policy: same-origin`, and HSTS only
  when the request is HTTPS. The session cookie is marked `secure` on port 443 too.
- `json_response()` escapes `<`, `>` and `&` (`JSON_HEX_TAG | JSON_HEX_AMP`), so search text echoed back in JSON
  can never form a tag.
- All 40 template echoes of bare variables now use `e()` or an `(int)` cast. The audit test keeps it that way.

**Admin sessions**
- Changing or resetting an admin's password now logs out that admin's other sessions. This uses a password
  fingerprint, the same as customers already had (pending item #11).
- Admin sessions now end after 12 hours at most (`ADMIN_MAX_SESSION_HOURS`), as well as after 30 idle minutes.
- Old `login_attempts` (older than 30 days) and expired `password_resets` (7 days after expiry) are deleted at login.

**Fixes found by the new tests**
- The booking wizard form had no `method`. If JS failed, the address would have gone into the URL. It is now
  `method="post"` with a CSRF field.
- The calendar filter form now states `method="get"`.
- `safety-reports.php` now checks the CSRF token on every POST, even one for a report that doesn't exist.

**System check**
- New read-only **Settings → System check** tab (`system_checks()`) with 15 go-live checks: environment, error
  display, HTTPS, APP_ORIGIN, the database account, the default admin password, PHP version, GD, upload limits,
  writable folders, time zone, maintenance mode, site name, legal starter text, and email delivery.
- Each check shows OK, Check or "Fix before launch", plus how to fix it. It never shows secrets.

**Cleanup**
- Deleted the dev-only UI kit (`ui-kit.php`, `js/ui-kit.js`, `booking@1937admin/ui-kit.php`) and `dev_only()`.
- `var_export()` was removed from admin code.

**New tests**
- `tests/audit-test.php`: static code rules (see the test log).
- `tests/security-http-test.php`: the site attacked from outside.
- `tests/integration-http-test.php`: one full journey from customer to admin and back.

**Docs**
- `docs/DEPLOYMENT.md`: go-live checklist covering server, php.ini and Apache, config, the database user, the
  database import, the first admin steps, file permissions, backups and log rotation, final checks, and owner items.

**Found and documented (server setting, not app code)**
- XAMPP's Apache answers HTTP `TRACE` and shows its full version. Apache handles `TRACE` before it reads
  `.htaccess`, so only `TraceEnable Off`, `ServerTokens Prod` and `ServerSignature Off` in httpd.conf can fix this.
  They are in DEPLOYMENT.md §3.
- The local XAMPP configuration was not changed.

### 2026-12-17 — Phase 11: Payments, reports, safety, content
**Payments** (`functions/payments.php`, permission `payments`)
- Staff record money received and refunds (cash / UPI / card / bank transfer / online, reference, date + time, note).
  A refund is its own row; a mistaken entry is **voided** (kept as `failed` with the reason — never deleted).
- Rules: a payment can't exceed the balance due and can't be added to a cancelled booking; a refund can't exceed what
  was paid; the date can't be in the future or before the booking was made; voiding is refused when it would leave
  more refunded than paid (void the refund first) or more paid than the total. Amounts are handled in paise.
- Each change locks the booking row, recomputes `bookings.payment_status` (unpaid / partly paid / paid / refunded),
  writes a "Payment updated" history line and the activity log, and tells the customer (in-app + `send_mail()`).
  Voiding sends nothing; voided rows are hidden on the customer's booking page.
- `booking-view.php`: payment list with Void, totals + balance due, record payment / refund form (only for staff with
  the Payments permission — Booking Staff see it read-only). `payments.php`: ledger (type tabs, search by code /
  customer / reference, dates, method), received / refunded / net totals, record by booking code, void, CSV export.

**Dashboard & reports**
- Dashboard: revenue figures are now **net** (payments − refunds); two 30-day charts (new bookings, net revenue).
- `reports.php` (permission `reports`): presets (today, 7 days, 30 days, this / last month, this year) or a custom
  range (max 2 years); net revenue chart (by day, by month above 92 days), bookings by status chart, revenue by
  month, by provider, by category, top services. Every section has a CSV export.
- Charts: Chart.js 3.8.2 via `booking@1937admin/js/charts.js` (`canvas[data-chart]` from `chart_canvas()`); one
  series per chart in the brand colour, hover tooltips, and a "Data table" under every chart.
- CSV: UTF-8 with BOM (₹ and names open correctly in Excel); cells starting with `= + - @` get a leading `'` so a
  customer name can never run as a spreadsheet formula.

**Safety reports** (`safety-reports.php`, permission `safety`)
- "Needs action" tab (open + reviewing) by default, red flags (possible minor, coercion / trafficking, safety concern)
  first and highlighted, reason filter, search; sidebar badge.
- Detail: report, booking, provider (status, upcoming bookings, other reports), reporter. Red flags show an
  escalation box (suspend, police 112, Childline 1098, keep every record, write down what was done).
- Actions: status + internal note (handled by / at; resolved / dismissed sends the reporter a neutral "reviewed"
  message); **quick suspend provider** (hidden at once, optional: cancel all their upcoming bookings — customers get a
  neutral "no longer available" message); **quick block reporting customer** (for abusive / false reports).

**Website content** (permission `content`)
- `pages.php` + `page-edit.php`: add / edit / delete pages with the Quill 2 editor (headings, bold, italic, lists,
  quotes, links); without JavaScript the textarea is a plain HTML field. Everything passes `clean_html()` before it is
  saved. Address fixed after creation. The 5 core pages (about, terms, privacy, safety, faq) can't be deleted or
  unpublished. FAQ hint: Heading 3 = question (the home page shows the first four).
- `homepage.php`: hero title / subtitle, featured section on/off + how many (1–24), list of featured providers
  (live or hidden). `save_settings()` moved to `booking@1937admin/functions/admin.php` (shared with settings.php).
- `messages.php`: contact form messages — Unread / All, search, open (marks it and its notification read), reply by
  email (mailto), mark unread, delete (confirm). Sidebar badge = unread messages.

**Fixed while building**
- `dashboard.php` had Windows line endings (CRLF) — converted to LF like every other file.

### 2026-12-17 — Phase 10: Admin booking management
**Admin pages (permission `bookings` unless noted)**
- `bookings.php` — status tabs with counts (they follow the other filters), search by booking code / customer name,
  email, phone / provider (an exact code opens the booking), filters: date range, provider, customer, payment status,
  sort (newest booked, soonest, latest), 20 per page, quick **Confirm** for pending bookings. The top-bar search
  goes here.
- `booking-view.php` — booking, customer (phone/email, age, other upcoming), provider (live or not, phone, calendar
  link), location (branch, directions, map link), status history with the staff member's name, payments + paid so far,
  internal note (staff only — never shown to the customer). Actions:
  - **Confirm** (pending) · **Cancel** (pending/confirmed, any time, reason required — the customer sees it) ·
    **Reschedule** (pending/confirmed) · **Completed / No-show** (confirmed, only after the start time).
  - Confirm and reschedule are refused while the provider is not live (suspended, inactive, unverified…) or the
    customer is blocked — the page explains this and suggests cancelling.
  - Reschedule shows the provider's free times for a chosen date (same rules as a new booking: hours, time off,
    notice, buffer, window; the booking's own time does not block itself) as radio chips — works without JavaScript.
    Saved with the §7.4 protection (customer → provider → booking locks, customer overlap, unique key).
- `calendar.php` — FullCalendar month / week / day / list (list on phones), provider filter, "show" filter
  (active / + finished / everything), status colours + legend, click → booking. Data: `ajax/calendar-events.php`.
- `notifications.php` (permission `notifications`) — shared team inbox: Unread / All, filter by kind (bookings,
  providers, safety, messages), open (marks read, follows only a local admin link), mark one / all as read.
- Every action writes `booking_status_history` (by admin) + `admin_activity_log`, notifies the customer in-app and
  through `send_mail()` (confirmed, cancelled, rescheduled; completed / no-show in-app only).

**Links & layout**
- Dashboard: codes link to the booking, "View all", "Calendar", awaiting-confirmation shortcut. Customer and provider
  pages: linked codes, "All bookings" / "Calendar". Sidebar badge = pending bookings. Bell and top-bar booking search
  only appear for staff who have those permissions.

**Fixed while building**
- Admin sidebar loop variables (`$items`, `$group`, `$item`…) overwrote page variables → renamed to `$menu…`.
- Every tab row (`.tabs`, customer + admin) scrolled 1px vertically → bottom line is now an inset shadow.
- Calendar month view cut times off ("11:0…") → time no longer shrinks.
- `tests/database-test.php` assumed an empty database; after the owner changed the admin password and registered a
  real customer it failed → checks now compare counts / read `seed.sql` and accept a changed seed password (while
  checking that `Admin@12345` no longer works).

### 2026-12-17 — Phase 9: Booking engine
**Booking wizard — `booking.php?provider=ID[&service=ID][&date=…]`** (login required; hidden provider → 404)
- One page, 5 steps with a stepper and a live summary panel: **Service → Date → Time → Location → Review**.
- Date: chips for the whole booking window from `ajax/get-available-dates.php`; days without a free slot are disabled;
  the first free day (or the date chosen on the profile) is pre-selected.
- Time: `ajax/get-slots.php` — slots grouped Morning / Afternoon / Evening; taken slots are shown crossed out and
  cannot be chosen.
- Location A (my address): pick a saved address or enter a new one with the map picker (OpenStreetMap search via the
  geocode proxy, draggable pin), landmark, PIN, instructions, optional "save this address".
  Location B (company branch): active branches, default pre-selected, small map of the branch.
- Review: every choice, price, duration, cancellation policy (`cancellation_cutoff_hours`), optional note, **18+ /
  Code of Conduct consent** (required).
- Without JavaScript a notice is shown (the wizard needs it); without bookable services: "No bookable services yet".

**Create booking — `ajax/create-booking.php` → `create_booking()` (CLAUDE.md §7.4)**
- POST + CSRF only. One transaction: customer row then provider row locked (`FOR UPDATE`), then **everything is
  re-checked on the server**: customer active and 18+, provider visible, service belongs to the provider and is active,
  the time is one of the generated **available** slots (window, lead time, time off, buffer), the customer has no
  overlapping booking and at most 5 pending ones, the address / branch is valid.
- Snapshots stored on the booking (service name, price, duration, address text, lat/lng, instructions). Booking code
  `BKyymmdd-XXXX` (retry on collision). The database unique key is the last guard → "This time was just taken".
- Status `pending`, or `confirmed` when Settings → auto-confirm is on. Status history row, admin notification,
  customer notification and a message through `send_mail()` (→ `logs/mail.log` until Phase 13).
- Errors say which step and which fields to fix; the wizard jumps back there (a taken slot reloads the slot list).

**Customer booking pages**
- `booking-success.php?code=` — code, status, summary, links (owner only, otherwise 404).
- `my-bookings.php` — tabs Upcoming / Past / Cancelled with counts, 10 per page.
- `booking-details.php?code=` — details, location (map link, branch phone, instructions), status history (admin notes
  never shown), payments + paid so far, **Cancel** (reason, confirm dialog) while allowed by the cancellation cutoff —
  otherwise the reason and a contact link; print receipt; report link (pre-fills the safety report).
- Cancelling frees the slot at once, writes history and notifies admins + customer.

**Shared**
- `functions/booking.php` part 2, `js/booking.js`, `data-print` helper in `js/main.js`, `map-picker:refresh` event in
  `js/map-picker.js`, booking styles in `style.css`.
- Planned `ajax/cancel-booking.php` and `ajax/save-address.php` were not needed (cancel = POST form on the details
  page; new addresses are saved inside `create_booking()`).

**Fixed while building**
- Consent checkbox text with links overflowed at 360 px (`label.check` is flex → each link became its own column);
  text now wrapped in a `<span>` like on the register / provider application pages.

### 2026-12-17 — Phase 8: Customer browsing
**Pages**
- `index.php` — hero (title/subtitle from Settings), live "verification promise" card (number of verified companions
  and cities), category cards with live counts, featured verified profiles (Settings: on/off + how many), how it
  works, safety promise, FAQ teaser read from the FAQ page (stays editable in one place), sign-up / browse CTA.
- `book.php` — category selection (Male / Female / Transgender) with counts → `providers.php?category=…`.
- `providers.php` — visible providers only; category tabs; filters: name/city search, service, price range,
  **available on date** (real free slots), sort (recommended, price ↑/↓, newest, name); 12 per page. Works without
  JavaScript (GET form); `js/providers.js` refreshes results in place via `ajax/get-providers.php` and keeps the URL
  shareable. Cards: photo, verified badge, **availability badge from real slots** (Available today / Next: date /
  Fully booked for now / Bookings opening soon), age, category, city, service chips, "From ₹X", View profile,
  Book now (only when the provider has a bookable service).
- `provider.php?slug=` — photo + gallery, ID-verified badge, age, city, languages, bio, services (price, duration,
  Book now per service), weekly hours (several windows per day), **next 14 days strip** from real slots (free dates
  link to the booking page with that date), Report link. Hidden profiles → the same 404 as a wrong link.
  Never shows DOB, phone, email or ID details.
- `page.php?slug=` — CMS pages; HTML passes the new allowlist sanitizer `clean_html()` on output.
  Privacy page now explains the OpenStreetMap address search (seed + local database updated).
- `contact.php` — contact form → `contact_messages` + admin notification; honeypot, max 3 per session / 5 per IP /
  100 site-wide per hour.
- `report.php` — **safety report** (login required): about a profile, one of the customer's own bookings, or a general
  concern; reasons incl. "may be under 18" and "may not be acting freely" → **URGENT** admin notification; emergency
  number 112 shown; max 5 per customer per day. (Admin review page = Phase 11.) Footer link now points here.
- `404.php` — friendly page for unknown URLs (Apache `ErrorDocument`) and `not_found()`.

**Booking engine part 1 — slot generation (`functions/booking.php`, CLAUDE.md §7.3)**
- Built now because the availability badges, date filter and 14-day strip must use the real rules (no fake data).
  `build_slots()` is pure (fixed clock in tests); `provider_schedule()` loads hours / time off / active bookings in
  3 queries; `provider_slots()`, `provider_free_days()`, `provider_next_free_date()`, `find_visible_provider()`,
  `provider_active_services()`. Phase 9 adds create / cancel / reschedule on top.

**Shared**
- `functions/browse.php` (filters, search, cards), `functions/content.php` (`clean_html()`, `faq_items()`,
  `find_page()`), `not_found()`, `duration_text()`, `SAFETY_REPORT_REASONS`.

**Fixed while building**
- CSS clash: `.profile-photo` was used both for the provider profile photo and the customer profile row (the row
  got a 4:5 box). Customer row renamed to `.account-photo`.
- Home page: the long safety button overflowed at 360 px → wrapping button (`.btn-wrap`).

### 2026-12-17 — Phase 7: Customer auth & account
**Customer pages**
- `register.php` — full name, email, mobile, DOB (**server rejects < 18 / `min_age`**, future dates), password +
  confirm, "I am 18+" and Terms/Code of Conduct checkboxes (both timestamps stored), honeypot, max 3 accounts per
  browser session per hour, welcome message via `send_mail()`, logs straight in and returns to the requested page.
- `login.php` (rate-limited like admin, blocked accounts refused, same message for wrong password / unknown email),
  `logout.php` (POST + CSRF), `forgot-password.php` (generic answer, 3 links/hour), `reset-password.php`.
- `dashboard.php` — counts (upcoming/completed/cancelled/unread), upcoming bookings, latest notifications, quick links.
- `profile.php` — name, phone, photo (WebP), email change needs the current password and notifies the old address,
  password change; DOB read-only.
- `addresses.php` — add/edit/delete/make default, map picker (search, click/drag pin, my location), max 20,
  exactly one default, every query scoped to the logged-in customer.
- `notifications.php` — list, open (marks read; only local links are followed), mark all read; unread count on the
  header bell and in the account tab bar (`include/account-nav.php`).
- `ajax/geocode.php` — address search proxy (customer IP not sent to OpenStreetMap, identifying User-Agent,
  1 search/s and 30 per 10 min per session, small session cache). `map-picker.js` uses it via `data-geocode-url`.

**Sessions (security)**
- `validate_customer_session()` runs on every request: a blocked or deleted account is logged out immediately; the
  session stores a fingerprint of the password hash, so a password change or reset logs out every other device.

**Admin — Customers module** (was not assigned to any phase; belongs with accounts)
- `customers.php` (search, Active/Blocked tabs, bookings count, last login) and `customer-view.php` (account,
  18+/terms record, booking history, stats, admin history; saved addresses only for staff that also have the
  `bookings` permission — CLAUDE.md §10.1; block with reason → logged out at once; unblock; send reset link).

**Shared**
- `functions/addresses.php` (validation + default handling, reused by the booking wizard in Phase 9),
  `customer_unread_notifications()`, `$noIndex` layout variable, SweetAlert2 + `data-confirm` now on both layouts
  (moved from admin.js to main.js, `App.confirm()`), map styles moved to style.css.

**Fixed while building**
- The customer header overwrote any page variable called `$customer` (the reset page said "link not valid", the
  dashboard read the wrong data). Header now uses `$navCustomer`; documented in CLAUDE.md §9.1.
- Geocode rate limit is measured from the end of the previous search (a slow answer allowed back-to-back calls).
- Map picker no longer repeats a name in the street line ("Apollo Bandar, Apollo Bandar").
- All HTTP tests now fail if any PHP warning/notice is logged during the run.


### 2026-12-17 — Phase 6: Provider management
**Admin pages (`booking@1937admin/`, permission `providers`)**
- `providers.php` — list with status tabs (counts), search (name/city/email/phone), category / active / source
  filters, pagination; shows age, status, "ID not verified", **Visible/Hidden** (computed with
  `visible_providers_sql()`), service count. Pending providers are listed first.
- `provider-form.php` — add/edit: profile, category, private DOB (must be 18+/`min_age`, never saved otherwise),
  private email/phone, languages, slug, bios, featured, main photo (WebP), **gallery** (max 8), ID document type +
  last 4 characters + private scan (image or PDF → `uploads/private/documents/`), consent declaration.
  Changing the ID document, type or last 4 **resets "ID verified"**. While a provider is approved the ID/consent
  fields are **locked** (suspend first).
- `provider-view.php` — profile, gallery, services, weekly hours, recent bookings, verification checklist,
  visibility reasons, admin history. Actions: verify / remove verification, **approve (blocked until every
  checklist item is OK)**, reject (reason required, sent through `send_mail()`), suspend (reason; warns about
  upcoming bookings), reinstate, activate/deactivate, feature, delete (only pending/rejected without bookings,
  removes all files).
- `provider-services.php` — add catalogue services (empty price/duration = defaults), edit price/duration,
  activate/deactivate, remove (blocked when bookings exist).
- `provider-availability.php` — weekly hours for several days at once (no overlaps, end > start; touching windows
  allowed), pause/remove; time off (whole day or a time range, never in the past) with a warning when bookings
  fall inside it.
- `file.php` — the only way to see an ID document: permission check, `no-store`, `nosniff`, every view logged.
- Sidebar shows a badge with the number of pending providers on every admin page.

**Public page**
- `become-provider.php` — application form (adult DOB, contact, city, bios, photo, ID type/last 4/scan, consent
  declaration + terms). Creates a **pending, inactive, unverified** provider (`source = application`,
  `consent_signed_at` = now), notifies admins, sends a confirmation through `send_mail()`. Protection: CSRF,
  honeypot field, 3 applications per session per hour, 30 per hour site-wide, one open application per email.
  Includes a help notice for anyone being coerced.

**Shared code**
- `functions/providers.php` — `minimum_age()`, `provider_approval_checks()`, `provider_can_be_approved()`,
  `provider_visibility_problems()`, `unique_provider_slug()`, `valid_id_last4()`, `delete_provider_files()`,
  `short_time()`, constants `PROVIDER_ID_TYPES`, `PROVIDER_STATUSES`, `DAY_NAMES`, `PROVIDER_MAX_GALLERY`.
- `functions/notify.php` — `notify_admins()`, `notify_customer()` (in-app notifications).
- CSS: admin gallery grid, provider header, weekly-hours list/pills; `.h4` + honeypot `.hp-field` in style.css.
- Tests: shared HTTP client moved to `tests/lib/http-client.php` (used by both HTTP test files).

**Fixed while building**
- `dbClass` returns `false` on SQL errors (it does not throw), so `try/catch` around writes never caught anything.
  `roles.php` (Phase 5) could have committed a half-saved role; it now checks every statement and rolls back.
  New code checks return values the same way.


### 2026-12-17 — Phase 5 leftovers: image uploads (GD enabled)
- **GD enabled in Apache** with owner approval: `C:\xampp\php\php.ini` line 931 `extension=gd` (backup taken first),
  Apache restarted. It now runs as a background process — the XAMPP Control Panel may show it as stopped; use
  the panel's Stop/Start once to take it back under the panel. EXIF is also available (phone photos auto-rotate).
- **Site logo** (Settings → General): upload → WebP 400px (transparency kept), replace/remove deletes the old file.
  New helper `brand_mark_html()` shows the logo (or the letter mark) in the customer header/footer, admin sidebar
  and admin login page.
- **Category card image** (Categories form): upload → WebP 1200px in `uploads/categories/`, thumbnail in the list,
  replace/remove/delete removes the old file.
- **Admin profile photo**: now tested end to end (600px WebP in `uploads/admins/`, shown in the top bar).
- Uploads are processed only after all other fields are valid, so a failed save never leaves an orphan file.
- `tests/admin-http-test.php` → **201/201** (21 new upload tests: real multipart uploads, PHP-disguised-as-JPG
  rejected, sizes, transparency, file deletion on replace/remove/delete, no files left behind).
  `foundation-test.php` now runs without `-d extension=gd` → 62/62. `database-test.php` 69/69.

### 2026-12-17 — Owner decision: email + WhatsApp at the very end
- Owner will use their own third-party integration for email and WhatsApp chat; it is added last (new **Phase 13**).
- Removed the SMTP/PHPMailer path: `functions/mail.php` now has one function, `send_mail()`, that writes to
  `logs/mail.log`; Settings → "Email & messages" keeps only sender name/email + "create test message" and explains
  that delivery comes in the final phase. Removed settings `mail_mode`, `smtp_host`, `smtp_port`, `smtp_user`,
  `smtp_pass`, `smtp_secure` from `seed.sql` and from the database (all were empty defaults) → 22 settings.
- Tests updated: `database-test.php` 69/69, `admin-http-test.php` 180/180.

### 2026-12-17 — Phase 5: Admin core
**Created — shared functions**
- `functions/security.php`: login rate limiting (`login_is_locked()`, `record_login_attempt()`,
  `login_locked_message()`) — 5 failures per email in 15 min (counted after the last success) or 20 per IP → locked;
  `password_check()` does dummy bcrypt work for unknown emails (timing does not reveal accounts).
- `functions/auth.php`: password reset tokens for customers **and** admins (`create_password_reset()`,
  `find_password_reset()`, `invalidate_password_resets()`) — 64-hex random token, only its SHA-256 stored,
  60-min expiry, single use, max 3 requests/hour/account.
- `functions/mail.php`: `send_mail()` — `log` mode writes to `logs/mail.log`; `smtp` mode uses PHPMailer **if it is
  installed in `classes/PHPMailer/` (it is not yet — see Pending)**, otherwise logs an error and returns false.
- `functions/helpers.php`: `absolute_url()`, `post_raw()` (passwords are never trimmed), `invalid_class()` /
  `field_error()` / `field_aria()` (form errors), `visible_providers_sql()` (the single visibility rule; uses
  `min_age` but never below 18).
- `config/config.php`: `APP_ORIGIN` (fixed site address for email links — never taken from the Host header),
  `ADMIN_PATH`, maintenance mode (public pages → 503 page / 503 JSON; admin area and logged-in admins unaffected),
  loads `functions/mail.php`.

**Created — admin**
- `booking@1937admin/functions/admin.php`: `ADMIN_MODULES`, `current_admin()` (re-read from DB every request, so
  deactivation/permission changes apply immediately), `admin_can()`, `require_admin()` (login, 30-min idle timeout,
  active status, forced password change), `require_permission()` (403 page / 403 JSON), `log_activity()`,
  `admin_unread_notifications()`, `admin_home_url()`, `admin_intended_url()`, `active_super_admin_count()`,
  `temporary_password()`.
- `booking@1937admin/include/auth.php` (page guard), `include/auth-header.php` + `auth-footer.php` (split-screen
  login layout), `include/flashes.php` (shared by both admin layouts). Topbar shows the admin photo when set.
- Pages: `index.php` (login), `logout.php` (POST + CSRF), `forgot-password.php`, `reset-password.php`,
  `change-password.php` (forced), `dashboard.php` (live counts: bookings today/upcoming/pending/completed/cancelled,
  revenue today/month/total from `payments`, live vs total providers, pending approvals, open safety reports,
  latest bookings, today's schedule — charts come with reports in Phase 11), `profile.php` (details, email change
  needs password, photo, password), `staff.php`, `roles.php`, `settings.php` (General / Booking rules / Email +
  test email), `categories.php`, `services.php`, `locations.php`.
- `js/map-picker.js` — reusable Leaflet picker: OSM tiles, Nominatim search (Enter does not submit the form),
  click/drag pin, "use my location", fills address/city/state/PIN, typed coordinates move the pin. Results are
  rendered with `textContent`. Uses a CSS pin (`divIcon`) because Leaflet's marker shadow images are missing.
- `admin.css`: check grid, chip list, map picker, settings tabs, inline table action forms.
- `tests/admin-http-test.php` — 182 HTTP tests against Apache (creates and removes its own data).

**Security rules implemented**
- Only super admins can change roles (a staff manager could otherwise grant their own role everything).
- A non-super staff manager can only manage accounts — and assign roles — whose permissions they also have, and
  never super admin accounts (prevents taking over a higher account by changing its email or resetting its password).
- Nobody can deactivate or change the role of their own account; the last active super admin is protected.
- New accounts / password resets by an admin get a temporary password shown **once** (never logged) and must change it.
- SMTP password is never echoed back into the page; blank = keep; explicit "remove" checkbox.
- `min_age` setting cannot go below 18.
- Every admin write is written to `admin_activity_log` (no passwords in details — tested).

**Changed**
- CSRF failure now returns **403** instead of 419: Apache (mod_php) turns the non-standard 419 into a 500 error.

**Deferred (honest status)**
- Category images, site logo upload, profile photo — completed after GD was enabled (see 2026-12-17 update below).
- Real email sending — superseded: owner's third-party email/WhatsApp integration in Phase 13 (see 2026-12-17 update).
- Per-admin read state for notifications addressed to "all admins" is shared (one `is_read` flag) — revisit in Phase 10.

### 2026-12-17 — Phase 4: Design system & layouts
**Assets added** (downloaded to scratch, verified — WOFF2 signatures, official FA 6.5.1 CSS with no scripts/imports)
- `libs/fontawesome/css/all.min.css` — Font Awesome Free 6.5.1 (matches the existing `fonts/fa-*` files, URLs rewritten).
- `fonts/inter/` (latin + latin-ext variable WOFF2, latin-ext has ₹), `fonts/playfair/` (latin + latin-ext). OFL licence.
- `images/favicon.svg`, `images/placeholder-avatar.svg`.

**Created**
- `css/style.css` — tokens (colours, type scale, spacing, radius, shadows) + components: buttons, forms, switches,
  cards, badges/status colours, alerts, toasts, header/dropdown/mobile drawer, footer, hero, category cards, steps,
  CTA band, provider card & profile, booking stepper, date strip, time slots (available/selected/unavailable),
  location option cards, summary card, booking code, tabs, modal, pagination, table, timeline, empty state,
  skeletons, auth card, stat cards, utilities, responsive rules, reduced motion, print.
- `booking@1937admin/css/admin.css` — sidebar (collapsible, remembers state), topbar (search, bell, profile menu),
  page head, filter bar, tables + simple-datatables theme, stat grid, chart card, schedule list, detail view,
  verification checklist, admin login layout, responsive drawer.
- `js/main.js` (`window.App`), `booking@1937admin/js/admin.js`.
- Customer `include/header.php`, `include/footer.php` (nav, account menu with POST logout + CSRF, flash messages,
  categories + CMS pages in footer from DB, 18+ notice).
- Admin `include/header.php`, `include/sidebar.php` (one menu array, permission-aware from Phase 5), `include/footer.php`.
- `functions/helpers.php`: `active_categories()`, `category_icon()`, `footer_pages()`, `initials()`,
  `is_current_page()`, `dev_only()`; `money()` now drops `.00` on whole amounts.
- DEV ONLY: `ui-kit.php`, `booking@1937admin/ui-kit.php`, `js/ui-kit.js` — 404 unless development + localhost.
  (Deleted in Phase 12.)

### 2026-12-17 — Phase 3: Database
**Created**
- `booking@1937admin/database/schema.sql` — 24 tables, 26 foreign keys, 17 CHECK constraints, all FK columns
  indexed. Re-runnable (`CREATE TABLE IF NOT EXISTS`), never deletes data.
- `booking@1937admin/database/seed.sql` — re-runnable (`INSERT IGNORE`, never overwrites admin edits):
  3 roles (Super Admin / Manager / Booking Staff) + 15 permissions, default super admin, 3 categories
  (Male / Female / Transgender), 6 starter services, 28 settings, 5 CMS pages (about, terms, privacy, safety, faq).
  No sample providers, customers or bookings.
- `tests/database-test.php`.

**Design decisions**
- `bookings.slot_lock` is a **generated column** computed from status (1 = pending/confirmed, NULL otherwise), so
  PHP can never forget to free a slot on cancel; `UNIQUE(provider_id, start_at, slot_lock)` blocks duplicate active
  bookings at the database level.
- Safety rules duplicated in the database as CHECK constraints: a provider cannot be `approved` without ID
  verification (document + type) and a recorded consent declaration.
- Only the last 4 characters of a provider's ID number are stored.
- `admins.must_change_password` added so the seeded default password must be changed at first login (Phase 5).
- Records that have history (providers, customers, bookings, payments, locations, categories in use) cannot be
  deleted (FK RESTRICT) — they are deactivated instead.

**Changed**
- `config/config.php`: the connection now forces **strict SQL mode** — XAMPP's MariaDB default
  (`NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION`) silently truncates bad data.
- `tests/foundation-test.php`: one label updated (settings table now exists).

### 2026-12-17 — Phase 2: Cleanup & foundation
**Removed (approved by owner)**
- `booking@1937admin/fckeditor/` — 436 files, including the enabled PHP upload connector and 17 bait `.rar` files.
- 94 × `OneNote Table Of Contents.onetoc2` junk files.
- `booking@1937admin/database/backup/2025-10-18_13-14-39-shibli_college.sql` (another project's data).

**Moved**
- `booking@1937admin/libs/` → `libs/`, `booking@1937admin/fonts/` → `fonts/` (so public pages never reveal the admin URL).

**Rewritten**
- `config/config.php` — now the single bootstrap file: environment constants (DB, `BASE_URL`, `ADMIN_DIR`),
  error logging to `logs/php-error.log`, Asia/Kolkata timezone (PHP + MySQL session `+05:30`), secure session
  cookie (`BKSESSID`, HttpOnly, SameSite=Lax, Secure on HTTPS, strict mode), cleaned `dbClass` (all original method
  names kept; errors now logged; added `isConnected()`, `getValue()`; deprecated `FILTER_SANITIZE_STRING` removed;
  old production credentials and old-site variables removed), creates `$db`, loads `functions/*`, friendly 503 if DB
  is down, sends security headers.

**Created**
- `functions/helpers.php`, `functions/security.php`, `functions/auth.php`, `functions/upload.php` (see CLAUDE.md §4).
- `.htaccess` (root) + deny-all `.htaccess` in `config/ functions/ classes/ include/ logs/ docs/ tests/
  uploads/private/`, admin `include/ functions/ database/`; `uploads/.htaccess` (no script execution).
- Folders: `include/`, `uploads/providers/`, `uploads/private/documents/`, `logs/`, `tests/`.
- Empty database `booking_app` (utf8mb4_unicode_ci) — tables come in Phase 3.
- `tests/foundation-test.php`.

### 2026-12-17 — Phase 0/1
- Inspected every folder/file; wrote CLAUDE.md and this file. Plan approved by owner.

## Pending work
1. **Phase 13**: email + WhatsApp delivery through the owner's third-party integration. Needs the provider name, API
   details and message templates from the owner. Until then nobody receives password-reset or booking messages
   (they are only written to `logs/mail.log`).
2. **Owner decision**: booking BK261217-3PU8 (account salman@gmail.com, made on 2026-12-17 through the website) is on the
   temporary Chrome-demo provider "Meera Nair" (`zz-demo10-meera`) and branch "ZZ Demo10 Bandra Lounge". Both were kept
   because the booking needs them (and they are live on the website). Tell me whether to cancel/remove that test
   booking so the demo provider and branch can be deleted, or keep them.
3. ~~Enable GD~~ — done 2026-12-17.
4. ~~Real email~~ — **decided**: email + WhatsApp via the owner's third-party integration in Phase 13 (last).
   Until then all messages are written to `logs/mail.log`.
5. ~~Owner action: set the admin password~~ — done by the owner (seed password no longer works; checked by the test).
6. **Owner action**: change the old `snajorgin_db` production database password (it was stored in plain text).
7. Owner to confirm or change the defaults in CLAUDE.md §14 (payments, provider portal, maps, email).
8. Owner to choose the real site name (Admin → Settings → General).
9. Before going live: set `APP_ORIGIN` in `config/config.php` to the real https address.
10. ~~Category images + site logo~~ — done 2026-12-17.
11. ~~Admin password change → log out other sessions~~ — done in Phase 12. Note: everyone logged in to the admin panel
    at that moment was logged out once, because their sessions had no fingerprint yet.
12. **Before going live**: work through `docs/DEPLOYMENT.md` until **Settings → System check** shows no red items,
    including `TraceEnable Off` / `ServerTokens Prod` on the live Apache.
## Bugs & issues
| # | Issue | Severity | Status |
|---|---|---|---|
| 1 | FCKeditor 2.x PHP upload connector enabled | Critical | ✅ Fixed — folder deleted (Phase 2) |
| 2 | Plain-text production DB credentials in `config/config.php` comments | High | ✅ Removed from file — owner still needs to rotate the password |
| 3 | Other client's data (`shibli_college.sql`) in project | Medium | ✅ Fixed — deleted |
| 4 | `dbClass::sanitize()` used deprecated `FILTER_SANITIZE_STRING` | Low | ✅ Fixed |
| 5 | PHP `gd` extension not enabled in Apache | Medium | ✅ Fixed — enabled with owner approval (2026-12-17) |
| 6 | Security headers were sent twice on PHP pages (PHP + `Header always set`) | Low | ✅ Fixed — `.htaccess` uses `Header set` |
| 7 | MariaDB server not in strict mode → bad data silently truncated | Medium | ✅ Fixed — strict mode set per connection (Phase 3) |
| 8 | Seeded default admin password `Admin@12345` is public in seed.sql | Medium | ✅ Mitigated — first login is forced to change it (tested in Phase 5) |
| 9 | CSRF failure status 419 became HTTP 500 under Apache/mod_php | Low | ✅ Fixed — 403 (Phase 5) |
| 10 | Staff manager (non-super) could have escalated privileges via roles/higher accounts | High | ✅ Prevented by design before release — only super admins edit roles; subset rule for staff (tested) |
| 11 | `try/catch` around DB writes never fired (`dbClass` returns false) — a failed role save could commit partly | Medium | ✅ Fixed (Phase 6) — return values checked, rollback on failure |
| 12 | Availability time pills wrapped onto two lines on phones | Low | ✅ Fixed (Phase 6) |
| 13 | Customer header variable `$customer` overwrote page variables (reset page broken, dashboard warning) | Medium | ✅ Fixed (Phase 7) — renamed to `$navCustomer` |
| 14 | Geocode proxy 1-second limit measured from request start | Low | ✅ Fixed (Phase 7) |
| 15 | `.profile-photo` CSS class used for two different things (customer profile row got a 4:5 box) | Low | ✅ Fixed (Phase 8) — `.account-photo` |
| 16 | Safety-section button overflowed the home page at 360 px | Low | ✅ Fixed (Phase 8) |
| 17 | Booking consent checkbox text overflowed the review step at 360 px | Low | ✅ Fixed (Phase 9) |
| 18 | Admin sidebar loop variables overwrote page variables (`$items` → notifications page warnings) | Medium | ✅ Fixed (Phase 10) — `$menu…` names |
| 19 | Tab rows scrolled 1px vertically (`.tabs` overflow + `-1px` tab margin) | Low | ✅ Fixed (Phase 10) |
| 20 | Database test failed on a database with real data | Low | ✅ Fixed (Phase 10) — data-independent checks |
| 21 | Exported CSV could carry spreadsheet formulas from user-typed names (CSV injection) | Medium | ✅ Prevented by design (Phase 11) — `csv_cell()`, tested |
| 22 | Two staff recording the same payment at once could have double-counted | Medium | ✅ Prevented by design (Phase 11) — booking row lock, tested with parallel requests |
| 23 | Admin password change did not log out the admin's other sessions | Medium | ✅ Fixed (Phase 12) — password fingerprint + 12-hour session cap, tested |
| 24 | Booking wizard form had no `method` — without JS the address would have been sent in the URL | Medium | ✅ Fixed (Phase 12) — `method="post"` + CSRF field |
| 25 | `safety-reports.php` skipped the CSRF check for a POST about a missing report (no data changed) | Low | ✅ Fixed (Phase 12) — every POST verified |
| 26 | Search text echoed back raw inside JSON (`<script>` as text in an `application/json` answer) | Low | ✅ Hardened (Phase 12) — `JSON_HEX_TAG` / `JSON_HEX_AMP` |
| 27 | Local Apache answers `TRACE` and shows its full version (`ServerTokens Full`) | Low | 📝 Server setting — fix on the live server per `docs/DEPLOYMENT.md` §3 (app code can't change it) |

## Test log

### 2026-12-17 — Phase 12
**`tests/audit-test.php` → 75 passed, 0 failed** (new; static, no Apache or database needed). It checks:
- every admin page and AJAX file has the auth guard and a permission check, and account pages call `require_customer()`;
- every POST handler calls `verify_csrf()`, every POST form has `csrf_field()`, and every `<form>` states its method;
- there are no raw echoes, and JS never builds HTML from data;
- no request data appears inside SQL text, PDO uses real prepared statements and strict mode;
- no dangerous or debug functions (eval/exec/unserialize/extract/md5/rand/var_dump…; the one md5 cache key and the
  legacy helper are allowlisted);
- no variable includes;
- CSP-safe markup: no inline handlers or styles, a nonce on every inline script, no `javascript:` links;
- `rel="noopener"` on every new-tab link;
- every admin write is written to the activity log;
- the 11 protected folders and uploads `.htaccess` are in place;
- leftovers are gone (UI kit, `dev_only`, old credentials, FCKeditor);
- session cookie settings are correct;
- `php -l` passes on every project and test file.

**`tests/security-http-test.php` → 223 passed, 0 failed** (new; Apache). It checks:
- 23 protected paths and an ID document in `uploads/private/` are never served;
- `.php`, `.phtml`, `.php5`, `.phar`, `.jpg.php`, `.html`, `.svg` and `.js` files in uploads are neither run nor
  served, and PHP code in a `.jpg` comes back as a plain image;
- 11 folders don't list their contents;
- security headers and CSP are correct on 3 pages; the nonce matches every inline script and changes on each response;
- the session cookie is HttpOnly + SameSite=Lax; an id chosen by an attacker is replaced; the id changes at login;
- all 34 admin pages send a guest to the login page with an empty body, guest POSTs are refused, and admin AJAX
  answers 401;
- Booking Staff get 403 on 20 pages and exports, and cannot change settings or create accounts;
- customer pages and AJAX send guests to log in;
- CSRF: a missing, wrong or other-session token gives 403 on 27 customer, admin and guest forms, plus logout and AJAX;
- XSS and SQL-injection payloads in 33 search and filter URLs (public, customer and admin) cause no raw output,
  no 5xx and no logged SQL error;
- array parameters (`?x[]=`) on 18 URLs and forms are handled without warnings;
- open redirects: 7 attack forms are rejected and the intended page stays local;
- wrong HTTP methods get 405;
- JSON answers have the right type and nosniff, and the calendar's range limit holds;
- the System check tab renders and shows no secrets;
- no PHP warnings were logged.
- TRACE is reported as a note: it is a server setting (bug #27).

**`tests/integration-http-test.php` → 65 passed, 0 failed** (new; Apache). One journey through the real pages:
1. Under-18 registration is refused; an adult registers and is logged in.
2. Category → listing → profile, with no private provider data shown.
3. Wizard, dates, slot and branch → booking, slot taken, success page, My bookings, notification.
4. Booking Staff: notification, exact-code search, confirm; recording a payment is impossible for them.
5. Manager: payment (booking paid, today's revenue +₹3,000 in reports and CSV, ledger, customer page).
6. Customer cancels (slot free again, admins told); a new payment is refused; refund (status refunded, revenue back).
7. Second booking and a coercion report: URGENT admin notification; Booking Staff get 403.
8. Quick suspend: provider suspended, booking cancelled with a neutral message, profile 404, gone from the listing,
   no dates offered, direct booking refused; report resolved by the manager.
9. Block: the open session ends and login is refused.
10. The activity log has all 8 action types, and booking messages went through `send_mail()`.

**Full regression, every suite after all Phase 12 changes: 1,440 / 1,440 passed**
- foundation 62, database 69, booking 139, payments 63, audit 75, admin HTTP 205 (3 new admin-session checks),
- provider 105, customer 97, browse 114, booking HTTP 53, admin booking 76, admin modules 94,
- security 223, integration 65.
- No test data is left behind (`zz-…` counts are 0).

**Chrome (demo fixture `zz-demo12`, torn down afterwards):** CSP violations were read with
`ReportingObserver({buffered: true})`. The method was proven by an injected inline script, which was blocked and
reported. **0 violations** on:
- admin: dashboard (2 charts), reports (2 charts), calendar (FullCalendar, 11 events), location map (Leaflet tiles +
  a direct Nominatim search), page editor (Quill), System check, and a SweetAlert2 confirm (opened, then cancelled —
  nothing changed);
- customer: home, AJAX listing filter, profile, the booking wizard up to the Location step (AJAX dates and slots, map
  tiles), and the address map search through `ajax/geocode.php`.

17 pages × 360/768 px showed no horizontal overflow. Desktop 1280 px and the System check at 360 px were checked
by eye. Nothing new was written to `logs/php-error.log`.

### 2026-12-17 — Phase 11
**`tests/payments-test.php` → 63 passed, 0 failed** (new; CLI, tagged rows removed at the end)
- Amount parsing (commas, ₹, 2 decimals, 0 / negative / text / 3 decimals refused), payment status from totals, date
  rules (future, impossible dates, too old), CSV formula neutralising.
- Record: every invalid input refused and nothing stored; partial → paid; over the balance refused; fully paid →
  further payments refused; refunds limited to the amount paid; history line + customer notifications.
- Void: reason required, twice refused, refund-first rule, voiding a refund, unknown id 404; cancelled bookings take
  refunds but no payments.
- Reports cross-checked with direct SQL: revenue today grew by exactly the test rows (voided rows not counted),
  30-day zero-filled series, monthly net for the year, new bookings, bookings by status, by provider (booked value
  leaves out cancelled, collected = net paid), category, service, presets.
- `admin_cancel_upcoming_bookings()` (safety quick action) with the neutral customer message.

**`tests/admin-modules-http-test.php` → 94 passed, 0 failed** (new; Apache)
- Access: guest → login on all 7 new pages; Booking Staff → 403 on each, no sidebar links, payments read-only on the
  booking page and a forced POST stores nothing; Manager → 200 everywhere.
- Payments: CSRF 403, record (reference escaped, activity log), over the balance refused, refund, void; **two admins
  record the full balance at the same moment (curl_multi) → exactly one payment, never ₹5,000**; ledger search, tabs,
  record by code (unknown code refused), void, CSV (BOM, header, signed amounts, `=HYPERLINK(...)` name neutralised).
- Dashboard charts + data tables, net revenue figure matches the report; reports default / custom (swapped) /
  2-year limit / bad dates; all 6 CSV sections; provider CSV figures exact; unknown section 404.
- Safety: red flag first, XSS in details escaped, reason filter, escalation box, invalid status refused, quick
  suspend (hidden from the site, 3 bookings cancelled with the neutral message, report → reviewing, logged), resolve
  with note (+ reporter notified, leaves the tab), quick block (reason required).
- Pages: core pages protected; bad / duplicate address and empty text refused; scripts, handlers, `javascript:` links
  and images stripped on save; page visible on the site + in the footer; draft → 404; FAQ can't be unpublished and
  the homepage FAQ still parses; delete.
- Homepage: limit > 24 refused; saved values shown on the home page (escaped). Messages: escaped, open marks read
  (+ notification), unread tab, mark unread, delete (CSRF 403 / success + notification removed + logged).
- Real homepage settings, the FAQ page and real unread notifications are restored after the run. No PHP warnings.

**All suites re-run:** foundation 62, database 69, booking 139, payments 63, admin 202, provider 105, customer 97,
browse 114, booking-http 53, admin-booking-http 76, admin-modules-http 94 — **1,074 checks, all pass.**

**Chrome** (temporary demo admin, 3 providers, 4 customers, 40 bookings over 4 weeks, 21 payments + a refund, 3 safety
reports, 2 messages — all removed afterwards): dashboard charts, payments, reports, safety list + red-flag detail,
booking payment card, page editor (Quill loads the FAQ; its saved HTML uses real `<ul>` / `<h3>`), homepage,
messages — 15 pages at 360 / 768 / 1280 px with no horizontal overflow and every chart drawn; no JS errors.
Found and fixed: the 3 payment totals wrapped 2 + 1, "Voideds" tab label, the escalation steps broke lines at bold
text, the payment line was squeezed in the narrow booking column, the record-form header was crowded on phones.

### 2026-12-17 — Phase 10
**`tests/booking-test.php` → 139 passed, 0 failed** (Part 4 = 37 admin-action checks on tagged rows)
- Transitions: pending can't be completed / no-show; unknown action; missing booking 404; confirm (timestamp, history
  by admin, customer notification + mail); confirm twice → 409; complete before the start refused.
- Reschedule: own time does not block itself, other booking blocks its time, window / past / off-grid / malformed /
  same time refused, **another booking's time → 409**, **customer busy elsewhere → 409**, success (duration + status
  kept, history "From … to …" + note, customer notified), old time free again, suspended provider / blocked customer
  → refused.
- Cancel: reason required, cancelled by admin + reason + time, history + notification, slot freed, twice refused.
- Completed / no-show only after the start; completed is final; a past pending booking must be confirmed first.

**`tests/admin-booking-http-test.php` → 76 passed, 0 failed** (Apache; run 3× — stable)
- Access: guest → login on all 4 pages, 401 JSON on the calendar feed; staff without Bookings → 403 on pages, AJAX and
  POST; no booking search / bell / linked codes for them; Booking Staff role works but sees no provider links.
- List: XSS in customer name escaped, sidebar badge, pending tab, search by email / provider name, provider /
  customer / date-range (also swapped) / payment filters, SQL injection + bad values harmless, exact code → booking,
  quick confirm (CSRF 403 / success + back to the same list + activity log).
- View & actions: contact details, branch, history; buttons per status; cancel without reason refused; confirm;
  reschedule panel (radios, current + taken times disabled), clash → error with the panel kept open, move → saved +
  logged + customer notified + mail; customer's page shows the new time; internal note saved, escaped, never shown to
  the customer; cancel → "by our team" + reason on the customer page; forced actions on a cancelled booking refused;
  completed after the start; CSRF 403; unknown action.
- **Concurrency:** two admins move two different bookings into the same free slot at the same moment (curl_multi) →
  exactly one moved, the other keeps its time.
- Calendar: page config, events (status class, link, wall-clock time), filters, show=all, bad / too long range 422,
  POST 405.
- Notifications: unread list, kind filter, open (CSRF 403 / marks read + goes to the booking), read one, read all,
  a foreign link is never followed. Real notifications that were unread before the run are restored.
- Links from dashboard / customer / provider pages. No PHP warnings.
- All other suites re-run after the last change: foundation 62, database 69, admin 202, provider 105, customer 97,
  browse 114, booking-http 53 — all pass.

**Chrome** (window visible this time; demo admin + 2 providers + 3 customers + 9 bookings, removed afterwards):
list, booking page, reschedule panel, calendar (month / week, list on phones), notifications, dashboard at
360 / 768 / 1280 px — no horizontal overflow, no JS errors. Clicked through: Confirm (SweetAlert2 dialog → confirmed,
badge 3 → 2), Reschedule (chip selected → moved to 4 PM, 2-hour duration kept), Cancel (modal with reason →
cancelled by staff). Found and fixed: tab-row scroll, cut-off calendar times, squeezed notification rows on phones.
Apache and MySQL had stopped between sessions — restarted from XAMPP for the check.

### 2026-12-17 — Phase 9
**`tests/booking-test.php` → 102 passed, 0 failed** (54 slot tests from Phase 8 + 48 new; real rows tagged `zz-bt-`,
removed at the end even if a check fails)
- Input checks: consent, unknown / hidden provider, other provider's or inactive service, past / outside window /
  too soon / off-grid / taken time, bad location type, missing address fields, someone else's saved address,
  inactive branch, long note, blocked and under-18 customer.
- Success: snapshot fields, booking code format, status history, admin + customer notifications.
- **Double booking**: same slot → refused; overlap inside the buffer → refused; customer overlap with another provider
  → refused; the DB unique key rejects a forced duplicate insert; cancelled booking frees the slot.
- New address saved (and becomes default for the first one) / not saved; 6th pending booking refused.
- Cancel: allowed before the cutoff, refused inside it, refused for another customer and for completed bookings.

**`tests/booking-http-test.php` → 53 passed, 0 failed** (Apache)
- Wizard page (guest → login, hidden provider 404, services, branches, saved addresses), dates/slots endpoints
  (shape, disabled slots, wrong service 422, guest 401).
- create-booking: GET 405, no CSRF 403, guest 401, consent required, success + redirect, taken slot 409, taken slot shown
  disabled afterwards, address field errors, mail logged; **auto-confirm setting → status confirmed**.
- **Concurrency (curl_multi, real parallel requests):** 8 customers for the same slot → exactly one 200 and seven 409,
  one row in the database; one customer submitting 3 times at once → one booking; overlapping 21:00 / 21:30 at once →
  one 200, one 409.
- Success page, my-bookings tabs, details (history, branch phone, payment status, XSS in the note escaped), **another
  customer's code → 404** on success and details, malformed code → 404, dashboard upcoming list, report pre-fill.
- Cancel: no CSRF 403, other customer 404, owner succeeds (history, notifications, slot free again), inside cutoff
  refused with the reason shown.
- No PHP warnings/notices. Other suites re-run after the final change: foundation 62, database 69, admin 202,
  provider 105, customer 97, browse 114 — all pass. Database checked empty of test data afterwards.

**Chrome:** window minimised → fixed-width iframes, logged in as a temporary demo customer with a demo provider,
2 branches and a saved address (all removed afterwards). Full booking at 360 px: service → date (30 chips, day off
disabled) → time (3 groups) → location (branch mini-map and new-address map render with tiles; missing fields shown)
→ review (consent required) → submitted → success page. All 5 steps, success, my bookings (3 tabs) and booking
details (cancel confirm uses SweetAlert2) checked at 360 / 768 / 1280 px: no horizontal overflow (after the consent
fix), no JS errors.
**Owner:** please make one test booking on your phone.

### 2026-12-17 — Phase 8
**`tests/booking-test.php` → 54 passed, 0 failed** (CLI; database part runs in a transaction that is rolled back)
- Pure slot builder with a fixed clock: windows, interval 15/30, duration = window / longer than window, two windows
  a day, day without hours, time off (whole day, range; touching slots kept), minimum notice (exact boundary allowed),
  bookings with buffer 0 (**touching slots allowed, 1-minute overlap rejected**) and buffer 15, unavailable slots
  still returned, booking that started the previous day.
- Database: pending/confirmed block, cancelled/no-show free the slot, other provider unaffected, inactive hours
  ignored, time off, 30-day window (day 30 yes, day 31 no, yesterday no, impossible/malformed dates no), free-day
  map + next free date, hidden providers (inactive, suspended, under 18) → no slots, inactive services not bookable.

**`tests/browse-http-test.php` → 114 passed, 0 failed** (Apache must be running; removes all its data)
- `clean_html()`: script/style/iframe/svg/img dropped, event handlers, `javascript:` (also obfuscated) and `data:`
  links removed, https links get `rel=noopener`, unknown tags unwrapped, editor classes only, UTF-8 (₹, Hindi) kept.
- Home (hero, featured only, live counts, FAQ teaser, featured switch in settings), category page.
- Listing: **pending, suspended, inactive, under-18 and unverified providers never appear** (home, listing, AJAX,
  profile → 404); category, service, min/max price (swapped if reversed), city search, **available-on-date** (day off
  and no-hours providers excluded), window limit, all 4 sorts, pagination (12 + 1) with filters kept, `noindex` on
  filtered pages; SQL injection in every filter harmless; empty state.
- AJAX endpoint: JSON shape, normalised query, pagination, POST → 405.
- Private data (email, phone, DOB, ID last 4, document path) never in listing, profile or JSON; XSS payloads in
  name/bio/city escaped everywhere.
- Profile: services, prices, durations, Book now per service, gallery, 7-day hours, 14-day strip (day off crossed out),
  report link; provider without services.
- CMS: 5 pages, privacy mentions OpenStreetMap, draft → 404, malicious page content sanitised, title escaped.
- 404 page; protected folders still 403.
- Contact: CSRF 403, validation, saved with IP, admin notified, honeypot, 4th message per hour refused, values escaped.
- Report: guest → login; CSRF; validation; saved + URGENT notification for red flags + customer notification;
  hidden provider id → general report (name not revealed); own booking linked; **another customer's booking ignored**;
  6th report per day refused.
- No PHP warnings/notices during the run. Other suites re-run: foundation 62, database 69, admin 202, provider 105,
  customer 97 — all pass. (A leftover-notification bug in the new test's clean-up was found by the database test and fixed.)

**Chrome:** window minimised again → fixed-width iframes with temporary demo providers (removed afterwards): home,
categories, listing (all + female), profile (with and without services), FAQ, contact, report, 404 at 360 / 768 /
1280 px — no horizontal overflow (after the home button fix), no broken images, no JS errors. Filter interaction:
service change refreshes results + URL, search waits for typing to pause, Reset clears everything. Profile at 360 px:
14 date chips scroll inside the card, Saturday shows two time windows, service price + button in one row.
**Owner:** please look at the home page, a listing and a profile on your phone.

### 2026-12-17 — Phase 7
**`tests/customer-http-test.php` → 97 passed, 0 failed** (Apache must be running; removes all its data)
- Guests → login on account pages; geocode proxy → 401; GET logout harmless; login page `noindex`.
- Register: 17 years and one-day-short rejected, future DOB rejected, exactly 18 today accepted; 18+/terms required;
  weak password / mismatch / bad email, phone, name; honeypot; CSRF → 403; duplicate email; 4th account per session
  refused; email stored lower-case; bcrypt hash; timestamps; welcome mail; name escaped.
- Login: same message for wrong password / unknown email; blocked refused; returns to requested page; new session
  id; logout needs CSRF; 5 failures lock the account; blocking a logged-in customer logs them out at once.
- Reset: generic answer (unknown + blocked → no token); only SHA-256 stored; absolute link from `APP_ORIGIN`;
  invalid/expired/used tokens refused; weak password refused; other devices logged out; max 3 links/hour.
- Profile: DOB cannot be changed; email change needs password, can't take another customer's email, old address
  notified; fake image rejected; photo replace/remove deletes files; password change keeps this device, logs out others.
- Addresses: validation (street, city, PIN, coordinate pair, ranges); first = default; exactly one default; edit;
  delete default → next becomes default; **another customer cannot open, edit or delete them (ID tampering)**;
  max 20; label escaped.
- Geocode: short query 422; live search (text "Mumbai") returned results; second search within 1 s → 429.
- Notifications: listing only own; open marks read + follows local link; external link never followed; another
  customer's notification untouched; mark all read.
- Admin customers: 403 without permission; addresses hidden without `bookings` permission; search, tabs, SQL-safe;
  block (reason logged, customer logged out) / unblock / reset link; CSRF → 403.
- No PHP warnings/notices during the run. Other suites re-run: foundation 62, database 69, admin 202, provider 105 — all pass.

**Chrome:** the Chrome window was minimised, so screenshots were not possible; checks ran inside fixed-width
iframes: dashboard, profile, addresses (list/add/edit), notifications, admin customers list/detail at 360, 768
and 1280 px — no horizontal overflow; map loads; proxy search → result click fills street/city/state/PIN and
coordinates; SweetAlert confirm (customer delete address, admin reset link), cancel, block modal; no JS errors.
**Owner:** please give the account pages a quick visual look on your phone as well.


### 2026-12-17 — Phase 6
**`tests/provider-http-test.php` → 104 passed, 0 failed** (Apache must be running; cleans up all data and files)
- Access: guests → login on all 6 pages; staff without `providers` permission → 403 on all 6 (incl. `file.php`).
- Age: 17-year-old and "one day short of 18" rejected (admin form and public application); exactly 18 today accepted.
- Uploads: PHP disguised as JPG rejected (photo, gallery, ID); invalid ID file → the already-uploaded photo is
  removed (no orphans); PDF and image IDs stored in `uploads/private/documents/`; direct URL → 403/404;
  `file.php` serves it with no-store/nosniff and logs the view.
- Approval: blocked until ID verified; approve → approved + active + visible; unverify of an approved provider
  refused; **DB CHECK** constraints reject unverified-approved and approved-without-consent even with direct SQL;
  ID/consent locked while approved; new ID file or new last 4 resets verification and deletes the old file.
- Visibility: pending, suspended, inactive and under-18 (DOB changed directly in DB) providers are hidden.
- Suspend/reinstate/activate/feature; reject needs a reason (logged to mail.log); delete only pending/rejected
  without bookings (files deleted); approved or with bookings → refused; CSRF missing → 403.
- Services: defaults, duplicates, invalid price/duration, override, deactivate, removal blocked by a booking.
- Availability: multi-day add, overlap → nothing added, end < start, invalid input, touching windows OK,
  pause/remove; time off past date rejected, whole day = NULL times, partial range, warning over a booking.
- XSS payloads in name/bio escaped in list and view; SQL in search harmless.
- Application: honeypot, CSRF, consent/terms required, duplicate email refused, 4th application per session
  refused, admins notified, confirmation via `send_mail()`, PRG success message shown once, not public.
- Re-ran: `foundation-test` 62/62, `database-test` 69/69, `admin-http-test` 201/201 (after moving the client).
- `logs/php-error.log`: only the 2 deliberate CHECK-constraint errors from the test.

**Chrome** (temporary admin + sample providers, removed afterwards): providers list, view, form, services,
availability, reject modal, become-provider at 1272px and at 360/768px (iframes) — no horizontal overflow,
no console errors. Fixed: time pills wrapping on phones.


### 2026-12-17 — Phase 5
**`tests/admin-http-test.php` → 182 passed, 0 failed** (`php tests/admin-http-test.php`, Apache must be running)
- Guests: every admin page → login redirect; AJAX → 401 JSON; admin `include/`, `functions/` → 403; GET logout harmless.
- Login: CSRF missing/wrong → 403; wrong password and unknown email → same message; inactive account refused;
  email case-insensitive; `last_login_at` + activity log written; return to the page that was requested.
- Lockout: 5 failures → even the right password refused; other accounts unaffected; lock expires after 15 min;
  a successful login resets the count.
- Permissions (Booking Staff): sidebar hides Settings/Staff/Catalogue; 6 pages → 403 "Access denied"; POST and
  AJAX POST without permission → 403, nothing saved. Deactivating an admin or removing a role permission takes
  effect on the very next request. Idle session (31 min, simulated in the session file) → logged out with message.
- Forced password change: all pages redirect to it; wrong current / same / weak / mismatched rejected; success clears
  the flag; new password works.
- Forgot/reset: identical response for unknown emails (and no email sent); link uses `APP_ORIGIN`; only the hash is
  stored; invalid, used and expired tokens refused; mismatch rejected; old password stops working; 3/hour limit.
- Profile: HTML in names shown escaped; email change needs password and must be unique; password change.
- Categories/services/locations: create, validation errors, duplicate slug, edit, activate/deactivate, delete
  blocked when in use (category used by a provider), delete when unused; `<script>` in names escaped; quotes stored
  safely; prices/coordinates stored exactly; exactly one default location; inactive cannot be default.
- Staff/roles: temp password shown once; forced change for new accounts; duplicate email; self-deactivate/self-role
  blocked; last super admin protected; staff-manager escalation attempts (role edit, super account, higher role,
  higher account) all blocked; role delete blocked when assigned, cascades permissions when not; super role locked.
- Settings: invalid values rejected with nothing saved; valid values saved; SMTP password kept/cleared/never shown;
  test email written to `logs/mail.log`; maintenance mode → public 503 (page + JSON), admin still works.
- Cleanup verified: database back to the seeded state (1 admin, 0 test rows, settings restored).

**Browser (Chrome, 1272px + 360/768px iframes)**: login → dashboard; location form: Nominatim search returned
results, choosing one filled address/city/state/PIN + pin + coordinates, clicking the map moved the pin, save →
listed as default, delete via SweetAlert confirm; roles form + permission chips; logout via profile menu → flash.
All 15 Phase 5 page variants: no horizontal overflow at 360 and 768px, no PHP errors; 0 JS console errors.
`foundation-test.php` 62/62, `database-test.php` 69/69; all PHP files lint clean; `logs/php-error.log` has no
new entries except two duplicate-email errors from an early run of the new test script (a fixture bug, fixed).

### 2026-12-17 — Phase 4 (Chrome, via the two dev UI-kit pages)
Widths: 1272px desktop window + 360px and 768px (same-origin iframes, because the Chrome window could not be
resized below its maximised size).
- **Bugs found & fixed during testing**
  1. Mobile menu button visible on desktop (`.icon-btn` overrode `.nav-toggle`) → fixed selector.
  2. Hero card labels low contrast → lighter text.
  3. Provider card buttons clipped + long availability label overlapping the Verified badge → buttons on their own
     full-width row, availability moved into the photo overlay.
  4. Sideways scrolling at 360/768px (grid column `1fr` grew to the date strip's width) → `minmax(0,1fr)` + `min-width:0`.
  5. Mobile header: menu button next to logo → pushed right.
  6. Mobile menu drawer collapsed into the header (header `backdrop-filter` became the fixed drawer's containing
     block) → blur disabled at ≤ 991px.
  7. Footer double spacing → removed extra margin.
  8. Admin data table not initialising (library loaded after admin.js) → init on `DOMContentLoaded`.
  9. Admin page sideways scrolling from wide table → `.table-wrap`, `min-width:0` on main/cards.
  10. Admin stat cards cramped at 1280px with sidebar → 2×2 below 1400px.
  11. Collapsed sidebar icons pushed out of view (hidden labels still took space) → `display:none`.
  12. `data-confirm` let other submit handlers run while the dialog was open → `stopImmediatePropagation` until confirmed.
- **Verified after fixes**: no horizontal overflow at 360/768/1272 on both kits (customer + admin); mobile menu opens
  full-screen, locks page scroll, closes on Escape; admin drawer opens with backdrop; sidebar collapse persists after
  reload; SweetAlert2 confirm blocks the submit until "Yes" (0 toasts while open, 1 after); data table search/sort/
  pagination render; Chart.js chart renders; all fonts load (Inter latin + latin-ext, Playfair, FA 400/900).
- 0 JS console errors on both pages; 0 failed network requests (16 resources on the admin kit).
- Password field appeared grey in screenshots only — confirmed via computed style that it is white (the browser
  tool masks password fields).
- `tests/foundation-test.php` 62/62, `tests/database-test.php` 69/69 (added a decimals check for `money()`).
  All PHP files lint clean; PHP log clean; no inline styles/handlers in layouts.
- HTTP: `include/*.php` and admin `include/*.php` → 403.

### 2026-12-17 — Phase 3
- `schema.sql` imported **twice** and `seed.sql` imported **twice** → no errors; row counts unchanged on the 2nd run
  (roles 3, permissions 15, admins 1, categories 3, services 6, settings 28, pages 5). `₹` stored as UTF-8 (`E282B9`).
- **`tests/database-test.php` → 68 passed, 0 failed** (all inside a rolled-back transaction; verified 0 rows left):
  - Structure: 24 tables, InnoDB + utf8mb4_unicode_ci, 26 FKs, every FK column indexed, strict mode active.
  - Seed: roles/permissions, admin (hash verifies, must change password), categories, services, settings via
    `setting()`/`money()`, pages, no sample people/bookings.
  - Strict mode: too-long text and invalid ENUM rejected; duplicate slugs/emails rejected.
  - Provider safety: approve without ID verification ✗, verify without document ✗, approve without consent ✗,
    approve with all checks ✓; category in use cannot be deleted.
  - Availability/time-off/price/duration/lat-lng CHECKs all reject bad values.
  - Bookings: same provider + same start time while pending/confirmed ✗; `slot_lock` can't be changed by hand;
    cancelling frees the slot; multiple cancelled rows at one slot allowed; end<start ✗; company booking without
    location ✗; provider/customer/location/booking with history can't be deleted.
  - Visibility rule: hidden when deactivated, hidden when 18th birthday is tomorrow.
  - Cascade: deleting a customer without bookings removes their addresses.
- `tests/foundation-test.php` → 62/62 still passing. `logs/php-error.log`: only the deliberate test SQL error.
- HTTP: `schema.sql` and `seed.sql` → 403.
- Not yet tested (belongs to Phase 9): overlapping (not identical) times and two simultaneous requests — handled by
  the PHP row lock in `functions/booking.php`.

### 2026-12-17 — Phase 2
**`tests/foundation-test.php` → 62 passed, 0 failed** (`php -d extension=gd tests/foundation-test.php`)
- DB: connection, `+05:30` session timezone, MySQL/PHP clocks agree, prepared params, injection string stored as
  data, bad SQL returns false + logged (no fatal).
- Escaping/URLs: `e()`, `url()`, `admin_url()`, safe redirect rejects external / `//host` / other-site paths.
- Validation: email, phone, strict dates (rejects 2026-02-30), times, password rules.
- Age: exactly-18-today accepted, 18-tomorrow rejected, future/invalid DOB rejected.
- CSRF: token format, stable per session, accepted via POST field and header, wrong/missing rejected.
- Uploads: JPEG resized 3000→1600px and saved as random-named `.webp`; PNG accepted; PHP renamed `.jpg` rejected;
  JPEG+PHP polyglot accepted but payload stripped by re-encode; GIF rejected; sub-folder traversal rejected; PDF
  stored in `private/`; fake PDF rejected; `../` paths refused; test files cleaned up.
- `logs/php-error.log` after run: only the 2 deliberate SQL errors from the tests. No warnings.

**Apache access check (http://localhost:8080/booking_app/)**
| Request | Result |
|---|---|
| PHP page using config.php | 200, DB connected, session cookie `HttpOnly; SameSite=Lax; path=/booking_app/`, headers sent once |
| `CLAUDE.md`, `docs/PROGRESS.md`, `config/config.php`, `functions/helpers.php`, `logs/php-error.log`, `tests/*.php` | 403 |
| `include/`, `classes/`, `libs/`, `uploads/` (directory listing), admin `database/`, admin `include/` | 403 |
| `.github/…` | 404 |
| `libs/leaflet/leaflet.js`, `fonts/*.woff2`, `uploads/providers/*.webp` | 200 |
| `uploads/providers/evil.php` | 403 |
| `uploads/providers/evil.php.jpg` | 200 served as raw `image/jpeg` + nosniff — **not executed** |
| `uploads/private/documents/*.webp` | 403 |
