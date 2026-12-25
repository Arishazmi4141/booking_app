-- =============================================================================
-- booking_app — database schema (MariaDB 10.4+ / MySQL 8+)
-- Safe to run more than once (CREATE TABLE IF NOT EXISTS). Does not delete data.
-- Import:  mysql -u root booking_app < schema.sql      then   seed.sql
-- Spec:    CLAUDE.md §7
-- Conventions: InnoDB, utf8mb4_unicode_ci, INT UNSIGNED ids, DATETIME in Asia/Kolkata,
--              money DECIMAL(10,2), snake_case plural table names.
-- =============================================================================

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
SET time_zone = '+05:30';

-- -----------------------------------------------------------------------------
-- 1. Admin roles, permissions, staff
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS roles (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name         VARCHAR(60)  NOT NULL,
    description  VARCHAR(255) NULL,
    is_super     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = all permissions',
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
    role_id  INT UNSIGNED NOT NULL,
    module   VARCHAR(40)  NOT NULL COMMENT 'dashboard, providers, catalog, customers, bookings, locations, payments, reports, notifications, safety, content, staff, settings',
    PRIMARY KEY (role_id, module),
    CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admins (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_id               INT UNSIGNED NOT NULL,
    name                  VARCHAR(100) NOT NULL,
    email                 VARCHAR(150) NOT NULL,
    phone                 VARCHAR(20)  NULL,
    password_hash         VARCHAR(255) NOT NULL,
    photo                 VARCHAR(255) NULL,
    status                ENUM('active','inactive') NOT NULL DEFAULT 'active',
    must_change_password  TINYINT(1)   NOT NULL DEFAULT 0,
    last_login_at         DATETIME     NULL,
    last_login_ip         VARCHAR(45)  NULL,
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_admins_email (email),
    KEY idx_admins_role (role_id),
    CONSTRAINT fk_admins_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_activity_log (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    admin_id    INT UNSIGNED NULL,
    action      VARCHAR(60)  NOT NULL COMMENT 'e.g. provider.approve, booking.cancel',
    entity      VARCHAR(60)  NULL,
    entity_id   INT UNSIGNED NULL,
    details     TEXT         NULL,
    ip          VARCHAR(45)  NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_activity_admin (admin_id, created_at),
    KEY idx_activity_entity (entity, entity_id),
    CONSTRAINT fk_activity_admin FOREIGN KEY (admin_id) REFERENCES admins (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. Customers & authentication support
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS customers (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name          VARCHAR(120) NOT NULL,
    email              VARCHAR(150) NOT NULL,
    phone              VARCHAR(20)  NOT NULL,
    password_hash      VARCHAR(255) NOT NULL,
    date_of_birth      DATE         NOT NULL COMMENT '18+ enforced in PHP at registration and every booking',
    photo              VARCHAR(255) NULL,
    status             ENUM('active','blocked') NOT NULL DEFAULT 'active',
    age_confirmed_at   DATETIME     NOT NULL COMMENT 'customer ticked "I am 18 or older"',
    terms_accepted_at  DATETIME     NOT NULL COMMENT 'Terms + Code of Conduct accepted',
    last_login_at      DATETIME     NULL,
    last_login_ip      VARCHAR(45)  NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customers_email (email),
    KEY idx_customers_phone (phone),
    KEY idx_customers_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_resets (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_type   ENUM('customer','admin') NOT NULL,
    user_id     INT UNSIGNED NOT NULL,
    token_hash  CHAR(64)     NOT NULL COMMENT 'sha256 of the emailed token — the raw token is never stored',
    expires_at  DATETIME     NOT NULL,
    used_at     DATETIME     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (user_type, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_type   ENUM('customer','admin') NOT NULL,
    identifier  VARCHAR(150) NOT NULL COMMENT 'email typed into the login form (lower-case)',
    ip          VARCHAR(45)  NOT NULL,
    success     TINYINT(1)   NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_login_attempts_identifier (user_type, identifier, created_at),
    KEY idx_login_attempts_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. Catalogue: categories (gender), services
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS categories (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name         VARCHAR(60)  NOT NULL,
    slug         VARCHAR(80)  NOT NULL,
    description  VARCHAR(500) NULL,
    image        VARCHAR(255) NULL,
    sort_order   SMALLINT     NOT NULL DEFAULT 0,
    status       ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS services (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name                  VARCHAR(100)      NOT NULL,
    slug                  VARCHAR(120)      NOT NULL,
    description           TEXT              NULL,
    default_duration_min  SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    default_price         DECIMAL(10,2)     NOT NULL DEFAULT 0.00,
    sort_order            SMALLINT          NOT NULL DEFAULT 0,
    status                ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at            DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_services_slug (slug),
    CONSTRAINT chk_services_duration CHECK (default_duration_min BETWEEN 15 AND 1440),
    CONSTRAINT chk_services_price    CHECK (default_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. Providers
-- Public visibility rule (functions: visible_providers_sql):
--   status='approved' AND is_active=1 AND id_verified=1 AND date_of_birth <= CURDATE() - INTERVAL 18 YEAR
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS providers (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id         INT UNSIGNED NOT NULL,
    display_name        VARCHAR(100) NOT NULL,
    slug                VARCHAR(120) NOT NULL,
    email               VARCHAR(150) NULL COMMENT 'private — never shown publicly',
    phone               VARCHAR(20)  NULL COMMENT 'private — never shown publicly',
    date_of_birth       DATE         NOT NULL COMMENT 'private; must be 18+ (checked in PHP)',
    short_bio           VARCHAR(255) NULL,
    bio                 TEXT         NULL,
    languages           VARCHAR(255) NULL,
    city                VARCHAR(100) NULL,
    photo               VARCHAR(255) NULL COMMENT 'path relative to /uploads',
    status              ENUM('pending','approved','rejected','suspended') NOT NULL DEFAULT 'pending',
    is_active           TINYINT(1)   NOT NULL DEFAULT 0,
    is_featured         TINYINT(1)   NOT NULL DEFAULT 0,
    -- Identity / consent verification (all private)
    id_verified         TINYINT(1)   NOT NULL DEFAULT 0,
    id_document_type    ENUM('aadhaar','passport','driving_licence','voter_id','pan','other') NULL,
    id_document_last4   VARCHAR(4)   NULL COMMENT 'only the last 4 characters of the ID number are stored',
    id_document_file    VARCHAR(255) NULL COMMENT 'uploads/private/... — served only via admin file.php',
    id_verified_by      INT UNSIGNED NULL,
    id_verified_at      DATETIME     NULL,
    consent_signed_at   DATETIME     NULL COMMENT 'provider confirmed they offer services voluntarily and lawfully',
    approved_by         INT UNSIGNED NULL,
    approved_at         DATETIME     NULL,
    rejection_reason    VARCHAR(500) NULL,
    source              ENUM('admin','application') NOT NULL DEFAULT 'admin',
    created_by          INT UNSIGNED NULL,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_providers_slug (slug),
    KEY idx_providers_listing (category_id, status, is_active, id_verified),
    KEY idx_providers_featured (is_featured, status, is_active),
    KEY idx_providers_status (status),
    CONSTRAINT fk_providers_category    FOREIGN KEY (category_id)    REFERENCES categories (id) ON DELETE RESTRICT,
    CONSTRAINT fk_providers_verified_by FOREIGN KEY (id_verified_by) REFERENCES admins (id)     ON DELETE SET NULL,
    CONSTRAINT fk_providers_approved_by FOREIGN KEY (approved_by)    REFERENCES admins (id)     ON DELETE SET NULL,
    CONSTRAINT fk_providers_created_by  FOREIGN KEY (created_by)     REFERENCES admins (id)     ON DELETE SET NULL,
    -- Safety rules enforced by the database itself, not only by PHP:
    CONSTRAINT chk_providers_verified_needs_document CHECK (id_verified = 0 OR (id_document_file IS NOT NULL AND id_document_type IS NOT NULL)),
    CONSTRAINT chk_providers_approved_needs_checks   CHECK (status <> 'approved' OR (id_verified = 1 AND consent_signed_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS provider_photos (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_id  INT UNSIGNED NOT NULL,
    file         VARCHAR(255) NOT NULL,
    sort_order   SMALLINT     NOT NULL DEFAULT 0,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_provider_photos_provider (provider_id, sort_order),
    CONSTRAINT fk_provider_photos_provider FOREIGN KEY (provider_id) REFERENCES providers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS provider_services (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_id   INT UNSIGNED      NOT NULL,
    service_id    INT UNSIGNED      NOT NULL,
    price         DECIMAL(10,2)     NOT NULL,
    duration_min  SMALLINT UNSIGNED NOT NULL,
    status        ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at    DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_provider_services (provider_id, service_id),
    KEY idx_provider_services_service (service_id),
    CONSTRAINT fk_provider_services_provider FOREIGN KEY (provider_id) REFERENCES providers (id) ON DELETE CASCADE,
    CONSTRAINT fk_provider_services_service  FOREIGN KEY (service_id)  REFERENCES services (id)  ON DELETE RESTRICT,
    CONSTRAINT chk_provider_services_price    CHECK (price >= 0),
    CONSTRAINT chk_provider_services_duration CHECK (duration_min BETWEEN 15 AND 1440)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS provider_availability (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_id  INT UNSIGNED NOT NULL,
    day_of_week  TINYINT UNSIGNED NOT NULL COMMENT '0 = Sunday … 6 = Saturday (same as PHP date("w"))',
    start_time   TIME         NOT NULL,
    end_time     TIME         NOT NULL,
    status       ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_provider_availability (provider_id, day_of_week, status),
    CONSTRAINT fk_provider_availability_provider FOREIGN KEY (provider_id) REFERENCES providers (id) ON DELETE CASCADE,
    CONSTRAINT chk_provider_availability_day   CHECK (day_of_week BETWEEN 0 AND 6),
    CONSTRAINT chk_provider_availability_range CHECK (end_time > start_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS provider_time_off (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider_id  INT UNSIGNED NOT NULL,
    off_date     DATE         NOT NULL,
    start_time   TIME         NULL COMMENT 'NULL start+end = whole day off',
    end_time     TIME         NULL,
    reason       VARCHAR(255) NULL,
    created_by   INT UNSIGNED NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_provider_time_off (provider_id, off_date),
    CONSTRAINT fk_provider_time_off_provider FOREIGN KEY (provider_id) REFERENCES providers (id) ON DELETE CASCADE,
    CONSTRAINT fk_provider_time_off_admin    FOREIGN KEY (created_by)  REFERENCES admins (id)    ON DELETE SET NULL,
    CONSTRAINT chk_provider_time_off_range CHECK (
        (start_time IS NULL AND end_time IS NULL) OR
        (start_time IS NOT NULL AND end_time IS NOT NULL AND end_time > start_time)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. Locations
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS company_locations (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(100)  NOT NULL,
    address_line  VARCHAR(255)  NOT NULL,
    city          VARCHAR(100)  NOT NULL,
    state         VARCHAR(100)  NULL,
    postal_code   VARCHAR(12)   NULL,
    country       VARCHAR(60)   NOT NULL DEFAULT 'India',
    latitude      DECIMAL(10,7) NULL,
    longitude     DECIMAL(10,7) NULL,
    phone         VARCHAR(20)   NULL,
    is_default    TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'only one row should be 1 (handled in PHP transaction)',
    status        ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_company_locations_status (status, is_default),
    CONSTRAINT chk_company_locations_lat CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90),
    CONSTRAINT chk_company_locations_lng CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_addresses (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id   INT UNSIGNED  NOT NULL,
    label         VARCHAR(50)   NOT NULL DEFAULT 'Home',
    address_line  VARCHAR(255)  NOT NULL,
    landmark      VARCHAR(150)  NULL,
    city          VARCHAR(100)  NOT NULL,
    state         VARCHAR(100)  NULL,
    postal_code   VARCHAR(12)   NULL,
    country       VARCHAR(60)   NOT NULL DEFAULT 'India',
    latitude      DECIMAL(10,7) NULL,
    longitude     DECIMAL(10,7) NULL,
    instructions  VARCHAR(500)  NULL,
    is_default    TINYINT(1)    NOT NULL DEFAULT 0,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_customer_addresses_customer (customer_id, is_default),
    CONSTRAINT fk_customer_addresses_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE,
    CONSTRAINT chk_customer_addresses_lat CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90),
    CONSTRAINT chk_customer_addresses_lng CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 6. Bookings
-- Double-booking protection (CLAUDE.md §7.4):
--   * PHP locks the provider row (SELECT … FOR UPDATE) and checks for time overlaps in a transaction.
--   * slot_lock is calculated by the database from status: 1 while pending/confirmed, NULL otherwise.
--     UNIQUE(provider_id, start_at, slot_lock) therefore rejects a second active booking at the same
--     start time, while cancelled/completed bookings (NULL) never block a slot.
-- service_name, price, address_* are SNAPSHOTS so history stays correct after later edits.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bookings (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_code          VARCHAR(20)       NOT NULL COMMENT 'e.g. BK261217-7QXM',
    customer_id           INT UNSIGNED      NOT NULL,
    provider_id           INT UNSIGNED      NOT NULL,
    service_id            INT UNSIGNED      NOT NULL,
    service_name          VARCHAR(100)      NOT NULL,
    duration_min          SMALLINT UNSIGNED NOT NULL,
    start_at              DATETIME          NOT NULL,
    end_at                DATETIME          NOT NULL,
    location_type         ENUM('customer','company') NOT NULL,
    company_location_id   INT UNSIGNED      NULL,
    customer_address_id   INT UNSIGNED      NULL,
    address_text          VARCHAR(500)      NOT NULL,
    latitude              DECIMAL(10,7)     NULL,
    longitude             DECIMAL(10,7)     NULL,
    address_instructions  VARCHAR(500)      NULL,
    price                 DECIMAL(10,2)     NOT NULL,
    total_amount          DECIMAL(10,2)     NOT NULL,
    currency              CHAR(3)           NOT NULL DEFAULT 'INR',
    status                ENUM('pending','confirmed','completed','cancelled','no_show') NOT NULL DEFAULT 'pending',
    payment_status        ENUM('unpaid','partially_paid','paid','refunded') NOT NULL DEFAULT 'unpaid',
    customer_note         VARCHAR(500)      NULL,
    admin_note            TEXT              NULL,
    cancel_reason         VARCHAR(500)      NULL,
    cancelled_by          ENUM('customer','admin') NULL,
    confirmed_at          DATETIME          NULL,
    completed_at          DATETIME          NULL,
    cancelled_at          DATETIME          NULL,
    slot_lock             TINYINT UNSIGNED AS (IF(status IN ('pending','confirmed'), 1, NULL)) PERSISTENT,
    created_at            DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bookings_code (booking_code),
    UNIQUE KEY uq_bookings_provider_slot (provider_id, start_at, slot_lock),
    KEY idx_bookings_provider_time (provider_id, start_at, end_at),
    KEY idx_bookings_customer_time (customer_id, start_at),
    KEY idx_bookings_status_time (status, start_at),
    KEY idx_bookings_start (start_at),
    KEY idx_bookings_service (service_id),
    KEY idx_bookings_company_location (company_location_id),
    KEY idx_bookings_customer_address (customer_address_id),
    CONSTRAINT fk_bookings_customer         FOREIGN KEY (customer_id)         REFERENCES customers (id)          ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_provider         FOREIGN KEY (provider_id)         REFERENCES providers (id)          ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_service          FOREIGN KEY (service_id)          REFERENCES services (id)           ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_company_location FOREIGN KEY (company_location_id) REFERENCES company_locations (id)  ON DELETE RESTRICT,
    CONSTRAINT fk_bookings_customer_address FOREIGN KEY (customer_address_id) REFERENCES customer_addresses (id) ON DELETE SET NULL,
    CONSTRAINT chk_bookings_time     CHECK (end_at > start_at),
    CONSTRAINT chk_bookings_amounts  CHECK (price >= 0 AND total_amount >= 0),
    CONSTRAINT chk_bookings_location CHECK (location_type = 'customer' OR company_location_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_status_history (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id       INT UNSIGNED NOT NULL,
    action           VARCHAR(30)  NOT NULL COMMENT 'created, confirmed, cancelled, rescheduled, completed, no_show, payment, note',
    from_status      VARCHAR(20)  NULL,
    to_status        VARCHAR(20)  NOT NULL,
    note             VARCHAR(500) NULL,
    changed_by_type  ENUM('customer','admin','system') NOT NULL,
    changed_by_id    INT UNSIGNED NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_booking_history_booking (booking_id, created_at),
    CONSTRAINT fk_booking_history_booking FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id       INT UNSIGNED  NOT NULL,
    amount           DECIMAL(10,2) NOT NULL,
    method           ENUM('cash','upi','card','bank_transfer','online') NOT NULL,
    transaction_ref  VARCHAR(100)  NULL,
    status           ENUM('paid','refunded','failed') NOT NULL DEFAULT 'paid' COMMENT 'a refund is its own row with status refunded',
    paid_at          DATETIME      NOT NULL,
    recorded_by      INT UNSIGNED  NULL,
    notes            VARCHAR(500)  NULL,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_payments_booking (booking_id),
    KEY idx_payments_paid_at (paid_at, status),
    CONSTRAINT fk_payments_booking FOREIGN KEY (booking_id)  REFERENCES bookings (id) ON DELETE RESTRICT,
    CONSTRAINT fk_payments_admin   FOREIGN KEY (recorded_by) REFERENCES admins (id)   ON DELETE SET NULL,
    CONSTRAINT chk_payments_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7. Notifications, settings, content, messages, safety
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    recipient_type  ENUM('admin','customer') NOT NULL,
    recipient_id    INT UNSIGNED NULL COMMENT 'NULL with recipient_type=admin means all admins',
    type            VARCHAR(40)  NOT NULL COMMENT 'booking_new, booking_cancelled, provider_application, safety_report, …',
    title           VARCHAR(150) NOT NULL,
    message         VARCHAR(500) NULL,
    link            VARCHAR(255) NULL,
    is_read         TINYINT(1)   NOT NULL DEFAULT 0,
    read_at         DATETIME     NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notifications_recipient (recipient_type, recipient_id, is_read, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    setting_key    VARCHAR(60) NOT NULL,
    setting_value  TEXT        NULL,
    setting_group  VARCHAR(30) NOT NULL DEFAULT 'general' COMMENT 'general, booking, email, homepage',
    updated_at     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key),
    KEY idx_settings_group (setting_group)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pages (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug              VARCHAR(80)  NOT NULL,
    title             VARCHAR(150) NOT NULL,
    content           MEDIUMTEXT   NULL COMMENT 'sanitized HTML from the admin editor',
    meta_description  VARCHAR(255) NULL,
    show_in_footer    TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order        SMALLINT     NOT NULL DEFAULT 0,
    status            ENUM('published','draft') NOT NULL DEFAULT 'published',
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pages_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS contact_messages (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(120) NOT NULL,
    email       VARCHAR(150) NOT NULL,
    phone       VARCHAR(20)  NULL,
    subject     VARCHAR(150) NULL,
    message     TEXT         NOT NULL,
    is_read     TINYINT(1)   NOT NULL DEFAULT 0,
    ip          VARCHAR(45)  NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_contact_messages_read (is_read, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS safety_reports (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id  INT UNSIGNED NOT NULL,
    provider_id  INT UNSIGNED NULL,
    booking_id   INT UNSIGNED NULL,
    reason       ENUM('safety_concern','underage_suspicion','coercion_or_trafficking','harassment','fraud','no_show','other') NOT NULL,
    details      TEXT         NOT NULL,
    status       ENUM('open','reviewing','resolved','dismissed') NOT NULL DEFAULT 'open',
    admin_note   TEXT         NULL,
    handled_by   INT UNSIGNED NULL,
    handled_at   DATETIME     NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_safety_reports_status (status, created_at),
    KEY idx_safety_reports_provider (provider_id),
    KEY idx_safety_reports_customer (customer_id),
    KEY idx_safety_reports_booking (booking_id),
    CONSTRAINT fk_safety_reports_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE RESTRICT,
    CONSTRAINT fk_safety_reports_provider FOREIGN KEY (provider_id) REFERENCES providers (id) ON DELETE RESTRICT,
    CONSTRAINT fk_safety_reports_booking  FOREIGN KEY (booking_id)  REFERENCES bookings (id)  ON DELETE RESTRICT,
    CONSTRAINT fk_safety_reports_admin    FOREIGN KEY (handled_by)  REFERENCES admins (id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
