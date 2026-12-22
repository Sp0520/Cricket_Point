-- CricketPoints Round 2 Features Migration (2026-12-22)
-- Safe to run via run_migration.php (duplicate tables/columns are ignored).

-- 1. Private Fantasy Friend Leagues
CREATE TABLE IF NOT EXISTS fantasy_leagues (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(80) NOT NULL,
  invite_code VARCHAR(12) NOT NULL,
  tournament_id INT UNSIGNED NULL,
  owner_user_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fl_code (invite_code),
  KEY idx_fl_owner (owner_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fantasy_league_members (
  league_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (league_id, user_id),
  KEY idx_flm_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
