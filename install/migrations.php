<?php
// Requêtes complémentaires rejouées à chaque migration (toujours idempotentes).
// Les nouvelles tables/colonnes s'ajoutent dans install/schema.sql : elles sont créées automatiquement.
return [
    "ALTER TABLE cc_planning_slots ADD COLUMN IF NOT EXISTS booking_mode VARCHAR(20) DEFAULT 'auto'",
    "ALTER TABLE cc_planning_slots ADD COLUMN IF NOT EXISTS color VARCHAR(7) DEFAULT '#6366f1'",
    "ALTER TABLE cc_planning_slots ADD COLUMN IF NOT EXISTS max_participants INT DEFAULT 0",
    "ALTER TABLE cc_benv_tasks ADD COLUMN IF NOT EXISTS time_start TIME DEFAULT NULL",
    "ALTER TABLE cc_benv_tasks ADD COLUMN IF NOT EXISTS time_end TIME DEFAULT NULL",
    "ALTER TABLE cc_benv_tasks ADD COLUMN IF NOT EXISTS recurring_days VARCHAR(50) DEFAULT NULL",
    "ALTER TABLE cc_benv_tasks ADD COLUMN IF NOT EXISTS max_volunteers INT DEFAULT 1",
    "ALTER TABLE cc_benv_tasks ADD COLUMN IF NOT EXISTS volunteer_id INT DEFAULT NULL",
    "ALTER TABLE cc_benv_profiles ADD COLUMN IF NOT EXISTS can_add_tasks TINYINT(1) DEFAULT 0",
    "ALTER TABLE cc_benv_profiles ADD COLUMN IF NOT EXISTS can_upload TINYINT(1) DEFAULT 0",
    "ALTER TABLE cc_benv_profiles ADD COLUMN IF NOT EXISTS can_manage_planning TINYINT(1) DEFAULT 0",
    "ALTER TABLE cc_benv_profiles ADD COLUMN IF NOT EXISTS can_delete_notes TINYINT(1) DEFAULT 0",
    "ALTER TABLE cc_benv_docs ADD COLUMN IF NOT EXISTS mimetype VARCHAR(100) DEFAULT NULL",
    "ALTER TABLE cc_benv_docs ADD COLUMN IF NOT EXISTS visibility VARCHAR(20) DEFAULT 'all'",
    "ALTER TABLE cc_benv_docs ADD COLUMN IF NOT EXISTS can_download VARCHAR(20) DEFAULT 'all'",
    "ALTER TABLE cc_benv_docs ADD COLUMN IF NOT EXISTS allowed_users TEXT DEFAULT NULL",
    "ALTER TABLE cc_users MODIFY COLUMN role VARCHAR(20) NOT NULL DEFAULT 'member'",
];
