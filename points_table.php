<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';

$pdo = db();
$tournaments = $pdo->query('SELECT id, tournament_name, start_date, overs_per_match FROM tournaments ORDER BY start_date DESC, id DESC')->fetchAll() ?: [];
$tournamentId = isset($_GET['tournament_id']) && $_GET['tournament_id'] !== '' ? (int)$_GET['tournament_id'] : (count($tournaments) > 0 ? (int)$tournaments[0]['id'] : 0);

$selectedTournament = null;
foreach ($tournaments as $t) {
    if ((int)$t['id'] === $tournamentId) {
        $selectedTournament = $t;
        break;
    }
}

/**
 * Compute Net Run Rate (NRR) & Tournament Standings from ball_by_ball / gully_state
 * Works cleanly even when matches are recorded via either scoring flow.
 */
$standings = [];
$completedMatches = [];
$knockoutBracket = ['semis' => [], 'final' => null];

$ensureTeam = static function (array &$table, int $teamId, string $teamName): void {
    if ($teamId <= 0) {
        return;
    }
    if (!isset($table[$teamId])) {
        $table[$teamId] = [
            'team_id' => $teamId,
            'team_name' => $teamName !== '' ? $teamName : ('Team #' . $teamId),
            'played' => 0,
            'won' => 0,
            'lost' => 0,
            'tied' => 0,
            'nr' => 0,
            'points' => 0,
            'runs_for' => 0,
            'balls_for' => 0,
            'runs_against' => 0,
            'balls_against' => 0,
            'nrr' => 0.0,
            'form' => [],
        ];
    }
};

$whereSql = $tournamentId > 0 ? 'WHERE m.tournament_id = :tid' : '';
$params = $tournamentId > 0 ? [':tid' => $tournamentId] : [];

$st = $pdo->prepare("
    SELECT m.*,
           ta.team_name AS team_a_name,
           tb.team_name AS team_b_name
    FROM matches m
    LEFT JOIN teams ta ON ta.id = m.team_a_id
    LEFT JOIN teams tb ON tb.id = m.team_b_id
    $whereSql
    ORDER BY m.match_date ASC, m.id ASC
");
$st->execute($params);
$matches = $st->fetchAll() ?: [];

foreach ($matches as $m) {
    $teamAId = (int)($m['team_a_id'] ?? 0);
    $teamBId = (int)($m['team_b_id'] ?? 0);
    if ($teamAId > 0) $ensureTeam($standings, $teamAId, (string)($m['team_a_name'] ?? ''));
    if ($teamBId > 0) $ensureTeam($standings, $teamBId, (string)($m['team_b_name'] ?? ''));

    $inn1Runs = 0; $inn1Balls = 0; $inn1Bat = 0;
    $inn2Runs = 0; $inn2Balls = 0; $inn2Bat = 0;
    $hasScore = false;
    $oversLimit = max(1, (int)($m['overs_limit'] ?? $m['total_overs'] ?? 20));
    $wicketsLimit = max(1, (int)($m['wickets_limit'] ?? 10));

    // Try ball_by_ball first
    $stB = $pdo->prepare('
        SELECT innings,
               SUM(total_runs) AS runs,
               SUM(CASE WHEN is_legal = 1 THEN 1 ELSE 0 END) AS balls,
               SUM(CASE WHEN is_wicket = 1 THEN 1 ELSE 0 END) AS wickets
        FROM ball_by_ball
        WHERE match_id = :mid
        GROUP BY innings
    ');
    $stB->execute([':mid' => (int)$m['id']]);
    $innRows = $stB->fetchAll() ?: [];

    if (count($innRows) >= 2) {
        $hasScore = true;
        $byInn = [];
        foreach ($innRows as $ir) {
            $byInn[(int)$ir['innings']] = $ir;
        }
        $inn1Runs = (int)($byInn[1]['runs'] ?? 0);
        $inn1Balls = (int)($byInn[1]['balls'] ?? 0);
        if ((int)($byInn[1]['wickets'] ?? 0) >= $wicketsLimit) {
            $inn1Balls = $oversLimit * 6; // ICC all-out rule for NRR
        }
        $inn2Runs = (int)($byInn[2]['runs'] ?? 0);
        $inn2Balls = (int)($byInn[2]['balls'] ?? 0);
        if ((int)($byInn[2]['wickets'] ?? 0) >= $wicketsLimit) {
            $inn2Balls = $oversLimit * 6;
        }
        // Innings 2 batting team is usually matches.batting_team_id
        $inn2Bat = (int)($m['batting_team_id'] ?? $teamBId);
        $inn1Bat = ($inn2Bat === $teamAId) ? $teamBId : $teamAId;
    } elseif (!empty($m['gully_state'])) {
        $gs = json_decode((string)$m['gully_state'], true);
        if (is_array($gs) && !empty($gs['innings1_summary']) && (int)($gs['innings'] ?? 1) === 2) {
            $inn1 = $gs['innings1_summary'];
            $inn1Runs = (int)($inn1['runs'] ?? 0);
            $inn1Balls = (int)($inn1['balls'] ?? 0);
            $inn1Bat = (int)($inn1['batting_team_id'] ?? $teamAId);
            if ((int)($inn1['wickets'] ?? 0) >= $wicketsLimit) {
                $inn1Balls = $oversLimit * 6;
            }
            $inn2Runs = (int)($gs['runs'] ?? 0);
            $inn2Balls = (int)($gs['balls'] ?? 0);
            $inn2Bat = (int)($gs['batting_team_id'] ?? $teamBId);
            if ((int)($gs['wickets'] ?? 0) >= $wicketsLimit) {
                $inn2Balls = $oversLimit * 6;
            }
            $isFinished = ($m['status'] ?? '') === 'completed'
                || $inn2Runs >= ($inn1Runs + 1)
                || $inn2Balls >= ($oversLimit * 6)
                || (int)($gs['wickets'] ?? 0) >= $wicketsLimit;
            $hasScore = $isFinished && $inn1Bat > 0 && $inn2Bat > 0 && $inn1Bat !== $inn2Bat;
        }
    }

    if (!$hasScore || $inn1Bat <= 0 || $inn2Bat <= 0) {
        continue;
    }

    $ensureTeam($standings, $inn1Bat, $inn1Bat === $teamAId ? (string)($m['team_a_name'] ?? '') : (string)($m['team_b_name'] ?? ''));
    $ensureTeam($standings, $inn2Bat, $inn2Bat === $teamAId ? (string)($m['team_a_name'] ?? '') : (string)($m['team_b_name'] ?? ''));

    $standings[$inn1Bat]['played']++;
    $standings[$inn2Bat]['played']++;
    $standings[$inn1Bat]['runs_for'] += $inn1Runs;
    $standings[$inn1Bat]['balls_for'] += max(1, $inn1Balls);
    $standings[$inn1Bat]['runs_against'] += $inn2Runs;
    $standings[$inn1Bat]['balls_against'] += max(1, $inn2Balls);

    $standings[$inn2Bat]['runs_for'] += $inn2Runs;
    $standings[$inn2Bat]['balls_for'] += max(1, $inn2Balls);
    $standings[$inn2Bat]['runs_against'] += $inn1Runs;
    $standings[$inn2Bat]['balls_against'] += max(1, $inn1Balls);

    $resultText = '';
    if ($inn1Runs > $inn2Runs) {
        $standings[$inn1Bat]['won']++;
        $standings[$inn1Bat]['points'] += 2;
        $standings[$inn1Bat]['form'][] = 'W';
        $standings[$inn2Bat]['lost']++;
        $standings[$inn2Bat]['form'][] = 'L';
        $resultText = $standings[$inn1Bat]['team_name'] . ' won by ' . ($inn1Runs - $inn2Runs) . ' runs';
    } elseif ($inn2Runs > $inn1Runs) {
        $standings[$inn2Bat]['won']++;
        $standings[$inn2Bat]['points'] += 2;
        $standings[$inn2Bat]['form'][] = 'W';
        $standings[$inn1Bat]['lost']++;
        $standings[$inn1Bat]['form'][] = 'L';
        $resultText = $standings[$inn2Bat]['team_name'] . ' won chasing ' . ($inn1Runs + 1);
    } else {
        $standings[$inn1Bat]['tied']++;
        $standings[$inn2Bat]['tied']++;
        $standings[$inn1Bat]['points'] += 1;
        $standings[$inn2Bat]['points'] += 1;
        $standings[$inn1Bat]['form'][] = 'T';
        $standings[$inn2Bat]['form'][] = 'T';
        $resultText = 'Match Tied';
    }

    $completedMatches[] = [
        'id' => (int)$m['id'],
        'match_name' => (string)$m['match_name'],
        'match_date' => (string)$m['match_date'],
        'team1' => $standings[$inn1Bat]['team_name'] . " ({$inn1Runs})",
        'team2' => $standings[$inn2Bat]['team_name'] . " ({$inn2Runs})",
        'result' => $resultText,
    ];
}

// Calculate NRR
foreach ($standings as &$row) {
    $rrFor = $row['balls_for'] > 0 ? ($row['runs_for'] / ($row['balls_for'] / 6)) : 0.0;
    $rrAgainst = $row['balls_against'] > 0 ? ($row['runs_against'] / ($row['balls_against'] / 6)) : 0.0;
    $row['nrr'] = round($rrFor - $rrAgainst, 3);
    $row['form'] = array_slice($row['form'], -5);
}
unset($row);

$tableRows = array_values($standings);
usort($tableRows, static function (array $a, array $b): int {
    if ($b['points'] !== $a['points']) return $b['points'] <=> $a['points'];
    if ($b['nrr'] !== $a['nrr']) return $b['nrr'] <=> $a['nrr'];
    if ($b['won'] !== $a['won']) return $b['won'] <=> $a['won'];
    return strcmp($a['team_name'], $b['team_name']);
});

if (count($tableRows) >= 4) {
    $knockoutBracket['semis'] = [
        ['label' => 'Semi-Final 1', 'a' => '#1 ' . $tableRows[0]['team_name'], 'b' => '#4 ' . $tableRows[3]['team_name']],
        ['label' => 'Semi-Final 2', 'a' => '#2 ' . $tableRows[1]['team_name'], 'b' => '#3 ' . $tableRows[2]['team_name']],
    ];
    $knockoutBracket['final'] = ['label' => 'Grand Final', 'a' => 'Winner SF1', 'b' => 'Winner SF2'];
} elseif (count($tableRows) >= 2) {
    $knockoutBracket['final'] = ['label' => 'Grand Final', 'a' => '#1 ' . $tableRows[0]['team_name'], 'b' => '#2 ' . $tableRows[1]['team_name']];
}

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-ranking-star me-1"></i> Tournament Standings</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-table text-success me-2"></i>Points Table &amp; Net Run Rate</h2>
    <div class="cp-muted">Auto-computed standings, recent form, NRR, and projected knockout bracket.</div>
  </div>
  <form method="get" class="d-flex gap-2 align-items-center">
    <select name="tournament_id" class="form-select" onchange="this.form.submit()" style="min-width:240px;">
      <option value="">All Tournaments</option>
      <?php foreach ($tournaments as $t): ?>
        <option value="<?= (int)$t['id'] ?>" <?= $tournamentId === (int)$t['id'] ? 'selected' : '' ?>>
          <?= h((string)$t['tournament_name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
    <?php if ($tournamentId > 0): ?>
      <a class="btn btn-outline-success" href="leaderboard.php?tournament_id=<?= (int)$tournamentId ?>">Caps & MVP</a>
    <?php endif; ?>
  </form>
</div>

<div class="cp-card p-3 p-md-4 mb-4">
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead>
        <tr>
          <th style="width:60px;">Pos</th>
          <th>Team</th>
          <th class="text-center">P</th>
          <th class="text-center">W</th>
          <th class="text-center">L</th>
          <th class="text-center">T</th>
          <th class="text-center">Pts</th>
          <th class="text-end">NRR</th>
          <th class="text-center">Last 5</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$tableRows): ?>
          <tr><td colspan="9" class="cp-muted py-4 text-center">No completed matches with two innings recorded yet.</td></tr>
        <?php else: ?>
          <?php foreach ($tableRows as $i => $r): ?>
            <?php $qualifies = count($tableRows) >= 4 ? $i < 4 : $i < 2; ?>
            <tr>
              <td class="fw-bold">
                <?= $i + 1 ?>
                <?php if ($qualifies): ?><span class="badge bg-success ms-1" title="Qualification Zone">Q</span><?php endif; ?>
              </td>
              <td class="fw-bold"><?= h($r['team_name']) ?></td>
              <td class="text-center"><?= (int)$r['played'] ?></td>
              <td class="text-center text-success fw-semibold"><?= (int)$r['won'] ?></td>
              <td class="text-center text-danger"><?= (int)$r['lost'] ?></td>
              <td class="text-center cp-muted"><?= (int)$r['tied'] ?></td>
              <td class="text-center fw-bold fs-6 text-white"><?= (int)$r['points'] ?></td>
              <td class="text-end font-monospace <?= $r['nrr'] >= 0 ? 'text-success' : 'text-danger' ?>">
                <?= ($r['nrr'] >= 0 ? '+' : '') . number_format($r['nrr'], 3) ?>
              </td>
              <td class="text-center">
                <?php if (!$r['form']): ?>
                  <span class="cp-muted small">—</span>
                <?php else: ?>
                  <div class="d-inline-flex gap-1">
                    <?php foreach ($r['form'] as $f): ?>
                      <span class="badge <?= $f === 'W' ? 'bg-success' : ($f === 'L' ? 'bg-danger' : 'bg-secondary') ?>" style="width:22px;padding:4px 0;"><?= h($f) ?></span>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($knockoutBracket['final'] !== null): ?>
  <div class="cp-card p-4 mb-4">
    <h5 class="fw-bold mb-3"><i class="fas fa-sitemap text-info me-2"></i>Projected Knockout Bracket</h5>
    <div class="row g-3 align-items-center">
      <?php if ($knockoutBracket['semis']): ?>
        <div class="col-md-6 vstack gap-3">
          <?php foreach ($knockoutBracket['semis'] as $sf): ?>
            <div class="p-3 rounded border border-secondary bg-dark bg-opacity-50">
              <div class="small text-info fw-semibold mb-2"><?= h($sf['label']) ?></div>
              <div class="d-flex justify-content-between py-1 border-bottom border-secondary border-opacity-50">
                <span class="fw-semibold"><?= h($sf['a']) ?></span>
                <span class="cp-muted small">vs</span>
              </div>
              <div class="d-flex justify-content-between py-1">
                <span class="fw-semibold"><?= h($sf['b']) ?></span>
                <span class="badge bg-dark border border-secondary">TBD</span>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <div class="<?= $knockoutBracket['semis'] ? 'col-md-6' : 'col-md-8 mx-auto' ?>">
        <div class="p-4 rounded border border-warning bg-warning bg-opacity-10 text-center">
          <div class="text-warning fw-bold mb-2"><i class="fas fa-trophy me-1"></i> <?= h($knockoutBracket['final']['label']) ?></div>
          <div class="fs-5 fw-bold"><?= h($knockoutBracket['final']['a']) ?></div>
          <div class="small cp-muted my-1">VS</div>
          <div class="fs-5 fw-bold"><?= h($knockoutBracket['final']['b']) ?></div>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>

<?php if ($completedMatches): ?>
  <div class="cp-card p-4">
    <h5 class="fw-bold mb-3">Completed Results</h5>
    <div class="row g-3">
      <?php foreach ($completedMatches as $cm): ?>
        <div class="col-md-6 col-lg-4">
          <div class="p-3 rounded border border-secondary h-100">
            <div class="d-flex justify-content-between small cp-muted mb-1">
              <span><?= h($cm['match_date']) ?></span>
              <a href="match.php?id=<?= (int)$cm['id'] ?>" class="text-success text-decoration-none">Scorecard →</a>
            </div>
            <div class="fw-semibold"><?= h($cm['team1']) ?></div>
            <div class="fw-semibold"><?= h($cm['team2']) ?></div>
            <div class="small text-info mt-2"><?= h($cm['result']) ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
