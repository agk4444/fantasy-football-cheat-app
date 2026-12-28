<?php
/**
 * Fantasy Football Cheat App — Sleeper data layer (box version).
 *
 * All player data comes from Sleeper's free public API (no key):
 *   https://api.sleeper.app/v1/state/nfl          — current week/season
 *   https://api.sleeper.app/v1/players/nfl       — full player pool
 *   https://api.sleeper.app/v1/projections/nfl/<season>/<week>
 *   https://api.sleeper.app/v1/players/nfl/trending/add
 *
 * ADP: Sleeper has no standalone ADP endpoint; the players feed carries
 * search_rank, which is used as the draft-order (ADP proxy) and labelled
 * as such in the UI. Projections are converted to fantasy points in
 * sleeper_points() for the configured scoring format.
 */

define('SLEEPER_BASE', 'https://api.sleeper.app/v1');
define('SLEEPER_TIMEOUT', 60);

function sleeper_get($path) {
    if (!function_exists('curl_init')) return array(null, 'PHP curl is not available on this server.');
    $ch = curl_init(SLEEPER_BASE . $path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, SLEEPER_TIMEOUT);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array('Accept: application/json'));
    $out = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($out === false || $out === '') return array(null, 'Sleeper request failed: ' . ($err ? $err : 'empty response'));
    $data = json_decode($out, true);
    if ($data === null) return array(null, "Sleeper returned non-JSON (HTTP {$code})");
    return array($data, null);
}

/** Current NFL week/season, authoritative — never date math. */
function sleeper_state() {
    list($data, $err) = sleeper_get('/state/nfl');
    if ($err) return array(null, $err);
    return array(array(
        'week' => (int) ($data['week'] ?? 1),
        'season' => (string) ($data['season'] ?? date('Y')),
        'season_type' => (string) ($data['season_type'] ?? 'regular'),
    ), null);
}

function sleeper_fantasy_positions() {
    return array('QB', 'RB', 'WR', 'TE', 'K', 'DEF');
}

/**
 * Full player pool, filtered to fantasy-relevant players only:
 * active, at a fantasy position, on an NFL team. Sorted by search_rank
 * (Sleeper rank = ADP proxy). Returns the filtered list keyed by id.
 */
function sleeper_players() {
    list($data, $err) = sleeper_get('/players/nfl');
    if ($err) return array(null, $err);
    $out = array();
    foreach ($data as $id => $p) {
        if (!is_array($p)) continue;
        $pos = isset($p['position']) ? $p['position'] : '';
        if (!in_array($pos, sleeper_fantasy_positions(), true)) continue;
        if (($p['status'] ?? '') !== 'Active') continue;
        if (empty($p['team'])) continue;
        $out[$id] = array(
            'id' => (string) $id,
            'name' => trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? '')),
            'pos' => $pos,
            'team' => $p['team'],
            'age' => isset($p['age']) ? (int) $p['age'] : null,
            'years_exp' => isset($p['years_exp']) ? (int) $p['years_exp'] : 0,
            'injury_status' => ($p['injury_status'] ?? '') ?: null,
            'injury_body_part' => ($p['injury_body_part'] ?? '') ?: null,
            'search_rank' => isset($p['search_rank']) ? (int) $p['search_rank'] : 9999,
            'fantasy_positions' => $p['fantasy_positions'] ?? array($pos),
        );
    }
    uasort($out, function ($a, $b) { return $a['search_rank'] - $b['search_rank']; });
    return array(array_values($out), null);
}

/** Weekly projections for one season/week. Returns map player_id => stats. */
function sleeper_projections($season, $week) {
    list($data, $err) = sleeper_get("/projections/nfl/{$season}/{$week}");
    if ($err) return array(null, $err);
    return array($data, null);
}

/** Trending adds (waiver wire), most-added first. */
function sleeper_trending_add($hours = 24, $limit = 25) {
    list($data, $err) = sleeper_get("/players/nfl/trending/add?lookback_hours={$hours}&limit={$limit}");
    if ($err) return array(null, $err);
    return array($data, null);
}

/**
 * Convert a Sleeper projection stat line to fantasy points.
 * $scoring: 'ppr' (1.0/rec), 'half' (0.5/rec), 'std' (0/rec).
 * Standard scoring: pass 0.04/yd + 4/TD, rush/rec 0.1/yd + 6/TD, -2 INT, -2 fum lost.
 */
function sleeper_points($s, $scoring = 'ppr') {
    if (!is_array($s)) return 0.0;
    $pts = 0.0;
    $pts += 0.04 * (float) ($s['pass_yd'] ?? 0);
    $pts += 4.0  * (float) ($s['pass_td'] ?? 0);
    $pts += -2.0 * (float) ($s['pass_int'] ?? 0);
    $pts += 0.1  * (float) ($s['rush_yd'] ?? 0);
    $pts += 6.0  * (float) ($s['rush_td'] ?? 0);
    $pts += 0.1  * (float) ($s['rec_yd'] ?? 0);
    $pts += 6.0  * (float) ($s['rec_td'] ?? 0);
    $pts += -2.0 * (float) ($s['fum_lost'] ?? 0);
    $rec_bonus = ($scoring === 'ppr') ? 1.0 : (($scoring === 'half') ? 0.5 : 0.0);
    $pts += $rec_bonus * (float) ($s['rec'] ?? 0);
    if (isset($s['idp_tkl'])) { // IDP leagues are out of scope; ignore defensive stats
    }
    return round($pts, 1);
}
