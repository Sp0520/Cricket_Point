<?php
declare(strict_types=1);

/**
 * CSV Exporter with spreadsheet formula-injection protection.
 * Supports: ?type=leaderboard | scorecard | squads
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/repo.php';

$type = (string)($_GET['type'] ?? 'leaderboard');
$tid = isset($_GET['tournament_id']) && $_GET['tournament_id'] !== '' ? (int)$_GET['tournament_id'] : 0;
$matchId = isset($_GET['match_id']) ? (int)$_GET['match_id'] : 0;

function csv_safe($value): string
{
    $str = (string)$value;
    // Prevent CSV formula injection (=, +, -, @, tab, CR)
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

function send_csv(string $filename, array $headers, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, array_map('csv_safe', $row));
    }
    fclose($out);
    exit;
}

$pdo = db();

if ($type === 'scorecard' && $matchId > 0) {
    $rows = fetch_match_scorecard($matchId);
    $csvRows = array_map(static fn($r) => [
        $r['full_name'], $r['runs'], $r['fours'], $r['sixes'],
        $r['wickets'], $r['catches'], $r['runouts'], $r['stumpings'],
        $r['maiden_overs'], $r['points']
    ], $rows);
    send_csv(
        "match_{$matchId}_scorecard.csv",
        ['Player', 'Runs', 'Fours', 'Sixes', 'Wickets', 'Catches', 'Runouts', 'Stumpings', 'Maidens', 'Points'],
        $csvRows
    );
}

if ($type === 'squads' && $tid > 0) {
    $st = $pdo->prepare('
        SELECT tm.team_name, p.full_name, ts.role, ts.jersey_number
        FROM tournament_squads ts
        JOIN teams tm ON tm.id = ts.team_id
        JOIN players p ON p.id = ts.player_id
        WHERE ts.tournament_id = :tid
        ORDER BY tm.team_name ASC, p.full_name ASC
    ');
    $st->execute([':tid' => $tid]);
    $csvRows = array_map(static fn($r) => [
        $r['team_name'], $r['full_name'], $r['role'], $r['jersey_number'] ?? ''
    ], $st->fetchAll() ?: []);
    send_csv("tournament_{$tid}_squads.csv", ['Team', 'Player', 'Role', 'Jersey'], $csvRows);
}

// Default: Leaderboard
$join = $tid > 0 ? 'LEFT JOIN matches m ON m.id = s.match_id AND m.tournament_id = :tid' : '';
$cond = $tid > 0 ? 'm.id IS NOT NULL' : '1=1';
$st = $pdo->prepare("
    SELECT p.full_name,
           COALESCE(SUM(CASE WHEN {$cond} THEN s.runs ELSE 0 END), 0) AS runs,
           COALESCE(SUM(CASE WHEN {$cond} THEN s.fours ELSE 0 END), 0) AS fours,
           COALESCE(SUM(CASE WHEN {$cond} THEN s.sixes ELSE 0 END), 0) AS sixes,
           COALESCE(SUM(CASE WHEN {$cond} THEN s.wickets ELSE 0 END), 0) AS wickets,
           COALESCE(SUM(CASE WHEN {$cond} THEN s.points ELSE 0 END), 0) AS points
    FROM players p
    LEFT JOIN player_match_stats s ON s.player_id = p.id
    {$join}
    GROUP BY p.id, p.full_name
    ORDER BY points DESC, runs DESC
");
$st->execute($tid > 0 ? [':tid' => $tid] : []);
$csvRows = array_map(static fn($r) => [
    $r['full_name'], $r['runs'], $r['fours'], $r['sixes'], $r['wickets'], $r['points']
], $st->fetchAll() ?: []);
send_csv($tid > 0 ? "tournament_{$tid}_leaderboard.csv" : 'cricketpoints_leaderboard.csv', ['Player', 'Runs', 'Fours', 'Sixes', 'Wickets', 'Points'], $csvRows);
