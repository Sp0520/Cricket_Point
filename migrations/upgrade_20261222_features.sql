-- CricketPoints Features Upgrade Migration (2026-12-22)
-- Safe to run via run_migration.php (duplicate tables/columns are ignored).

-- 1. Fantasy Team / Contest Builder
CREATE TABLE IF NOT EXISTS fantasy_teams (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  match_id INT UNSIGNED NOT NULL,
  team_name VARCHAR(80) NOT NULL DEFAULT 'My Fantasy XI',
  captain_player_id INT UNSIGNED NOT NULL,
  vice_captain_player_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ft_user_match (user_id, match_id),
  KEY idx_ft_match (match_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fantasy_team_players (
  fantasy_team_id INT UNSIGNED NOT NULL,
  player_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (fantasy_team_id, player_id),
  KEY idx_ftp_player (player_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Auction current bidding lot metadata (for live countdown & TV board)
CREATE TABLE IF NOT EXISTS auction_live_state (
  tournament_id INT UNSIGNED NOT NULL,
  active_lot_id INT UNSIGNED NULL,
  current_bid INT NOT NULL DEFAULT 0,
  leading_team_id INT UNSIGNED NULL,
  timer_ends_at DATETIME NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tournament_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
