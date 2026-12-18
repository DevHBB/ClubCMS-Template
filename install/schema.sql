-- ============================================================
-- ClubCMS - Schéma de base de données COMPLET
-- Compatible : MySQL 5.7+ / MariaDB 10.3+
-- ============================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ── Configuration ────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_config` (
  `key`        varchar(100) NOT NULL,
  `value`      text,
  `group`      varchar(50) DEFAULT 'general',
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Utilisateurs ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_users` (
  `id`                       int(11) NOT NULL AUTO_INCREMENT,
  `email`                    varchar(191) NOT NULL,
  `password`                 varchar(255) NOT NULL,
  `role`                     varchar(20) NOT NULL DEFAULT 'member',
  `admin_perms`              text DEFAULT NULL,
  `public_profile`           tinyint(1) NOT NULL DEFAULT 1,
  `allow_pm`                 tinyint(1) NOT NULL DEFAULT 1,
  `public_fields`            text DEFAULT NULL,
  `bio`                      varchar(300) DEFAULT NULL,
  `chat_seen_id`             int NOT NULL DEFAULT 0,
  `status`                   enum('pending','active','suspended','banned') NOT NULL DEFAULT 'pending',
  `firstname`                varchar(100) DEFAULT NULL,
  `lastname`                 varchar(100) DEFAULT NULL,
  `phone`                    varchar(30) DEFAULT NULL,
  `birthdate`                date DEFAULT NULL,
  `avatar`                   varchar(255) DEFAULT NULL,
  `address`                  text DEFAULT NULL,
  `city`                     varchar(100) DEFAULT NULL,
  `zip`                      varchar(20) DEFAULT NULL,
  `country`                  varchar(100) DEFAULT 'France',
  `license_number`           varchar(100) DEFAULT NULL,
  `license_file`             varchar(255) DEFAULT NULL,
  `license_expiry`           date DEFAULT NULL,
  `license_status`           enum('none','pending','valid','expired','rejected') DEFAULT 'none',
  `member_card_hash`         varchar(64) DEFAULT NULL,
  `member_card_generated_at` datetime DEFAULT NULL,
  `email_verified`           tinyint(1) DEFAULT 0,
  `email_token`              varchar(64) DEFAULT NULL,
  `reset_token`              varchar(64) DEFAULT NULL,
  `reset_expires`            datetime DEFAULT NULL,
  `last_login`               datetime DEFAULT NULL,
  `twofa_enabled`            tinyint(1) NOT NULL DEFAULT 0,
  `created_at`               datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at`               datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Modules ──────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_modules` (
  `slug`          varchar(50) NOT NULL,
  `label`         varchar(100) NOT NULL,
  `enabled`       tinyint(1) DEFAULT 1,
  `require_login` tinyint(1) DEFAULT 0,
  `settings`      json DEFAULT NULL,
  PRIMARY KEY (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Pages & Articles ─────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_articles` (
  `id`            int(11) NOT NULL AUTO_INCREMENT,
  `user_id`       int(11) NOT NULL,
  `type`          enum('article','page') DEFAULT 'article',
  `title`         varchar(255) NOT NULL,
  `slug`          varchar(255) NOT NULL,
  `excerpt`       text DEFAULT NULL,
  `content`       longtext NOT NULL,
  `cover`         varchar(255) DEFAULT NULL,
  `published`     tinyint(1) DEFAULT 0,
  `require_login` tinyint(1) DEFAULT 0,
  `created_at`    datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `access_mode` varchar(20) DEFAULT 'public',
  `access_message` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Menu ─────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_menu` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `label`      varchar(100) NOT NULL,
  `url`        varchar(255) NOT NULL,
  `parent_id`  int(11) DEFAULT NULL,
  `order`      int(11) DEFAULT 0,
  `target`     varchar(10) DEFAULT '_self',
  `access_mode` varchar(20) DEFAULT 'public',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Forum ─────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_forum_categories` (
  `id`            int(11) NOT NULL AUTO_INCREMENT,
  `name`          varchar(150) NOT NULL,
  `slug`          varchar(150) NOT NULL,
  `description`   text DEFAULT NULL,
  `icon`          varchar(50) DEFAULT NULL,
  `order`         int(11) DEFAULT 0,
  `require_login` tinyint(1) DEFAULT 1,
  `created_at`    datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_forum_topics` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `category_id` int(11) NOT NULL,
  `user_id`     int(11) NOT NULL,
  `title`       varchar(255) NOT NULL,
  `slug`        varchar(255) NOT NULL,
  `pinned`      tinyint(1) DEFAULT 0,
  `locked`      tinyint(1) DEFAULT 0,
  `read_mode`   varchar(20) DEFAULT 'members',
  `reply_mode`  varchar(20) DEFAULT 'members',
  `views`       int(11) DEFAULT 0,
  `created_at`  datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `category_id` (`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_forum_posts` (
  `id`           int(11) NOT NULL AUTO_INCREMENT,
  `topic_id`     int(11) NOT NULL,
  `user_id`      int(11) NOT NULL,
  `content`      text NOT NULL,
  `is_first_post` tinyint(1) DEFAULT 0,
  `edited_at`    datetime DEFAULT NULL,
  `created_at`   datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `topic_id` (`topic_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Boutique ──────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_shop_categories` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `name`        varchar(150) NOT NULL,
  `slug`        varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `color`       varchar(7) DEFAULT '#6366f1',
  `icon`        varchar(10) DEFAULT NULL,
  `order`       int(11) DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_shop_products` (
  `id`             int(11) NOT NULL AUTO_INCREMENT,
  `category_id`    int(11) DEFAULT NULL,
  `name`           varchar(255) NOT NULL,
  `slug`           varchar(255) NOT NULL,
  `description`    text DEFAULT NULL,
  `price`          decimal(10,2) NOT NULL DEFAULT 0.00,
  `stock`          int(11) DEFAULT -1,
  `images`         json DEFAULT NULL,
  `variants`       json DEFAULT NULL,
  `published`      tinyint(1) DEFAULT 1,
  `delivery_mode`  varchar(20) DEFAULT 'both',
  `shipping_price` decimal(10,2) DEFAULT 0.00,
  `tva_rate`       decimal(5,2) DEFAULT NULL,
  `price_mode`     enum('ttc','ht') DEFAULT 'ttc',
  `pickup_info`    varchar(255) DEFAULT NULL,
  `size_guide`     text DEFAULT NULL,
  `size_guide_img` varchar(255) DEFAULT NULL,
  `preorder_note`  varchar(255) DEFAULT NULL,
  `size_stock`     json DEFAULT NULL,
  `created_at`     datetime DEFAULT CURRENT_TIMESTAMP,
  `ref` varchar(60) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_shop_orders` (
  `id`               int(11) NOT NULL AUTO_INCREMENT,
  `user_id`          int(11) DEFAULT NULL,
  `status`           enum('pending','paid','shipped','cancelled','refunded') DEFAULT 'pending',
  `payment_method`   varchar(20) DEFAULT 'offline',
  `payment_id`       varchar(255) DEFAULT NULL,
  `total`            decimal(10,2) NOT NULL DEFAULT 0.00,
  `items`            json NOT NULL,
  `shipping_address` json DEFAULT NULL,
  `notes`            text DEFAULT NULL,
  `created_at`       datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Galerie ───────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_gallery_folders` (
  `id`            int(11) NOT NULL AUTO_INCREMENT,
  `parent_id`     int(11) DEFAULT NULL,
  `name`          varchar(150) NOT NULL,
  `slug`          varchar(150) NOT NULL,
  `description`   text DEFAULT NULL,
  `cover`         varchar(255) DEFAULT NULL,
  `require_login` tinyint(1) DEFAULT 0,
  `order`         int(11) DEFAULT 0,
  `created_at`    datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_gallery_photos` (
  `id`        int(11) NOT NULL AUTO_INCREMENT,
  `folder_id` int(11) NOT NULL,
  `user_id`   int(11) DEFAULT NULL,
  `filename`  varchar(255) NOT NULL,
  `title`     varchar(255) DEFAULT NULL,
  `caption`   text DEFAULT NULL,
  `order`     int(11) DEFAULT 0,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Planning ──────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_planning_types` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `slug`       varchar(50) NOT NULL,
  `label`      varchar(100) NOT NULL,
  `color`      varchar(7) NOT NULL DEFAULT '#6366f1',
  `is_system`  tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `button_text` varchar(80) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_planning_slots` (
  `id`                 int(11) NOT NULL AUTO_INCREMENT,
  `title`              varchar(255) NOT NULL,
  `type`               varchar(50) NOT NULL DEFAULT 'open',
  `coach_id`           int(11) DEFAULT NULL,
  `description`        text DEFAULT NULL,
  `date_start`         datetime NOT NULL,
  `date_end`           datetime NOT NULL,
  `recurrence`         varchar(20) DEFAULT 'none',
  `recurrence_end`     date DEFAULT NULL,
  `max_participants`   int(11) DEFAULT NULL,
  `require_booking`    tinyint(1) DEFAULT 0,
  `booking_form`       varchar(20) DEFAULT 'internal',
  `external_url`       varchar(500) DEFAULT NULL,
  `custom_form_fields` json DEFAULT NULL,
  `color`              varchar(7) DEFAULT '#3b82f6',
  `published`          tinyint(1) DEFAULT 1,
  `members_only`       tinyint(1) DEFAULT 0 COMMENT 'Invisible aux visiteurs non connectés',
  `members_message`    tinyint(1) DEFAULT 0 COMMENT 'Visible mais message aux non-membres',
  `members_msg_text`   varchar(500) DEFAULT 'Il faut être membre pour participer.',
  `criteria_ids`       text DEFAULT NULL,
  `criteria_required`  text DEFAULT NULL,
  `criteria_quotas`    text DEFAULT NULL,
  `booking_mode`       varchar(20) DEFAULT 'auto',
  `created_at`         datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_planning_blacklist` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `field`      varchar(30) NOT NULL DEFAULT 'any',
  `value`      varchar(255) NOT NULL,
  `norm`       varchar(255) NOT NULL,
  `action`     varchar(10) NOT NULL DEFAULT 'refuse',
  `note`       varchar(255) DEFAULT NULL,
  `hits`       int(11) NOT NULL DEFAULT 0,
  `last_hit`   datetime DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `norm` (`norm`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_planning_bookings` (
  `id`             int(11) NOT NULL AUTO_INCREMENT,
  `slot_id`        int(11) NOT NULL,
  `user_id`        int(11) DEFAULT NULL,
  `guest_name`     varchar(150) DEFAULT NULL,
  `guest_email`    varchar(191) DEFAULT NULL,
  `status`         varchar(20) DEFAULT 'confirmed',
  `is_waitlist`    tinyint(1) NOT NULL DEFAULT 0,
  `form_data`      json DEFAULT NULL,
  `criteria_data`  text DEFAULT NULL,
  `created_at`     datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `slot_id` (`slot_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_planning_criteria` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `name`        varchar(100) NOT NULL,
  `field_type`  varchar(20) NOT NULL DEFAULT 'text',
  `options`     text DEFAULT NULL,
  `use_color`   tinyint(1) NOT NULL DEFAULT 0,
  `color`       varchar(7) NOT NULL DEFAULT '#6366f1',
  `range_min`   int(11) DEFAULT NULL,
  `range_max`   int(11) DEFAULT NULL,
  `range_unit`  varchar(30) NOT NULL DEFAULT '',
  `required`    tinyint(1) NOT NULL DEFAULT 1,
  `allow_other` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order`  int(11) NOT NULL DEFAULT 0,
  `active`      tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_planning_criteria_values` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `user_id`     int(11) NOT NULL,
  `criteria_id` int(11) NOT NULL,
  `value`       varchar(255) NOT NULL DEFAULT '',
  `value2`      varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_crit` (`user_id`,`criteria_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Mail queue ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_mail_queue` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `to_email`   varchar(191) NOT NULL,
  `to_name`    varchar(150) DEFAULT NULL,
  `subject`    varchar(255) NOT NULL,
  `body_html`  text NOT NULL,
  `status`     enum('pending','sent','failed') DEFAULT 'pending',
  `attempts`   int(11) DEFAULT 0,
  `sent_at`    datetime DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Newsletter ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_newsletter_subscribers` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `email`      varchar(191) NOT NULL,
  `firstname`  varchar(100) DEFAULT NULL,
  `active`     tinyint(1) DEFAULT 1,
  `token`      varchar(64) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_newsletter_campaigns` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `subject`    varchar(255) NOT NULL,
  `body`       text NOT NULL,
  `sent_at`    datetime DEFAULT NULL,
  `sent_count` int(11) DEFAULT 0,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Bénévoles ─────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `cc_benv_events` (
  `id`             int(11) NOT NULL AUTO_INCREMENT,
  `title`          varchar(200) NOT NULL,
  `description`    text,
  `location`       varchar(200) DEFAULT NULL,
  `date_start`     datetime NOT NULL,
  `date_end`       datetime DEFAULT NULL,
  `max_volunteers` int(11) DEFAULT 0,
  `created_by`     int(11) NOT NULL,
  `recurring`      varchar(20) DEFAULT 'none',
  `color`          varchar(7) DEFAULT '#6366f1',
  `created_at`     datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_participations` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `event_id`   int(11) NOT NULL,
  `user_id`    int(11) NOT NULL,
  `status`     varchar(20) DEFAULT 'confirmed',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_evt_user` (`event_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_tasks` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `title`       varchar(200) NOT NULL,
  `description` text,
  `status`      varchar(20) DEFAULT 'todo',
  `priority`    varchar(10) DEFAULT 'normal',
  `assigned_to` int(11) DEFAULT NULL,
  `due_date`    date DEFAULT NULL,
  `created_by`  int(11) NOT NULL,
  `recurring`   varchar(20) DEFAULT 'none',
  `color`       varchar(7) DEFAULT '#6366f1',
  `created_at`  datetime DEFAULT CURRENT_TIMESTAMP,
  `time_start` time DEFAULT NULL,
  `time_end` time DEFAULT NULL,
  `recurring_days` varchar(50) DEFAULT NULL,
  `max_volunteers` int(11) DEFAULT 1,
  `volunteer_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_chat` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `user_id`    int(11) NOT NULL,
  `message`    text NOT NULL,
  `channel`    varchar(50) DEFAULT 'general',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_alerts` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `title`      varchar(200) NOT NULL,
  `message`    text,
  `level`      varchar(10) DEFAULT 'info',
  `active`     tinyint(1) DEFAULT 1,
  `created_by` int(11) NOT NULL,
  `expires_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_alerts_seen` (
  `id`       int(11) NOT NULL AUTO_INCREMENT,
  `alert_id` int(11) NOT NULL,
  `user_id`  int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_alert_user` (`alert_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_folders` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `name`       varchar(200) NOT NULL,
  `parent_id`  int(11) DEFAULT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_docs` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `folder_id`  int(11) DEFAULT NULL,
  `title`      varchar(200) NOT NULL,
  `type`       varchar(10) DEFAULT 'note',
  `content`    text,
  `filename`    varchar(255) DEFAULT NULL,
  `filesize`    int(11) DEFAULT NULL,
  `mimetype`    varchar(100) DEFAULT NULL,
  `visibility`  varchar(20) DEFAULT 'all',
  `can_download` varchar(20) DEFAULT 'all',
  `allowed_users` text DEFAULT NULL COMMENT 'JSON array of user IDs for specific access',
  `created_by`  int(11) NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_profiles` (
  `user_id`          int(11) NOT NULL,
  `skills`           text,
  `notes`            text,
  `blacklisted`      tinyint(1) DEFAULT 0,
  `blacklist_reason` text,
  `can_add_tasks`    tinyint(1) DEFAULT 0,
  `can_upload`       tinyint(1) DEFAULT 0,
  `can_manage_planning` tinyint(1) DEFAULT 0,
  `can_delete_notes` tinyint(1) DEFAULT 0,
  `updated_at`       datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_channels` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `name`       varchar(100) NOT NULL,
  `slug`       varchar(100) NOT NULL,
  `open`       tinyint(1) DEFAULT 1,
  `created_by` int(11) NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_chat_muted` (
  `id`       int(11) NOT NULL AUTO_INCREMENT,
  `user_id`  int(11) NOT NULL,
  `muted_by` int(11) NOT NULL,
  `until`    datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_muted` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_coach_access` (
  `coach_id`      int(11) NOT NULL,
  `can_access`    tinyint(1) DEFAULT 0,
  `see_blacklist` tinyint(1) DEFAULT 0,
  PRIMARY KEY (`coach_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_reminders_sent` (
  `id`       int(11) NOT NULL AUTO_INCREMENT,
  `event_id` int(11) NOT NULL,
  `user_id`  int(11) NOT NULL,
  `sent_at`  datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rem` (`event_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_task_volunteers` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `task_id`    int(11) NOT NULL,
  `user_id`    int(11) NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tv` (`task_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_slot_volunteers` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `slot_id`    int(11) NOT NULL,
  `user_id`    int(11) NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sv` (`slot_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_benv_task_suggestions` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `title`       varchar(200) NOT NULL,
  `description` text,
  `suggested_by` int(11) NOT NULL,
  `status`      varchar(20) DEFAULT 'pending' COMMENT 'pending|approved|rejected',
  `reviewed_by` int(11) DEFAULT NULL,
  `review_note` text DEFAULT NULL,
  `created_at`  datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_video_folders` (
  `id`           int(11) NOT NULL AUTO_INCREMENT,
  `name`         varchar(200) NOT NULL,
  `slug`         varchar(200) NOT NULL UNIQUE,
  `description`  text DEFAULT NULL,
  `require_login` tinyint(1) DEFAULT 0,
  `order`        int(11) DEFAULT 0,
  `created_at`   datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_videos` (
  `id`           int(11) NOT NULL AUTO_INCREMENT,
  `folder_id`    int(11) NOT NULL,
  `title`        varchar(200) NOT NULL,
  `description`  text DEFAULT NULL,
  `filename`     varchar(255) DEFAULT NULL COMMENT 'Fichier local uploadé',
  `embed_url`    varchar(500) DEFAULT NULL COMMENT 'URL YouTube/Vimeo embed',
  `thumbnail`    varchar(255) DEFAULT NULL,
  `allow_download` tinyint(1) DEFAULT 0,
  `require_login` tinyint(1) DEFAULT 0,
  `filesize`     bigint DEFAULT NULL,
  `duration`     int(11) DEFAULT NULL COMMENT 'Durée en secondes',
  `order`        int(11) DEFAULT 0,
  `created_by`   int(11) NOT NULL,
  `created_at`   datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_results_categories` (
  `id`    int(11) NOT NULL AUTO_INCREMENT,
  `name`  varchar(200) NOT NULL,
  `slug`  varchar(200) NOT NULL UNIQUE,
  `icon`  varchar(10)  DEFAULT '',
  `order` int(11) DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_results` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `category_id` int(11) NOT NULL,
  `title`       varchar(200) NOT NULL,
  `date`        date DEFAULT NULL,
  `source_type` varchar(20) DEFAULT 'manual' COMMENT 'manual|iframe|gsheet',
  `iframe_url`  varchar(500) DEFAULT NULL,
  `content`     text DEFAULT NULL COMMENT 'JSON tableau manuel ou embed URL',
  `published`   tinyint(1) DEFAULT 1,
  `created_by`  int(11) NOT NULL,
  `created_at`  datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_page_views` (
  `id`       int(11) NOT NULL AUTO_INCREMENT,
  `page`     varchar(200) NOT NULL,
  `views`    int(11) DEFAULT 1,
  `date`     date NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_page_date` (`page`,`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_contact_messages` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `name`       varchar(200) NOT NULL,
  `firstname`  varchar(100) DEFAULT NULL,
  `email`      varchar(200) NOT NULL,
  `phone`      varchar(30) DEFAULT NULL,
  `subject`    varchar(300) DEFAULT '',
  `message`    text NOT NULL,
  `ip`         varchar(45) DEFAULT '',
  `read_at`    datetime DEFAULT NULL,
  `replied_at` datetime DEFAULT NULL,
  `reply`      text DEFAULT NULL,
  `replied_by` int(11) DEFAULT NULL,
  `emailed`    tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_tombola` (
  `id`              int(11) NOT NULL AUTO_INCREMENT,
  `name`            varchar(200) NOT NULL,
  `description`     text DEFAULT NULL,
  `status`          enum('draft','active','closed','done') DEFAULT 'draft',
  `paid`            tinyint(1) DEFAULT 0 COMMENT 'Participation payante',
  `price`           decimal(10,2) DEFAULT 0.00,
  `product_id`      int(11) DEFAULT NULL COMMENT 'Produit boutique lié',
  `multi_entry`     tinyint(1) DEFAULT 0 COMMENT 'Inscriptions multiples autorisées',
  `visibility`      enum('all','members') DEFAULT 'all' COMMENT 'Visibilité',
  `participation`   varchar(20) DEFAULT 'all' COMMENT 'Qui peut participer',
  `elig_rule`       text DEFAULT NULL COMMENT 'Inscrits à certaines dates : types + période',
  `conditions`      text DEFAULT NULL COMMENT 'Conditions à remplir pour participer',
  `close_at`        datetime DEFAULT NULL COMMENT 'Date clôture inscriptions',
  `msg_waiting`     varchar(500) DEFAULT 'Le tirage au sort aura lieu prochainement. Bonne chance !',
  `winner_id`       int(11) DEFAULT NULL,
  `winner_name`     varchar(200) DEFAULT NULL,
  `drawn_at`        datetime DEFAULT NULL,
  `created_at`      datetime DEFAULT CURRENT_TIMESTAMP,
  `guest_fields` JSON DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_tombola_participants` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `tombola_id`  int(11) NOT NULL,
  `user_id`     int(11) DEFAULT NULL,
  `name`        varchar(200) NOT NULL,
  `email`       varchar(200) DEFAULT NULL,
  `tickets`     int(11) DEFAULT 1 COMMENT 'Nombre de tickets (plus de chances)',
  `created_at`  datetime DEFAULT CURRENT_TIMESTAMP,
  `order_id` int(11) DEFAULT NULL,
  `extra_data` JSON DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


CREATE TABLE IF NOT EXISTS `cc_invoices` (
  `id`             int(11) NOT NULL AUTO_INCREMENT,
  `invoice_number` varchar(30) NOT NULL UNIQUE COMMENT 'Format: YYYY-NNNN',
  `order_id`       int(11) NOT NULL,
  `user_id`        int(11) DEFAULT NULL,
  `status`         enum('draft','issued','paid','cancelled','refunded') DEFAULT 'issued',
  `subtotal_ht`    decimal(10,2) NOT NULL DEFAULT 0.00,
  `tva_rate`       decimal(5,2)  NOT NULL DEFAULT 0.00,
  `tva_amount`     decimal(10,2) NOT NULL DEFAULT 0.00,
  `total_ttc`      decimal(10,2) NOT NULL DEFAULT 0.00,
  `billing_info`   json DEFAULT NULL,
  `items`          json NOT NULL,
  `notes`          text DEFAULT NULL,
  `issued_at`      datetime DEFAULT CURRENT_TIMESTAMP,
  `due_at`         datetime DEFAULT NULL,
  `paid_at`        datetime DEFAULT NULL,
  `cancelled_at`   datetime DEFAULT NULL,
  `refunded_at`    datetime DEFAULT NULL,
  `created_at`     datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Conservation légale 10 ans';

CREATE TABLE IF NOT EXISTS `cc_activity_log` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `user_id`    int(11) DEFAULT NULL,
  `action`     varchar(100) NOT NULL,
  `entity`     varchar(50)  DEFAULT NULL,
  `entity_id`  int(11)      DEFAULT NULL,
  `details`    json         DEFAULT NULL,
  `ip`         varchar(45)  DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_action` (`action`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_backups` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `filename`   varchar(255) NOT NULL,
  `size`       int(11) DEFAULT 0,
  `type`       varchar(20)  DEFAULT 'manual',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Données initiales ─────────────────────────────────────────
INSERT IGNORE INTO `cc_modules` (`slug`,`label`,`enabled`,`require_login`) VALUES
  ('forum',    'Forum',    1, 1),
  ('shop',     'Boutique', 1, 0),
  ('gallery',  'Galerie',  1, 0),
  ('planning', 'Planning', 1, 0),
  ('members',  'Annuaire', 0, 1),
  ('videos',   'Vidéos',   1, 0);

INSERT IGNORE INTO `cc_benv_channels` (`name`,`slug`,`open`,`created_by`) VALUES
  ('Général', 'general', 1, 1),
  ('Organisation', 'organisation', 1, 1),
  ('Logistique', 'logistique', 1, 1);

INSERT IGNORE INTO `cc_planning_types` (`slug`,`label`,`color`,`is_system`,`sort_order`) VALUES
  ('open',        'Libre',       '#22c55e', 1, 1),
  ('training',    'Entraînement','#3b82f6', 1, 2),
  ('event',       'Événement',   '#f59e0b', 1, 3),
  ('maintenance', 'Fermé',       '#6b7280', 1, 4),
  ('competition', 'Compétition', '#ef4444', 1, 5);

CREATE TABLE IF NOT EXISTS `cc_login_attempts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `action` VARCHAR(20) NOT NULL DEFAULT 'login',
  `ip_hash` CHAR(64) NOT NULL DEFAULT '',
  `ident` CHAR(64) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ip` (`action`,`ip_hash`,`created_at`),
  KEY `idx_ident` (`action`,`ident`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cc_visit_hits` (
  `date`  DATE NOT NULL,
  `vhash` CHAR(32) CHARACTER SET ascii NOT NULL,
  `page`  VARCHAR(150) NOT NULL,
  PRIMARY KEY (`date`,`vhash`,`page`),
  KEY `idx_date_page` (`date`,`page`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cc_reminders_sent` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind` VARCHAR(20) NOT NULL,
  `ref_id` INT NOT NULL DEFAULT 0,
  `user_id` INT NOT NULL DEFAULT 0,
  `ref_date` DATE NOT NULL,
  `sent_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rem` (`kind`,`ref_id`,`user_id`,`ref_date`),
  KEY `idx_sent` (`sent_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cc_remember_tokens` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `selector` CHAR(24) CHARACTER SET ascii NOT NULL,
  `token_hash` CHAR(64) CHARACTER SET ascii NOT NULL,
  `label` VARCHAR(120) DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `last_used` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sel` (`selector`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_trusted_devices` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `selector` CHAR(24) CHARACTER SET ascii NOT NULL,
  `token_hash` CHAR(64) CHARACTER SET ascii NOT NULL,
  `label` VARCHAR(120) DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sel` (`selector`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cc_gallery_submissions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `folder_id` INT DEFAULT NULL,
  `album_name` VARCHAR(150) DEFAULT NULL,
  `album_description` VARCHAR(500) DEFAULT NULL,
  `message` TEXT DEFAULT NULL,
  `status` VARCHAR(12) NOT NULL DEFAULT 'pending',
  `admin_note` VARCHAR(500) DEFAULT NULL,
  `result_folder_id` INT DEFAULT NULL,
  `reviewed_by` INT DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cc_gallery_submission_photos` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `submission_id` INT UNSIGNED NOT NULL,
  `filename` VARCHAR(255) NOT NULL,
  `original_name` VARCHAR(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sub` (`submission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cc_user_identities` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `provider` VARCHAR(20) NOT NULL,
  `provider_uid` VARCHAR(191) NOT NULL,
  `email` VARCHAR(191) DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_prov` (`provider`,`provider_uid`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cc_news` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `text` TEXT DEFAULT NULL,
  `image` VARCHAR(255) DEFAULT NULL,
  `video` VARCHAR(255) DEFAULT NULL,
  `link` VARCHAR(500) DEFAULT NULL,
  `fb_id` VARCHAR(80) DEFAULT NULL,
  `ig_id` VARCHAR(80) DEFAULT NULL,
  `fb_url` VARCHAR(500) DEFAULT NULL,
  `ig_url` VARCHAR(500) DEFAULT NULL,
  `published_at` DATETIME NOT NULL,
  `hidden` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fb` (`fb_id`),
  UNIQUE KEY `uq_ig` (`ig_id`),
  KEY `idx_pub` (`published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Publications en cours vers Facebook / Instagram / le site (une ligne par étape, suivie en direct)
CREATE TABLE IF NOT EXISTS `cc_social_jobs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `payload` MEDIUMTEXT NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cc_social_job_steps` (
  `job_id` INT UNSIGNED NOT NULL,
  `step` VARCHAR(20) NOT NULL,
  `state` VARCHAR(10) NOT NULL DEFAULT 'wait',
  `msg` VARCHAR(500) DEFAULT NULL,
  `result_id` VARCHAR(80) DEFAULT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`job_id`, `step`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Messages WhatsApp (reçus par le webhook Meta, réponses envoyées depuis l'admin)
CREATE TABLE IF NOT EXISTS `cc_wa_messages` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `wamid` VARCHAR(120) NOT NULL,
  `wa_id` VARCHAR(30) NOT NULL,
  `name` VARCHAR(120) NOT NULL DEFAULT '',
  `direction` VARCHAR(3) NOT NULL DEFAULT 'in',
  `type` VARCHAR(20) NOT NULL DEFAULT 'text',
  `text` TEXT DEFAULT NULL,
  `media_id` VARCHAR(40) DEFAULT NULL,
  `media_mime` VARCHAR(80) DEFAULT NULL,
  `media_file` VARCHAR(40) DEFAULT NULL,
  `status` VARCHAR(12) DEFAULT NULL,
  `created_at` DATETIME NOT NULL,
  `read_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_wamid` (`wamid`),
  KEY `idx_wa` (`wa_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Espace membres : messages privés, discussion du club, notifications ──
CREATE TABLE IF NOT EXISTS `cc_pm` (
  `id`         int NOT NULL AUTO_INCREMENT,
  `from_id`    int NOT NULL,
  `to_id`      int NOT NULL,
  `body`       text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `read_at`    datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_to` (`to_id`,`read_at`),
  KEY `idx_pair` (`from_id`,`to_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_member_chat` (
  `id`         int NOT NULL AUTO_INCREMENT,
  `user_id`    int NOT NULL,
  `body`       text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `deleted`    tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_push_prefs` (
  `user_id`    int(11) NOT NULL,
  `prefs`      text DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_push_subs` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `user_id`    int(11) NOT NULL,
  `endpoint`   text NOT NULL,
  `ep_hash`    char(64) NOT NULL,
  `p256dh`     varchar(200) NOT NULL,
  `auth`       varchar(100) NOT NULL,
  `ua`         varchar(200) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `last_ok`    datetime DEFAULT NULL,
  `fails`      int(11) NOT NULL DEFAULT 0,
  `last_try`   datetime DEFAULT NULL,
  `last_code`  int(11) DEFAULT NULL,
  `last_error` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ep_hash` (`ep_hash`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_notifications` (
  `id`         int NOT NULL AUTO_INCREMENT,
  `user_id`    int NOT NULL,
  `type`       varchar(30) NOT NULL DEFAULT 'info',
  `title`      varchar(255) NOT NULL,
  `url`        varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `read_at`    datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`,`read_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_user_blocks` (
  `user_id`    int NOT NULL,
  `blocked_id` int NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`blocked_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Groupes de discussion entre membres + signalements ──
CREATE TABLE IF NOT EXISTS `cc_pm_groups` (
  `id`         int NOT NULL AUTO_INCREMENT,
  `name`       varchar(80) NOT NULL,
  `created_by` int NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_pm_group_members` (
  `group_id`     int NOT NULL,
  `user_id`      int NOT NULL,
  `last_read_id` int NOT NULL DEFAULT 0,
  `joined_at`    datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`group_id`,`user_id`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_pm_group_msgs` (
  `id`         int NOT NULL AUTO_INCREMENT,
  `group_id`   int NOT NULL,
  `user_id`    int NOT NULL,
  `body`       text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_group` (`group_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_reports` (
  `id`          int NOT NULL AUTO_INCREMENT,
  `reporter_id` int NOT NULL,
  `kind`        varchar(10) NOT NULL,
  `target_id`   int NOT NULL DEFAULT 0,
  `reason`      text,
  `status`      varchar(10) NOT NULL DEFAULT 'open',
  `handled_by`  int DEFAULT NULL,
  `handled_at`  datetime DEFAULT NULL,
  `created_at`  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_tombola_acks` (
  `tombola_id` int NOT NULL,
  `user_id`    int NOT NULL,
  `answers`    text,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`tombola_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_shop_order_log` (
  `id`          int(11) NOT NULL AUTO_INCREMENT,
  `order_id`    int(11) NOT NULL,
  `user_id`     int(11) DEFAULT NULL,
  `from_status` varchar(20) DEFAULT NULL,
  `to_status`   varchar(20) NOT NULL,
  `detail`      varchar(255) DEFAULT NULL,
  `created_at`  datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_invoice_prints` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `invoice_id` int(11) NOT NULL,
  `sha256`     char(64) NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sha256` (`sha256`),
  KEY `invoice_id` (`invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_shop_promos` (
  `id`         int(11) NOT NULL AUTO_INCREMENT,
  `code`       varchar(40) NOT NULL,
  `type`       varchar(10) NOT NULL DEFAULT 'percent',
  `value`      decimal(10,2) NOT NULL DEFAULT 0.00,
  `min_total`  decimal(10,2) NOT NULL DEFAULT 0.00,
  `max_uses`   int(11) NOT NULL DEFAULT 0,
  `used`       int(11) NOT NULL DEFAULT 0,
  `expires_at` date DEFAULT NULL,
  `active`     tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sondages
CREATE TABLE IF NOT EXISTS `cc_polls` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `slug` varchar(120) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `audience` enum('all','members','guests') NOT NULL DEFAULT 'all',
  `results_mode` enum('after_vote','always','after_end','never') NOT NULL DEFAULT 'after_vote',
  `anonymous` tinyint(1) NOT NULL DEFAULT 0,
  `listed` tinyint(1) NOT NULL DEFAULT 1,
  `status` enum('draft','published') NOT NULL DEFAULT 'draft',
  `starts_at` datetime DEFAULT NULL,
  `ends_at` datetime DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `thanks` varchar(300) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_poll_questions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `poll_id` int(11) NOT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `label` varchar(300) NOT NULL,
  `help` varchar(300) DEFAULT NULL,
  `type` enum('single','multiple','text') NOT NULL DEFAULT 'single',
  `required` tinyint(1) NOT NULL DEFAULT 1,
  `max_choices` int(11) NOT NULL DEFAULT 0,
  `image` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `poll_id` (`poll_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_poll_options` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `question_id` int(11) NOT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `label` varchar(200) NOT NULL,
  `image` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `question_id` (`question_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_poll_votes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `poll_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `voter` char(64) NOT NULL,
  `ip_hash` char(64) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `poll_voter` (`poll_id`,`voter`),
  KEY `poll_id` (`poll_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_poll_answers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `vote_id` int(11) NOT NULL,
  `question_id` int(11) NOT NULL,
  `option_id` int(11) DEFAULT NULL,
  `text` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `vote_id` (`vote_id`),
  KEY `question_id` (`question_id`),
  KEY `option_id` (`option_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `cc_invoice_versions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `invoice_id` int(11) NOT NULL,
  `version` int(11) NOT NULL DEFAULT 1,
  `status` varchar(20) NOT NULL,
  `label` varchar(255) DEFAULT NULL,
  `file` varchar(120) NOT NULL,
  `sha256` char(64) DEFAULT NULL,
  `size` int(11) DEFAULT 0,
  `user_id` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `invoice_id` (`invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
