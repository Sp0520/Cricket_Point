<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/points_rules.php';

require_admin();

$pdo = db();
$msg = '';
$err = '';
$seededSummary = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        $err = 'Invalid CSRF token.';
    } else {
        try {
            $tName = 'CricketPoints Premier League';
            $chk = $pdo->prepare('SELECT id FROM tournaments WHERE tournament_name = :n LIMIT 1');
            $chk->execute([':n' => $tName]);
            $existingTid = $chk->fetchColumn();
            if ($existingTid) {
                throw new RuntimeException('Demo tournament "' . $tName . '" already exists (ID #' . $existingTid . '). Delete it first if you want to re-seed.');
            }

            $pdo->beginTransaction();

            // 1. Tournament
            $pdo->prepare('
                INSERT INTO tournaments (tournament_name, owner_user_id, start_date, end_date, venue, overs_per_match, wickets_per_team, description)
                VALUES (:n, :oid, :sd, :ed, :v, 5, 10, :d)
            ')->execute([
                ':n' => $tName,
                ':oid' => (int)(current_user()['id'] ?? 0) ?: null,
                ':sd' => date('Y-m-d', strtotime('-2 days')),
                ':ed' => date('Y-m-d', strtotime('+5 days')),
                ':v' => 'Broadcast Arena Stadium',
                ':d' => 'Realistic showcase tournament seeded with ball-by-ball spatial shots, pitch heatmaps, and Fantasy XI fixtures.',
            ]);
            $tid = (int)$pdo->lastInsertId();

            // 2. Teams
            $teamNames = ['Emerald Strikers', 'Cyber Titans', 'Solar Panthers', 'Nightmare Royals'];
            $teamIds = [];
            $findTeam = $pdo->prepare('SELECT id FROM teams WHERE team_name = :n LIMIT 1');
            $insTeam = $pdo->prepare('INSERT INTO teams (team_name, registration_source) VALUES (:n, \'admin\')');
            foreach ($teamNames as $tn) {
                $findTeam->execute([':n' => $tn]);
                $id = $findTeam->fetchColumn();
                if (!$id) {
                    $insTeam->execute([':n' => $tn]);
                    $id = (int)$pdo->lastInsertId();
                }
                $teamIds[] = (int)$id;
            }

            // 3. Players (6 per team = 24 realistic showcase players)
            $roster = [
                0 => [
                    ['Aarav Sharma', 'Batsman', 18], ['Rohan Verma', 'Batsman', 7], ['Dev Patel', 'Wicketkeeper', 23],
                    ['Karan Mehta', 'All-rounder', 33], ['Vikram Nair', 'Bowler', 11], ['Siddharth Rao', 'Bowler', 99],
                ],
                1 => [
                    ['Kabir Malhotra', 'Batsman', 45], ['Arjun Desai', 'Batsman', 10], ['Ishaan Joshi', 'Wicketkeeper', 17],
                    ['Neel Kulkarni', 'All-rounder', 21], ['Yash Thakur', 'Bowler', 19], ['Pranav Iyer', 'Bowler', 93],
                ],
                2 => [
                    ['Manav Kapoor', 'Batsman', 12], ['Vivaan Gill', 'Batsman', 77], ['Aditya Singh', 'Wicketkeeper', 9],
                    ['Rishi Bansal', 'All-rounder', 55], ['Tanmay Gupta', 'Bowler', 27], ['Harsh Chawla', 'Bowler', 4],
                ],
                3 => [
                    ['Samar Khanna', 'Batsman', 24], ['Dhruv Sethi', 'Batsman', 63], ['Kunal Tiwari', 'Wicketkeeper', 1],
                    ['Nikhil Pandey', 'All-rounder', 88], ['Ankit Yadav', 'Bowler', 14], ['Omkar Sawant', 'Bowler', 31],
                ],
            ];
            $findP = $pdo->prepare('SELECT id FROM players WHERE full_name = :n LIMIT 1');
            $insP = $pdo->prepare('INSERT INTO players (full_name) VALUES (:n)');
            $insTp = $pdo->prepare('INSERT IGNORE INTO team_players (team_id, player_id) VALUES (:t, :p)');
            $insSq = $pdo->prepare('INSERT IGNORE INTO tournament_squads (tournament_id, team_id, player_id, role, jersey_number) VALUES (:tid, :t, :p, :r, :j)');
            $teamPlayers = [];

            foreach ($roster as $ti => $list) {
                $teamPlayers[$ti] = [];
                foreach ($list as [$pName, $role, $jersey]) {
                    $findP->execute([':n' => $pName]);
                    $pid = $findP->fetchColumn();
                    if (!$pid) {
                        $insP->execute([':n' => $pName]);
                        $pid = (int)$pdo->lastInsertId();
                    }
                    $pid = (int)$pid;
                    $insTp->execute([':t' => $teamIds[$ti], ':p' => $pid]);
                    $insSq->execute([':tid' => $tid, ':t' => $teamIds[$ti], ':p' => $pid, ':r' => $role, ':j' => $jersey]);
                    $teamPlayers[$ti][] = $pid;
                }
            }

            // 4. Match 1 (Completed 5-over thriller with full spatial ball-by-ball)
            $pdo->prepare('
                INSERT INTO matches (match_name, match_date, venue, overs_limit, total_overs, wickets_limit, tournament_id, team_a_id, team_b_id, batting_team_id, bowling_team_id, toss_winner_team_id, toss_decision, status, current_innings, owner_user_id)
                VALUES (:n, :d, :v, 5, 5, 10, :tid, :ta, :tb, :ta, :tb, :ta, \'bat\', \'completed\', 2, :oid)
            ')->execute([
                ':n' => 'Emerald Strikers vs Cyber Titans',
                ':d' => date('Y-m-d', strtotime('-1 day')),
                ':v' => 'Broadcast Arena Stadium',
                ':tid' => $tid,
                ':ta' => $teamIds[0],
                ':tb' => $teamIds[1],
                ':oid' => (int)(current_user()['id'] ?? 0) ?: null,
            ]);
            $m1 = (int)$pdo->lastInsertId();

            $insBall = $pdo->prepare('
                INSERT INTO ball_by_ball (match_id, innings, over_number, ball_number, bowler_id, striker_id, non_striker_id, runs_off_bat, extras, extra_type, is_wicket, wicket_type, fielder_id, total_runs, is_legal, shot_angle, shot_distance, pitch_x, pitch_y, commentary)
                VALUES (:mid, :inn, :ov, :bn, :bowl, :str, :nstr, :rob, :ext, :et, :wkt, :wt, :fld, :tot, 1, :ang, :dist, :px, :py, :comm)
            ');

            $simulateInnings = static function (int $inn, array $batIds, array $bowlIds, array $pattern) use ($insBall, $m1): array {
                $strikerIdx = 0; $nonStrikerIdx = 1; $nextIdx = 2;
                $stats = [];
                $ensure = static function (int $pid) use (&$stats): void {
                    if (!isset($stats[$pid])) {
                        $stats[$pid] = ['runs' => 0, 'fours' => 0, 'sixes' => 0, 'balls_faced' => 0, 'wickets' => 0, 'balls_bowled' => 0, 'runs_conceded' => 0, 'catches' => 0, 'maiden_overs' => 0, 'is_out' => 0];
                    }
                };
                $totalRuns = 0; $totalWkts = 0;
                foreach ($pattern as $ov => $overBalls) {
                    $bowler = $bowlIds[4 + ($ov % 2)];
                    $ensure($bowler);
                    $overRuns = 0;
                    foreach ($overBalls as $bi => $ev) {
                        $str = $batIds[$strikerIdx % count($batIds)];
                        $nstr = $batIds[$nonStrikerIdx % count($batIds)];
                        $ensure($str);
                        $rob = $ev === 'W' ? 0 : (int)$ev;
                        $isW = $ev === 'W' ? 1 : 0;
                        $wt = $isW ? (($bi % 2 === 0) ? 'caught' : 'bowled') : 'none';
                        $fld = ($isW && $wt === 'caught') ? $bowlIds[($ov + $bi) % 4] : null;
                        if ($fld) { $ensure($fld); $stats[$fld]['catches']++; }

                        $angle = (float)(($ov * 73 + $bi * 59 + $inn * 41) % 360);
                        $dist = $rob === 6 ? (float)(88 + ($bi % 11)) : ($rob === 4 ? (float)(74 + ($bi % 12)) : ($rob === 0 ? 18.0 : (float)(32 + $rob * 10)));
                        $px = (float)(20 + (($ov * 17 + $bi * 19 + $inn * 7) % 60));
                        $py = (float)(22 + (($ov * 23 + $bi * 13) % 58));
                        $comm = $isW ? 'WICKET! Crucial breakthrough!' : ($rob === 6 ? 'MASSIVE SIX into the stands!' : ($rob === 4 ? 'Crisp boundary through the gap!' : ($rob === 0 ? 'Dot ball, tight bowling.' : "Takes {$rob} run(s).")));

                        $insBall->execute([
                            ':mid' => $m1, ':inn' => $inn, ':ov' => $ov, ':bn' => $bi + 1,
                            ':bowl' => $bowler, ':str' => $str, ':nstr' => $nstr,
                            ':rob' => $rob, ':ext' => 0, ':et' => 'none',
                            ':wkt' => $isW, ':wt' => $wt, ':fld' => $fld, ':tot' => $rob,
                            ':ang' => $angle, ':dist' => $dist, ':px' => $px, ':py' => $py, ':comm' => $comm,
                        ]);

                        $stats[$str]['balls_faced']++;
                        $stats[$str]['runs'] += $rob;
                        if ($rob === 4) $stats[$str]['fours']++;
                        if ($rob === 6) $stats[$str]['sixes']++;
                        $stats[$bowler]['balls_bowled']++;
                        $stats[$bowler]['runs_conceded'] += $rob;
                        $overRuns += $rob;
                        $totalRuns += $rob;

                        if ($isW) {
                            $stats[$str]['is_out'] = 1;
                            $stats[$bowler]['wickets']++;
                            $totalWkts++;
                            $strikerIdx = $nextIdx++;
                        } elseif ($rob % 2 === 1) {
                            [$strikerIdx, $nonStrikerIdx] = [$nonStrikerIdx, $strikerIdx];
                        }
                    }
                    if ($overRuns === 0) $stats[$bowler]['maiden_overs']++;
                    [$strikerIdx, $nonStrikerIdx] = [$nonStrikerIdx, $strikerIdx];
                }
                return ['runs' => $totalRuns, 'wickets' => $totalWkts, 'stats' => $stats];
            };

            $inn1 = $simulateInnings(1, $teamPlayers[0], $teamPlayers[1], [
                [4, 0, 6, 1, 2, 1],
                [1, 4, 'W', 0, 2, 4],
                [6, 1, 4, 0, 6, 1],
                [0, 2, 'W', 4, 1, 2],
                [6, 4, 1, 6, 'W', 2],
            ]);
            $inn2 = $simulateInnings(2, $teamPlayers[1], $teamPlayers[0], [
                [1, 4, 2, 0, 6, 1],
                [4, 1, 0, 'W', 4, 1],
                [2, 6, 1, 4, 0, 2],
                ['W', 1, 4, 2, 'W', 1],
                [6, 1, 2, 4, 0, 1],
            ]);

            $rules = cp_get_scoring_rules($tid)['rules'];
            $insStat = $pdo->prepare('
                INSERT INTO player_match_stats (match_id, player_id, innings_number, runs, fours, sixes, wickets, catches, runouts, stumpings, maiden_overs, balls_faced, strike_rate, economy, balls_bowled, runs_conceded, is_out, fantasy_points, points)
                VALUES (:mid, :pid, :inn, :runs, :fours, :sixes, :wkts, :cat, 0, 0, :mdn, :bf, :sr, :econ, :bb, :rc, :isout, :pts, :pts)
            ');
            $momId = null; $momPts = -1;
            $playerMatchTotals = [];

            foreach ([1 => $inn1['stats'], 2 => $inn2['stats']] as $innNo => $stMap) {
                foreach ($stMap as $pid => $s) {
                    $bd = cp_calculate_points_breakdown($s, $rules);
                    $sr = $s['balls_faced'] > 0 ? round(($s['runs'] / $s['balls_faced']) * 100, 2) : 0.0;
                    $econ = $s['balls_bowled'] > 0 ? round($s['runs_conceded'] / ($s['balls_bowled'] / 6), 2) : 0.0;
                    $insStat->execute([
                        ':mid' => $m1, ':pid' => $pid, ':inn' => $innNo,
                        ':runs' => $s['runs'], ':fours' => $s['fours'], ':sixes' => $s['sixes'],
                        ':wkts' => $s['wickets'], ':cat' => $s['catches'], ':mdn' => $s['maiden_overs'],
                        ':bf' => $s['balls_faced'], ':sr' => $sr, ':econ' => $econ,
                        ':bb' => $s['balls_bowled'], ':rc' => $s['runs_conceded'], ':isout' => $s['is_out'],
                        ':pts' => (int)$bd['total_pts'],
                    ]);
                    $playerMatchTotals[$pid] = ($playerMatchTotals[$pid] ?? 0) + (int)$bd['total_pts'];
                }
            }
            foreach ($playerMatchTotals as $pid => $tot) {
                if ($tot > $momPts) { $momPts = $tot; $momId = $pid; }
            }

            $winnerIdx = $inn1['runs'] >= $inn2['runs'] ? 0 : 1;
            $margin = abs($inn1['runs'] - $inn2['runs']);
            $resSummary = $winnerIdx === 0
                ? $teamNames[0] . " won by {$margin} runs"
                : $teamNames[1] . ' won by ' . (10 - $inn2['wickets']) . ' wickets';
            $pdo->prepare('UPDATE matches SET winner_team_id = :w, result_summary = :rs, man_of_match_player_id = :mom, man_of_match_points = :mp WHERE id = :mid')
                ->execute([':w' => $teamIds[$winnerIdx], ':rs' => $resSummary, ':mom' => $momId, ':mp' => max(0, $momPts), ':mid' => $m1]);

            // 5. Match 2 (Scheduled — open for Fantasy XI picks!)
            $pdo->prepare('
                INSERT INTO matches (match_name, match_date, venue, overs_limit, total_overs, wickets_limit, tournament_id, team_a_id, team_b_id, status, owner_user_id)
                VALUES (:n, :d, :v, 5, 5, 10, :tid, :ta, :tb, \'scheduled\', :oid)
            ')->execute([
                ':n' => 'Solar Panthers vs Nightmare Royals',
                ':d' => date('Y-m-d', strtotime('+1 day')),
                ':v' => 'Broadcast Arena Stadium',
                ':tid' => $tid,
                ':ta' => $teamIds[2],
                ':tb' => $teamIds[3],
                ':oid' => (int)(current_user()['id'] ?? 0) ?: null,
            ]);
            $m2 = (int)$pdo->lastInsertId();

            // 6. Seed Auction Purses & Sample Lots (optional if table exists)
            try {
                foreach ($teamIds as $ti) {
                    $pdo->prepare('INSERT IGNORE INTO auction_budgets (tournament_id, team_id, starting_purse, remaining_purse, max_players) VALUES (:tid, :t, 10000, 10000, 10)')
                        ->execute([':tid' => $tid, ':t' => $ti]);
                }
                foreach (array_slice($teamPlayers[0], 0, 4) as $pi => $pid) {
                    $pdo->prepare('INSERT IGNORE INTO auction_lots (tournament_id, player_id, base_price, status) VALUES (:tid, :pid, :bp, \'pending\')')
                        ->execute([':tid' => $tid, ':pid' => $pid, ':bp' => 500 + ($pi * 250)]);
                }
            } catch (Throwable $e) {}

            $pdo->commit();
            $seededSummary = [
                'tournament_id' => $tid,
                'match1_id' => $m1,
                'match2_id' => $m2,
                'inn1' => $inn1['runs'] . '/' . $inn1['wickets'],
                'inn2' => $inn2['runs'] . '/' . $inn2['wickets'],
                'result' => $resSummary,
            ];
            $msg = 'Showcase demo tournament seeded successfully!';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $err = $e->getMessage();
        }
    }
}

$cpPageTitle = 'Seed Demo Tournament — ' . APP_NAME;
require_once __DIR__ . '/header.php';
?>

<div class="admin-shell">
  <?php require_once __DIR__ . '/admin_sidebar.php'; ?>
  <div class="flex-grow-1">
    <div class="cp-card p-4 p-md-5">
      <div class="cp-section-label"><i class="fas fa-magic me-1"></i> Showcase Seeder</div>
      <h2 class="fw-bold mb-1">1-Click Demo Tournament Seeder</h2>
      <div class="cp-muted mb-4">
        Populate a realistic tournament (<strong>CricketPoints Premier League</strong>) with 4 teams, 24 players,
        a completed 5-over match with full spatial shot wheels &amp; bowling pitch heatmaps, auction purses, and an upcoming unlocked match ready for Fantasy XI picks.
      </div>

      <?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
      <?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>

      <?php if ($seededSummary): ?>
        <div class="cp-kpi p-4 mb-4">
          <div class="fw-bold text-success mb-2">Seeded Results</div>
          <div class="small mb-3">
            Innings 1: <strong><?= h($seededSummary['inn1']) ?></strong> • Innings 2: <strong><?= h($seededSummary['inn2']) ?></strong> • <?= h($seededSummary['result']) ?>
          </div>
          <div class="d-flex flex-wrap gap-2">
            <a href="match_scoreboard.php?match_id=<?= (int)$seededSummary['match1_id'] ?>" class="btn btn-sm btn-cp">Open 3D Scoreboard</a>
            <a href="match_report.php?match_id=<?= (int)$seededSummary['match1_id'] ?>" target="_blank" class="btn btn-sm btn-outline-success">PDF Report</a>
            <a href="wagon_wheel.php?match_id=<?= (int)$seededSummary['match1_id'] ?>" class="btn btn-sm btn-outline-warning">Wagon Wheel</a>
            <a href="head_to_head.php" class="btn btn-sm btn-outline-info">H2H Pitch Heatmap</a>
            <a href="fantasy.php?match_id=<?= (int)$seededSummary['match2_id'] ?>" class="btn btn-sm btn-outline-light">Fantasy XI (Unlocked)</a>
            <a href="tournament.php?id=<?= (int)$seededSummary['tournament_id'] ?>" class="btn btn-sm btn-outline-light">Tournament Hub</a>
          </div>
        </div>
      <?php endif; ?>

      <form method="post">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-cp px-4" onclick="return confirm('Seed the showcase demo tournament now?');">
          <i class="fas fa-bolt me-2"></i>Seed Showcase Tournament
        </button>
      </form>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
