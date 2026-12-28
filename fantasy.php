<?php
/**
 * Fantasy Football Cheat App — box version (fantasy.socialnews.xyz).
 *
 * Single-page app: weekly lineup optimizer, draft cheat sheet, waiver
 * wire and trade analyzer — all with Jev start/sit + value calls.
 * Box-native rebuild of the Muse artifact `fantasy-football-cheat-app`
 * (the artifact's hosted code cannot be exported, so this is a fresh
 * implementation of the same features in the tharoor-app pattern:
 * static index.html + this PHP backend + JSON files in data/).
 *
 * GET/POST ?action=... -> JSON. Actions:
 *   getState        (GET)  settings + roster + meta + week + counts
 *   listProfiles    (GET)  known profiles (name picker)
 *   createProfile   (POST) {name} — create a profile (migrates legacy data)
 *   refreshPlayers  (GET)  pull Sleeper pool + projections for this week
 *   refreshAll      (GET)  cron: refreshPlayers + Jev lineup + waiver cache
 *   saveRoster      (POST) {players:[ids]} — replace the roster
 *   getLineup       (GET)  Jev start/sit verdicts for the roster (?force=1 re-runs)
 *   draftBoard      (GET)  ADP board with tiers + mine/gone marks
 *   markDraft       (POST) {id, mark:"mine"|"gone"|"clear"}
 *   resetDraft      (POST) — clear all mine/gone marks
 *   draftValue      (POST) {id} — Jev value check for one board player
 *   applyAutoDraft  (POST) {players:[ids]} — apply the auto-drafted team (roster + mine marks)
 *   draftOptions    (GET)  auto-draft team + best strategy + best first pick (?run=1 for Jev)
 *   waiverList      (GET)  trending adds + Jev pickup calls (?force=1 re-runs)
 *   analyzeTrade    (POST) {give:[ids], receive:[ids]} — Jev verdict + fairness
 *   saveSettings    (POST) {scoring, slots, week, draft_slot, teams}
 *
 * Jev key, first hit wins (same order as tharoor.php's OpenRouter key):
 *   1. environment variable TYPESAFE_API_KEY
 *   2. config.php next to this file: define('TYPESAFE_API_KEY', '...');
 * No key is stored here or in the repo. Without a key every Jev call
 * returns a transparent stub verdict labelled jev-stub (see lib/jev.php).
 *
 * Data lives in data/*.json (flock-locked on write). No database, no
 * login — profiles are a name picker, not auth: roster, settings,
 * verdicts, draft marks and trades live per profile under
 * data/profiles/<slug>/, while players, projections, meta and the
 * waiver cache are shared. Rate limit: 20 Jev actions per IP
 * per hour (file-based, fails open), same approach as tharoor.php.
 */

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0'); // never leak PHP warnings into the JSON
set_time_limit(300);

require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/sleeper.php';
require_once __DIR__ . '/lib/jev.php';

define('RATE_DIR', DATA_DIR . '/ratelimit');

function fail($code, $msg) {
    http_response_code($code);
    echo json_encode(array('error' => $msg));
    exit;
}

function input_json() {
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return array();
    $d = json_decode($raw, true);
    return is_array($d) ? $d : array();
}

/** 20 Jev actions per IP per hour, file-based, fails open (tharoor pattern). */
function rate_ok() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
    $dir = RATE_DIR;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $file = $dir . '/' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $ip) . '.json';
    $now = time();
    $hits = array();
    if (file_exists($file)) {
        $hits = json_decode(@file_get_contents($file), true) ?: array();
        $hits = array_values(array_filter($hits, function ($t) use ($now) { return ($now - (int) $t) < 3600; }));
    }
    if (count($hits) >= 20) return false;
    $hits[] = $now;
    @file_put_contents($file, json_encode($hits), LOCK_EX);
    return true;
}

/* --- shared helpers --- */

function current_week($settings) {
    if (!empty($settings['week'])) return (int) $settings['week'];
    $meta = store_read('meta', array());
    if (!empty($meta['week'])) return (int) $meta['week'];
    list($st, $err) = sleeper_state();
    if ($err) return 16; // fallback only; refreshPlayers normally sets meta
    return (int) $st['week'];
}

function players_index() {
    $players = store_read('players', null);
    if (!$players) return array(null, 'No player data yet — run refresh first.');
    $by_id = array();
    foreach ($players as $p) $by_id[$p['id']] = $p;
    return array($by_id, null);
}

function projections_for($settings) {
    $meta = store_read('meta', array());
    $week = current_week($settings);
    $season = isset($meta['season']) ? $meta['season'] : date('Y');
    $proj = store_read('projections', null);
    if (!$proj || ($proj['_week'] ?? null) !== $week) return array(array(), $week, $season);
    $scoring = $settings['scoring'] ?? 'ppr';
    $pts = array();
    foreach ($proj['data'] as $id => $s) $pts[$id] = sleeper_points($s, $scoring);
    return array($pts, $week, $season);
}

/** Position average projection (for the Jev stub + state text). */
function pos_avg($players, $pts, $pos) {
    $vals = array();
    foreach ($players as $p) {
        if ($p['pos'] !== $pos) continue;
        if (isset($pts[$p['id']])) $vals[] = $pts[$p['id']];
    }
    if (!$vals) return 0.0;
    return round(array_sum($vals) / count($vals), 1);
}

/** Position rank of a player by projection (1 = best). */
function pos_rank($players, $pts, $player) {
    $list = array();
    foreach ($players as $p) {
        if ($p['pos'] !== $player['pos']) continue;
        if (!isset($pts[$p['id']])) continue;
        $list[] = array('id' => $p['id'], 'pts' => $pts[$p['id']]);
    }
    usort($list, function ($a, $b) { return $b['pts'] - $a['pts']; });
    foreach ($list as $i => $row) {
        if ($row['id'] === $player['id']) return $i + 1;
    }
    return count($list) + 1;
}

function pos_count($players, $pos) {
    $n = 0;
    foreach ($players as $p) if ($p['pos'] === $pos) $n++;
    return max(1, $n);
}

function is_out($p) {
    $s = strtoupper((string) ($p['injury_status'] ?? ''));
    return in_array($s, array('OUT', 'IR', 'SUSPENDED', 'PUP'), true);
}

function jev_state_lineup($p, $pts, $players, $week, $season) {
    $proj = isset($pts[$p['id']]) ? $pts[$p['id']] : 0.0;
    $avg = pos_avg($players, $pts, $p['pos']);
    $rank = pos_rank($players, $pts, $p);
    $inj = !empty($p['injury_status']) ? " Injury: {$p['injury_status']}" . (!empty($p['injury_body_part']) ? " ({$p['injury_body_part']})" : '') . '.' : ' No injury listed.';
    return "Week {$week}, {$season} NFL fantasy. {$p['name']} ({$p['pos']}, {$p['team']}). Sleeper projection {$proj} fantasy points (position average {$avg}). Ranked #{$rank} at {$p['pos']} by projection.{$inj}";
}

/** Pick starters from a roster by projection, honouring slots; OUT/IR excluded. */
function pick_starters($roster, $players, $pts, $slots) {
    $by_pos = array();
    foreach ($roster as $id) {
        if (!isset($players[$id])) continue;
        $p = $players[$id];
        if (is_out($p)) continue;
        $by_pos[$p['pos']][] = $p;
    }
    foreach ($by_pos as $pos => &$list) {
        usort($list, function ($a, $b) use ($pts) {
            return ($pts[$b['id']] ?? 0) - ($pts[$a['id']] ?? 0);
        });
    }
    unset($list);
    $starters = array();
    $used = array();
    $take = function ($pos, $n) use (&$by_pos, &$starters, &$used) {
        $got = 0;
        foreach (($by_pos[$pos] ?? array()) as $p) {
            if ($got >= $n) break;
            if (isset($used[$p['id']])) continue;
            $starters[] = $p;
            $used[$p['id']] = true;
            $got++;
        }
        return $got;
    };
    foreach (array('QB', 'RB', 'WR', 'TE', 'K', 'DEF') as $pos) {
        if (!empty($slots[$pos])) $take($pos, (int) $slots[$pos]);
    }
    // FLEX: best remaining RB/WR/TE.
    if (!empty($slots['FLEX'])) {
        $flex_pool = array();
        foreach (array('RB', 'WR', 'TE') as $pos) {
            foreach (($by_pos[$pos] ?? array()) as $p) {
                if (!isset($used[$p['id']])) $flex_pool[] = $p;
            }
        }
        usort($flex_pool, function ($a, $b) use ($pts) {
            return ($pts[$b['id']] ?? 0) - ($pts[$a['id']] ?? 0);
        });
        for ($i = 0; $i < (int) $slots['FLEX'] && $i < count($flex_pool); $i++) {
            $starters[] = $flex_pool[$i];
            $used[$flex_pool[$i]['id']] = true;
        }
    }
    $bench = array();
    foreach ($roster as $id) {
        if (!isset($players[$id])) continue;
        if (!isset($used[$id])) $bench[] = $players[$id];
    }
    $total = 0.0;
    foreach ($starters as $p) $total += (float) ($pts[$p['id']] ?? 0);
    return array($starters, $bench, round($total, 1), $used);
}

/* --- actions --- */

$action = isset($_GET['action']) ? $_GET['action'] : 'getState';
$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

/* --- profiles: ?profile=<slug> on GETs, {"profile": ...} in POST bodies.
 * A supplied-but-invalid profile is a 400, never a silent legacy read.
 * A valid profile is created on first use (dir + legacy migration). */
$profile = null;
$profile_name = null;
{
    $profile_raw = isset($_GET['profile']) ? $_GET['profile'] : null;
    if ($profile_raw === null && $method === 'POST') {
        $body = input_json();
        if (isset($body['profile'])) $profile_raw = $body['profile'];
    }
    if ($profile_raw !== null && $profile_raw !== '') {
        $profile = profile_slug($profile_raw);
        if ($profile === null) fail(400, 'Invalid profile name — use letters and numbers, up to 32 characters.');
        $reg = profiles_registry();
        $profile_name = isset($reg[$profile]['name']) ? $reg[$profile]['name'] : $profile;
        ensure_profile($profile, $profile_name);
    }
}

$settings = store_read('settings', default_settings(), $profile);
if (!is_array($settings)) $settings = default_settings();

switch ($action) {

case 'listProfiles': {
    echo json_encode(array('ok' => true, 'profiles' => profiles_list()));
    break;
}

case 'createProfile': {
    if ($method !== 'POST') fail(405, 'POST only.');
    $in = input_json();
    $raw = isset($in['name']) ? trim((string) $in['name']) : '';
    if ($raw === '') fail(400, 'Enter a name for the profile.');
    if (strlen($raw) > 40) fail(400, 'Profile name is too long — 40 characters max.');
    $slug = profile_slug($raw);
    if ($slug === null) fail(400, 'Invalid profile name — use letters and numbers.');
    profiles_register($slug, $raw);
    ensure_profile($slug, $raw);
    echo json_encode(array('ok' => true, 'slug' => $slug, 'name' => $raw, 'profiles' => profiles_list()));
    break;
}

case 'getState': {
    $meta = store_read('meta', array());
    $players = store_read('players', array());
    $roster = store_read('roster', array(), $profile);
    $verdicts = store_read('verdicts', array(), $profile);
    $week = current_week($settings);
    $season = isset($meta['season']) ? $meta['season'] : date('Y');
    echo json_encode(array(
        'settings' => $settings,
        'week' => $week,
        'season' => $season,
        'jev_live' => jev_is_live(),
        'jev_model' => jev_is_live() ? JEV_LIVE_MODEL : JEV_STUB_MODEL,
        'players_count' => count($players),
        'players_updated' => isset($meta['players_updated']) ? $meta['players_updated'] : null,
        'roster' => $roster,
        'verdicts_week' => isset($verdicts['_week']) ? $verdicts['_week'] : null,
        'draft_marks' => store_read('draft', array(), $profile),
        'trades' => array_slice(store_read('trades', array(), $profile), 0, 10),
        'profile' => $profile === null ? null : array('slug' => $profile, 'name' => $profile_name),
    ));
    break;
}

case 'refreshPlayers': {
    list($st, $err) = sleeper_state();
    if ($err) fail(502, $err);
    $season = $st['season'];
    $week = $st['week'];
    list($players, $err) = sleeper_players();
    if ($err) fail(502, $err);
    list($proj, $err) = sleeper_projections($season, $week);
    if ($err) fail(502, $err);
    if (!store_write('players', $players)) fail(500, 'Could not save players.json — check that data/ is writable by PHP.');
    if (!store_write('projections', array('_week' => $week, '_season' => $season, 'data' => $proj))) fail(500, 'Could not save projections.json — check that data/ is writable by PHP.');
    $meta = store_read('meta', array());
    $meta['week'] = $week;
    $meta['season'] = $season;
    $meta['season_type'] = $st['season_type'];
    $meta['players_updated'] = gmdate('c');
    $meta['players_count'] = count($players);
    if (!store_write('meta', $meta)) fail(500, 'Could not save meta.json — check that data/ is writable by PHP.');
    echo json_encode(array('ok' => true, 'week' => $week, 'season' => $season, 'players' => count($players)));
    break;
}

case 'saveRoster': {
    if ($method !== 'POST') fail(405, 'POST only.');
    $in = input_json();
    $ids = isset($in['players']) && is_array($in['players']) ? array_values(array_unique(array_map('strval', $in['players']))) : array();
    list($by_id, $err) = players_index();
    if ($err) fail(400, $err);
    $roster = array();
    foreach ($ids as $id) {
        if (isset($by_id[$id])) $roster[] = $by_id[$id];
    }
    store_write('roster', $roster, $profile);
    echo json_encode(array('ok' => true, 'roster' => $roster));
    break;
}

case 'saveSettings': {
    if ($method !== 'POST') fail(405, 'POST only.');
    $in = input_json();
    if (isset($in['scoring']) && in_array($in['scoring'], array('ppr', 'half', 'std'), true)) $settings['scoring'] = $in['scoring'];
    if (isset($in['slots']) && is_array($in['slots'])) {
        foreach ($in['slots'] as $pos => $n) {
            if (in_array($pos, array('QB', 'RB', 'WR', 'TE', 'FLEX', 'K', 'DEF'), true)) $settings['slots'][$pos] = max(0, (int) $n);
        }
    }
    if (array_key_exists('week', $in)) $settings['week'] = ($in['week'] === null || $in['week'] === '') ? null : max(1, min(18, (int) $in['week']));
    if (isset($in['draft_slot'])) $settings['draft_slot'] = max(1, min(16, (int) $in['draft_slot']));
    if (isset($in['teams'])) $settings['teams'] = max(6, min(16, (int) $in['teams']));
    store_write('settings', $settings, $profile);
    echo json_encode(array('ok' => true, 'settings' => $settings));
    break;
}

case 'getLineup': {
    list($by_id, $err) = players_index();
    if ($err) fail(400, $err);
    $roster = store_read('roster', array(), $profile);
    if (!$roster) fail(400, 'Roster is empty — add players first.');
    list($pts, $week, $season) = projections_for($settings);
    $force = isset($_GET['force']) && $_GET['force'] === '1';
    $verdicts = store_read('verdicts', array(), $profile);
    $key_week = $season . '-W' . $week;
    if ($force || ($verdicts['_week'] ?? null) !== $key_week) {
        if (!rate_ok()) fail(429, 'Rate limit: 20 Jev calls per hour per IP. Try again later.');
        $verdicts = array('_week' => $key_week, 'season' => $season, 'week' => $week, 'calls' => array());
    }
    $players_list = array_values($by_id);
    $calls = &$verdicts['calls'];
    foreach ($roster as $rp) {
        $id = $rp['id'];
        if (isset($calls[$id]) && !$force) continue;
        $p = $by_id[$id];
        $signals = array(
            'projection' => (float) ($pts[$id] ?? 0),
            'pos_avg' => pos_avg($players_list, $pts, $p['pos']),
            'pos_rank' => pos_rank($players_list, $pts, $p),
            'pos_count' => pos_count($players_list, $p['pos']),
        );
        $res = jev_system_one(jev_state_lineup($p, $pts, $players_list, $week, $season), jev_lineup_questions(), $signals);
        if (isset($res['error'])) fail(502, $res['error']);
        $calls[$id] = array(
            'call' => $res['answers']['call']['choice'] ?? 'flex_lean',
            'score' => (int) ($res['answers']['start_confidence']['score'] ?? 50),
            'confidence' => (float) ($res['answers']['confidence']['noul'] ?? 0.5),
            'model' => $res['model'],
            'stub' => !empty($res['stub']),
            'projection' => (float) ($pts[$id] ?? 0),
            'out' => is_out($p),
        );
    }
    unset($calls);
    store_write('verdicts', $verdicts, $profile);
    $roster_ids = array_map(function ($p) { return $p['id']; }, $roster);
    list($starters, $bench, $total, $used) = pick_starters($roster_ids, $by_id, $pts, $settings['slots']);
    echo json_encode(array(
        'ok' => true, 'week' => $week, 'season' => $season,
        'jev_live' => jev_is_live(), 'jev_model' => jev_is_live() ? JEV_LIVE_MODEL : JEV_STUB_MODEL,
        'starters' => $starters, 'bench' => $bench, 'projected_total' => $total,
        'verdicts' => $verdicts['calls'],
    ));
    break;
}

case 'draftBoard': {
    list($by_id, $err) = players_index();
    if ($err) fail(400, $err);
    list($pts, $week, $season) = projections_for($settings);
    $marks = store_read('draft', array(), $profile);
    $players_list = array_values($by_id);
    // Tiers by search_rank: 1-12 tier 1, 13-36 tier 2, 37-72 tier 3, 73-120 tier 4, rest tier 5.
    $board = array();
    foreach ($players_list as $p) {
        $r = $p['search_rank'];
        $tier = ($r <= 12) ? 1 : (($r <= 36) ? 2 : (($r <= 72) ? 3 : (($r <= 120) ? 4 : 5)));
        $board[] = array(
            'id' => $p['id'], 'name' => $p['name'], 'pos' => $p['pos'], 'team' => $p['team'],
            'rank' => $r, 'tier' => $tier,
            'projection' => (float) ($pts[$p['id']] ?? 0),
            'injury_status' => $p['injury_status'],
            'mark' => isset($marks[$p['id']]) ? $marks[$p['id']] : null,
        );
    }
    usort($board, function ($a, $b) { return $a['rank'] - $b['rank']; });
    echo json_encode(array('ok' => true, 'week' => $week, 'season' => $season, 'board' => array_slice($board, 0, 300)));
    break;
}

case 'markDraft': {
    if ($method !== 'POST') fail(405, 'POST only.');
    $in = input_json();
    $id = isset($in['id']) ? (string) $in['id'] : '';
    $mark = isset($in['mark']) ? $in['mark'] : 'clear';
    if ($id === '') fail(400, 'Missing player id.');
    $marks = store_read('draft', array(), $profile);
    if ($mark === 'clear') unset($marks[$id]);
    elseif (in_array($mark, array('mine', 'gone'), true)) $marks[$id] = $mark;
    else fail(400, 'mark must be mine, gone or clear.');
    store_write('draft', $marks, $profile);
    echo json_encode(array('ok' => true, 'marks' => $marks));
    break;
}

case 'draftOptions': {
    list($by_id, $err) = players_index();
    if ($err) fail(400, $err);
    list($pts, $week, $season) = projections_for($settings);
    $run = isset($_GET['run']) && $_GET['run'] === '1';
    $players_list = array_values($by_id);
    $slot = (int) ($settings['draft_slot'] ?? 6);
    $teams = (int) ($settings['teams'] ?? 12);
    $marks = store_read('draft', array(), $profile);
    $available = array();
    foreach ($players_list as $p) {
        if (($marks[$p['id']] ?? null) === 'gone') continue;
        $available[] = $p;
    }
    usort($available, function ($a, $b) { return $a['search_rank'] - $b['search_rank']; });
    $top = array_slice($available, 0, 200);

    // 1) Auto-draft: best available by rank with positional need, then one Jev grade.
    $need = array('QB' => 1, 'RB' => 2, 'WR' => 3, 'TE' => 1, 'K' => 1, 'DEF' => 1);
    $auto = array();
    $counts = array('QB' => 0, 'RB' => 0, 'WR' => 0, 'TE' => 0, 'K' => 0, 'DEF' => 0);
    $rounds = 15;
    $pool = $top;
    for ($round = 1; $round <= $rounds && $pool; $round++) {
        // Snake: pick order flips each round; need is the same either way.
        $pick = null;
        foreach ($pool as $i => $p) {
            if (($counts[$p['pos']] ?? 0) < ($need[$p['pos']] ?? 0)) { $pick = $p; unset($pool[$i]); break; }
        }
        if ($pick === null) { $pick = array_shift($pool); }
        $counts[$pick['pos']]++;
        $auto[] = array('round' => $round, 'id' => $pick['id'], 'name' => $pick['name'],
            'pos' => $pick['pos'], 'team' => $pick['team'],
            'projection' => (float) ($pts[$pick['id']] ?? 0), 'rank' => $pick['search_rank']);
        $pool = array_values($pool);
    }

    $out = array('ok' => true, 'slot' => $slot, 'teams' => $teams, 'auto_draft' => $auto);
    if ($run) {
        if (!rate_ok()) fail(429, 'Rate limit: 20 Jev calls per hour per IP. Try again later.');
        // 2) Best strategy for the slot.
        $state = "Fantasy football draft, {$teams} teams, drafting from slot {$slot} (snake). Top of the board: " .
            implode(', ', array_map(function ($p) { return "{$p['name']} ({$p['pos']}, {$p['team']})"; }, array_slice($top, 0, 12))) . '.';
        $res = jev_system_one($state, jev_strategy_questions());
        if (isset($res['error'])) fail(502, $res['error']);
        $out['best_strategy'] = array(
            'strategy' => $res['answers']['strategy']['choice'] ?? null,
            'fit' => (int) ($res['answers']['fit']['score'] ?? 50),
            'confidence' => (float) ($res['answers']['confidence']['noul'] ?? 0.5),
            'model' => $res['model'], 'stub' => !empty($res['stub']),
        );
        // 3) Best first pick among the top candidates at this slot.
        $cands = array_slice($top, max(0, $slot - 1), 8);
        $names = array_map(function ($p) { return $p['name'] . " ({$p['pos']}, {$p['team']})"; }, $cands);
        $res2 = jev_system_one(
            "Fantasy football draft, {$teams} teams, your first pick is #{$slot} overall. Candidates on the board: " . implode('; ', $names) . '.',
            jev_first_pick_questions($names)
        );
        if (isset($res2['error'])) fail(502, $res2['error']);
        $out['best_first_pick'] = array(
            'pick' => $res2['answers']['pick']['choice'] ?? null,
            'value' => (int) ($res2['answers']['pick_value']['score'] ?? 50),
            'confidence' => (float) ($res2['answers']['confidence']['noul'] ?? 0.5),
            'model' => $res2['model'], 'stub' => !empty($res2['stub']),
            'candidates' => $names,
        );
        // Grade the auto-drafted team with one Jev call.
        $team_text = implode(', ', array_map(function ($a) { return "{$a['name']} ({$a['pos']})"; }, $auto));
        $res3 = jev_system_one(
            "Auto-drafted fantasy team (best available by Sleeper rank with positional need): {$team_text}. Grade this draft.",
            array(
                'grade' => jev_choice('How good is this auto-drafted team?', array(
                    'great' => 'Great draft — a contender',
                    'solid' => 'Solid draft — competitive with a few gaps',
                    'weak' => 'Weak draft — needs waiver work',
                )),
                'grade_score' => jev_score('Draft quality, 0 to 100', array('0: poor draft', '50: average draft', '100: excellent draft')),
                'confidence' => jev_noul('How confident is this draft grade'),
            )
        );
        if (!isset($res3['error'])) {
            $out['auto_draft_grade'] = array(
                'grade' => $res3['answers']['grade']['choice'] ?? null,
                'score' => (int) ($res3['answers']['grade_score']['score'] ?? 50),
                'confidence' => (float) ($res3['answers']['confidence']['noul'] ?? 0.5),
                'model' => $res3['model'], 'stub' => !empty($res3['stub']),
            );
        }
    }
    echo json_encode($out);
    break;
}

case 'waiverList': {
    list($by_id, $err) = players_index();
    if ($err) fail(400, $err);
    list($pts, $week, $season) = projections_for($settings);
    $force = isset($_GET['force']) && $_GET['force'] === '1';
    list($trend, $err) = sleeper_trending_add(24, 25);
    if ($err) fail(502, $err);
    $cache = store_read('waiver', array());
    $key_week = $season . '-W' . $week;
    if ($force || ($cache['_week'] ?? null) !== $key_week) {
        if (!rate_ok()) fail(429, 'Rate limit: 20 Jev calls per hour per IP. Try again later.');
        $cache = array('_week' => $key_week, 'calls' => array());
        $players_list = array_values($by_id);
        $n = 0;
        foreach ($trend as $t) {
            if ($n >= 10) break;
            $id = (string) ($t['player_id'] ?? '');
            if ($id === '' || !isset($by_id[$id])) continue;
            $p = $by_id[$id];
            $proj = (float) ($pts[$id] ?? 0);
            $state = "Week {$week}, {$season} NFL fantasy waiver wire. {$p['name']} ({$p['pos']}, {$p['team']}) was added in " . (int) ($t['count'] ?? 0) . " Sleeper leagues in the last 24 hours. Sleeper projection {$proj} fantasy points this week." . (!empty($p['injury_status']) ? " Injury: {$p['injury_status']}." : ' No injury listed.');
            $res = jev_system_one($state, jev_waiver_questions(), array(
                'projection' => $proj,
                'pos_avg' => pos_avg($players_list, $pts, $p['pos']),
                'pos_rank' => pos_rank($players_list, $pts, $p),
                'pos_count' => pos_count($players_list, $p['pos']),
            ));
            if (isset($res['error'])) fail(502, $res['error']);
            $cache['calls'][$id] = array(
                'call' => $res['answers']['call']['choice'] ?? 'skip',
                'value' => (int) ($res['answers']['pickup_value']['score'] ?? 50),
                'confidence' => (float) ($res['answers']['confidence']['noul'] ?? 0.5),
                'model' => $res['model'], 'stub' => !empty($res['stub']),
                'adds' => (int) ($t['count'] ?? 0),
            );
            $n++;
        }
        store_write('waiver', $cache);
    }
    $items = array();
    foreach ($trend as $t) {
        $id = (string) ($t['player_id'] ?? '');
        if ($id === '' || !isset($by_id[$id])) continue;
        $p = $by_id[$id];
        $items[] = array(
            'id' => $id, 'name' => $p['name'], 'pos' => $p['pos'], 'team' => $p['team'],
            'adds' => (int) ($t['count'] ?? 0),
            'projection' => (float) ($pts[$id] ?? 0),
            'injury_status' => $p['injury_status'],
            'jev' => isset($cache['calls'][$id]) ? $cache['calls'][$id] : null,
        );
    }
    echo json_encode(array('ok' => true, 'week' => $week, 'season' => $season,
        'jev_live' => jev_is_live(), 'items' => $items));
    break;
}

case 'analyzeTrade': {
    if ($method !== 'POST') fail(405, 'POST only.');
    if (!rate_ok()) fail(429, 'Rate limit: 20 Jev calls per hour per IP. Try again later.');
    $in = input_json();
    list($by_id, $err) = players_index();
    if ($err) fail(400, $err);
    list($pts, $week, $season) = projections_for($settings);
    $give_ids = isset($in['give']) && is_array($in['give']) ? array_map('strval', $in['give']) : array();
    $recv_ids = isset($in['receive']) && is_array($in['receive']) ? array_map('strval', $in['receive']) : array();
    if (!$give_ids || !$recv_ids) fail(400, 'Pick at least one player on each side.');
    $sum = function ($ids) use ($by_id, $pts) {
        $total = 0.0; $names = array();
        foreach ($ids as $id) {
            if (!isset($by_id[$id])) continue;
            $total += (float) ($pts[$id] ?? 0);
            $names[] = "{$by_id[$id]['name']} ({$by_id[$id]['pos']}, {$by_id[$id]['team']}, " . round((float) ($pts[$id] ?? 0), 1) . " pts)";
        }
        return array($total, $names);
    };
    list($give_pts, $give_names) = $sum($give_ids);
    list($recv_pts, $recv_names) = $sum($recv_ids);
    $edge_pts = round($recv_pts - $give_pts, 1);
    $state = "Week {$week}, {$season} fantasy trade. You give: " . implode('; ', $give_names) . " (projected {$give_pts} pts). You receive: " . implode('; ', $recv_names) . " (projected {$recv_pts} pts). Net projection edge for your side: {$edge_pts} pts.";
    $res = jev_system_one($state, jev_trade_questions(), array(
        'projection' => max(0.0, 50.0 + $edge_pts * 5.0),
        'pos_avg' => 50.0, 'pos_rank' => 50, 'pos_count' => 100,
    ));
    if (isset($res['error'])) fail(502, $res['error']);
    $fairness = max(0, min(100, (int) round(50 + $edge_pts * 5)));
    $result = array(
        'ok' => true, 'week' => $week, 'season' => $season,
        'give_pts' => $give_pts, 'receive_pts' => $recv_pts, 'edge_pts' => $edge_pts,
        'fairness' => $fairness,
        'verdict' => $res['answers']['verdict']['choice'] ?? 'fair',
        'edge' => (int) ($res['answers']['edge']['score'] ?? 50),
        'confidence' => (float) ($res['answers']['confidence']['noul'] ?? 0.5),
        'model' => $res['model'], 'stub' => !empty($res['stub']),
        'give_names' => $give_names, 'receive_names' => $recv_names,
        'at' => gmdate('c'),
    );
    $history = store_read('trades', array(), $profile);
    array_unshift($history, $result);
    store_write('trades', array_slice($history, 0, 20), $profile);
    echo json_encode($result);
    break;
}

case 'draftValue': {
    if ($method !== 'POST') fail(405, 'POST only.');
    if (!rate_ok()) fail(429, 'Rate limit: 20 Jev calls per hour per IP. Try again later.');
    $in = input_json();
    $id = isset($in['id']) ? (string) $in['id'] : '';
    if ($id === '') fail(400, 'Missing player id.');
    list($by_id, $err) = players_index();
    if ($err) fail(400, $err);
    if (!isset($by_id[$id])) fail(400, 'Unknown player id.');
    $p = $by_id[$id];
    list($pts, $week, $season) = projections_for($settings);
    $players_list = array_values($by_id);
    $state = "2027 fantasy football draft. {$p['name']} ({$p['pos']}, {$p['team']}), Sleeper rank #{$p['search_rank']} (ADP proxy), projected " . round((float) ($pts[$id] ?? 0), 1) . " fantasy points per week." . (!empty($p['injury_status']) ? " Injury: {$p['injury_status']}." : ' No injury listed.');
    $res = jev_system_one($state, jev_draft_value_questions(), array(
        'projection' => (float) ($pts[$id] ?? 0),
        'pos_avg' => pos_avg($players_list, $pts, $p['pos']),
        'pos_rank' => pos_rank($players_list, $pts, $p),
        'pos_count' => pos_count($players_list, $p['pos']),
    ));
    if (isset($res['error'])) fail(502, $res['error']);
    echo json_encode(array(
        'ok' => true, 'id' => $id, 'name' => $p['name'],
        'value' => $res['answers']['value']['choice'] ?? 'fair_value',
        'score' => (int) ($res['answers']['value_score']['score'] ?? 50),
        'confidence' => (float) ($res['answers']['confidence']['noul'] ?? 0.5),
        'model' => $res['model'], 'stub' => !empty($res['stub']),
    ));
    break;
}

case 'resetDraft': {
    if ($method !== 'POST') fail(405, 'POST only.');
    store_write('draft', array(), $profile);
    echo json_encode(array('ok' => true, 'marks' => array()));
    break;
}

case 'applyAutoDraft': {
    if ($method !== 'POST') fail(405, 'POST only.');
    $in = input_json();
    $ids = isset($in['players']) && is_array($in['players']) ? array_values(array_unique(array_map('strval', $in['players']))) : array();
    if (!$ids) fail(400, 'No players to apply.');
    list($by_id, $err) = players_index();
    if ($err) fail(400, $err);
    $roster = array();
    $marks = store_read('draft', array(), $profile);
    foreach ($ids as $id) {
        if (!isset($by_id[$id])) continue;
        $roster[] = $by_id[$id];
        $marks[$id] = 'mine';
    }
    store_write('roster', $roster, $profile);
    store_write('draft', $marks, $profile);
    echo json_encode(array('ok' => true, 'roster' => $roster, 'marks' => $marks));
    break;
}

case 'refreshAll': {
    // Cron entry point (Plesk scheduled task, Tue ~9:49 AM ET):
    // refresh players + projections, then Jev lineup verdicts for the roster.
    list($st, $err) = sleeper_state();
    if ($err) fail(502, $err);
    $season = $st['season'];
    $week = $st['week'];
    list($players, $err) = sleeper_players();
    if ($err) fail(502, $err);
    list($proj, $err) = sleeper_projections($season, $week);
    if ($err) fail(502, $err);
    store_write('players', $players);
    store_write('projections', array('_week' => $week, '_season' => $season, 'data' => $proj));
    $meta = store_read('meta', array());
    $meta['week'] = $week; $meta['season'] = $season;
    $meta['players_updated'] = gmdate('c');
    $meta['players_count'] = count($players);
    $meta['last_refresh_all'] = gmdate('c');
    store_write('meta', $meta);
    $roster = store_read('roster', array(), $profile);
    $ran = 0;
    if ($roster) {
        // Same Jev loop as getLineup, but never fail the whole cron on one bad call.
        list($by_id, $err2) = players_index();
        if (!$err2) {
            list($pts2, $week2, $season2) = projections_for($settings);
            $players_list = array_values($by_id);
            $verdicts = array('_week' => $season2 . '-W' . $week2, 'season' => $season2, 'week' => $week2, 'calls' => array());
            foreach ($roster as $rp) {
                $id = $rp['id'];
                if (!isset($by_id[$id])) continue;
                $p = $by_id[$id];
                $res = jev_system_one(jev_state_lineup($p, $pts2, $players_list, $week2, $season2), jev_lineup_questions(), array(
                    'projection' => (float) ($pts2[$id] ?? 0),
                    'pos_avg' => pos_avg($players_list, $pts2, $p['pos']),
                    'pos_rank' => pos_rank($players_list, $pts2, $p),
                    'pos_count' => pos_count($players_list, $p['pos']),
                ));
                if (isset($res['error'])) continue;
                $verdicts['calls'][$id] = array(
                    'call' => $res['answers']['call']['choice'] ?? 'flex_lean',
                    'score' => (int) ($res['answers']['start_confidence']['score'] ?? 50),
                    'confidence' => (float) ($res['answers']['confidence']['noul'] ?? 0.5),
                    'model' => $res['model'], 'stub' => !empty($res['stub']),
                    'projection' => (float) ($pts2[$id] ?? 0),
                    'out' => is_out($p),
                );
                $ran++;
            }
            store_write('verdicts', $verdicts, $profile);
        }
    }
    echo json_encode(array('ok' => true, 'week' => $week, 'season' => $season,
        'players' => count($players), 'jev_lineup_calls' => $ran,
        'jev_live' => jev_is_live()));
    break;
}

default:
    fail(400, 'Unknown action.');
}
