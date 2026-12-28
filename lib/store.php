<?php
/**
 * Fantasy Football Cheat App — JSON data store (box version).
 *
 * Same approach as tharoor.php's data/words.json + data/exchanges.json:
 * plain JSON files in data/, flock-locked on write, created automatically.
 * No database, no login.
 *
 * Shared/global files in data/ (everyone sees the same):
 *   players.json     — filtered Sleeper pool for the current week
 *   projections.json — weekly projections
 *   meta.json        — last refresh times, Sleeper week/season
 *   waiver.json      — cached Jev waiver calls keyed by week
 *   profiles.json    — registry of known profiles {slug: {name, created}}
 *
 * Per-profile files in data/profiles/<slug>/:
 *   roster.json   — that profile's roster: [{id, name, pos, team}]
 *   settings.json — that profile's scoring, lineup slots, week override
 *   verdicts.json — that profile's Jev lineup verdicts
 *   draft.json    — that profile's draft board marks: {player_id: "mine"|"gone"}
 *   trades.json   — that profile's past-trades history
 *
 * Legacy files (roster.json, settings.json, verdicts.json, draft.json,
 * trades.json directly in data/) are the old single-user state. They are
 * never deleted: a profile with no file of its own falls back to reading
 * the legacy file, and the first time a profile is created its files are
 * copied in from the legacy ones (migration).
 *
 * Profiles are a name picker, not authentication: anyone who picks a
 * name sees that profile's data. The slug is strictly validated so a
 * profile can never escape data/profiles/.
 */

define('DATA_DIR', __DIR__ . '/../data');

/** Per-profile file names — everything else in data/ is shared/global. */
define('PROFILE_NAMES', array('roster', 'settings', 'verdicts', 'draft', 'trades'));

function store_dir() {
    if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0775, true);
    return DATA_DIR;
}

/** Slug for a profile name: lowercase letters/numbers/dashes, max 32 chars. Null when unusable. */
function profile_slug($raw) {
    if (!is_string($raw)) return null;
    $slug = strtolower(trim($raw));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');
    if ($slug === '' || strlen($slug) > 32) return null;
    return $slug;
}

function profile_dir($slug) {
    return DATA_DIR . '/profiles/' . $slug;
}

/** Registry of known profiles: data/profiles.json {slug: {name, created}}. */
function profiles_registry() {
    $reg = store_read('profiles', array());
    return is_array($reg) ? $reg : array();
}

function profiles_register($slug, $display_name) {
    $reg = profiles_registry();
    if (!isset($reg[$slug])) {
        $reg[$slug] = array('name' => (string) $display_name, 'created' => gmdate('c'));
        store_write('profiles', $reg);
    }
    return $reg;
}

function profiles_list() {
    $reg = profiles_registry();
    $out = array();
    foreach ($reg as $slug => $info) {
        $out[] = array(
            'slug' => $slug,
            'name' => isset($info['name']) ? $info['name'] : $slug,
            'created' => isset($info['created']) ? $info['created'] : null,
        );
    }
    // Include profile dirs that have no registry entry (e.g. created by hand).
    $base = DATA_DIR . '/profiles';
    if (is_dir($base)) {
        foreach (scandir($base) as $d) {
            if ($d === '.' || $d === '..') continue;
            if (!is_dir($base . '/' . $d)) continue;
            if (!isset($reg[$d])) $out[] = array('slug' => $d, 'name' => $d, 'created' => null);
        }
    }
    return $out;
}

/**
 * Create the profile dir on first use; copy legacy single-user files in.
 * Only runs when the dir is brand new — an existing profile is untouched.
 */
function ensure_profile($slug, $display_name = null) {
    $dir = profile_dir($slug);
    if (is_dir($dir)) return true;
    if (!mkdir($dir, 0775, true)) return false;
    foreach (PROFILE_NAMES as $name) {
        $legacy = DATA_DIR . '/' . $name . '.json';
        $target = $dir . '/' . $name . '.json';
        if (file_exists($legacy) && !file_exists($target)) @copy($legacy, $target);
    }
    profiles_register($slug, $display_name !== null ? $display_name : $slug);
    return true;
}

function store_path($name, $profile = null) {
    if ($profile !== null && in_array($name, PROFILE_NAMES, true)) {
        return profile_dir($profile) . '/' . $name . '.json';
    }
    return store_dir() . '/' . $name . '.json';
}

function store_read($name, $default = null, $profile = null) {
    $path = store_path($name, $profile);
    if (!file_exists($path)) {
        // Legacy fallback: a profile with no file of its own reads the old
        // single-user file (covers profiles created before migration ran).
        if ($profile !== null && in_array($name, PROFILE_NAMES, true)) {
            $legacy = DATA_DIR . '/' . $name . '.json';
            if (file_exists($legacy)) $path = $legacy;
            else return $default;
        } else {
            return $default;
        }
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return $default;
    $data = json_decode($raw, true);
    return ($data === null) ? $default : $data;
}

/** Atomic write: temp file + rename, LOCK_EX while writing. */
function store_write($name, $data, $profile = null) {
    if ($profile !== null && in_array($name, PROFILE_NAMES, true)) {
        $dir = profile_dir($profile);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
    } else {
        $dir = store_dir();
    }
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
