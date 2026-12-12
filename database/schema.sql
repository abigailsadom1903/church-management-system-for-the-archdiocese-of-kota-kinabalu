-- =====================================================================
-- Web-Based Church Management System - Archdiocese of Kota Kinabalu
-- Database Schema: the 25 tables of the data dictionary (Chapter 4.7, Tables 4.11 - 4.35)
-- =====================================================================
--
-- Fresh install: import this in phpMyAdmin, or run   mysql -u root < database/schema.sql
-- Existing database from before this layout: run database/migrate_to_dictionary.sql instead (it keeps the data).
-- Optional real parish data afterwards: church_details.sql, church_history.sql, church_coordinates.sql,
-- mass_times.sql, demo_user.sql and the seed_*.php scripts in this folder.
--
--   admin                           Table 4.11      catechesis_teachers            Table 4.29
--   user                            Table 4.12      catechesis_lessons             Table 4.30
--   church_info                     Table 4.13      catechesis_lesson_progress     Table 4.31
--   announcement_bulletin           Table 4.14      event_organizers               Table 4.32
--   catechesis_programs             Table 4.15      event_chat_messages            Table 4.33
--   catechesis_enrolments           Table 4.16      priest_assignments             Table 4.34
--   catechesis_attendance_records   Table 4.17      priest_leave                   Table 4.35
--   church_priests                  Table 4.18
--   financial_records               Table 4.19
--   confession_slot                 Table 4.20
--   events                          Table 4.21
--   event_registrations             Table 4.22
--   newsletter_subscribers          Table 4.23
--   pastoral_requests               Table 4.24
--   pastoral_services               Table 4.25
--   sacrament_applications          Table 4.26
--   sacrament_schedules             Table 4.27
--   church_gallery                  Table 4.28
--
-- Not stored in tables: the "About Us" text and Home page figures are a JSON file (uploads/site/site-data.json),
-- unread chat messages are remembered in the browser, and one-time email codes live in user.verify_token_hash /
-- admin.invite_token_hash (see includes/one_time_code.php).
--
-- NOTE ON TABLE ORDER: `admin` and `church_info` reference each other, so `admin` is created first without its
-- church_id foreign key, then `church_info`, then the key is added to `admin`.
-- =====================================================================

CREATE DATABASE IF NOT EXISTS church_management_system;
USE church_management_system;

-- ---------------------------------------------------------------------
-- Table 4.11: admin (Super Admin: church_id NULL; Church Admin: the one church they manage)
-- ---------------------------------------------------------------------
CREATE TABLE admin (
    admin_id          INT(11) NOT NULL AUTO_INCREMENT,
    admin_name        VARCHAR(100) NOT NULL,
    admin_address     VARCHAR(255) NULL,
    admin_contact     VARCHAR(50) NULL,
    admin_email       VARCHAR(100) NOT NULL,
    admin_password    VARCHAR(255) NOT NULL,                  -- password_hash()
    admin_role        VARCHAR(50) NOT NULL DEFAULT 'church_admin',   -- super_admin | church_admin
    church_id         INT(11) NULL,
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    admin_photo       VARCHAR(100) NULL,                      -- file name inside uploads/admin_photos/
    invite_token_hash VARCHAR(255) NULL,                      -- set-password invite (SHA-256) or a password-reset code (one_time_code.php)
    invite_expires    TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (admin_id),
    UNIQUE KEY uq_admin_email (admin_email),
    CONSTRAINT chk_admin_role CHECK (admin_role IN ('super_admin', 'church_admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.13: church_info
-- ---------------------------------------------------------------------
CREATE TABLE church_info (
    church_info_id          INT(11) NOT NULL AUTO_INCREMENT,
    admin_id                INT(11) NULL,                     -- admin responsible (usually the Super Admin who added it)
    church_name             VARCHAR(100) NOT NULL,
    church_location         VARCHAR(255) NULL,                -- the town shown in the Directory
    church_address          VARCHAR(255) NULL,
    church_lat              DECIMAL(10,7) NULL,
    church_lng              DECIMAL(10,7) NULL,
    church_contact_details  VARCHAR(255) NULL,                -- phone numbers
    church_email            VARCHAR(100) NULL,
    church_website          VARCHAR(255) NULL,
    church_facebook         VARCHAR(255) NULL,
    church_whatsapp         VARCHAR(50) NULL,                 -- WhatsApp Community invite link
    church_office_hours     TEXT NULL,                        -- one line per day range
    church_priest           VARCHAR(255) NULL,
    church_priest_title     VARCHAR(100) NULL,
    created_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    church_photo            VARCHAR(255) NULL,
    donation_bank_name      VARCHAR(255) NULL,
    donation_account_name   VARCHAR(255) NULL,
    donation_account_number VARCHAR(50) NULL,
    donation_qr_image       VARCHAR(255) NULL,                -- file name inside uploads/donation_qr/
    church_history          TEXT NULL,                        -- history text; last line "Source: <web address it was summarised from>"
    church_virtual_tour     VARCHAR(1000) NULL,               -- Google Maps 360° embed address (these are usually longer than 255)
    PRIMARY KEY (church_info_id),
    CONSTRAINT fk_church_admin FOREIGN KEY (admin_id) REFERENCES admin (admin_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE admin
    ADD CONSTRAINT fk_admin_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE SET NULL;

-- ---------------------------------------------------------------------
-- Table 4.12: user (Public User / parishioner)
-- ---------------------------------------------------------------------
CREATE TABLE user (
    user_id           INT(11) NOT NULL AUTO_INCREMENT,
    admin_id          INT(11) NULL,                           -- admin who created the user, if any
    church_id         INT(11) NULL,                           -- home parish
    user_name         VARCHAR(100) NOT NULL,
    user_email        VARCHAR(100) NOT NULL,
    user_password     VARCHAR(255) NOT NULL,
    user_phone        VARCHAR(20) NULL,
    date_of_birth     DATE NULL,
    user_address      VARCHAR(255) NULL,
    user_photo        VARCHAR(100) NULL,                      -- file name inside uploads/profile_photos/
    user_verified     TINYINT(1) NOT NULL DEFAULT 0,
    verify_token_hash VARCHAR(64) NULL,                       -- email-verification or password-reset code (one_time_code.php)
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_user_email (user_email),
    CONSTRAINT fk_user_admin  FOREIGN KEY (admin_id)  REFERENCES admin (admin_id) ON DELETE SET NULL,
    CONSTRAINT fk_user_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.14: announcement_bulletin (announcements and digital bulletins)
-- An announcement is shown while publish_date <= today and (expires_date is empty or >= today).
-- A bulletin is an uploaded PDF (file_name) or one made with the Bulletin Builder (body = its JSON snapshot).
-- ---------------------------------------------------------------------
CREATE TABLE announcement_bulletin (
    post_id      INT(11) NOT NULL AUTO_INCREMENT,
    church_id    INT(11) NOT NULL,
    post_type    ENUM('announcement', 'bulletin') NOT NULL,
    title        VARCHAR(150) NOT NULL,
    body         MEDIUMTEXT NULL,
    category     VARCHAR(50) NULL,                            -- announcements: General, Liturgical, Community ...
    topic        VARCHAR(100) NULL,                           -- bulletins: e.g. "4th Sunday of Easter"
    language     VARCHAR(5) NULL,                             -- bulletins: en, ms, zh or kzj
    is_urgent    TINYINT(1) NOT NULL DEFAULT 0,
    is_pinned    TINYINT(1) NOT NULL DEFAULT 0,
    publish_date DATE NOT NULL,                               -- a bulletin's date
    expires_date DATE NULL,
    notified_at  DATETIME NULL,                               -- when it was emailed to subscribers
    file_name    VARCHAR(150) NULL,                           -- uploaded bulletin PDF inside uploads/bulletins/
    cover_image  VARCHAR(150) NULL,
    created_by   INT(11) NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id),
    KEY idx_post_church (church_id, post_type, publish_date),
    CONSTRAINT fk_post_church FOREIGN KEY (church_id)  REFERENCES church_info (church_info_id) ON DELETE CASCADE,
    CONSTRAINT fk_post_admin  FOREIGN KEY (created_by) REFERENCES admin (admin_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.15: catechesis_programs
-- ---------------------------------------------------------------------
CREATE TABLE catechesis_programs (
    program_id       INT(11) NOT NULL AUTO_INCREMENT,
    church_id        INT(11) NOT NULL,
    title            VARCHAR(100) NOT NULL,
    category         VARCHAR(40) NOT NULL,                    -- Children & Youth, Conversion, Growth ...
    description      TEXT NULL,
    photo            VARCHAR(100) NULL,                       -- inside uploads/catechesis_photos/
    frequency        ENUM('weekly', 'monthly_last') NOT NULL DEFAULT 'weekly',
    weekday          TINYINT(4) NOT NULL DEFAULT 0,           -- 0 = Sunday ... 6 = Saturday
    start_time       TIME NULL,
    end_time         TIME NULL,
    location         VARCHAR(120) NULL,
    total_sessions   SMALLINT(5) UNSIGNED NOT NULL DEFAULT 20,
    attendance_mode  ENUM('student_qr', 'session_qr', 'couple') NOT NULL DEFAULT 'student_qr',
    checkin_token    CHAR(32) NULL,                           -- today's Session QR check-in code
    checkin_expires  DATETIME NULL,
    term_label       VARCHAR(30) NULL,
    notes            TEXT NULL,
    notes_updated_at TIMESTAMP NULL DEFAULT NULL,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (program_id),
    UNIQUE KEY uq_catprog_checkin (checkin_token),
    KEY idx_catprog_church (church_id),
    CONSTRAINT fk_catprog_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.16: catechesis_enrolments
-- ---------------------------------------------------------------------
CREATE TABLE catechesis_enrolments (
    enrolment_id       INT(11) NOT NULL AUTO_INCREMENT,
    program_id         INT(11) NOT NULL,
    user_id            INT(11) NOT NULL,
    church_id          INT(11) NOT NULL,
    status             ENUM('draft', 'active', 'completed', 'dropped') NOT NULL DEFAULT 'draft',
    details            JSON NULL,                             -- registration answers (and a couple's partner_name)
    files              JSON NULL,                             -- uploaded documents (private, uploads/sacrament_docs)
    attendance         INT(11) NOT NULL DEFAULT 0,            -- lessons attended
    attendance_updated DATETIME NULL,
    joined_at          DATETIME NULL,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    qr_token           CHAR(20) NULL,                         -- the student's own QR code (random)
    PRIMARY KEY (enrolment_id),
    UNIQUE KEY uq_program_user (program_id, user_id),
    UNIQUE KEY uq_cat_qr (qr_token),
    KEY idx_catenr_church (church_id),
    CONSTRAINT fk_catenr_program FOREIGN KEY (program_id) REFERENCES catechesis_programs (program_id) ON DELETE CASCADE,
    CONSTRAINT fk_catenr_user    FOREIGN KEY (user_id)    REFERENCES user (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.17: catechesis_attendance_records
-- 'attendance' rows: one mark per person per date. 'history' rows: every change (old -> new status, who, how).
-- ---------------------------------------------------------------------
CREATE TABLE catechesis_attendance_records (
    record_id    INT(11) NOT NULL AUTO_INCREMENT,
    record_type  ENUM('attendance', 'history') NOT NULL,
    enrolment_id INT(11) NOT NULL,
    session_date DATE NOT NULL,
    person       TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,      -- 0 = the student, 1 = the partner in a couple
    status       ENUM('present', 'absent', 'excused') NULL,   -- attendance rows
    old_status   VARCHAR(10) NULL,                            -- history rows (NULL = was not marked)
    new_status   VARCHAR(10) NULL,                            -- history rows (NULL = mark removed)
    method       VARCHAR(12) NOT NULL DEFAULT 'manual',       -- manual, qr_student, qr_session
    actor_type   ENUM('admin', 'user') NOT NULL,
    actor_id     INT(11) NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (record_id),
    KEY idx_catrec_enrolment (enrolment_id, record_type, session_date, person),
    CONSTRAINT fk_catrec_enrolment FOREIGN KEY (enrolment_id) REFERENCES catechesis_enrolments (enrolment_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.18: church_priests
-- ---------------------------------------------------------------------
CREATE TABLE church_priests (
    priest_id       INT(11) NOT NULL AUTO_INCREMENT,
    church_id       INT(11) NOT NULL,
    user_id         INT(11) NULL,                             -- the priest's own sign-in (optional)
    priest_name     VARCHAR(100) NOT NULL,
    priest_title    VARCHAR(50) NULL,
    priest_whatsapp VARCHAR(20) NULL,
    priest_photo    VARCHAR(100) NULL,
    priest_dob      DATE NULL,
    priest_ordained DATE NULL,
    priest_details  TEXT NULL,
    sort_order      SMALLINT(6) NOT NULL DEFAULT 0,
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (priest_id),
    UNIQUE KEY uq_priest_user (user_id),
    KEY idx_priest_church (church_id, sort_order),
    CONSTRAINT fk_priest_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE,
    CONSTRAINT fk_priest_user   FOREIGN KEY (user_id)   REFERENCES user (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.19: financial_records (online donations and weekly collections)
-- A church with financial records cannot be deleted.
-- ---------------------------------------------------------------------
CREATE TABLE financial_records (
    record_id      INT(11) NOT NULL AUTO_INCREMENT,
    record_type    ENUM('donation', 'collection') NOT NULL,
    church_id      INT(11) NOT NULL,
    donor_user_id  INT(11) NULL,
    donor_name     VARCHAR(100) NULL,
    donor_phone    VARCHAR(30) NULL,
    donor_email    VARCHAR(100) NULL,
    purpose        VARCHAR(100) NULL,
    message        VARCHAR(500) NULL,
    amount         DECIMAL(12,2) NOT NULL,
    payment_method ENUM('bank', 'qr') NULL,
    receipt_file   VARCHAR(150) NULL,                         -- private, uploads/receipts/
    status         ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',   -- collections are 'approved'
    reject_reason  VARCHAR(255) NULL,
    reviewed_by    INT(11) NULL,
    reviewed_at    DATETIME NULL,
    email_sent_at  DATETIME NULL,
    week_date      DATE NULL,                                 -- collections: the Sunday of that week
    note           VARCHAR(150) NULL,
    created_by     INT(11) NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (record_id),
    UNIQUE KEY uq_fin_week (record_type, church_id, week_date),   -- one collection per church per date
    KEY idx_fin_church (church_id, record_type, status, created_at),
    KEY idx_fin_email (donor_email, created_at),
    CONSTRAINT fk_fin_church   FOREIGN KEY (church_id)     REFERENCES church_info (church_info_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fin_user     FOREIGN KEY (donor_user_id) REFERENCES user (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_fin_reviewer FOREIGN KEY (reviewed_by)   REFERENCES admin (admin_id) ON DELETE SET NULL,
    CONSTRAINT fk_fin_creator  FOREIGN KEY (created_by)    REFERENCES admin (admin_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.20: confession_slot
-- ---------------------------------------------------------------------
CREATE TABLE confession_slot (
    slot_id      INT(11) NOT NULL AUTO_INCREMENT,
    church_id    INT(11) NOT NULL,
    slot_date    DATE NOT NULL,
    slot_time    TIME NOT NULL,
    location     VARCHAR(255) NULL,
    max_bookings INT(11) NOT NULL DEFAULT 1,
    PRIMARY KEY (slot_id),
    UNIQUE KEY uq_slot (church_id, slot_date, slot_time),
    CONSTRAINT fk_confslot_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.21: events (Church Calendar)
-- ---------------------------------------------------------------------
CREATE TABLE events (
    event_id              INT(11) NOT NULL AUTO_INCREMENT,
    church_id             INT(11) NOT NULL,
    title                 VARCHAR(150) NOT NULL,
    category              ENUM('mass', 'event', 'other') NOT NULL DEFAULT 'event',
    event_type            VARCHAR(50) NOT NULL DEFAULT 'Event',   -- Mass, Adoration, Meeting, Practice ...
    event_date            DATE NOT NULL,                     -- the date, or the first date when it repeats
    start_time            TIME NULL,
    end_time              TIME NULL,
    is_all_day            TINYINT(1) NOT NULL DEFAULT 0,
    location              VARCHAR(150) NULL,
    description           TEXT NULL,
    repeat_weekly         TINYINT(1) NOT NULL DEFAULT 0,
    repeat_until          DATE NULL,
    registration_required TINYINT(1) NOT NULL DEFAULT 0,
    capacity              INT(10) UNSIGNED NULL,             -- empty = unlimited
    created_by            INT(11) NULL,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id),
    KEY idx_event_church_date (church_id, event_date),
    CONSTRAINT fk_event_church FOREIGN KEY (church_id)  REFERENCES church_info (church_info_id) ON DELETE CASCADE,
    CONSTRAINT fk_event_admin  FOREIGN KEY (created_by) REFERENCES admin (admin_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.22: event_registrations
-- ---------------------------------------------------------------------
CREATE TABLE event_registrations (
    registration_id INT(11) NOT NULL AUTO_INCREMENT,
    event_id        INT(11) NOT NULL,
    user_id         INT(11) NULL,
    name            VARCHAR(100) NOT NULL,
    email           VARCHAR(100) NULL,
    phone           VARCHAR(30) NULL,
    people          TINYINT(3) UNSIGNED NOT NULL DEFAULT 1,
    details         TEXT NULL,                               -- JSON: type, parish_id, participants[], questions ...
    pass_code       CHAR(12) NULL,                           -- secret code on the admission pass (QR)
    reminded_at     DATETIME NULL,
    checked_in_at   DATETIME NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (registration_id),
    UNIQUE KEY uq_event_email (event_id, email),
    UNIQUE KEY uq_reg_pass (pass_code),
    CONSTRAINT fk_reg_event FOREIGN KEY (event_id) REFERENCES events (event_id) ON DELETE CASCADE,
    CONSTRAINT fk_reg_user  FOREIGN KEY (user_id)  REFERENCES user (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.23: newsletter_subscribers ("Stay Updated")
-- ---------------------------------------------------------------------
CREATE TABLE newsletter_subscribers (
    subscriber_id INT(11) NOT NULL AUTO_INCREMENT,
    email         VARCHAR(100) NOT NULL,
    church_id     INT(11) NOT NULL,
    unsub_token   VARCHAR(64) NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (subscriber_id),
    UNIQUE KEY uq_subscriber (email, church_id),
    UNIQUE KEY uq_unsub_token (unsub_token),
    CONSTRAINT fk_sub_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.24: pastoral_requests
-- ---------------------------------------------------------------------
CREATE TABLE pastoral_requests (
    request_id   INT(11) NOT NULL AUTO_INCREMENT,
    user_id      INT(11) NOT NULL,
    church_id    INT(11) NOT NULL,                           -- always the parishioner's home parish
    service      VARCHAR(50) NOT NULL,                       -- mass_intention, prayer, counselling, sick_visit ...
    details      JSON NULL,
    files        JSON NULL,
    submitted_at DATETIME NULL,
    status       ENUM('draft', 'submitted', 'review', 'given', 'declined') NOT NULL DEFAULT 'draft',
    admin_note   VARCHAR(255) NULL,
    reviewed_by  INT(11) NULL,
    reviewed_at  DATETIME NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id),
    KEY idx_pcreq_user (user_id),
    KEY idx_pcreq_church (church_id, status),
    CONSTRAINT fk_pcreq_user   FOREIGN KEY (user_id)   REFERENCES user (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_pcreq_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.25: pastoral_services
-- ---------------------------------------------------------------------
CREATE TABLE pastoral_services (
    service_id  INT(11) NOT NULL AUTO_INCREMENT,
    church_id   INT(11) NOT NULL,
    service_key VARCHAR(30) NOT NULL,                        -- a standard form, or c_<random> for one the church added
    title       VARCHAR(60) NOT NULL,
    description VARCHAR(255) NOT NULL,
    photo       VARCHAR(100) NULL,
    is_open     TINYINT(1) NOT NULL DEFAULT 1,
    sort_order  SMALLINT(6) NOT NULL DEFAULT 0,
    deleted_at  DATETIME NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (service_id),
    UNIQUE KEY uq_church_service (church_id, service_key),
    CONSTRAINT fk_pcsvc_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.26: sacrament_applications
-- ---------------------------------------------------------------------
CREATE TABLE sacrament_applications (
    application_id INT(11) NOT NULL AUTO_INCREMENT,
    user_id        INT(11) NOT NULL,
    church_id      INT(11) NOT NULL,
    sacrament      VARCHAR(50) NOT NULL,                     -- baptism, confession, eucharist, anointing ...
    status         ENUM('draft', 'submitted', 'verifying', 'review', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'draft',
    details        JSON NULL,
    files          JSON NULL,
    admin_note     VARCHAR(255) NULL,
    submitted_at   DATETIME NULL,
    reviewed_by    INT(11) NULL,
    reviewed_at    DATETIME NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (application_id),
    KEY idx_sacapp_user (user_id),
    KEY idx_sacapp_church (church_id, status),
    CONSTRAINT fk_sacapp_user   FOREIGN KEY (user_id)   REFERENCES user (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_sacapp_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.27: sacrament_schedules (notes beside each sacrament form; composite key church + sacrament)
-- ---------------------------------------------------------------------
CREATE TABLE sacrament_schedules (
    church_id   INT(11) NOT NULL,
    sacrament   VARCHAR(50) NOT NULL,
    line_date   DATE NULL,                                   -- date of the sacrament session
    line_brief  VARCHAR(255) NULL,                           -- short note, e.g. the godparent briefing
    line_close  VARCHAR(255) NULL,                           -- registration deadline, or (Anointing) the emergency number
    notes       TEXT NULL,
    apply_until DATE NULL,                                   -- applications close by themselves after this day
    is_open     TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (church_id, sacrament),
    CONSTRAINT fk_sacsch_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.28: church_gallery
-- ---------------------------------------------------------------------
CREATE TABLE church_gallery (
    photo_id   INT(11) NOT NULL AUTO_INCREMENT,
    church_id  INT(11) NOT NULL,
    photo_file VARCHAR(100) NOT NULL,                        -- inside uploads/church_gallery/
    caption    VARCHAR(120) NULL,
    sort_order INT(11) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (photo_id),
    KEY idx_church_gallery_church (church_id),
    CONSTRAINT fk_church_gallery_church FOREIGN KEY (church_id) REFERENCES church_info (church_info_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.29: catechesis_teachers
-- ---------------------------------------------------------------------
CREATE TABLE catechesis_teachers (
    teacher_id            INT(11) NOT NULL AUTO_INCREMENT,
    program_id            INT(11) NOT NULL,
    user_id               INT(11) NOT NULL,
    role_label            ENUM('teacher', 'catechist', 'facilitator') NOT NULL DEFAULT 'teacher',
    can_manage_attendance TINYINT(1) NOT NULL DEFAULT 1,
    can_manage_sessions   TINYINT(1) NOT NULL DEFAULT 1,
    can_update_progress   TINYINT(1) NOT NULL DEFAULT 0,
    can_manage_lessons    TINYINT(1) NOT NULL DEFAULT 1,
    assigned_by           INT(11) NULL,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    revoked_at            DATETIME NULL,                     -- NULL = assignment active
    revoked_by            INT(11) NULL,
    PRIMARY KEY (teacher_id),
    UNIQUE KEY uq_cat_teacher (program_id, user_id),
    KEY idx_cat_teacher_user (user_id, revoked_at),
    CONSTRAINT fk_catteach_program  FOREIGN KEY (program_id)  REFERENCES catechesis_programs (program_id) ON DELETE CASCADE,
    CONSTRAINT fk_catteach_user     FOREIGN KEY (user_id)     REFERENCES user (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_catteach_assigned FOREIGN KEY (assigned_by) REFERENCES admin (admin_id) ON DELETE SET NULL,
    CONSTRAINT fk_catteach_revoked  FOREIGN KEY (revoked_by)  REFERENCES admin (admin_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.30: catechesis_lessons
-- ---------------------------------------------------------------------
CREATE TABLE catechesis_lessons (
    lesson_id       INT(11) NOT NULL AUTO_INCREMENT,
    program_id      INT(11) NOT NULL,
    position        SMALLINT(5) NOT NULL DEFAULT 0,
    title           VARCHAR(150) NOT NULL,
    summary         VARCHAR(300) NULL,
    body            MEDIUMTEXT NULL,
    video_url       VARCHAR(300) NULL,
    file            VARCHAR(60) NULL,                        -- handout inside uploads/catechesis_lessons/ (private)
    file_name       VARCHAR(150) NULL,
    is_published    TINYINT(1) NOT NULL DEFAULT 1,
    created_by_type ENUM('admin', 'user') NULL,
    created_by_id   INT(11) NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (lesson_id),
    KEY idx_catles_program (program_id, position),
    CONSTRAINT fk_catles_program FOREIGN KEY (program_id) REFERENCES catechesis_programs (program_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.31: catechesis_lesson_progress
-- ---------------------------------------------------------------------
CREATE TABLE catechesis_lesson_progress (
    enrolment_id INT(11) NOT NULL,
    lesson_id    INT(11) NOT NULL,
    completed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (enrolment_id, lesson_id),
    KEY idx_catlp_lesson (lesson_id),
    CONSTRAINT fk_catlp_enrolment FOREIGN KEY (enrolment_id) REFERENCES catechesis_enrolments (enrolment_id) ON DELETE CASCADE,
    CONSTRAINT fk_catlp_lesson    FOREIGN KEY (lesson_id)    REFERENCES catechesis_lessons (lesson_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.32: event_organizers
-- ---------------------------------------------------------------------
CREATE TABLE event_organizers (
    organizer_id INT(11) NOT NULL AUTO_INCREMENT,
    event_id     INT(11) NOT NULL,
    user_id      INT(11) NOT NULL,
    assigned_by  INT(11) NULL,
    assigned_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_by   INT(11) NULL,
    revoked_at   DATETIME NULL,                              -- NULL = access is active
    PRIMARY KEY (organizer_id),
    UNIQUE KEY uq_event_organizer (event_id, user_id),
    KEY idx_organizer_user (user_id, revoked_at),
    CONSTRAINT fk_org_event    FOREIGN KEY (event_id)    REFERENCES events (event_id) ON DELETE CASCADE,
    CONSTRAINT fk_org_user     FOREIGN KEY (user_id)     REFERENCES user (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_org_assigned FOREIGN KEY (assigned_by) REFERENCES admin (admin_id) ON DELETE SET NULL,
    CONSTRAINT fk_org_revoked  FOREIGN KEY (revoked_by)  REFERENCES admin (admin_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.33: event_chat_messages
-- ---------------------------------------------------------------------
CREATE TABLE event_chat_messages (
    message_id      INT(11) NOT NULL AUTO_INCREMENT,
    event_id        INT(11) NOT NULL,
    author_type     ENUM('user', 'admin') NOT NULL,
    author_id       INT(11) NOT NULL,
    author_name     VARCHAR(100) NOT NULL,
    body            VARCHAR(1000) NOT NULL,
    media_file      VARCHAR(80) NULL,
    media_kind      ENUM('image', 'video') NULL,
    media_mime      VARCHAR(40) NULL,
    media_size      INT(10) UNSIGNED NULL,
    media_w         SMALLINT(5) UNSIGNED NULL,
    media_h         SMALLINT(5) UNSIGNED NULL,
    is_announcement TINYINT(1) NOT NULL DEFAULT 0,
    hidden_at       DATETIME NULL,
    hidden_by_type  ENUM('user', 'admin') NULL,
    hidden_by_id    INT(11) NULL,
    pinned_at       DATETIME NULL,
    pinned_by       INT(11) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (message_id),
    KEY idx_chat_event (event_id, message_id),
    KEY idx_chat_author (author_type, author_id, created_at),
    KEY idx_chat_pinned (event_id, pinned_at),
    CONSTRAINT fk_chat_event FOREIGN KEY (event_id) REFERENCES events (event_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.34: priest_assignments
-- ---------------------------------------------------------------------
CREATE TABLE priest_assignments (
    assignment_id INT(11) NOT NULL AUTO_INCREMENT,
    church_id     INT(11) NOT NULL,
    kind          ENUM('request') NOT NULL DEFAULT 'request',
    request_id    INT(11) NULL,
    priest_id     INT(11) NULL,
    service       VARCHAR(30) NOT NULL,
    starts_at     DATETIME NOT NULL,
    ends_at       DATETIME NOT NULL,
    lat           DECIMAL(10,7) NULL,
    lng           DECIMAL(10,7) NULL,
    status        ENUM('proposed', 'accepted', 'needs_reassignment', 'completed', 'cancelled') NOT NULL DEFAULT 'proposed',
    flag_reason   ENUM('declined', 'leave') NULL,
    flagged_at    DATETIME NULL,
    confirmed_via ENUM('priest', 'whatsapp') NULL,
    confirmed_by  INT(11) NULL,
    confirmed_at  DATETIME NULL,
    response_note VARCHAR(255) NULL,
    completed_at  DATETIME NULL,
    created_by    INT(11) NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    reply_token   CHAR(64) NULL,                             -- WhatsApp answer link
    reply_expires DATETIME NULL,
    PRIMARY KEY (assignment_id),
    UNIQUE KEY uq_assign_request (request_id),
    UNIQUE KEY uq_reply_token (reply_token),
    KEY idx_assign_priest (priest_id, starts_at),
    KEY idx_assign_church (church_id, status, starts_at),
    CONSTRAINT fk_assign_church  FOREIGN KEY (church_id)  REFERENCES church_info (church_info_id) ON DELETE CASCADE,
    CONSTRAINT fk_assign_request FOREIGN KEY (request_id) REFERENCES pastoral_requests (request_id) ON DELETE CASCADE,
    CONSTRAINT fk_assign_priest  FOREIGN KEY (priest_id)  REFERENCES church_priests (priest_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Table 4.35: priest_leave
-- ---------------------------------------------------------------------
CREATE TABLE priest_leave (
    leave_id   INT(11) NOT NULL AUTO_INCREMENT,
    priest_id  INT(11) NOT NULL,
    starts_at  DATETIME NOT NULL,
    ends_at    DATETIME NOT NULL,
    reason     VARCHAR(150) NULL,
    created_by INT(11) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (leave_id),
    KEY idx_leave_priest (priest_id, starts_at),
    CONSTRAINT fk_pleave_priest FOREIGN KEY (priest_id)  REFERENCES church_priests (priest_id) ON DELETE CASCADE,
    CONSTRAINT fk_pleave_admin  FOREIGN KEY (created_by) REFERENCES admin (admin_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- =====================================================================
-- SEED DATA
-- Passwords below are real bcrypt hashes of "Password123!" generated with PHP's password_hash(), so you can log in
-- straight away. CHANGE/remove these before going live.
-- =====================================================================

-- 1 Super Admin (church_id left NULL: manages the whole Archdiocese, not one church)
INSERT INTO admin (admin_name, admin_email, admin_password, admin_role, church_id)
VALUES ('System Super Admin', 'superadmin@akk.org', '$2y$10$UwZarrCQZMtfcOewuvZOju2jCrIQdi.GglqJVigLpGvcVdhY9ftyy', 'super_admin', NULL);

-- 2 sample churches, created/owned by the Super Admin (admin_id = 1)
INSERT INTO church_info (admin_id, church_name, church_location, church_address, church_contact_details, church_email, church_website, church_facebook, church_office_hours, church_priest, church_priest_title, church_photo)
VALUES
(1, 'Sacred Heart Cathedral', 'Kota Kinabalu', '14B, Jalan Tunku Abdul Rahman, 88000 Kota Kinabalu, Sabah, Malaysia', '+60 88-223 222', 'office@shckk.org', 'www.shckk.org', 'facebook.com/sacredheartcathedralkk', 'Mon - Fri: 8:30 AM - 4:30 PM\nSat: 8:30 AM - 12:30 PM\nSun: Closed', 'Rev. Msgr. Nicholas Huang', 'Rector', 'sacred-heart-cathedral.jpg'),
(1, 'St Simon Church',         'Likas',         NULL, '088-654321', NULL, NULL, NULL, 'Mon-Fri 9am-5pm', 'Fr. Peter Lim', NULL, NULL);

-- The other 21 parishes shown on the public Directory page (church_location = town).
INSERT INTO church_info (admin_id, church_name, church_location) VALUES
(1, 'St Paul Church', 'Dontozidon'),
(1, 'St Catherine Church', 'Inanam'),
(1, 'Good Shepherd Church', 'Manggatal'),
(1, 'Holy Family Church', 'Telipok'),
(1, 'St Thomas Church', 'Kepayan'),
(1, 'Stella Maris Church', 'Tanjung Aru'),
(1, 'Sacred Heart Church', 'Inobong'),
(1, 'St Augustine Church', 'Kinarut'),
(1, 'St Michael Church', 'Penampang'),
(1, 'Holy Rosary Church', 'Limbahau'),
(1, 'St Joseph Church', 'Papar'),
(1, 'Church of Mary Immaculate', 'Bukit Padang'),
(1, 'St Pius X Church', 'Bundu Tuhan'),
(1, 'St Joseph Husband of Mary Church', 'Kiulu'),
(1, 'St Edmund Church', 'Kota Belud'),
(1, 'St Theresa Church', 'Kota Marudu'),
(1, 'St Peter Church', 'Kudat'),
(1, 'Blessed Sacrament Church', 'Labuan'),
(1, 'St Peter Claver Church', 'Ranau'),
(1, 'Holy Nativity Church', 'Terawi'),
(1, 'St John Church', 'Tuaran');

-- 2 Church Admin accounts, one per church, so registration has churches to list
INSERT INTO admin (admin_name, admin_email, admin_password, admin_role, church_id)
VALUES
('Sacred Heart Admin', 'admin.sacredheart@akk.org', '$2y$10$UwZarrCQZMtfcOewuvZOju2jCrIQdi.GglqJVigLpGvcVdhY9ftyy', 'church_admin', 1),
('St. Simon Admin',    'admin.stsimon@akk.org',     '$2y$10$UwZarrCQZMtfcOewuvZOju2jCrIQdi.GglqJVigLpGvcVdhY9ftyy', 'church_admin', 2);

-- 1 demo Public User (home parish = Sacred Heart Cathedral) for the login page's demo buttons
INSERT INTO user (admin_id, church_id, user_name, user_email, user_password, user_phone, user_verified)
VALUES (2, 1, 'Abigail Robert', 'demo.user@example.com', '$2y$10$UwZarrCQZMtfcOewuvZOju2jCrIQdi.GglqJVigLpGvcVdhY9ftyy', '+60 12-345 6789', 1);

-- ---------------------------------------------------------------------
-- Real parish details (source: catholicadkk.org/parishes, Sept 2026). Unlisted details stay empty.
-- ---------------------------------------------------------------------
UPDATE church_info SET church_priest='Fr Thomas Madanan', church_priest_title='Parish Priest', church_contact_details='087-424285',
  church_address='Jalan OKK Abdullah, P.O. Box 38, 87008 Labuan FT'
 WHERE church_name='Blessed Sacrament Church';

UPDATE church_info SET church_priest='Msgr Nicholas Stephen', church_priest_title='Parish Priest', church_contact_details='088-244345',
  church_address='Jalan Kolam, Bukit Padang, P.O. Box 21283, 88770 Luyang, Kota Kinabalu, Sabah', church_website='https://www.cmikk.org/'
 WHERE church_name='Church of Mary Immaculate';

UPDATE church_info SET church_priest='Fr David Sham', church_priest_title='Parish Priest'
 WHERE church_name='Good Shepherd Church';

UPDATE church_info SET church_priest='Fr David Sham', church_priest_title='Parish Priest', church_contact_details='088-491681',
  church_address='Jalan Tuaran, P.O. Box 10975, 88810 Kota Kinabalu, Sabah'
 WHERE church_name='Holy Family Church';

UPDATE church_info SET church_priest='Fr Thomas Yip', church_priest_title='Parish Priest', church_contact_details='088-761495',
  church_address='P.O. Box 218, 89507 Penampang, Sabah', church_email='hnctterawi@yahoo.com',
  church_website='https://hnctterawi.blogspot.com/p/about-us.html'
 WHERE church_name='Holy Nativity Church';

UPDATE church_info SET church_priest='Msgr Nicholas Stephen', church_priest_title='Parish Priest', church_contact_details='088-913773',
  church_address='Jalan Lama, P.O. Box 9, 89607 Papar, Sabah', church_email='hrc.limbahau@gmail.com'
 WHERE church_name='Holy Rosary Church';

UPDATE church_info SET church_priest='Fr Sunny Chung', church_priest_title='Parish Priest',
  church_address='P.O. Box 1150, 89507 Penampang, Sabah, Malaysia'
 WHERE church_name='Sacred Heart Church';

UPDATE church_info SET church_website='https://www.staugustineparishkinarut.com/'
 WHERE church_name='St Augustine Church';

UPDATE church_info SET church_priest='Fr David Sham', church_priest_title='Parish Priest', church_contact_details='088-421293',
  church_address='Jalan Kiansom, WDT 10, 89359 Inanam, Sabah'
 WHERE church_name='St Catherine Church';

UPDATE church_info SET church_priest='Fr Isidore Gondilou', church_priest_title='Parish Priest', church_contact_details='088-976186',
  church_address='Jalan St Edmund, P.O. Box 50, 89157 Kota Belud, Sabah'
 WHERE church_name='St Edmund Church';

UPDATE church_info SET church_priest='Fr Jalius Sading', church_priest_title='Parish Priest', church_contact_details='088-788472',
  church_address='Jalan Tanjong Lubuaya, P.O. Box 8, 89207 Tuaran, Sabah'
 WHERE church_name='St John Church';

UPDATE church_info SET church_priest='Fr Paul Lo', church_priest_title='Parish Priest', church_contact_details='088-913542',
  church_address='Jalan Pos, P.O. Box 1, 89607 Papar, Sabah'
 WHERE church_name='St Joseph Church';

UPDATE church_info SET church_priest='Fr Erik Jerome', church_priest_title='Parish Priest', church_contact_details='088-783996',
  church_address='P.O. Box 160, Pejabat Pos Mini Kiulu, 89250 Kiulu, Sabah'
 WHERE church_name='St Joseph Husband of Mary Church';

UPDATE church_info SET church_priest='Fr Wilfred Atin', church_priest_title='Parish Priest', church_contact_details='088-711009 / 088-715804',
  church_address='Jalan Dakata, P.O. Box 110, 89507 Penampang, Sabah', church_website='https://www.stmichaelparishpenampang.com/'
 WHERE church_name='St Michael Church';

UPDATE church_info SET church_priest='Msgr Nicholas Stephen', church_priest_title='Parish Priest',
  church_address='Mile 4.5, Jalan Penampang Lama, P.O. Box 11580, 88817 Kota Kinabalu, Sabah'
 WHERE church_name='St Paul Church';

UPDATE church_info SET church_priest='Fr Rayner Bisius', church_priest_title='Parish Priest', church_contact_details='088-611271',
  church_address='Jalan Tanjung Kapur, P.O. Box 26, 89057 Kudat, Sabah'
 WHERE church_name='St Peter Church';

UPDATE church_info SET church_priest='Fr Ambrose Atang', church_priest_title='Parish Priest', church_contact_details='088-875250',
  church_address='P.O. Box 312, 89308 Ranau, Sabah'
 WHERE church_name='St Peter Claver Church';

UPDATE church_info SET church_priest='Fr Frederick Raymond', church_priest_title='Parish Priest', church_contact_details='088-889948 / 088-889942',
  church_address='Jalan Bundu Tuhan, P.O. Box 1032, 89308 Ranau, Sabah'
 WHERE church_name='St Pius X Church';

-- St Simon Church: replaces the placeholder sample priest, phone and office hours.
UPDATE church_info SET church_priest='Fr Michael Modoit', church_priest_title='Parish Priest', church_contact_details='088-212713',
  church_address='P.O. Box 45, Likas, Kota Kinabalu, Sabah', church_website='stsimonlikas.wordpress.com', church_office_hours=NULL
 WHERE church_name='St Simon Church';

UPDATE church_info SET church_priest='Fr Rayner Bisius', church_priest_title='Parish Priest', church_contact_details='088-663075',
  church_address='Jalan Tandek, P.O. Box 369, 89107 Kota Marudu, Sabah'
 WHERE church_name='St Theresa Church';

UPDATE church_info SET church_priest='Fr Rhobby Mojolou', church_priest_title='Parish Priest',
  church_address='Gereja St Thomas, 88200 Kepayan, Kota Kinabalu', church_email='st.thomaskepayan@yahoo.com',
  church_website='https://katolikkpynchurch.blogspot.com/'
 WHERE church_name='St Thomas Church';

UPDATE church_info SET church_priest='Fr Rhobby Mojolou', church_priest_title='Parish Priest', church_contact_details='088-254321',
  church_address='Jalan Tanjung Aru, Kg Baru, P.O. Box 10533, 88806 Kota Kinabalu, Sabah', church_website='stellamarisparish.org'
 WHERE church_name='Stella Maris Church';

-- The example announcement from the page design, for Sacred Heart Cathedral.
INSERT INTO announcement_bulletin (church_id, post_type, title, body, category, is_urgent, publish_date)
SELECT c.church_info_id, 'announcement', 'Parish Family Day 2026: Registration Now Open',
       'The annual Parish Family Day will be held on the last Sunday of May. We invite all families to register their participation at the parish office by the end of this week. Volunteers are also needed for various committees.',
       'Liturgical', 1, '2026-04-25'
  FROM church_info c
 WHERE c.church_name = 'Sacred Heart Cathedral';

-- Sacred Heart Cathedral's bank account, as given in the design.
UPDATE church_info SET
    donation_bank_name      = 'Alliance Bank Malaysia Berhad',
    donation_account_name   = 'RTDKK - Sacred Heart Caritas',
    donation_account_number = '101960010200370'
WHERE church_name = 'Sacred Heart Cathedral';

-- The example baptism notes from the design for Sacred Heart Cathedral (edit them to the real dates).
INSERT INTO sacrament_schedules (church_id, sacrament, line_date, line_brief, line_close)
SELECT church_info_id, 'baptism', '2026-05-17', '10 May 2026 (Sun.), 2.00 pm at St. Matthew Room', 'Last date to register is 4 May 2026.'
  FROM church_info WHERE church_name = 'Sacred Heart Cathedral';

-- The three programs from the design for Sacred Heart Cathedral (edit or delete them from Catechesis Management).
INSERT INTO catechesis_programs (church_id, title, category, description, frequency, weekday, start_time, end_time, location, total_sessions, attendance_mode, term_label)
SELECT c.church_info_id, p.title, p.category, p.description, p.frequency, p.weekday, p.start_time, p.end_time, p.location, p.total_sessions, p.attendance_mode, p.term_label
  FROM church_info c
  JOIN (
        SELECT 'Sunday School' AS title, 'Children & Youth' AS category,
               'Foundational religious education for children aged 5-16, following the liturgical year.' AS description,
               'weekly' AS frequency, 0 AS weekday, '08:30:00' AS start_time, '10:00:00' AS end_time, 'Parish Community Hall' AS location, 40 AS total_sessions, 'student_qr' AS attendance_mode, '2026' AS term_label
        UNION ALL SELECT 'RCIA', 'Conversion',
               'Rite of Christian Initiation for Adults. A journey of discovery for those seeking full communion with the Church.',
               'weekly', 2, '19:30:00', '21:00:00', 'Cathedral Meeting Room', 24, 'session_qr', '2026'
        UNION ALL SELECT 'Adult Faith Formation', 'Growth',
               'Monthly seminars and study groups focused on scripture, theology, and the social teachings of the Church.',
               'monthly_last', 6, NULL, NULL, 'Main Auditorium', 12, 'session_qr', '2026'
       ) p
 WHERE c.church_name = 'Sacred Heart Cathedral';

-- Anointing of the Sick: the after-hours emergency number shown beside the form (edit it on Sacrament Forms).
INSERT INTO sacrament_schedules (church_id, sacrament, line_close)
SELECT church_info_id, 'anointing', '+60 88 123 4567'
  FROM church_info WHERE church_name = 'Sacred Heart Cathedral';

-- Each church's parish priest goes into church_priests (Table 4.18), where the Church Information page lists them
-- (several per church, with photos). church_info.church_priest / church_priest_title keep the original text.
INSERT INTO church_priests (church_id, priest_name, priest_title)
SELECT c.church_info_id, c.church_priest, NULLIF(c.church_priest_title, '')
  FROM church_info c
 WHERE c.church_priest IS NOT NULL AND c.church_priest <> '';
