-- CricketPoints Social Login & Username Support Migration (2026-12-22)
-- Safe to run via run_migration.php (duplicate columns/keys are ignored).

ALTER TABLE users ADD COLUMN username VARCHAR(60) NULL;
ALTER TABLE users ADD UNIQUE KEY uq_users_username (username);
ALTER TABLE users ADD COLUMN google_id VARCHAR(120) NULL;
ALTER TABLE users ADD UNIQUE KEY uq_users_google_id (google_id);
ALTER TABLE users ADD COLUMN facebook_id VARCHAR(120) NULL;
ALTER TABLE users ADD UNIQUE KEY uq_users_facebook_id (facebook_id);
ALTER TABLE users ADD COLUMN auth_provider ENUM('local','google','facebook') NOT NULL DEFAULT 'local';
