-- =============================================================================
-- booking_app — starting data
-- Safe to run more than once: it never duplicates rows and never overwrites values that
-- the admin has changed (INSERT IGNORE everywhere).
-- Contains NO sample providers/customers/bookings — real data is entered through the admin panel.
-- =============================================================================

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
SET time_zone = '+05:30';

-- -----------------------------------------------------------------------------
-- Roles & permissions
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO roles (id, name, description, is_super) VALUES
    (1, 'Super Admin',   'Full access, including staff, roles and settings', 1),
    (2, 'Manager',       'Day-to-day operations: providers, bookings, customers, reports, content', 0),
    (3, 'Booking Staff', 'Handles bookings and customer queries', 0);

INSERT IGNORE INTO role_permissions (role_id, module) VALUES
    (2, 'dashboard'), (2, 'providers'), (2, 'catalog'), (2, 'customers'), (2, 'bookings'),
    (2, 'locations'), (2, 'payments'), (2, 'reports'), (2, 'notifications'), (2, 'safety'), (2, 'content'),
    (3, 'dashboard'), (3, 'bookings'), (3, 'customers'), (3, 'notifications');

-- -----------------------------------------------------------------------------
-- Default super admin — login: admin@bookingapp.local / Admin@12345
-- must_change_password = 1 → the admin panel forces a new password at first login.
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO admins (id, role_id, name, email, password_hash, status, must_change_password) VALUES
    (1, 1, 'Super Admin', 'admin@bookingapp.local',
     '$2y$10$.FfWNVy7g6rZVEx778H16epi7F.ZykvQA5AuvqYFAluF.AIgv87nm', 'active', 1);

-- -----------------------------------------------------------------------------
-- Gender categories
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO categories (name, slug, description, sort_order) VALUES
    ('Male',        'male',        'Verified male companions.',        1),
    ('Female',      'female',      'Verified female companions.',      2),
    ('Transgender', 'transgender', 'Verified transgender companions.', 3);

-- -----------------------------------------------------------------------------
-- Service catalogue (admin can edit names, prices, durations; providers get their own prices)
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO services (name, slug, description, default_duration_min, default_price, sort_order) VALUES
    ('Coffee Meet',            'coffee-meet',            'A relaxed one-hour meeting over coffee in a public place.',              60, 1500.00, 1),
    ('Dinner Companion',       'dinner-companion',       'Pleasant company for a lunch or dinner at a restaurant of your choice.', 120, 3000.00, 2),
    ('Social Event Companion', 'social-event-companion', 'A confident companion for parties, weddings, and corporate events.',     180, 4500.00, 3),
    ('City Tour Companion',    'city-tour-companion',    'Explore the city — sightseeing, museums, and local spots together.',     180, 4000.00, 4),
    ('Shopping Companion',     'shopping-companion',     'A friendly second opinion for a shopping trip.',                         120, 2500.00, 5),
    ('Movie & Leisure',        'movie-leisure',          'Watch a film, play a game, or enjoy a leisure activity together.',       150, 3000.00, 6);

-- -----------------------------------------------------------------------------
-- Settings
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO settings (setting_key, setting_value, setting_group) VALUES
    -- general
    ('site_name',                 'Booking App',                 'general'),
    ('site_tagline',              'Verified companions, booked with confidence', 'general'),
    ('site_email',                'support@bookingapp.local',    'general'),
    ('site_phone',                '',                            'general'),
    ('site_address',              '',                            'general'),
    ('site_logo',                 '',                            'general'),
    ('currency_code',             'INR',                         'general'),
    ('currency_symbol',           '₹',                           'general'),
    ('maintenance_mode',          '0',                           'general'),
    -- booking rules
    ('slot_interval_min',         '30',                          'booking'),
    ('booking_buffer_min',        '15',                          'booking'),
    ('min_lead_time_hours',       '2',                           'booking'),
    ('booking_window_days',       '30',                          'booking'),
    ('cancellation_cutoff_hours', '6',                           'booking'),
    ('auto_confirm_bookings',     '0',                           'booking'),
    ('min_age',                   '18',                          'booking'),
    -- email (sender details only — delivery via the owner's third-party integration, final phase)
    ('mail_from_name',            'Booking App',                 'email'),
    ('mail_from_email',           'no-reply@bookingapp.local',   'email'),
    -- homepage
    ('hero_title',                'Meet verified companions, on your terms', 'homepage'),
    ('hero_subtitle',             'Every profile is ID-verified and 18+. Choose a companion, pick a time, and book in minutes.', 'homepage'),
    ('home_show_featured',        '1',                           'homepage'),
    ('home_featured_limit',       '8',                           'homepage');

-- -----------------------------------------------------------------------------
-- Content pages — STARTER TEXT ONLY. The owner must review (and have Terms/Privacy checked by a
-- legal professional for the operating jurisdiction) before going live.
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO pages (slug, title, meta_description, sort_order, content) VALUES
('about', 'About Us', 'Learn about our verified companion booking platform.', 1,
'<h2>Who we are</h2>
<p>We connect adults with verified, professional companions for social occasions — dinners, events, city tours and more.</p>
<h2>Our promise</h2>
<ul>
<li>Every companion is 18 or older and identity-verified by our team before their profile goes live.</li>
<li>All bookings are for lawful, consensual, non-explicit companionship services.</li>
<li>Your personal details are kept private and are never shown to other customers.</li>
</ul>'),

('terms', 'Terms & Conditions', 'Terms and conditions for using the platform.', 2,
'<p><em>Starter text — to be reviewed by a legal professional before launch.</em></p>
<h2>1. Eligibility</h2>
<p>You must be at least 18 years old to create an account or make a booking. We may ask for proof of age at any time.</p>
<h2>2. Lawful use only</h2>
<p>The platform may only be used to book lawful, consensual companionship services. Any request for illegal services, or any behaviour that is abusive, coercive or unsafe, will lead to immediate account suspension and may be reported to the authorities.</p>
<h2>3. Bookings and cancellations</h2>
<p>A booking is confirmed only when its status shows “Confirmed”. You may cancel a booking from your account up to the cancellation cut-off time shown at booking.</p>
<h2>4. Payments</h2>
<p>Prices are shown before you confirm a booking. Payment terms are shown on your booking details page.</p>
<h2>5. Account suspension</h2>
<p>We may suspend or close accounts that break these terms or our Code of Conduct.</p>'),

('privacy', 'Privacy Policy', 'How we collect, use and protect your personal data.', 3,
'<p><em>Starter text — to be reviewed by a legal professional before launch.</em></p>
<h2>What we collect</h2>
<p>Account details (name, email, phone, date of birth), booking details and addresses you enter for bookings.</p>
<h2>How we use it</h2>
<p>Only to provide and manage bookings, verify age, keep the platform safe and contact you about your bookings.</p>
<h2>Address search and maps</h2>
<p>When you search for an address, only the text you type is sent from our server to the OpenStreetMap Nominatim service to find matching places — never your name or account details. Map images are loaded by your browser from OpenStreetMap, which can see your IP address, as with any website.</p>
<h2>Who can see it</h2>
<p>Your details are visible only to you and authorised staff. We never sell your data.</p>
<h2>Your rights</h2>
<p>You can update your profile at any time and contact us to request deletion of your account.</p>'),

('safety', 'Safety & Code of Conduct', 'Our safety standards and code of conduct for customers and companions.', 4,
'<h2>Our safety standards</h2>
<ul>
<li>Adults only: every customer and companion must be 18 or older.</li>
<li>Every companion is identity-verified and has confirmed they offer their services voluntarily.</li>
<li>Only lawful, consensual, non-explicit companionship services may be booked.</li>
</ul>
<h2>Code of conduct</h2>
<ul>
<li>Treat every person with respect. Consent can be withdrawn at any time.</li>
<li>No harassment, pressure, threats, or requests for illegal services.</li>
<li>Meet in safe, appropriate places and arrive on time.</li>
</ul>
<h2>Report a concern</h2>
<p>If anything makes you feel unsafe, or you suspect someone is underage or not acting freely, use the <strong>Report</strong> button on a profile or booking. Our team reviews every report. In an emergency, contact local emergency services immediately.</p>'),

('faq', 'Frequently Asked Questions', 'Answers to common questions about booking.', 5,
'<h3>How are companions verified?</h3>
<p>Our team checks a government-issued ID, confirms the companion is 18 or older, and records their consent before a profile is published.</p>
<h3>How do I book?</h3>
<p>Choose a category, select a companion, pick a service, date and time, choose a location, and confirm.</p>
<h3>Can I cancel?</h3>
<p>Yes — from “My Bookings”, up to the cancellation cut-off time shown when you booked.</p>
<h3>Where does the meeting take place?</h3>
<p>Either at an address you choose or at one of our company locations.</p>');
