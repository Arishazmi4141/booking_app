# CLAUDE.md — Companion Dating & Service Booking Platform

> Single source of truth for this project. Read it fully before any work. Keep it updated as the project evolves.
> Progress tracking lives in [docs/PROGRESS.md](docs/PROGRESS.md).

---

## 1. Project Overview

A web application where adult customers browse **admin-verified** service providers (companions / dating service
providers), grouped by gender category (Male / Female / Transgender), and book them for a specific **service, date,
time slot and location**. Admins manage everything from a secure admin panel.

| Item | Value |
|---|---|
| Local URL | `http://localhost:8080/booking_app/` (XAMPP Apache listens on **port 8080**) |
| Admin URL | `http://localhost:8080/booking_app/booking@1937admin/` (folder name is intentionally obscure — never link to it from the public site or robots.txt) |
| Stack | HTML5, CSS3, vanilla JavaScript, AJAX (fetch), simple PHP 8.2, MySQL (MariaDB 10.4) via PDO |
| Server | XAMPP on Windows (Apache + PHP 8.2.12 + MariaDB 10.4.32) |
| Timezone | `Asia/Kolkata` (PHP and MySQL session both set to +05:30) |
| Currency | INR (₹) — configurable in settings |
| Database | `booking_app` (utf8mb4 / utf8mb4_unicode_ci, InnoDB) |

### Non-negotiable constraints
- **Simple PHP only.** One page = one PHP file. No Laravel/CodeIgniter/Symfony, no MVC, no routers, no Composer
  frameworks, no React/Next/Node. No unnecessary design patterns.
- **PDO + prepared statements** for every query. Never concatenate user input into SQL.
- **Lawful, consensual, adults only.** See §10 Safety & Compliance — these rules override any feature request.
- **No fake features.** Never claim something works unless it is implemented end-to-end and tested.
- **Phase discipline.** Finish and verify a phase, update docs, get approval, then move on.

---

## 2. Business Requirements

1. Customers (18+) register, log in, browse verified providers by gender category, view profiles and book.
2. A booking = provider + service + date + time slot + location (customer's address **or** a company branch).
3. Slots are generated from provider availability; booked/blocked/past slots can never be selected.
4. Double bookings are impossible (server-side validation + transaction lock + DB unique key).
5. Every booking gets a unique human-readable code (e.g. `BK261217-7QXM`) and a full status history.
6. Admin approves providers only after identity, 18+ age and consent verification.
7. Admin manages providers, customers, bookings, services, pricing, availability, locations, payments, reports,
   notifications, website content, staff/permissions and settings.
8. Only providers that are **approved + active + ID-verified + 18+** are ever shown publicly.

### Roles
| Role | Description |
|---|---|
| Guest | Browses home, categories, provider listings/profiles, content pages. Must log in to book. |
| Customer | Registered adult. Books, manages profile/addresses, views/cancels bookings, reports safety issues. |
| Provider | Does **not** log in (v1). Applies via public application form or is added by admin. Managed by admin. |
| Admin staff | Logs into admin panel. Access limited by role permissions. |
| Super admin | Full access, manages staff and roles. |

---

## 3. Existing Project Inspection (Phase 0 — 2026-12-17)

### 3.1 What existed before development
```
booking_app/
├── .github/modernize/…            VS Code "App Modernization" extension runtime files — NOT part of the app. Ignore.
├── ajax/                          (empty)
├── booking@1937admin/             Admin area (obscure folder name — keep)
│   ├── ajax/ css/ data/ functions/ images/ include/ js/   (all empty)
│   ├── database/backup/2025-10-18_13-14-39-shibli_college.sql   ← from an unrelated old project (has real data)
│   ├── database/recycle_bin/      (empty)
│   ├── fckeditor/                 ← FCKeditor 2.x (2009). PHP file-manager connector ENABLED = critical upload vuln
│   ├── fonts/                     Font Awesome 6, Line Awesome, IcoFont font files (no matching CSS files)
│   └── libs/                      ~30 third-party JS/CSS libraries (see 3.3)
├── cgi-bin/.htaccess              "Options -Indexes"
├── classes/ css/ functions/ images/ js/ pdf/   (all empty)
└── config/config.php              PDO wrapper class `dbClass` from a previous project (DB `snaj`)
```
No `index.php`, no pages, no schema, no CSS/JS of our own. **Effectively a fresh project with a skeleton.**

### 3.2 Findings & decisions
| Finding | Decision |
|---|---|
| `config/config.php` – `dbClass` PDO wrapper (prepared statements, ERRMODE_EXCEPTION, EMULATE_PREPARES=false) | **Reuse.** Clean it: DB name → `booking_app`, remove old site title, remove deprecated `FILTER_SANITIZE_STRING`, stop using `addslashes`, log errors instead of silently swallowing them, secure session start. |
| Commented-out **production DB credentials** (`snajorgin_db` + password) in `config.php` | Remove from file. **Owner should rotate that password** — it was stored in plain text. |
| `fckeditor/` with enabled PHP upload connector + ASP/CFM/Perl connectors | **Delete** (needs owner approval). Use Quill (already in `libs/quill`) for the CMS editor. |
| 17 identical 98-byte `.rar` files with bait names (`passwords.rar`, `office_crack.rar`, `windows_secrets.rar`…) inside fckeditor | Junk/bait files. Deleted together with fckeditor. Never open/extract. |
| 94 identical `OneNote Table Of Contents.onetoc2` files across folders | OneNote sync junk. **Delete.** |
| `database/backup/…shibli_college.sql` (another client's admin hash + contact form personal data) | Not related to this app and contains personal data. **Remove from project** (owner may archive it elsewhere). |
| Empty folders `ajax/ classes/ css/ functions/ images/ js/ pdf/` and admin `ajax/ css/ functions/ images/ include/ js/` | **Reuse** exactly for their natural purpose (see §4). |
| `booking@1937admin/data/`, `database/recycle_bin/` | Purpose unknown. Leave untouched / unused. |
| Libraries live inside the admin folder | Customer pages also need some (Leaflet, SweetAlert2, datepicker). Linking them from public pages would expose the secret admin URL. **Move `libs/` and `fonts/` to project root** (admin references `../libs/`). Requires approval. |
| Fonts exist without CSS (Font Awesome 6) | Handled in Phase 4 (design system): add matching Font Awesome CSS locally, or use inline SVG icons. |
| PHP `gd` extension **not enabled** in XAMPP | Needed to re-encode/resize uploaded images securely. ✅ Enabled 2026-12-17 (owner approved; `php.ini` line 931, Apache restarted). |
| `php.ini` timezone is Europe/Berlin | App sets `Asia/Kolkata` in `config.php` and MySQL session `time_zone='+05:30'`. |

### 3.3 Third-party libraries — what we use
| Use | Library (already present) | Where |
|---|---|---|
| Location picker map | `leaflet` + OpenStreetMap tiles + Nominatim search (free, no API key) | Customer booking, admin locations |
| Alerts / confirms | `sweetalert2` | Both |
| Toast messages | `toastr` → **not used**; our own small toast in `js/main.js` (toastr needs jQuery) | — |
| Admin tables (search/sort/paginate) | `simple-datatables` | Admin |
| Admin charts | `chart.js` | Admin dashboard/reports |
| Admin booking calendar | `fullcalendar` | Admin |
| Date picker | `vanillajs-datepicker` | Both |
| Rich text CMS editor | `quill` | Admin content pages |
| Image crop (optional) | `cropperjs` | Admin provider photo |

Unused duplicates (apexcharts, tui-chart, justgage, raphael, vanilla-datatables, gmaps, uppy, dragula, etc.) stay
on disk but are **not loaded**. Bootstrap is **not** used (only its JS exists, no CSS) — we write our own CSS.

---

## 4. Final Folder Structure

Legend: **[existing]** reused folder · **[new]** created with justification.

```
booking_app/
├── CLAUDE.md                         [new] this file
├── .htaccess                         [new] no directory listing, deny config/, docs/, tests/, *.sql, security headers
├── index.php                         ✅ Home (hero, live counts, featured, how it works, safety, FAQ teaser from the faq page)
├── book.php                          ✅ Step 1 – gender/category selection (live counts)
├── providers.php                     ✅ Listing: category tabs + filters (search, service, price, available on date, sort),
│                                        12/page; GET form without JS, js/providers.js + ajax/get-providers.php with JS
├── provider.php                      ✅ Profile by slug: gallery, services + Book now, weekly hours, 14-day strip, report link
├── booking.php                       ✅ Booking wizard ?provider=ID[&service=ID] (service → date → slot → location → review)
├── booking-success.php               ✅ Confirmation page ?code= (owner only, booking code + status)
├── login.php / register.php / logout.php   ✅ (register: 18+ DOB, honeypot, 3/session/hour; logout POST+CSRF)
├── forgot-password.php / reset-password.php ✅ (generic answer; reset logs out other devices)
├── dashboard.php                     ✅ Customer dashboard (counts, upcoming, notifications, quick links)
├── my-bookings.php                   ✅ Booking history (tabs: upcoming / past / cancelled, 10/page)
├── booking-details.php               ✅ ?code= owner only: details, location, history, payments, cancel (POST form +
│                                        CSRF + data-confirm → customer_cancel_booking()), print receipt, report link
├── profile.php                       ✅ Name/phone/photo, email (needs password), change password; DOB read-only
├── addresses.php                     ✅ Saved addresses (add/edit/delete/default, map picker, max 20, owner-scoped)
├── notifications.php                 ✅ Customer notifications (open = mark read + safe local link, mark all read)
├── report.php                        ✅ Safety report (login; profile / own booking / general; red flags → URGENT; 5/day)
├── become-provider.php               ✅ Provider application form (→ pending; honeypot + throttles, consent declaration)
├── page.php                          ✅ CMS pages by slug (about, terms, privacy, safety, faq) — clean_html() on output
├── contact.php                       ✅ Contact form (honeypot; 3/session, 5/IP, 100 site-wide per hour) → admin notification
├── 404.php                           ✅ Friendly 404 (Apache ErrorDocument + not_found())
│
├── config/                           [existing]
│   └── config.php                    ✅ bootstrap: constants, errors, timezone, secure session, dbClass, $db, loads functions/*
├── functions/                        [existing] plain function files, grouped by topic
│   ├── helpers.php                   ✅ e(), url(), admin_url(), asset(), upload_url(), redirect(), safe_redirect_target(),
│   │                                    post(), get(), int_param(), json_response(), flash()/get_flashes(), setting(),
│   │                                    money(), format_date/time/datetime(), str_limit(), valid_email/phone/date/time/password(),
│   │                                    age_from_dob(), is_adult(), random_code(), paginate(), client_ip(), absolute_url(),
│   │                                    post_raw() (passwords), invalid_class()/field_error()/field_aria() (form errors),
│   │                                    visible_providers_sql() (the ONLY public-visibility rule)
│   ├── security.php                  ✅ csrf_token(), csrf_field(), csrf_meta(), csrf_is_valid(), verify_csrf(),
│   │                                    send_security_headers(), login_is_locked(), record_login_attempt(),
│   │                                    login_locked_message(), password_check() (timing-safe for unknown emails);
│   │                                    Phase 12: request_is_https(), csp_nonce()/csp_nonce_attr(), content_security_policy(),
│   │                                    purge_old_security_rows() (old login attempts / expired reset tokens, run at login)
│   ├── auth.php                      ✅ current_customer(), customer_id(), login_customer_session(), logout_customer(),
│   │                                    refresh_customer_session(), validate_customer_session() (every request:
│   │                                    blocked/deleted account or password changed elsewhere → logged out),
│   │                                    require_customer(), intended_url(); password resets for customers AND admins:
│   │                                    create_password_reset(), find_password_reset(), invalidate_password_resets()
│   ├── addresses.php                 ✅ address_input(), validate_address(), address_db_values(), find_customer_address(),
│   │                                    set_default_address(), ensure_default_address(), address_one_line() (Phase 9 reuses)
│   ├── upload.php                    ✅ upload_image(), process_image(), upload_private_document(), delete_upload()
│   ├── booking.php                   ✅ part 1 (Phase 8): booking_rules(), booking_date_range/allowed(), provider_schedule(),
│   │                                    build_slots() (pure), provider_slots(), provider_free_days(), provider_next_free_date(),
│   │                                    find_visible_provider(_by_slug)(), provider_active_services(); BOOKING_STATUSES.
│   │                                    ✅ part 2 (Phase 9): generate_booking_code(), create_booking() (§7.4),
│   │                                    find_customer_booking($cid, $code) (always owner-scoped), booking_cancel_check(),
│   │                                    customer_cancel_booking(), booking_status_badge(), active_company_locations(),
│   │                                    company_location_text(); BOOKING_STATUS_LABELS, PAYMENT_STATUS_LABELS,
│   │                                    MAX_OPEN_BOOKINGS.
│   │                                    ✅ part 3 (Phase 10): ADMIN_BOOKING_ACTIONS, admin_find_booking(),
│   │                                    admin_booking_action_check(), admin_update_booking_status() (confirm/cancel/
│   │                                    complete/no_show), admin_reschedule_slots(), admin_reschedule_booking() (§7.4),
│   │                                    booking_when_text(); provider_schedule() takes $excludeBookingId;
│   │                                    admin_cancel_upcoming_bookings() (Phase 11, safety quick actions)
│   ├── browse.php                    ✅ provider_filters(), search_providers(), add_provider_card_data(), provider_card_html(),
│   │                                    provider_results_html(), category_provider_counts(), active_services()
│   ├── content.php                   ✅ clean_html() (CMS allowlist sanitizer — use on output AND before saving), safe_link(),
│   │                                    faq_items(), find_page(); CORE_PAGES (about/terms/privacy/safety/faq — never deleted or unpublished)
│   ├── mail.php                      ✅ send_mail() — the ONE outgoing-message hook; writes to logs/mail.log until the
│   │                                    owner's third-party email/WhatsApp integration replaces its body (Phase 13)
│   ├── notify.php                    ✅ notify_admins() (all admins), notify_customer(), customer_unread_notifications()
│   ├── payments.php                  ✅ (Phase 11, §7.6) PAYMENT_METHODS, PAYMENT_ROW_LABELS, payment_amount_paise(),
│   │                                    to_paise()/paise_to_decimal(), booking_payment_totals(), payment_status_for() (pure),
│   │                                    refresh_booking_payment_status(), payment_datetime(), record_payment(), void_payment()
│   └── providers.php                 ✅ minimum_age(), provider_approval_checks(), provider_can_be_approved(),
│                                        provider_visibility_problems(), unique_provider_slug(), valid_id_last4(),
│                                        delete_provider_files(), short_time(); PROVIDER_ID_TYPES, DAY_NAMES,
│                                        SAFETY_REPORT_REASONS, SAFETY_RED_FLAGS, …
├── classes/                          [existing] third-party PHP classes only (none needed so far; no Composer)
├── include/                          [new] customer layout parts, mirrors admin's existing include/ folder
│   ├── header.php  footer.php        ✅ (navigation lives inside header.php — no separate nav.php)
│   ├── account-nav.php               ✅ tab bar for the account pages (dashboard, bookings, profile, addresses, notifications)
├── ajax/                             [existing] customer AJAX endpoints (JSON in/out)
│   ├── get-providers.php ✅ (public GET; returns server-rendered, escaped results HTML + summary + normalised query)
│   ├── get-available-dates.php ✅ get-slots.php ✅ (GET, login; slots grouped Morning/Afternoon/Evening, disabled kept)
│   ├── create-booking.php ✅ (POST + CSRF → create_booking(); errors carry {step, fields} so the wizard jumps back)
│   │   (planned cancel-booking.php / save-address.php were not needed: cancel is a POST form on booking-details.php,
│   │    a new address is saved inside create_booking() when save_address=1)
│   ├── geocode.php ✅ (Nominatim proxy: login required, 1 search/s + 30/10 min per
│   │                                    session, 20-entry session cache, only the search text leaves the server)
├── css/                              [existing]
│   └── style.css                     design system tokens + customer components
├── js/                               [existing]
│   ├── main.js                       ✅ App.request/toast/escape/modals/confirm, dropdowns, mobile nav, tabs, double-submit
│   │                                    guard, data-confirm (SweetAlert2 — loaded by BOTH layouts since Phase 7)
│   ├── map-picker.js                 ✅ reusable Leaflet picker ([data-map-picker]): search, click/drag pin, my location;
│   │                                    data-geocode-url → search via ajax/geocode.php (customer pages)
│   ├── providers.js                  ✅ listing filters (AJAX, debounced search, pagination, URL kept in sync)
│   ├── provider.js                   ✅ profile gallery thumbnails
│   └── booking.js                    ✅ booking wizard (steps, dates/slots via AJAX, location A/B, review, submit)
├── images/                           [existing] favicon.svg ✅, placeholder-avatar.svg ✅, later hero/category images
├── uploads/                          [new] user-uploaded files — must live outside admin folder, PHP execution disabled
│   ├── .htaccess                     php_flag engine off; deny scripts
│   ├── providers/                    public provider photos (random filenames)
│   └── private/                      .htaccess "Require all denied" — provider ID documents, served only via admin script
├── libs/                             [moved from admin ✅] shared third-party JS/CSS (+ fontawesome/css/all.min.css 6.5.1)
├── fonts/                            [moved from admin ✅] icon fonts + inter/ + playfair/ (self-hosted, OFL)
├── pdf/                              [existing] reserved for generated receipts/exports (v1 uses printable HTML)
├── logs/                             [new] PHP error log + dev mail log; .htaccess deny all
├── docs/                             [new] PROGRESS.md (required), DEPLOYMENT.md (go-live checklist, Phase 12)
├── tests/                            [new] CLI PHP test scripts; denied via .htaccess. lib/http-client.php = shared
│                                        check() + Browser (cookie jar, CSRF, multipart) for the HTTP tests.
│                                        Phase 12: audit-test.php (static code rules), security-http-test.php,
│                                        integration-http-test.php (full customer → admin journey)
├── cgi-bin/                          [existing] untouched
│
└── booking@1937admin/                [existing] admin panel
    ├── index.php                     ✅ Admin login (rate-limited)
    ├── logout.php  forgot-password.php  reset-password.php  change-password.php (forced)   ✅
    ├── dashboard.php                 ✅ Live counts, today's schedule, latest bookings (charts: Phase 11)
    ├── providers.php                 ✅ List + status tabs + filters (search, category, active, source)
    ├── provider-form.php             ✅ Add/edit (details, photo, gallery, ID document, consent; ID locked while approved)
    ├── provider-view.php             ✅ Detail + checklist + verify/approve/reject/suspend/reinstate/activate/feature/delete
    ├── provider-services.php         ✅ Services & pricing per provider
    ├── provider-availability.php     ✅ Weekly hours (no overlaps) + time off (full day / range)
    ├── categories.php                ✅ Gender categories (Male / Female / Transgender) + card image
    ├── services.php                  ✅ Master service catalogue + default price/duration
    ├── customers.php  customer-view.php  ✅ list/search/status tabs; detail, bookings, addresses (only with `bookings`
    │                                    permission), block (logs out at once) / unblock, send reset link
    ├── bookings.php                  ✅ Status tabs + search (code/customer/provider; exact code opens it) + filters
    │                                    (dates, provider, customer, payment, sort), 20/page, quick Confirm
    ├── booking-view.php              ✅ Details, customer/provider contact, location, history (with admin names),
    │                                    payments (list, void, record payment / refund — needs `payments`), internal note;
    │                                    confirm / cancel (reason, modal) /
    │                                    reschedule (?reschedule=1&date= → free-time radios, no JS needed) /
    │                                    completed / no-show (after the start)
    ├── calendar.php                  ✅ FullCalendar 6 (month/week/day/list; list on phones), provider + status filters
    ├── locations.php                 ✅ Company branches (add/edit/default, map picker)
    ├── payments.php                  ✅ Ledger: type tabs, search/dates/method, received/refunded/net totals, record by
    │                                    booking code, void (reason), CSV export (?export=csv)
    ├── reports.php                   ✅ Presets/custom range (≤ 2 years): net revenue chart (day, or month > 92 days), status
    │                                    chart, revenue by month, by provider / category / top services; CSV per section
    ├── notifications.php             ✅ Shared team inbox: Unread/All tabs, kind filter, open (mark read + safe admin
    │                                    link only), mark one / all read
    ├── safety-reports.php            ✅ "Needs action" tab, red flags first; ?id= review (status, note, handled by/at),
    │                                    escalation box, quick suspend provider / block customer (+ cancel upcoming bookings)
    ├── pages.php  page-edit.php      ✅ CMS pages: Quill 2 (textarea fallback), clean_html() before saving, core pages protected
    ├── homepage.php                  ✅ Hero title/subtitle, featured on/off + limit (settings group 'homepage'), featured list
    ├── messages.php                  ✅ Contact messages: Unread/All, search, open (marks read), reply (mailto), unread, delete
    ├── staff.php  roles.php          ✅ Staff accounts + role permissions
    ├── profile.php                   ✅ Admin own profile/email/photo/password
    ├── settings.php                  ✅ General (+ logo) / booking rules / email sender (+ test message), maintenance mode,
    │                                    System check tab (read-only go-live checks from system_checks())
    ├── file.php                      ✅ Auth-protected viewer for private ID documents (no-store, every view logged)
    ├── include/                      [existing] header.php sidebar.php footer.php flashes.php auth.php (guard)
    │                                 auth-header.php auth-footer.php (login-type pages)   ✅
    ├── ajax/                         [existing] admin AJAX endpoints
    │   └── calendar-events.php       ✅ GET start/end (≤ 100 days), provider, show=active|done|all → {events}
    ├── css/admin.css                 [existing folder] ✅
    ├── js/admin.js                   [existing folder] ✅ sidebar, data-confirm (SweetAlert2), data-datatable
    ├── js/calendar.js                ✅ FullCalendar setup (timeZone 'UTC' + server `now` → wall-clock times as stored)
    ├── js/charts.js                  ✅ Chart.js 3.8.2 for every canvas[data-chart] (single series, tooltips, no legend)
    ├── js/page-editor.js             ✅ Quill 2 on textarea[data-rich-editor]; submit copies getSemanticHTML() back
    ├── functions/admin.php           ✅ ADMIN_MODULES, current_admin(), admin_can(), require_admin(), require_permission(),
    │                                 log_activity(), admin_unread_notifications(), admin_home_url(), temporary_password(),
    │                                 save_settings(), csv_cell() (formula-safe), csv_download() (UTF-8 BOM);
    │                                 Phase 12: ADMIN_MAX_SESSION_HOURS, refresh_admin_session_after_password_change(),
    │                                 system_checks(), ini_bytes()
    ├── functions/reports.php         ✅ Report queries (required only by dashboard.php / reports.php): REPORT_PRESETS,
    │                                 report_revenue(), report_new_bookings(), report_bookings_by_status(),
    │                                 report_bookings_by(provider|category|service), chart_canvas()
    ├── images/                       [existing] admin UI images
    └── database/                     [existing] .htaccess deny all
        ├── schema.sql                full schema
        ├── seed.sql                  categories, services, settings, roles, default super admin, CMS pages
        └── backup/                   [existing]
```

**Removed in Phase 2 (approved 2026-12-17):** `booking@1937admin/fckeditor/` (436 files incl. 17 bait `.rar`),
all 94 `*.onetoc2`, the `shibli_college.sql` backup.

**Access rules (verified on Apache 2026-12-17):**
- Root `.htaccess`: no directory listing; `ErrorDocument 404` → `404.php`; blocks `*.sql|log|md|ini|json|yml|yaml|env|bak|old|orig|swp|dist|lock|sh`;
  `.github/` → 404; security headers (`Header set`, so PHP pages don't get duplicates).
- `Require all denied` in: `config/ functions/ classes/ include/ logs/ docs/ tests/ uploads/private/` and admin
  `include/ functions/ database/`. (Files there are only `require`d by PHP.)
- `uploads/.htaccess`: PHP engine off, script extensions (php/phtml/phar/pl/py/cgi/html/svg/js…) denied, nosniff.
- A new web-facing folder that must not be browsable needs its own `.htaccess` — add it in the same commit.

---

## 5. Customer Website — Pages & Functionality

| Page | Purpose / key features |
|---|---|
| `index.php` | Hero + CTA "Book now", category cards (Male/Female/Transgender), featured verified profiles, How it works (4 steps), safety & verification promise, FAQ teaser, login/register CTA. |
| `book.php` | Three large selectable cards: Male / Female / Transgender (from `categories`). Click → `providers.php?category=slug`. |
| `providers.php` | Grid of provider cards: photo, name, age, city, short description, service chips, "from ₹X", availability badge (Available today / Next: date), **View profile**, **Book now**. Filters (AJAX): service, price range, date available, sort. Pagination. Only visible providers (§10). |
| `provider.php` | Photo + gallery, verified badge, bio, languages, city, services table (name, duration, price), weekly availability, next 14 days availability strip, **Book now** (per service). Report button. |
| `booking.php` | Login required. Wizard on one page, steps validated via AJAX: **1 Service → 2 Date → 3 Time slot → 4 Location → 5 Review & confirm.** |
| `booking-success.php` | Booking code, status badge, summary, links to booking details / my bookings. |
| `register.php` | Name, email, phone, password, **date of birth (must be ≥18)**, confirm 18+, accept terms & code of conduct. |
| `login.php` / `logout.php` | Email + password, rate-limited, redirect back to intended page. |
| `forgot-password.php` / `reset-password.php` | Email → token link (hashed, 60-min expiry, single use). |
| `dashboard.php` | Welcome, upcoming bookings, counts, quick links, latest notifications. |
| `my-bookings.php` | Tabs: Upcoming / Past / Cancelled, status badges, pagination. |
| `booking-details.php` | Full details, status history timeline, payment status, **Cancel** (if allowed by policy), printable receipt. |
| `profile.php` | Edit name/phone/photo, change password. Email change requires password. |
| `addresses.php` | Saved addresses (add/edit/delete/default) with map picker. |
| `notifications.php` | In-app notifications, mark read. |
| `report.php` | Safety report about a provider/booking → admin `safety-reports`. |
| `become-provider.php` | Public application: details, category, photo, DOB, ID document upload, consent declaration → status `pending`. |
| `page.php?slug=` | About, Terms, Privacy, Safety & Code of Conduct, FAQ (CMS). |
| `contact.php` | Contact form → `contact_messages`. |

### 5.1 Booking workflow (detailed)
1. **Category**: customer picks Male / Female / Transgender (`book.php`).
2. **Provider**: listing shows only visible providers in that category → profile → **Book now**.
3. **Login gate**: guests are sent to login/register, then returned to `booking.php?provider=ID[&service=ID]`.
4. **Service**: choose one of the provider's active services (price + duration shown).
5. **Date**: datepicker enables only dates within `booking_window_days` where the provider has at least one free slot
   (`ajax/get-available-dates.php`).
6. **Time slot**: `ajax/get-slots.php` returns slots; unavailable slots are rendered disabled and are not clickable.
7. **Location**:
   - **A – Customer location**: search box (Nominatim via `ajax/geocode.php`) + Leaflet map with draggable pin
     (lat/lng captured) + address fields (address line, landmark, city, state, PIN) + instructions. Option to pick a
     saved address or save this one.
   - **B – Company location**: radio list of active company branches (default pre-selected) with address + mini map.
     No address entry needed.
8. **Review**: provider, service, date, time, location, duration, total amount, cancellation policy, consent
   checkbox ("I confirm I am 18+ and agree to the Code of Conduct").
9. **Submit** (`ajax/create-booking.php`, POST + CSRF): server re-validates everything (§7.4), inserts booking,
   status history, notifications → returns booking code → redirect to `booking-success.php?code=…`.
10. **After**: status `pending` (or `confirmed` if setting `auto_confirm_bookings = 1`). Admin confirms →
    completed after service. Customer may cancel until `cancellation_cutoff_hours` before start.

### 5.2 Booking statuses
`pending` → `confirmed` → `completed`
`pending|confirmed` → `cancelled` (by customer within policy, or admin any time)
`confirmed` → `no_show` (admin)
Reschedule = admin action that changes date/time (re-validated like a new booking) and logs history.
Payment status (separate): `unpaid` | `partially_paid` | `paid` | `refunded`.

---

## 6. Admin Panel — Pages & Functionality

| Module (permission key) | Pages | Features |
|---|---|---|
| Dashboard (`dashboard`) | `dashboard.php` | Total customers, total providers, active providers, pending approvals, total bookings, today's, upcoming, completed, cancelled, revenue (today/month/total), 30-day bookings & revenue charts, today's schedule, latest bookings. |
| Providers (`providers`) | `providers.php`, `provider-form.php`, `provider-view.php`, `provider-services.php`, `provider-availability.php` | Add/edit, photo upload (+ gallery), category, bio, DOB, ID verification (document, type, verified by/at), consent record, approve/reject (with reason), activate/deactivate, feature on homepage, services & per-provider pricing/duration, weekly availability, time-off/blocked dates. Approve is **blocked** unless verified & 18+. |
| Categories (`catalog`) | `categories.php` | Edit names, descriptions, images, order, active. |
| Services & pricing (`catalog`) | `services.php` | Master services (name, description, default duration, default price, active). |
| Customers (`customers`) | `customers.php`, `customer-view.php` | List, search (name/email/phone), details, addresses, booking history, block/unblock, reset password link. |
| Bookings (`bookings`) | `bookings.php`, `booking-view.php`, `calendar.php` | Search by booking code, filters (date range, provider, customer, status, payment), confirm, cancel (reason), reschedule (slot re-validation), mark completed / no-show, admin notes, status history, calendar view. |
| Locations (`locations`) | `locations.php` | Add/edit company branches, address + map pin (lat/lng), set default, activate/deactivate. |
| Payments (`payments`) | `payments.php`, inside `booking-view.php` | Record payment (cash/UPI/card/bank/online), transaction ref, refund, void (reason), payment status auto-updates booking (§7.6), CSV. |
| Reports (`reports`) | `reports.php` | Revenue by day/month, bookings by status, by provider, by category, top services, date range filter, CSV export. Revenue = payments − refunds by payment date; booking tables by start date; "booked value" leaves out cancelled/no-show. |
| Notifications (`notifications`) | `notifications.php` + header bell | New booking, cancellation, provider application, safety report, contact message. Shared team inbox (read for one = read for all, since most rows have `recipient_id` NULL). Bell + top-bar booking search only shown with the matching permission. |
| Safety (`safety`) | `safety-reports.php` | Review reports, set status, notes, quick-suspend provider / block customer (optionally cancelling their upcoming bookings with a neutral message), red-flag escalation box. |
| Content (`content`) | `pages.php`, `page-edit.php`, `homepage.php`, `messages.php` | CMS pages (Quill), homepage hero + featured section, contact messages. |
| Staff (`staff`, super admin) | `staff.php`, `roles.php` | Admin accounts, roles, per-module permissions, activate/deactivate. |
| Settings (`settings`) | `settings.php` | Site name, logo, contact info, currency, booking rules (slot interval, buffer, lead time, window, cutoff, auto-confirm), email sender details, maintenance mode. (Email/WhatsApp delivery settings come with the third-party integration in Phase 13.) |
| Profile (all) | `profile.php` | Own details, photo, password. |

All admin pages: `include/auth.php` → `require_admin()` + `require_permission('module')`. Every write action is
written to `admin_activity_log`.

---

## 7. Database Design

✅ **Built in Phase 3** — `booking@1937admin/database/schema.sql` (24 tables, 26 foreign keys, 17 CHECK
constraints) and `seed.sql`. Both are re-runnable (`CREATE TABLE IF NOT EXISTS`, `INSERT IGNORE`) and never delete
or overwrite data. Tested by `tests/database-test.php`.

- Engine InnoDB, `utf8mb4_unicode_ci`. `id INT UNSIGNED AUTO_INCREMENT PK` (except `settings`, `role_permissions`),
  `created_at` / `updated_at` as `DATETIME` in Asia/Kolkata. Money `DECIMAL(10,2)`.
- FKs use `ON DELETE RESTRICT` unless stated: providers, customers, bookings, payments, company locations and
  categories that are in use **cannot be deleted** — deactivate them instead (status / is_active). Child rows
  (photos, provider services, availability, time-off, customer addresses, role permissions, booking history)
  CASCADE. Admin references use SET NULL so staff can be removed without losing history.
- **Strict SQL mode** is forced per connection in `config.php` (XAMPP's server default is not strict) — too-long text
  or invalid ENUM values cause an error instead of being silently changed. Validate in PHP first anyway.
- **Rules enforced by the database** (CHECK constraints, in addition to PHP validation):
  provider cannot be `approved` unless `id_verified = 1` and `consent_signed_at` is set; `id_verified = 1` needs an
  ID document file + type; durations 15–1440 min; prices ≥ 0; payments > 0; availability day 0–6 and end > start;
  time-off is full-day (both times NULL) or a valid range; lat/lng ranges; booking end > start; company-location
  bookings need `company_location_id`.
- Age (18+) cannot be a CHECK constraint (MySQL forbids `CURDATE()` there) — it is enforced in PHP and in the
  visibility SQL.
- Default super admin (seed): `admin@bookingapp.local` / `Admin@12345`, `must_change_password = 1`.

### 7.1 Tables
| # | Table | Key columns | Notes / indexes |
|---|---|---|---|
| 1 | `roles` | name, is_super | |
| 2 | `role_permissions` | role_id FK, module | PK(role_id, module), CASCADE |
| 3 | `admins` | role_id FK, name, email, phone, password_hash, photo, status(active/inactive), must_change_password, last_login_at, last_login_ip | UNIQUE(email) |
| 4 | `admin_activity_log` | admin_id FK, action, entity, entity_id, details, ip | INDEX(admin_id, created_at) |
| 5 | `customers` | full_name, email, phone, password_hash, date_of_birth, photo, status(active/blocked), age_confirmed_at, terms_accepted_at, last_login_at | UNIQUE(email), INDEX(phone) |
| 6 | `password_resets` | user_type(customer/admin), user_id, token_hash, expires_at, used_at | INDEX(token_hash) |
| 7 | `login_attempts` | user_type, identifier, ip, success | INDEX(identifier, created_at), INDEX(ip, created_at) |
| 8 | `categories` | name, slug, description, image, sort_order, status | UNIQUE(slug). Seed: male, female, transgender |
| 9 | `providers` | category_id FK, display_name, slug, email, phone, date_of_birth, short_bio, bio, languages, city, photo, status(pending/approved/rejected/suspended), is_active, is_featured, id_verified, id_document_type(aadhaar/passport/driving_licence/voter_id/pan/other), id_document_last4 (never the full number), id_document_file, id_verified_by FK admins, id_verified_at, consent_signed_at, approved_by FK admins, approved_at, rejection_reason, source(admin/application), created_by | UNIQUE(slug), INDEX(category_id, status, is_active, id_verified), CHECK approval rules |
| 10 | `provider_photos` | provider_id FK, file, sort_order | CASCADE |
| 11 | `services` | name, slug, description, default_duration_min, default_price, status, sort_order | UNIQUE(slug) |
| 12 | `provider_services` | provider_id FK, service_id FK, price, duration_min, status | UNIQUE(provider_id, service_id) |
| 13 | `provider_availability` | provider_id FK, day_of_week(0-6), start_time, end_time, status | INDEX(provider_id, day_of_week) |
| 14 | `provider_time_off` | provider_id FK, off_date, start_time NULL, end_time NULL (NULL = full day), reason | INDEX(provider_id, off_date) |
| 15 | `company_locations` | name, address_line, city, state, postal_code, country, latitude, longitude, phone, is_default, status | |
| 16 | `customer_addresses` | customer_id FK, label, address_line, landmark, city, state, postal_code, latitude, longitude, instructions, is_default | CASCADE on customer |
| 17 | `bookings` | booking_code, customer_id FK, provider_id FK, service_id FK, service_name (snapshot), duration_min, start_at, end_at, location_type(customer/company), company_location_id FK NULL, customer_address_id FK NULL, address_text, latitude, longitude, address_instructions (snapshot), price, total_amount, currency, status(pending/confirmed/completed/cancelled/no_show), payment_status, customer_note, admin_note, cancel_reason, cancelled_by(customer/admin), confirmed_at, completed_at, cancelled_at, **slot_lock = generated column** | UNIQUE(booking_code), **UNIQUE(provider_id, start_at, slot_lock)**, INDEX(provider_id, start_at, end_at), INDEX(customer_id, start_at), INDEX(status), INDEX(start_at) |
| 18 | `booking_status_history` | booking_id FK, from_status, to_status, action, note, changed_by_type(customer/admin/system), changed_by_id | INDEX(booking_id) |
| 19 | `payments` | booking_id FK, amount, method(cash/upi/card/bank_transfer/online), transaction_ref, status(paid/refunded/failed), paid_at, recorded_by FK admins, notes | INDEX(booking_id), INDEX(paid_at) |
| 20 | `notifications` | recipient_type(admin/customer), recipient_id NULL (= all admins), type, title, message, link, is_read | INDEX(recipient_type, recipient_id, is_read) |
| 21 | `settings` | `setting_key` PK, setting_value, setting_group(general/booking/email/homepage), updated_at | key/value |
| 22 | `pages` | slug, title, content, meta_description, show_in_footer, sort_order, status(published/draft) | UNIQUE(slug). Seed: about, terms, privacy, safety, faq (starter text — legal review needed) |
| 23 | `contact_messages` | name, email, phone, subject, message, is_read | |
| 24 | `safety_reports` | customer_id FK, provider_id FK NULL, booking_id FK NULL, reason(safety_concern/underage_suspicion/coercion_or_trafficking/harassment/fraud/no_show/other), details, status(open/reviewing/resolved/dismissed), admin_note, handled_by, handled_at | INDEX(status, created_at) |

Address/price/service fields on `bookings` are **snapshots** so history stays correct when providers, prices or
addresses change later.

### 7.2 Key settings (seeded)
`site_name, site_email, site_phone, currency_code=INR, currency_symbol=₹, slot_interval_min=30,
booking_buffer_min=15, min_lead_time_hours=2, booking_window_days=30, cancellation_cutoff_hours=6,
auto_confirm_bookings=0, min_age=18, mail_from_name, mail_from_email,
hero_title, hero_subtitle, maintenance_mode=0`

### 7.3 Slot generation (functions/booking.php)
For provider P, service duration D, date X:
1. Reject if X is in the past, outside the window (bookable dates = today … today + `booking_window_days` − 1),
   or provider not visible.
2. Working windows = active `provider_availability` rows for weekday(X) (several per day allowed).
3. Candidate starts every `slot_interval_min` from each window start while `start + D <= window end`. The grid stays
   aligned to the window start (10:00, 10:30 …), not to the end of a time-off.
4. Drop candidates that overlap a `provider_time_off` entry for X (whole day = everything; touching is fine) and
   candidates earlier than `now + min_lead_time_hours` (exact boundary allowed).
5. Mark **unavailable** (keep, shown disabled) candidates overlapping any booking of P with status `pending|confirmed`:
   `existing.start_at < new_end + buffer AND existing.end_at > new_start - buffer` (buffer 0 → touching slots allowed).
6. Return all remaining candidates with `available: true/false` so the UI can show disabled slots.
✅ Built in Phase 8 (`build_slots()` is pure and takes `$nowTs`/`$rules`, so tests use a fixed clock). Listing badges,
the "available on date" filter and the profile's 14-day strip use the **shortest active service** of the provider.

### 7.4 Double-booking protection (create / reschedule)
✅ Built in Phase 9 (`create_booking()`); the admin reschedule (`admin_reschedule_booking()`, Phase 10) uses the
same rules and locks customer → provider → the booking itself, and excludes the booking from its own clash check.
Isolation level `READ COMMITTED` for that transaction (so the re-check
after the lock sees rows committed by the request that held it). Locks are always taken **customer row first, then
provider row** (fixed order → no deadlocks). A customer may hold at most `MAX_OPEN_BOOKINGS` (5) pending bookings.
Inside one DB transaction:
1. `SELECT id FROM providers WHERE id = ? FOR UPDATE` — serialises all bookings for that provider.
2. Re-run full validation: customer active & 18+, provider visible, service belongs to provider and is active,
   slot is one of the generated available slots, overlap check (step 5 above), location valid.
3. Customer cannot hold two overlapping active bookings either.
4. Insert the booking. `slot_lock` is a **generated (PERSISTENT) column** —
   `IF(status IN ('pending','confirmed'), 1, NULL)` — so PHP never sets it. `UNIQUE(provider_id, start_at, slot_lock)`
   is the last-line guard: a second active booking with the same provider + start time fails with a duplicate-key
   error (catch it → "slot just taken"), while cancelled/completed/no-show rows (NULL) never block a slot
   (multiple NULLs are allowed). Writes to `slot_lock` are ignored by MariaDB.
5. Insert status history + notifications, commit. Any failure → rollback + friendly JSON error.

### 7.5 Booking code
`BK` + `YYMMDD` + `-` + 4 chars from `ABCDEFGHJKMNPQRSTUVWXYZ23456789` (no ambiguous chars). Retry on collision.

### 7.6 Payments (Phase 11, `functions/payments.php`)
Offline recording by staff. A payment is a `paid` row, a refund its own `refunded` row, a mistake is **voided**
(`failed` + reason in notes — rows are never deleted). Net paid = paid − refunded; amounts handled in paise.
`payment_status`: net ≤ 0 → `refunded` if any refund else `unpaid`; net < total → `partially_paid`; else `paid`.
Rules: payment ≤ balance due, never on a cancelled booking; refund ≤ net paid; date not in the future and not before
the booking was made; a void must not leave net < 0 or net > total. Every change runs in a transaction holding the
booking row lock (`FOR UPDATE`), recomputes the status, writes a `payment` history line; record/refund notify the
customer (in-app + `send_mail()`). The customer's booking page never shows voided rows.

---

## 8. Design System

Look & feel: **premium, warm, trustworthy** — elegant serif headings, generous whitespace, soft shadows, rounded
cards, restrained accent colour. All tokens are CSS custom properties in `css/style.css` (`:root`) and reused by
`booking@1937admin/css/admin.css`.

### 8.1 Colours
| Token | Value | Use |
|---|---|---|
| `--primary` | `#8B1E4F` (wine/raspberry) | Primary buttons, links, active states |
| `--primary-dark` | `#6E173E` | Hover/pressed |
| `--primary-soft` | `#FBEFF4` | Tinted backgrounds, selected slot bg |
| `--accent` | `#C9A24D` (muted gold) | Verified badge, featured ribbon, highlights (sparingly) |
| `--ink` | `#1F1A24` | Headings, body text |
| `--muted` | `#6B6475` | Secondary text |
| `--bg` | `#FAF8F6` | Page background (warm off-white) |
| `--surface` | `#FFFFFF` | Cards, inputs |
| `--border` | `#ECE7EA` | Dividers, input borders |
| `--dark` | `#1C1622` | Footer, admin sidebar |
| `--success` `#1F9D6B` · `--warning` `#B87503` · `--danger` `#C93434` · `--info` `#2F6FDB` (+ `-soft` tints) | | Status/feedback (warning/danger darkened in Phase 4 for text contrast) |

Status badges: use `class="badge badge-dot status-<value>"` with the raw DB value (`status-pending`,
`status-confirmed`, `status-completed`, `status-cancelled`, `status-no_show`, `status-paid`, `status-approved`, …) —
colours are mapped in `style.css` §9. Contrast: body text ≥ 4.5:1 against its background.

✅ **Built in Phase 4** — `css/style.css` (tokens + all shared components), `booking@1937admin/css/admin.css`
(admin shell, loaded after style.css), `js/main.js`, `booking@1937admin/js/admin.js`, customer
`include/header.php` + `footer.php`, admin `include/header.php` + `sidebar.php` + `footer.php`.
The dev-only UI kit pages were deleted in Phase 12 — copy markup from an existing page that uses the component.

### 8.2 Typography
- Headings: **Playfair Display** (600/700), self-hosted variable woff2 in `fonts/playfair/`, fallback `Georgia, serif`.
- Body/UI: **Inter** (400/500/600), self-hosted variable woff2 in `fonts/inter/` (latin + latin-ext — latin-ext
  contains the ₹ glyph), fallback `system-ui, -apple-system, Segoe UI, Roboto, sans-serif`.
- Icons: **Font Awesome Free 6.5.1** — `libs/fontawesome/css/all.min.css` (official CSS, font URLs rewritten to the
  existing `fonts/fa-*.woff2`). Usage: `<i class="fa-solid fa-calendar-check" aria-hidden="true"></i>`.
  Category icons via `category_icon($slug)`: male → `fa-mars`, female → `fa-venus`, transgender → `fa-transgender`.
- Money: `money($amount)` → `₹3,000` for whole amounts, `₹1,499.50` otherwise.
- Admin uses Inter only.
- Scale (rem, base 16px): 0.75 · 0.875 · 1 · 1.125 · 1.25 · 1.5 · 1.875 · 2.25 · 3. Line-height 1.6 body, 1.2 headings.

### 8.3 Layout & tokens
- Spacing scale 4px base: 4, 8, 12, 16, 24, 32, 48, 64, 96.
- Radius: `--r-sm 8px`, `--r-md 12px`, `--r-lg 20px`, `--r-pill 999px`.
- Shadows: `--shadow-sm 0 1px 2px rgba(31,26,36,.06)`, `--shadow-md 0 6px 20px rgba(31,26,36,.08)`,
  `--shadow-lg 0 16px 40px rgba(31,26,36,.12)`.
- Container max 1200px; grid via CSS Grid/Flexbox. Breakpoints used in CSS: `max-width` 1199 / 991 / 767 / 400 px
  (admin also 1399). Mobile nav + admin sidebar switch to drawers at ≤ 991px.
- Transitions 150–200ms ease; respect `prefers-reduced-motion`.
- **Layout gotchas found in Phase 4 testing** (keep these):
  - Grid columns must be `minmax(0, 1fr)` (or children `min-width: 0`), otherwise wide children such as the date
    strip or a table stretch the page and cause sideways scrolling on phones.
  - Don't put `backdrop-filter` on an element that contains a `position: fixed` child — it becomes the child's
    containing block (the mobile menu broke this way; the header drops the blur at ≤ 991px).
  - Wide tables always go inside `.table-wrap` (scrolls horizontally inside the card).
  - `.tabs` draws its bottom line with an inset box-shadow (no `margin-bottom: -1px` on the tabs): with
    `overflow-x: auto` the 1px overlap made every tab row scroll vertically (fixed Phase 10).

### 8.4 Components (build once, reuse everywhere)
Buttons (primary, outline, ghost, gold, sizes, loading state) · form fields (label, help, error) · cards ·
**provider card** (4:5 photo, verified gold badge, name + age + city, category chip, 2-line description, service
chips, "from ₹X", availability dot, View profile / Book now) · category selection cards (large, icon, hover lift) ·
**booking stepper** (5 steps, progress) · **slot chips** (available / selected / disabled-struck) · date strip ·
location option cards · summary panel (sticky on desktop) · status badges · alerts · toast · modal · tabs ·
pagination · empty states · skeleton loaders · timeline (status history).
Admin: dark sidebar with icons + collapsible on mobile, top bar (search, notification bell, profile), stat cards,
data tables, filter bars, chart cards, detail panels.

### 8.5 Accessibility
Semantic HTML, labels for every input, visible focus rings, keyboard-operable slots/cards, `alt` text, ARIA live
region for toasts, min tap target 44px.

---

## 9. Development Guidelines

### 9.1 Page pattern (every PHP page)
```php
<?php
require_once __DIR__ . '/config/config.php';      // the ONLY include needed: $db, session, constants, functions/*
require_customer();                               // if login required
// 1. Handle POST (verify_csrf → validate → save → flash → redirect)  [Post/Redirect/Get]
// 2. Load data with $db->getAllData('SELECT … WHERE x = ?', [$x]);
$pageTitle = 'My Bookings';                       // optional layout variables, see below
$extraCss  = ['libs/leaflet/leaflet.css'];
$extraJs   = ['libs/leaflet/leaflet.js', 'js/booking.js'];
$pageData  = ['providerId' => $id];               // → window.PAGE in JS (safely json_encoded)
include __DIR__ . '/include/header.php';
?>
<!-- HTML, every dynamic value echoed with e() -->
<?php include __DIR__ . '/include/footer.php'; ?>
```
**Customer layout variables:** `$pageTitle`, `$pageDescription`, `$bodyClass`, `$extraCss`, `$extraJs`, `$pageData`,
`$noIndex` (true on login/account pages → `robots: noindex`). The header keeps its own data in `$navCustomer` /
`$customerUnread` — never name a page variable that way (a clash silently replaced page data in Phase 7).
Account pages include `include/account-nav.php` under the page heading.
Paths in `$extraCss/$extraJs` are relative to the project root (cache-busted by `asset()`).
**Admin pages** (`booking@1937admin/x.php`): `require_once __DIR__ . '/../config/config.php';` →
`require_once __DIR__ . '/include/auth.php';` → `require_permission('module');` (key from `ADMIN_MODULES`) →
handle POST (`verify_csrf()`, validate into `$errors`, save, `log_activity('thing.action', 'entity', $id, 'note')`,
`flash()`, `redirect()`) → `include __DIR__ . '/include/header.php'` … `include/footer.php`. Admin AJAX files use the
same guard (`__DIR__ . '/../include/auth.php'`) and get 401/403 JSON automatically. Show field errors with
`invalid_class($errors, 'f')`, `field_aria($errors, 'f')`, `field_error($errors, 'f')`. List + inline add/edit form on
one page (`?add=1`, `?edit=ID`); row actions are small POST forms with `action` + `id` (+ `data-confirm`).
In-use records are never deleted — deactivate instead (delete button disabled with a tooltip).
The admin layout keeps its own data in `$siteName`, `$currentAdmin`, `$adminUnread`, `$adminMenu`, `$currentFile` and
`$menu…` loop variables (renamed in Phase 10 after the sidebar's `$items` loop overwrote a page's `$items`) — never
name page variables that way. Admin variables: `$pageTitle`, `$activeMenu` (sidebar key), `$breadcrumbs` (`['Bookings' => 'bookings.php',
'Detail' => null]`), `$menuBadges` (`['providers' => 3]`), `$extraCss`, `$extraJs`, `$pageData`. The sidebar
menu is one array in `include/sidebar.php`; items hide automatically when `admin_can($module)` is false.
Flash messages (`flash('success', '…')`) render automatically in both layouts.

### 9.1b Front-end API (`js/main.js`, `admin/js/admin.js`)
- `App.request(url, {method: 'POST', data: {...}|FormData})` → Promise of `{success, message, data}`; sends
  `X-Requested-With` + `X-CSRF-Token` automatically; on 401 redirects to login.
- `App.toast(msg, 'success'|'error'|'warning'|'info')`, `App.escape(str)`, `App.openModal(id)`, `App.closeModal(id)`.
- Declarative attributes: `data-dropdown`, `data-nav-toggle`, `data-modal-open="id"` / `data-modal-close`,
  `data-tabs` + `data-tab="panel-id"`, `data-password-toggle`, `data-loading` (form: spinner + no double submit),
  `data-dismiss="alert"`, `data-print` (button → `window.print()`; `.print-only` elements show only on paper).
  Map picker: dispatch `map-picker:refresh` on a `[data-map-picker]` element after un-hiding it (Leaflet re-measures).
  Checkbox labels (`label.check`) are flex: wrap the label text in a `<span>` when it contains links, otherwise every
  text run/link becomes its own flex item and overflows on phones. Admin: `data-sidebar-toggle`, `data-confirm="Message"` (form or link — blocks other
  submit handlers until confirmed), `data-datatable` (+ load `libs/simple-datatables` on that page).
  Charts: `chart_canvas()` (admin `functions/reports.php`) + load `libs/chart.js/chart.min.js` and `ADMIN_DIR/js/charts.js`;
  always put a "Data table" `<details>` with the same figures next to a chart. Small no-JS disclosures (void form,
  record form) are `<details>` with `summary.btn`; CSV downloads go through `csv_download()` (never echo raw cells).
- Page scripts load after `main.js`/`admin.js`; code in `admin.js` that needs page libraries runs on `DOMContentLoaded`.

### 9.2 AJAX pattern
- Endpoint files in `ajax/` (customer) and `booking@1937admin/ajax/` (admin). One action per file, or a small
  `switch ($_POST['action'])` when actions are closely related.
- Mutations: POST only, `verify_csrf()` (token sent as `X-CSRF-Token` header by `js/main.js` fetch helper).
- Always respond with `json_response(bool $success, string $message, array $data = [], int $status = 200)` →
  `{"success": true, "message": "...", "data": {...}}` (encoded with `JSON_HEX_TAG | JSON_HEX_AMP`, so `<`, `>`, `&` in
  echoed user text can never form a tag).
- JS renders user-provided strings with `textContent` / escaped templates — never raw `innerHTML` with user data.
  Exception that is allowed: an endpoint may return a block of HTML rendered by a PHP template that escapes every
  value with `e()` (e.g. `ajax/get-providers.php` → `provider_results_html()`), so page and AJAX share one template.

### 9.3 Coding rules
- PHP 8.2, `declare(strict_types=1)` not required; keep code readable for beginners. Short functions, comments only
  where logic isn't obvious.
- Use the existing `$db` (`dbClass`) methods: `getData`, `getAllData`, `insertData`, `updateData`,
  `executeStatement`, `getProductCount` (count queries), `startTransaction/commitTransaction/rollbackTransaction`.
  **These never throw on SQL errors** — they log the error and return `false`. Check the return value of every
  write (especially inside a transaction: roll back if any step returned false); `try/catch` will not catch it.
- Never use `addStr()`/`addslashes` for SQL safety — prepared statements do that. Don't use `sanitize()` with
  deprecated filters.
- Filenames: kebab-case (`booking-details.php`). PHP functions/variables: snake_case. JS: camelCase. DB: snake_case,
  plural table names.
- Enumerations validated against whitelists (`in_array($status, BOOKING_STATUSES, true)`).
- Money stored as `DECIMAL(10,2)`; dates/times as `DATETIME` in Asia/Kolkata.
- Reuse header/footer/sidebar includes; no copy-pasted layouts.
- CSS in `css/style.css` / `admin/css/admin.css`, JS in `js/` / `admin/js/`. No inline `<script>` blocks except tiny
  page config (`window.PAGE = {...}` via `$pageData`) and the admin pre-paint sidebar snippet. No inline styles, no
  `onclick=`/`onsubmit=` attributes. **Content-Security-Policy (Phase 12):** scripts run only from this site or with
  the response's nonce — every inline `<script>` must be written `<script<?= csp_nonce_attr() ?>>`, otherwise the
  browser blocks it. A new external host (CDN, API, tile server) must be added to `content_security_policy()` in
  `functions/security.php`. Every `<form>` states `method="get"` or `method="post"` (a JS-only form without a
  method would put its fields into the URL if JS fails). Echo with `e()` or a cast — never `<?= $var ?>`.
  `tests/audit-test.php` enforces these rules.
- Logout is always a POST form with `csrf_field()` (never a GET link).
- No new dependency without a clear need and a note in this file.
- Don't delete/rename/overwrite existing files without a technical reason documented here.

---

## 10. Safety, Compliance & Security

### 10.1 Safety & compliance (mandatory)
- Platform is limited to **lawful, consensual services between adults**. Content and service descriptions must be
  non-explicit and lawful in the operating jurisdiction. The operator is responsible for local licensing/legal
  compliance.
- **Customers:** DOB required at registration; server rejects age < `min_age` (18). Explicit 18+ confirmation and
  acceptance of Terms & Code of Conduct (timestamps stored). Age re-checked on every booking.
- **Providers:** must be ≥ 18 (computed from DOB server-side). Admin **cannot approve** unless: ID document
  uploaded & marked verified (type, verifier, timestamp), age ≥ 18, consent declaration recorded
  (`consent_signed_at`). Providers can be suspended instantly.
- Public visibility rule (single SQL helper `visible_providers_sql()`):
  `status='approved' AND is_active=1 AND id_verified=1 AND date_of_birth <= CURDATE() - INTERVAL 18 YEAR`.
- **Safety reports:** customers can report a provider/booking; admin reviews in `safety-reports.php`; red flags
  (suspected coercion, trafficking or a minor) → immediate suspension and escalation to authorities per policy.
- Never build features that facilitate exploitation, trafficking, coercion, or anything involving minors.
- **Privacy:** provider phone/email/DOB/ID documents never public. Customer addresses visible only to the customer
  and admins with `bookings` permission. ID documents stored in `uploads/private/` (denied over HTTP) and served
  only through `booking@1937admin/file.php` after permission check.

### 10.2 Security checklist
| Area | Implementation |
|---|---|
| Passwords | `password_hash(PASSWORD_DEFAULT)`, `password_verify`, `password_needs_rehash`. Min 8 chars, letter + number. |
| Sessions | Cookie `httponly`, `samesite=Lax`, `secure` on HTTPS; `session_regenerate_id(true)` on login; separate `$_SESSION['customer']` / `$_SESSION['admin']`; admin idle timeout 30 min and a 12-hour maximum session (`ADMIN_MAX_SESSION_HOURS`); admin password fingerprint in the session (a password change/reset logs out the admin's other sessions); admin row (status/role/permissions) re-read from DB on every request; customer row re-checked on every request with a password fingerprint in the session (blocked → logged out at once; a password change/reset logs out every other device); logout (POST + CSRF) clears that user's session part and regenerates the id. |
| SQL injection | PDO prepared statements everywhere, `EMULATE_PREPARES=false`. Dynamic ORDER BY only from whitelists. |
| CSRF | Per-session token; `csrf_field()` in every form; `X-CSRF-Token` header on AJAX; `hash_equals` check on every POST. Failure → **403** (not 419: Apache/mod_php turns unknown codes into 500). |
| XSS | `e()` = `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')` on all output; JSON via `json_encode`; CMS HTML sanitized with a tag/attribute allowlist on save. |
| Validation | Server-side for every field (type, length, format, enum, ranges, dates); client-side only for UX. |
| Auth / roles | `require_customer()`, `require_admin()`, `require_permission($module)` on every admin page **and** admin AJAX file. Super admin bypasses permission checks. Only super admins edit roles; a non-super staff manager can only manage accounts / assign roles whose permissions are a subset of their own; nobody changes their own role or deactivates themselves; the last active super admin is protected; admin-set passwords are temporary (forced change). |
| Brute force | `login_attempts`: max 5 failures / 15 min per email (counted after the last success) or 20 per IP, then lockout message; dummy hash check for unknown emails. Password reset: generic response, SHA-256-hashed single-use token, 60 min, 3/hour; links built from `APP_ORIGIN`, never the Host header. |
| Uploads | jpg/png/webp only; `finfo` MIME + `getimagesize`; max 3 MB; random filename; re-encode with GD (strips payloads/EXIF); `uploads/.htaccess` disables PHP execution. ID docs to private folder. |
| Booking integrity | §7.3–7.4: server-side slot validation, row lock, unique key, ownership checks (customer can only view/cancel own bookings — always `WHERE id = ? AND customer_id = ?`). |
| Errors | `display_errors=0` in production, errors logged to `logs/php-error.log`; users see generic messages. |
| Headers | `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` (camera/mic/geolocation-self/payment), `Cross-Origin-Opener-Policy: same-origin`, `Content-Security-Policy` with a per-response script nonce (`default-src 'self'`, `object-src 'none'`, `base-uri`/`form-action`/`frame-ancestors 'self'`; allowed hosts: OpenStreetMap tiles + Nominatim), HSTS only over HTTPS. Server-level `TraceEnable Off` / `ServerTokens Prod` are in `docs/DEPLOYMENT.md` (Apache answers TRACE before `.htaccess`). |
| Files | `.htaccess` denies `config/`, `logs/`, `docs/`, `tests/`, `*.sql`, `database/`; `Options -Indexes`. |
| Audit | `admin_activity_log` for all admin writes. Old `login_attempts` (30 days) and expired `password_resets` (7 days) are purged at login. |
| Secrets | DB credentials only in `config/config.php` (web access denied); credentials of the future email/WhatsApp integration (Phase 13) must stay server-side and never be echoed back into pages. Never commit real credentials to a public repository. |

---

## 11. Development Phases

| Phase | Scope | Exit criteria |
|---|---|---|
| **0** | Inspect project, write CLAUDE.md + PROGRESS.md | ✅ Done 2026-12-17 |
| **1** | Planning & approval (pages, DB, design, roadmap, open decisions) | ✅ Approved 2026-12-17 |
| **2** | Cleanup & foundation: remove fckeditor/junk/old backup (approved), move libs/fonts, `.htaccess` files, clean `config.php`, `functions/*` (helpers, security, auth, upload), uploads/logs folders | ✅ Done 2026-12-17 — 62/62 foundation tests, Apache access rules verified (GD in Apache = owner action) |
| **3** | Database: `schema.sql` + `seed.sql`, import, verify FKs/indexes | ✅ Done 2026-12-17 — schema & seed each imported twice without error; 68/68 database tests |
| **4** | Design system & layouts: `style.css` tokens + components, customer header/footer, admin shell (sidebar/topbar), UI kit check page (dev only) | ✅ Done 2026-12-17 — checked in Chrome at 360/768/1272px, no overflow, no console errors |
| **5** | Admin core: login/logout/forgot, roles/permissions, staff, profile, settings, categories, services, locations | ✅ Done 2026-12-17 — 182/182 admin HTTP tests, Chrome 360/768/1272px |
| **6** | Provider management: add/edit, photos, verification, approve/reject/activate, services & pricing, availability & time-off; public provider application form | ✅ Done 2026-12-17 — 104/104 provider HTTP tests, Chrome 360/768/1272px |
| **7** | Customer auth & account: register (18+), login, forgot/reset, profile, addresses, dashboard (+ notifications page, admin Customers module, geocode proxy) | ✅ Done 2026-12-17 — 97/97 customer HTTP tests; Chrome checks via iframes (window was minimised) |
| **8** | Customer browsing: home, gender selection, listing + filters, provider profile, CMS pages, contact (+ slot generation, safety report form, 404) | ✅ Done 2026-12-17 — 54/54 booking (slot) tests, 114/114 browse HTTP tests; Chrome via iframes at 360/768/1280px |
| **9** | Booking engine: slots, dates, wizard, location A/B, review, create booking, success page, my bookings, details, cancel | ✅ Done 2026-12-17 — 102/102 booking tests, 53/53 booking HTTP tests (8 parallel requests for one slot → exactly 1 booking); Chrome via iframes at 360/768/1280px |
| **10** | Admin bookings: list/search/filters, view, confirm/cancel/reschedule/complete/no-show, calendar, notifications (in-app; outgoing messages via `send_mail()` → log until Phase 13) | ✅ Done 2026-12-17 — 139/139 booking tests (37 admin-action), 76/76 admin booking HTTP tests (2 admins moving 2 bookings into one slot at once → exactly 1 moved); Chrome 360/768/1280px |
| **11** | Payments, dashboard stats, reports + CSV, safety reports, CMS/homepage editor, contact messages | ✅ Done 2026-12-17 — 63/63 payment + report tests (figures cross-checked with direct SQL), 94/94 admin module HTTP tests (2 admins paying the full balance at once → exactly 1 payment); Chrome 360/768/1280px |
| **12** | Security hardening, full integration test pass, cleanup, deployment checklist | ✅ Done 2026-12-17 — CSP + nonce, admin session hardening, System check, UI kit removed; 75/75 audit, 223/223 security HTTP, 65/65 integration; all 14 suites 1,440/1,440; Chrome CSP check (0 violations) at 360/768/1280px; `docs/DEPLOYMENT.md` |
| **13** | **Email + WhatsApp delivery via the owner's third-party integration (done last, owner decision 2026-12-17).** Replace the body of `send_mail()` (and add a WhatsApp sender beside it); every message already goes through it. | Password reset, booking emails/WhatsApp messages delivered; failures logged, never shown as success |

Rule: do not start a phase before the previous one is complete, verified, documented in PROGRESS.md and approved.

---

## 12. Testing Requirements

- **Per phase:** manual test checklist in `docs/PROGRESS.md` (happy path + failure cases); browser test via Chrome
  at mobile (360px) and desktop widths; zero PHP warnings/notices in `logs/php-error.log`; zero JS console errors.
- **Booking logic (`tests/` CLI scripts, `php tests/booking-test.php`):** slot generation (availability, time off,
  lead time, buffer, window), overlap detection edge cases (touching slots allowed, 1-min overlap rejected),
  cancelled booking frees slot, two simultaneous requests for the same slot → exactly one succeeds.
- **Security tests:** POST without CSRF token rejected; SQL injection strings in search/filters harmless; XSS
  payloads in names/bios rendered escaped; customer A cannot view/cancel customer B's booking (ID tampering);
  staff without permission gets 403 on page and AJAX; upload of `.php` renamed to `.jpg` rejected; login lockout
  after 5 failures; underage DOB rejected (customer and provider).
- **Data checks:** dashboard/report numbers cross-checked with direct SQL.
- **Static audit (`tests/audit-test.php`, Phase 12):** guards on every admin page/AJAX file, `require_customer()` on account
  pages, CSRF on every POST handler and form, no raw echoes, no request data in SQL text, no dangerous/debug functions,
  CSP-safe markup, `rel="noopener"`, audit log on admin writes, protected folders, `php -l` of every file. Run it
  after every change; add a new page's rules there if it is an exception.
- **Before a release:** run every suite in §13 and check `logs/php-error.log`; then the browser CSP check (no
  `csp-violation` reports via `ReportingObserver` on maps, calendar, editor, charts, wizard).
- Never mark a feature complete in PROGRESS.md without having run its tests.

---

## 13. Useful commands
```bash
# PHP lint a file
/c/xampp/php/php.exe -l path/to/file.php
# Import schema + seed
/c/xampp/mysql/bin/mysql.exe -u root -e "CREATE DATABASE IF NOT EXISTS booking_app CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
/c/xampp/mysql/bin/mysql.exe -u root --default-character-set=utf8mb4 booking_app < "booking@1937admin/database/schema.sql"
/c/xampp/mysql/bin/mysql.exe -u root --default-character-set=utf8mb4 booking_app < "booking@1937admin/database/seed.sql"
# (phpMyAdmin import also works: select database booking_app → Import → schema.sql, then seed.sql)
# Run tests
/c/xampp/php/php.exe tests/foundation-test.php
/c/xampp/php/php.exe tests/database-test.php           # runs in a transaction, rolls back — leaves no data
/c/xampp/php/php.exe tests/admin-http-test.php         # needs Apache on :8080; creates + removes its own test data
/c/xampp/php/php.exe tests/provider-http-test.php      # needs Apache; providers, uploads, approval rules, application form
/c/xampp/php/php.exe tests/customer-http-test.php      # needs Apache; register/login/reset/profile/addresses/notifications/admin customers
# Every HTTP test also fails if a PHP warning/notice was written to logs/php-error.log during the run.
/c/xampp/php/php.exe tests/booking-test.php            # slot generation (fixed clock) + create/cancel/double booking + admin actions (tagged rows, removed at the end)
/c/xampp/php/php.exe tests/booking-http-test.php       # needs Apache; wizard, dates/slots, create, auto-confirm, CONCURRENT requests (curl_multi), success/my-bookings/details, IDOR, cancel
/c/xampp/php/php.exe tests/browse-http-test.php        # needs Apache; home/listing/filters/profile/visibility/CMS/contact/report/404
/c/xampp/php/php.exe tests/admin-booking-http-test.php # needs Apache; admin bookings list/view/actions/reschedule (+ concurrent), calendar JSON, notifications, permissions
/c/xampp/php/php.exe tests/payments-test.php          # payment rules, report queries vs direct SQL, CSV cell safety (no Apache needed)
/c/xampp/php/php.exe tests/admin-modules-http-test.php # needs Apache; payments (+ concurrent), reports + CSV, safety reports, CMS pages, homepage, messages, permissions
/c/xampp/php/php.exe tests/audit-test.php            # static code audit (no Apache/DB needed) — security rules of §9/§10 + php -l of every file
/c/xampp/php/php.exe tests/security-http-test.php     # needs Apache; protected paths, uploads never execute, headers + CSP nonce, cookies, guests/staff 403, CSRF, XSS/SQLi/array params, open redirects
/c/xampp/php/php.exe tests/integration-http-test.php  # needs Apache; register → browse → book → confirm → pay → cancel → refund → safety report → suspend → block
# All tests leave real data alone: they only touch rows they tag ("zz-…") and compare counts instead of expecting an empty DB.
```

---

## 14. Open decisions (defaults are used until the owner decides otherwise)
1. Payments: offline recording only (cash/UPI recorded by admin) **[default]** vs. online gateway (e.g. Razorpay) in Phase 11.
2. Provider self-application form (`become-provider.php`) **[default: yes]**; provider login portal **[default: not in v1]**.
3. ~~Cleanup approval~~ — approved and completed in Phase 2.
4. Maps: Leaflet + OpenStreetMap/Nominatim (free) **[default]** vs. Google Maps/Places (API key + billing).
5. ~~Email~~ **Decided 2026-12-17:** email **and WhatsApp** messages will use the owner's own third-party integration,
   added in the very last phase (Phase 13). Until then `send_mail()` only writes to `logs/mail.log`; no SMTP/PHPMailer.
   Every feature that notifies someone (password reset, booking created/confirmed/cancelled…) must call `send_mail()`
   (or the future WhatsApp helper next to it) — never send directly — so the integration plugs into one place.

---

## 15. Domain lock (added 2026-12-25 — owner request)

A **speed-breaker** so a straight copy of this code does not run on an unapproved domain. On any other
domain every page shows a "License invalid" notice instead of the site. **This is a deterrent, not real
security** — PHP source is readable, so a technical person can find and delete the check. Real protection
is the written agreement + handing over the full code only after payment.

- **Files:** `functions/license.php` (`license_host()`, `license_is_allowed()`, `license_check()`), loaded
  in `config/config.php` right after the other `functions/*` and called in the web-only block, immediately
  after `send_security_headers()` and before `validate_customer_session()`.
- **Allowed domains:** the `LICENSE_DOMAINS` constant in `config/config.php` (section 1). Currently
  `['gsaservices.in', 'www.gsaservices.in', 'localhost', '127.0.0.1']`. Host match is exact (case-insensitive,
  port ignored); sub-domains are NOT allowed unless listed.
- **CLI/tests are never gated** (the check returns early for `PHP_SAPI === 'cli'`), so every test suite runs
  unchanged.
- **A wrong domain** gets HTTP 403 + `X-Robots-Tag: noindex`; AJAX requests get a 403 JSON error.
- **TO TURN IT OFF** (owner may ask later): set the constant to an empty array in `config/config.php` —
  `define('LICENSE_DOMAINS', []);` — or delete the single `license_check();` line there. Nothing else changes.
- To add a domain: add it to `LICENSE_DOMAINS`.
