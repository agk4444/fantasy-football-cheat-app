<?php
/**
 * Fantasy Football Cheat App — JSON data store (box version).
 *
 * Same approach as tharoor.php's data/words.json + data/exchanges.json:
 * plain JSON files in data/, flock-locked on write, created automatically.
 * No database, no login. The roster and settings are single-user on
 * purpose — this is Gopi's own cheat app.
 *
 * Files (all gitignored except .gitkeep — live state never commits):
 *   players.json   — filtered Sleeper pool + projections for the current week
 *   roster.json    — the user's roster: [{id, name, pos, team}]
 *   settings.json  — scoring, lineup slots, week override
 *   verdicts.json  — Jev lineup verdicts keyed by "<season>-W<week>:<player_id>"
 *   draft.json     — draft board marks: {player_id: "mine"|"gone"}
 *   waiver.json    — cached Jev waiver calls keyed by week
 *   meta.json      — last refresh times, Sleeper week/season, Jev model
 */

define('DATA_DIR', __DIR__ . '/../data');

function store_dir() {
    if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0775, true);
    return DATA_DIR;
}

function store_read($name, $default = null) {
    $path = store_dir() . '/' . $name . '.json';
    if (!file_exists($path)) return $default;
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return $default;
    $data = json_decode($raw, true);
    return ($data === null) ? $default : $data;
}

/** Atomic write: temp file + rename, LOCK_EX while writing. */
function store_write($name, $data) {
    $dir = store_dir();
    $path = $dir . '/' . $name . '.json';
    $tmp = $path . '.tmp.' . getmypid();
    $json = json_encode($data, JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $fp = fopen($tmp, 'w');
    if (!$fp) return false;
    if (!flock($fp, LOCK_EX)) { fclose($fp); @unlink($tmp); return false; }
    fwrite($fp, $json);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return rename($tmp, $path);
}

/** Default settings (match the artifact's stored state: Standard, slot 1, 12 teams). */
function default_settings() {
    return array(
        'scoring' => 'std',          // ppr | half | std
        'slots' => array('QB' => 1, 'RB' => 2, 'WR' => 2, 'TE' => 1, 'FLEX' => 1, 'K' => 1, 'DEF' => 1),
        'week' => null,              // null = follow Sleeper's current week
        'draft_slot' => 1,           // 1-16, for the best-strategy / first-pick options
        'teams' => 12,
    );
}
