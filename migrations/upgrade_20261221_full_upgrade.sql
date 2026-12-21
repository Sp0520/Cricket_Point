-- CricketPoints Full Upgrade Migration (2026-12-21)
-- Safe to run via run_migration.php (duplicate columns/tables are ignored).

-- 1. Match result & toss metadata (powers Points Table / NRR / Brackets)
ALTER TABLE matches ADD COLUMN winner_team_id INT UNSIGNED NULL;
ALTER TABLE matches ADD COLUMN result_summary VARCHAR(255) NULL;
ALTER TABLE matches ADD COLUMN toss_winner_team_id INT UNSIGNED NULL;
ALTER TABLE matches ADD COLUMN toss_decision ENUM('bat','bowl') NULL;
ALTER TABLE matches ADD COLUMN updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

-- 2. Spatial ball tracking columns (powers real Wagon Wheel, 3D trajectories, Pitch Map)
ALTER TABLE ball_by_ball ADD COLUMN shot_angle DECIMAL(6,2) NULL;
ALTER TABLE ball_by_ball ADD COLUMN shot_distance DECIMAL(5,2) NULL;
ALTER TABLE ball_by_ball ADD COLUMN pitch_x DECIMAL(5,2) NULL;
ALTER TABLE ball_by_ball ADD COLUMN pitch_y DECIMAL(5,2) NULL;
ALTER TABLE ball_by_ball ADD COLUMN commentary VARCHAR(255) NULL;

-- 3. Configurable scoring rules per tournament (NULL tournament_id = global default)
CREATE TABLE IF NOT EXISTS scoring_rules (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tournament_id INT UNSIGNED NULL,
  preset_name VARCHAR(60) NOT NULL DEFAULT 'classic',
  rules_json LONGTEXT NOT NULL,
  updated_by_user_id INT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_scoring_rules_tournament (tournament_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. Multi-team / per-tournament roster support (optional bridge table)
CREATE TABLE IF NOT EXISTS tournament_squads (
  tournament_id INT UNSIGNED NOT NULL,
  team_id INT UNSIGNED NOT NULL,
  player_id INT UNSIGNED NOT NULL,
  role ENUM('Batsman','Bowler','All-rounder','Wicketkeeper') NOT NULL DEFAULT 'Batsman',
  jersey_number INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tournament_id, team_id, player_id),
  KEY idx_ts_player (player_id),
  KEY idx_ts_team (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
