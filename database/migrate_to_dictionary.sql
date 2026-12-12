-- =====================================================================
-- Convert an EXISTING church_management_system database to the 25 tables of the data dictionary
-- (Chapter 4.7, Tables 4.11 - 4.35). The data is kept. Run ONCE, after backing up:
--
--   mysqldump -u root church_management_system > backup.sql
--   mysql -u root < database/migrate_to_dictionary.sql
--
-- (A new installation uses database/schema.sql instead.)
--
-- How it works: the new tables are built in a temporary database (cms_dictionary_tmp) with exactly the definitions of schema.sql,
-- the rows are copied into them, and only when every copy has worked are the old tables dropped and the new ones
-- moved into church_management_system. If any step fails, the old database is left as it was.
--
-- What moves where:
--   announcements + bulletins                       -> announcement_bulletin (post_type; a bulletin's date -> publish_date,
--                                                      a Bulletin Builder snapshot -> body)
--   donations + weekly_collections                  -> financial_records (record_type; donation ids are kept, so the
--                                                      DON- references in emails stay the same; method -> payment_method)
--   catechesis_attendance + catechesis_attendance_log -> catechesis_attendance_records ('attendance' / 'history' rows)
--   confession_slots                                -> confession_slot
--   catechesis_enrolments.partner_name              -> the partner_name in the enrolment's details (JSON)
--   catechesis_enrolments.attendance_undated        -> already included in attendance
--   church_info.church_history_source               -> last line of church_history ("Source: ...")
--   church_info.church_location_verified            -> dropped (a stored map point is used as the church's point)
--   sacrament_schedules.line_date (text -> DATE)    -> Anointing's emergency number moves to line_close; other text that
--                                                      is not a date is kept at the start of line_brief
--   user.verify_expires / verify_attempts           -> dropped (pending verification codes must be sent again)
-- Dropped without a new home (see includes/site_content.php and includes/event_access.php for what replaced them):
--   catechesis_sessions, password_resets, site_stats, site_content, event_chat_reads, event_chat_mutes,
--   priest_locations, priest_assignment_log
-- =====================================================================

DROP DATABASE IF EXISTS cms_dictionary_tmp;
CREATE DATABASE cms_dictionary_tmp DEFAULT CHARACTER SET utf8mb4;
USE cms_dictionary_tmp;

-- ---- 1. The new tables (same definitions as schema.sql) ----------------------------------------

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

-- ---- 2. Copy the data ------------------------------------------------------------------------------------

SET FOREIGN_KEY_CHECKS = 0;

INSERT INTO cms_dictionary_tmp.admin (admin_id, admin_name, admin_address, admin_contact, admin_email, admin_password, admin_role, church_id, created_at, updated_at, admin_photo, invite_token_hash, invite_expires)
SELECT admin_id,
       admin_name,
       admin_address,
       admin_contact,
       admin_email,
       admin_password,
       admin_role,
       church_id,
       created_at,
       updated_at,
       admin_photo,
       invite_token_hash,
       invite_expires
  FROM church_management_system.admin;

INSERT INTO cms_dictionary_tmp.church_info (church_info_id, admin_id, church_name, church_location, church_address, church_lat, church_lng, church_contact_details, church_email, church_website, church_facebook, church_whatsapp, church_office_hours, church_priest, church_priest_title, created_at, updated_at, church_photo, donation_bank_name, donation_account_name, donation_account_number, donation_qr_image, church_virtual_tour, church_history)
SELECT church_info_id,
       admin_id,
       church_name,
       church_location,
       church_address,
       church_lat,
       church_lng,
       church_contact_details,
       church_email,
       church_website,
       church_facebook,
       church_whatsapp,
       church_office_hours,
       church_priest,
       church_priest_title,
       created_at,
       updated_at,
       church_photo,
       donation_bank_name,
       donation_account_name,
       donation_account_number,
       donation_qr_image,
       church_virtual_tour,
       CASE WHEN TRIM(COALESCE(church_history_source, '')) <> ''
            THEN CONCAT(IF(TRIM(COALESCE(church_history, '')) <> '', CONCAT(TRIM(church_history), '\n\n'), ''), 'Source: ', TRIM(church_history_source))
            ELSE NULLIF(TRIM(COALESCE(church_history, '')), '') END
  FROM church_management_system.church_info;

INSERT INTO cms_dictionary_tmp.user (user_id, admin_id, church_id, user_name, user_email, user_password, user_phone, date_of_birth, user_address, user_photo, user_verified, created_at, updated_at, verify_token_hash)
SELECT user_id,
       admin_id,
       church_id,
       user_name,
       user_email,
       user_password,
       user_phone,
       date_of_birth,
       user_address,
       user_photo,
       user_verified,
       created_at,
       updated_at,
       NULL
  FROM church_management_system.user;

INSERT INTO cms_dictionary_tmp.announcement_bulletin (post_id, church_id, post_type, title, body, category, is_urgent, is_pinned, publish_date, expires_date, notified_at, created_by, created_at, updated_at)
SELECT announcement_id,
       church_id,
       'announcement',
       title,
       body,
       category,
       is_urgent,
       is_pinned,
       publish_date,
       expires_date,
       notified_at,
       created_by,
       created_at,
       updated_at
  FROM church_management_system.announcements;

INSERT INTO cms_dictionary_tmp.announcement_bulletin (church_id, post_type, title, body, topic, language, publish_date, file_name, cover_image, created_by, created_at, updated_at)
SELECT church_id,
       'bulletin',
       title,
       content,
       topic,
       language,
       bulletin_date,
       file_name,
       cover_image,
       created_by,
       created_at,
       created_at
  FROM church_management_system.bulletins ORDER BY bulletin_id;

INSERT INTO cms_dictionary_tmp.catechesis_programs (program_id, church_id, title, category, description, photo, frequency, weekday, start_time, end_time, location, total_sessions, attendance_mode, term_label, notes, notes_updated_at, created_at)
SELECT program_id,
       church_id,
       title,
       category,
       description,
       photo,
       frequency,
       weekday,
       start_time,
       end_time,
       location,
       total_sessions,
       attendance_mode,
       term_label,
       notes,
       notes_updated_at,
       created_at
  FROM church_management_system.catechesis_programs;

INSERT INTO cms_dictionary_tmp.catechesis_enrolments (enrolment_id, program_id, user_id, church_id, status, attendance, joined_at, created_at, updated_at, qr_token, details, files)
SELECT enrolment_id,
       program_id,
       user_id,
       church_id,
       status,
       attendance,
       joined_at,
       created_at,
       updated_at,
       qr_token,
       CASE WHEN TRIM(COALESCE(partner_name, '')) <> ''
            THEN JSON_SET(COALESCE(NULLIF(details, ''), '{}'), '$.partner_name', TRIM(partner_name))
            ELSE NULLIF(details, '') END,
       NULLIF(files, '')
  FROM church_management_system.catechesis_enrolments;

INSERT INTO cms_dictionary_tmp.catechesis_attendance_records (record_type, enrolment_id, session_date, person, status, method, actor_type, actor_id, created_at, updated_at)
SELECT 'attendance',
       enrolment_id,
       session_date,
       person,
       status,
       method,
       marked_by_type,
       marked_by,
       created_at,
       updated_at
  FROM church_management_system.catechesis_attendance ORDER BY attendance_id;

INSERT INTO cms_dictionary_tmp.catechesis_attendance_records (record_type, enrolment_id, session_date, person, old_status, new_status, method, actor_type, actor_id, created_at, updated_at)
SELECT 'history',
       enrolment_id,
       session_date,
       person,
       old_status,
       new_status,
       method,
       actor_type,
       actor_id,
       created_at,
       created_at
  FROM church_management_system.catechesis_attendance_log ORDER BY log_id;

INSERT INTO cms_dictionary_tmp.church_priests (priest_id, church_id, user_id, priest_name, priest_title, priest_whatsapp, priest_photo, priest_dob, priest_ordained, priest_details, sort_order, is_active, created_at, updated_at)
SELECT priest_id,
       church_id,
       user_id,
       priest_name,
       priest_title,
       priest_whatsapp,
       priest_photo,
       priest_dob,
       priest_ordained,
       priest_details,
       sort_order,
       is_active,
       created_at,
       updated_at
  FROM church_management_system.church_priests;

INSERT INTO cms_dictionary_tmp.financial_records (record_id, record_type, church_id, donor_user_id, donor_name, donor_phone, donor_email, purpose, message, amount, payment_method, receipt_file, status, reject_reason, reviewed_by, reviewed_at, email_sent_at, created_at, updated_at)
SELECT donation_id,
       'donation',
       church_id,
       donor_user_id,
       donor_name,
       donor_phone,
       donor_email,
       purpose,
       message,
       amount,
       method,
       receipt_file,
       status,
       reject_reason,
       reviewed_by,
       reviewed_at,
       email_sent_at,
       created_at,
       COALESCE(reviewed_at, created_at)
  FROM church_management_system.donations;

INSERT INTO cms_dictionary_tmp.financial_records (record_type, church_id, amount, status, week_date, note, created_by, created_at, updated_at)
SELECT 'collection',
       church_id,
       amount,
       'approved',
       week_date,
       note,
       created_by,
       created_at,
       updated_at
  FROM church_management_system.weekly_collections ORDER BY collection_id;

INSERT INTO cms_dictionary_tmp.confession_slot (slot_id, church_id, slot_date, slot_time, location, max_bookings)
SELECT slot_id,
       church_id,
       slot_date,
       slot_time,
       location,
       max_bookings
  FROM church_management_system.confession_slots;

INSERT INTO cms_dictionary_tmp.events (event_id, church_id, title, category, event_type, event_date, start_time, end_time, is_all_day, location, description, repeat_weekly, repeat_until, registration_required, capacity, created_by, created_at, updated_at)
SELECT event_id,
       church_id,
       title,
       category,
       event_type,
       event_date,
       start_time,
       end_time,
       is_all_day,
       location,
       description,
       repeat_weekly,
       repeat_until,
       registration_required,
       capacity,
       created_by,
       created_at,
       updated_at
  FROM church_management_system.events;

INSERT INTO cms_dictionary_tmp.event_registrations (registration_id, event_id, user_id, name, email, phone, people, details, pass_code, reminded_at, checked_in_at, created_at)
SELECT registration_id,
       event_id,
       user_id,
       name,
       email,
       phone,
       people,
       details,
       pass_code,
       reminded_at,
       checked_in_at,
       created_at
  FROM church_management_system.event_registrations;

INSERT INTO cms_dictionary_tmp.newsletter_subscribers (subscriber_id, email, church_id, unsub_token, created_at)
SELECT subscriber_id,
       email,
       church_id,
       unsub_token,
       created_at
  FROM church_management_system.newsletter_subscribers;

INSERT INTO cms_dictionary_tmp.pastoral_requests (request_id, user_id, church_id, service, submitted_at, status, admin_note, reviewed_by, reviewed_at, created_at, updated_at, details, files)
SELECT request_id,
       user_id,
       church_id,
       service,
       submitted_at,
       status,
       admin_note,
       reviewed_by,
       reviewed_at,
       created_at,
       updated_at,
       NULLIF(details, ''),
       NULLIF(files, '')
  FROM church_management_system.pastoral_requests;

INSERT INTO cms_dictionary_tmp.pastoral_services (service_id, church_id, service_key, title, description, photo, is_open, sort_order, deleted_at, created_at, updated_at)
SELECT service_id,
       church_id,
       service_key,
       title,
       description,
       photo,
       is_open,
       sort_order,
       deleted_at,
       created_at,
       updated_at
  FROM church_management_system.pastoral_services;

INSERT INTO cms_dictionary_tmp.sacrament_applications (application_id, user_id, church_id, sacrament, status, admin_note, submitted_at, reviewed_by, reviewed_at, created_at, updated_at, details, files)
SELECT application_id,
       user_id,
       church_id,
       sacrament,
       status,
       admin_note,
       submitted_at,
       reviewed_by,
       reviewed_at,
       created_at,
       updated_at,
       NULLIF(details, ''),
       NULLIF(files, '')
  FROM church_management_system.sacrament_applications;

INSERT INTO cms_dictionary_tmp.sacrament_schedules (church_id, sacrament, notes, apply_until, is_open, line_date, line_brief, line_close)
SELECT church_id,
       sacrament,
       notes,
       apply_until,
       is_open,
       CASE WHEN sacrament <> 'anointing' AND line_date REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN line_date END,
       CASE WHEN sacrament <> 'anointing' AND TRIM(COALESCE(line_date, '')) <> '' AND NOT (line_date REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}$')
                             THEN LEFT(CONCAT_WS(' · ', TRIM(line_date), NULLIF(line_brief, '')), 255) ELSE line_brief END,
       CASE WHEN sacrament = 'anointing' THEN COALESCE(NULLIF(TRIM(line_date), ''), line_close) ELSE line_close END
  FROM church_management_system.sacrament_schedules;

INSERT INTO cms_dictionary_tmp.church_gallery (photo_id, church_id, photo_file, caption, sort_order, created_at)
SELECT photo_id,
       church_id,
       photo_file,
       caption,
       sort_order,
       created_at
  FROM church_management_system.church_gallery;

INSERT INTO cms_dictionary_tmp.catechesis_teachers (teacher_id, program_id, user_id, role_label, can_manage_attendance, can_manage_sessions, can_update_progress, can_manage_lessons, assigned_by, created_at, updated_at, revoked_at, revoked_by)
SELECT teacher_id,
       program_id,
       user_id,
       role_label,
       can_manage_attendance,
       can_manage_sessions,
       can_update_progress,
       can_manage_lessons,
       assigned_by,
       created_at,
       updated_at,
       revoked_at,
       revoked_by
  FROM church_management_system.catechesis_teachers;

INSERT INTO cms_dictionary_tmp.catechesis_lessons (lesson_id, program_id, position, title, summary, body, video_url, file, file_name, is_published, created_by_type, created_by_id, created_at, updated_at)
SELECT lesson_id,
       program_id,
       position,
       title,
       summary,
       body,
       video_url,
       file,
       file_name,
       is_published,
       created_by_type,
       created_by_id,
       created_at,
       updated_at
  FROM church_management_system.catechesis_lessons;

INSERT INTO cms_dictionary_tmp.catechesis_lesson_progress (enrolment_id, lesson_id, completed_at)
SELECT enrolment_id,
       lesson_id,
       completed_at
  FROM church_management_system.catechesis_lesson_progress;

INSERT INTO cms_dictionary_tmp.event_organizers (organizer_id, event_id, user_id, assigned_by, assigned_at, revoked_by, revoked_at)
SELECT organizer_id,
       event_id,
       user_id,
       assigned_by,
       assigned_at,
       revoked_by,
       revoked_at
  FROM church_management_system.event_organizers;

INSERT INTO cms_dictionary_tmp.event_chat_messages (message_id, event_id, author_type, author_id, author_name, body, media_file, media_kind, media_mime, media_size, media_w, media_h, is_announcement, hidden_at, hidden_by_type, hidden_by_id, pinned_at, pinned_by, created_at, updated_at)
SELECT message_id,
       event_id,
       author_type,
       author_id,
       author_name,
       body,
       media_file,
       media_kind,
       media_mime,
       media_size,
       media_w,
       media_h,
       is_announcement,
       hidden_at,
       hidden_by_type,
       hidden_by_id,
       pinned_at,
       pinned_by,
       created_at,
       updated_at
  FROM church_management_system.event_chat_messages;

INSERT INTO cms_dictionary_tmp.priest_assignments (assignment_id, church_id, kind, request_id, priest_id, service, starts_at, ends_at, lat, lng, status, flag_reason, flagged_at, confirmed_via, confirmed_by, confirmed_at, response_note, completed_at, created_by, created_at, updated_at, reply_token, reply_expires)
SELECT assignment_id,
       church_id,
       kind,
       request_id,
       priest_id,
       service,
       starts_at,
       ends_at,
       lat,
       lng,
       status,
       flag_reason,
       flagged_at,
       confirmed_via,
       confirmed_by,
       confirmed_at,
       response_note,
       completed_at,
       created_by,
       created_at,
       updated_at,
       reply_token,
       reply_expires
  FROM church_management_system.priest_assignments;

INSERT INTO cms_dictionary_tmp.priest_leave (leave_id, priest_id, starts_at, ends_at, reason, created_by, created_at)
SELECT leave_id,
       priest_id,
       starts_at,
       ends_at,
       reason,
       created_by,
       created_at
  FROM church_management_system.priest_leave;

-- ---- 3. Swap: drop the old tables, move the new ones in ---------------------------------------------

DROP TABLE IF EXISTS
    church_management_system.admin,
    church_management_system.announcements,
    church_management_system.bulletins,
    church_management_system.catechesis_attendance,
    church_management_system.catechesis_attendance_log,
    church_management_system.catechesis_enrolments,
    church_management_system.catechesis_lessons,
    church_management_system.catechesis_lesson_progress,
    church_management_system.catechesis_programs,
    church_management_system.catechesis_sessions,
    church_management_system.catechesis_teachers,
    church_management_system.church_gallery,
    church_management_system.church_info,
    church_management_system.church_priests,
    church_management_system.confession_slots,
    church_management_system.donations,
    church_management_system.events,
    church_management_system.event_chat_messages,
    church_management_system.event_chat_mutes,
    church_management_system.event_chat_reads,
    church_management_system.event_organizers,
    church_management_system.event_registrations,
    church_management_system.newsletter_subscribers,
    church_management_system.password_resets,
    church_management_system.pastoral_requests,
    church_management_system.pastoral_services,
    church_management_system.priest_assignments,
    church_management_system.priest_assignment_log,
    church_management_system.priest_leave,
    church_management_system.priest_locations,
    church_management_system.sacrament_applications,
    church_management_system.sacrament_schedules,
    church_management_system.site_content,
    church_management_system.site_stats,
    church_management_system.user,
    church_management_system.weekly_collections;

RENAME TABLE
    cms_dictionary_tmp.admin TO church_management_system.admin,
    cms_dictionary_tmp.church_info TO church_management_system.church_info,
    cms_dictionary_tmp.user TO church_management_system.user,
    cms_dictionary_tmp.announcement_bulletin TO church_management_system.announcement_bulletin,
    cms_dictionary_tmp.catechesis_programs TO church_management_system.catechesis_programs,
    cms_dictionary_tmp.catechesis_enrolments TO church_management_system.catechesis_enrolments,
    cms_dictionary_tmp.catechesis_attendance_records TO church_management_system.catechesis_attendance_records,
    cms_dictionary_tmp.church_priests TO church_management_system.church_priests,
    cms_dictionary_tmp.financial_records TO church_management_system.financial_records,
    cms_dictionary_tmp.confession_slot TO church_management_system.confession_slot,
    cms_dictionary_tmp.events TO church_management_system.events,
    cms_dictionary_tmp.event_registrations TO church_management_system.event_registrations,
    cms_dictionary_tmp.newsletter_subscribers TO church_management_system.newsletter_subscribers,
    cms_dictionary_tmp.pastoral_requests TO church_management_system.pastoral_requests,
    cms_dictionary_tmp.pastoral_services TO church_management_system.pastoral_services,
    cms_dictionary_tmp.sacrament_applications TO church_management_system.sacrament_applications,
    cms_dictionary_tmp.sacrament_schedules TO church_management_system.sacrament_schedules,
    cms_dictionary_tmp.church_gallery TO church_management_system.church_gallery,
    cms_dictionary_tmp.catechesis_teachers TO church_management_system.catechesis_teachers,
    cms_dictionary_tmp.catechesis_lessons TO church_management_system.catechesis_lessons,
    cms_dictionary_tmp.catechesis_lesson_progress TO church_management_system.catechesis_lesson_progress,
    cms_dictionary_tmp.event_organizers TO church_management_system.event_organizers,
    cms_dictionary_tmp.event_chat_messages TO church_management_system.event_chat_messages,
    cms_dictionary_tmp.priest_assignments TO church_management_system.priest_assignments,
    cms_dictionary_tmp.priest_leave TO church_management_system.priest_leave;

DROP DATABASE cms_dictionary_tmp;
SET FOREIGN_KEY_CHECKS = 1;
USE church_management_system;
