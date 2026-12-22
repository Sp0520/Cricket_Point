<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/points_rules.php';

$u = current_user();
$isAdmin = is_admin_user();
$isOrganizer = is_organizer_user();
$canEdit = $isAdmin || $isOrganizer;

$pdo = db();
$tournaments = [];
try {
    if ($isAdmin) {
        $tournaments = $pdo->query('SELECT id, tournament_name FROM tournaments ORDER BY start_date DESC, id DESC')->fetchAll() ?: [];
    } elseif ($isOrganizer) {
        $st = $pdo->prepare('SELECT id, tournament_name FROM tournaments WHERE owner_user_id = :oid ORDER BY start_date DESC, id DESC');
        $st->execute([':oid' => (int)($u['id'] ?? 0)]);
        $tournaments = $st->fetchAll() ?: [];
    } else {
        $tournaments = $pdo->query('SELECT id, tournament_name FROM tournaments ORDER BY start_date DESC, id DESC LIMIT 20')->fetchAll() ?: [];
    }
} catch (Throwable $e) {
    $tournaments = [];
}

$selectedTid = isset($_GET['tournament_id']) && $_GET['tournament_id'] !== '' ? (int)$_GET['tournament_id'] : null;
if ($selectedTid !== null && $selectedTid <= 0) {
    $selectedTid = null;
}

$msg = '';
$err = '';
$presets = cp_scoring_presets();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
    if (!verify_csrf_token()) {
        $err = 'Invalid CSRF token. Please refresh and try again.';
    } else {
        $postTid = isset($_POST['tournament_id']) && $_POST['tournament_id'] !== '' ? (int)$_POST['tournament_id'] : null;
        if ($postTid !== null && $postTid <= 0) {
            $postTid = null;
        }
        // Only admins can edit global default rules; organizers can edit only their own tournaments.
        if ($postTid === null && !$isAdmin) {
            $err = 'Only admins can modify global default scoring rules. Select one of your tournaments.';
        } elseif ($postTid !== null && !$isAdmin) {
            $chk = $pdo->prepare('SELECT owner_user_id FROM tournaments WHERE id = :id LIMIT 1');
            $chk->execute([':id' => $postTid]);
            $tRow = $chk->fetch();
            if (!$tRow || (int)$tRow['owner_user_id'] !== (int)($u['id'] ?? 0)) {
                $err = 'Access Denied: You can only configure rules for your own tournaments.';
            }
        }

        if ($err === '') {
            if (!empty($_POST['recalculate_points'])) {
                // Recompute points across all matching matches using the saved rules
                try {
                    if ($postTid !== null) {
                        $mSt = $pdo->prepare('SELECT id FROM matches WHERE tournament_id = :tid');
                        $mSt->execute([':tid' => $postTid]);
                    } else {
                        $mSt = $pdo->query('SELECT id FROM matches');
                    }
                    $mIds = $mSt ? ($mSt->fetchAll(PDO::FETCH_COLUMN) ?: []) : [];
                    $activeRuleSet = cp_get_scoring_rules($postTid)['rules'];
                    $updSt = $pdo->prepare('UPDATE player_match_stats SET points = :pts, fantasy_points = :fp WHERE id = :id');
                    $recalcCount = 0;
                    foreach ($mIds as $midVal) {
                        $midInt = (int)$midVal;
                        $rowsSt = $pdo->prepare('SELECT * FROM player_match_stats WHERE match_id = :mid');
                        $rowsSt->execute([':mid' => $midInt]);
                        foreach ($rowsSt->fetchAll() ?: [] as $sr) {
                            $bd = cp_calculate_points_breakdown($sr, $activeRuleSet);
                            $updSt->execute([':pts' => $bd['total_pts'], ':fp' => $bd['total_pts'], ':id' => (int)$sr['id']]);
                            $recalcCount++;
                        }
                        // Refresh Man of the Match for each recalculated match
                        $momSt = $pdo->prepare('SELECT player_id, SUM(points) AS tot FROM player_match_stats WHERE match_id = :mid GROUP BY player_id ORDER BY tot DESC LIMIT 1');
                        $momSt->execute([':mid' => $midInt]);
                        $mom = $momSt->fetch();
                        if ($mom) {
                            $pdo->prepare('UPDATE matches SET man_of_match_player_id = :pid, man_of_match_points = :pts WHERE id = :mid')
                                ->execute([':pid' => (int)$mom['player_id'], ':pts' => (int)$mom['tot'], ':mid' => $midInt]);
                        }
                    }
                    $selectedTid = $postTid;
                    $msg = "Recalculated points for {$recalcCount} player stat row(s) across " . count($mIds) . ' match(es)!';
                } catch (Throwable $e) {
                    $err = 'Recalculation failed: ' . $e->getMessage();
                }
            } else {
                $presetName = (string)($_POST['preset_name'] ?? 'custom');
                if (!empty($_POST['apply_preset']) && isset($presets[$presetName])) {
                    $rulesData = $presets[$presetName];
                } else {
                    $rulesData = [
                        'run' => (int)($_POST['run'] ?? 1),
                        'four_bonus' => (int)($_POST['four_bonus'] ?? 4),
                        'six_bonus' => (int)($_POST['six_bonus'] ?? 8),
                        'wicket' => (int)($_POST['wicket'] ?? 10),
                        'catch' => (int)($_POST['catch'] ?? 6),
                        'runout' => (int)($_POST['runout'] ?? 6),
                        'stumping' => (int)($_POST['stumping'] ?? 8),
                        'maiden_over' => (int)($_POST['maiden_over'] ?? 12),
                        'fifty_bonus' => (int)($_POST['fifty_bonus'] ?? 0),
                        'hundred_bonus' => (int)($_POST['hundred_bonus'] ?? 0),
                        'three_wkt_bonus' => (int)($_POST['three_wkt_bonus'] ?? 0),
                        'five_wkt_bonus' => (int)($_POST['five_wkt_bonus'] ?? 0),
                        'duck_penalty' => (int)($_POST['duck_penalty'] ?? 0),
                        'sr_bonus_enabled' => !empty($_POST['sr_bonus_enabled']) ? 1 : 0,
                        'econ_bonus_enabled' => !empty($_POST['econ_bonus_enabled']) ? 1 : 0,
                    ];
                }

                try {
                    cp_save_scoring_rules($postTid, $presetName, $rulesData, (int)($u['id'] ?? 0));
                    $selectedTid = $postTid;
                    $msg = 'Scoring rules saved successfully!';
                } catch (Throwable $e) {
                    $err = 'Unable to save rules. Please make sure the latest DB migration has been run.';
                }
            }
        }
    }
}

$activeConfig = cp_get_scoring_rules($selectedTid);
$activeRules = $activeConfig['rules'];

require_once __DIR__ . '/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
  <div>
    <div class="cp-section-label"><i class="fas fa-cogs me-1"></i> Scoring Engine</div>
    <h2 class="fw-bold mb-1"><i class="fas fa-sliders-h text-success me-2"></i>Points System &amp; Rules</h2>
    <div class="cp-muted">Unified scoring configuration for Classic Club, Dream11 Fantasy, T10 Blitz, and Gully Cricket.</div>
  </div>
  <form method="get" class="d-flex gap-2 align-items-center">
    <select name="tournament_id" class="form-select" onchange="this.form.submit()" style="min-width:240px;">
      <option value="">Global Default Rules</option>
      <?php foreach ($tournaments as $t): ?>
        <option value="<?= (int)$t['id'] ?>" <?= $selectedTid === (int)$t['id'] ? 'selected' : '' ?>>
          <?= h((string)$t['tournament_name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </form>
</div>

<?php if ($msg): ?>
  <div class="alert alert-success"><?= h($msg) ?></div>
<?php endif; ?>
<?php if ($err): ?>
  <div class="alert alert-danger"><?= h($err) ?></div>
<?php endif; ?>

<div class="row g-4">
  <!-- Presets -->
  <div class="col-lg-5">
    <div class="cp-card p-4 h-100">
      <h5 class="fw-bold mb-3">Quick Presets</h5>
      <div class="vstack gap-3">
        <?php foreach ($presets as $key => $p): ?>
          <div class="p-3 rounded border <?= $activeConfig['preset_name'] === $key ? 'border-success bg-success bg-opacity-10' : 'border-secondary' ?>">
            <div class="d-flex justify-content-between align-items-start gap-2">
              <div>
                <div class="fw-bold"><?= h($p['label']) ?></div>
                <div class="small cp-muted"><?= h($p['description']) ?></div>
              </div>
              <?php if ($activeConfig['preset_name'] === $key): ?>
                <span class="badge bg-success rounded-pill">Active</span>
              <?php endif; ?>
            </div>
            <div class="small mt-2 cp-muted">
              Run: <strong class="text-light"><?= (int)$p['run'] ?></strong> ·
              4s: <strong class="text-light">+<?= (int)$p['four_bonus'] ?></strong> ·
              6s: <strong class="text-light">+<?= (int)$p['six_bonus'] ?></strong> ·
              Wkt: <strong class="text-light"><?= (int)$p['wicket'] ?></strong> ·
              Catch: <strong class="text-light"><?= (int)$p['catch'] ?></strong>
            </div>
            <?php if ($canEdit && ($selectedTid !== null || $isAdmin)): ?>
              <form method="post" class="mt-2">
                <?= csrf_field() ?>
                <input type="hidden" name="tournament_id" value="<?= $selectedTid !== null ? (int)$selectedTid : '' ?>">
                <input type="hidden" name="preset_name" value="<?= h($key) ?>">
                <input type="hidden" name="apply_preset" value="1">
                <button type="submit" class="btn btn-sm btn-outline-success">Apply <?= h($p['label']) ?></button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <!-- Active Rules / Editor -->
  <div class="col-lg-7">
    <div class="cp-card p-4 h-100">
      <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="fw-bold mb-0">
          <?= $selectedTid ? 'Tournament Rules' : 'Global Default Rules' ?>
        </h5>
        <span class="badge bg-dark border border-secondary text-uppercase"><?= h($activeConfig['source']) ?></span>
      </div>

      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="tournament_id" value="<?= $selectedTid !== null ? (int)$selectedTid : '' ?>">
        <input type="hidden" name="preset_name" value="custom">

        <div class="row g-3">
          <div class="col-12"><h6 class="text-success fw-semibold mb-0">Batting</h6></div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">Per Run</label>
            <input type="number" class="form-control" name="run" value="<?= (int)$activeRules['run'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">Four Bonus</label>
            <input type="number" class="form-control" name="four_bonus" value="<?= (int)$activeRules['four_bonus'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">Six Bonus</label>
            <input type="number" class="form-control" name="six_bonus" value="<?= (int)$activeRules['six_bonus'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">Half-Century (50)</label>
            <input type="number" class="form-control" name="fifty_bonus" value="<?= (int)$activeRules['fifty_bonus'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">Century (100)</label>
            <input type="number" class="form-control" name="hundred_bonus" value="<?= (int)$activeRules['hundred_bonus'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">Duck Penalty</label>
            <input type="number" class="form-control" name="duck_penalty" value="<?= (int)$activeRules['duck_penalty'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>

          <div class="col-12 mt-3"><h6 class="text-success fw-semibold mb-0">Bowling</h6></div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">Per Wicket</label>
            <input type="number" class="form-control" name="wicket" value="<?= (int)$activeRules['wicket'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">Maiden Over</label>
            <input type="number" class="form-control" name="maiden_over" value="<?= (int)$activeRules['maiden_over'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">3-Wicket Haul</label>
            <input type="number" class="form-control" name="three_wkt_bonus" value="<?= (int)$activeRules['three_wkt_bonus'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-6 col-md-4">
            <label class="form-label small cp-muted">5-Wicket Haul</label>
            <input type="number" class="form-control" name="five_wkt_bonus" value="<?= (int)$activeRules['five_wkt_bonus'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>

          <div class="col-12 mt-3"><h6 class="text-success fw-semibold mb-0">Fielding</h6></div>
          <div class="col-4">
            <label class="form-label small cp-muted">Catch</label>
            <input type="number" class="form-control" name="catch" value="<?= (int)$activeRules['catch'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-4">
            <label class="form-label small cp-muted">Run Out</label>
            <input type="number" class="form-control" name="runout" value="<?= (int)$activeRules['runout'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>
          <div class="col-4">
            <label class="form-label small cp-muted">Stumping</label>
            <input type="number" class="form-control" name="stumping" value="<?= (int)$activeRules['stumping'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
          </div>

          <div class="col-12 mt-3">
            <div class="form-check form-switch mb-2">
              <input class="form-check-input" type="checkbox" name="sr_bonus_enabled" id="srBonus" value="1" <?= !empty($activeRules['sr_bonus_enabled']) ? 'checked' : '' ?> <?= $canEdit ? '' : 'disabled' ?>>
              <label class="form-check-label small" for="srBonus">Enable Strike Rate Bonus (15+ balls faced)</label>
            </div>
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" name="econ_bonus_enabled" id="econBonus" value="1" <?= !empty($activeRules['econ_bonus_enabled']) ? 'checked' : '' ?> <?= $canEdit ? '' : 'disabled' ?>>
              <label class="form-check-label small" for="econBonus">Enable Economy Rate Bonus (1+ over bowled)</label>
            </div>
          </div>

          <?php if ($canEdit && ($selectedTid !== null || $isAdmin)): ?>
            <div class="col-12 mt-3 d-flex flex-wrap gap-2">
              <button type="submit" class="btn btn-cp px-4"><i class="fas fa-save me-1"></i> Save Custom Rules</button>
              <button type="submit" name="recalculate_points" value="1" class="btn btn-outline-warning px-4" onclick="return confirm('Recalculate points & Man of the Match for all matching matches using the currently active rules?');">
                <i class="fas fa-sync-alt me-1"></i> Recalculate Points
              </button>
            </div>
          <?php else: ?>
            <div class="col-12 mt-2 small cp-muted">Log in as Admin (or tournament Organizer) to customize these rules.</div>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
