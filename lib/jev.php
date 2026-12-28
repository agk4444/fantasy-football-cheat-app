<?php
/**
 * Fantasy Football Cheat App — Jev decision layer (box version).
 *
 * Same TypeSafe System One API shape as the workspace Jev clients
 * (bin/jev-decide, bin/jev-sports-pick, chunav-odds/lib/jev-client.js):
 *   state (text) + questions (Choice / Score / Noul)
 *   -> answers with typed values, probability distributions, confidence.
 *
 * LIVE — TYPESAFE_API_KEY is set: POST https://api.typesafe.ai/v1/systemone
 *        with model "jev-latest" (override with JEV_MODEL in config.php).
 *        Auth is a plain Bearer key — the Muse authd surrogate exchange
 *        (hsurr: tokens via /run/hatch/auth/authd.sock) does NOT exist on
 *        the box, so the box build uses the real key, never a surrogate.
 * STUB — no key: a transparent local engine returning the SAME shapes,
 *        labelled jev-stub in every response and in the UI. Flip to live
 *        by setting TYPESAFE_API_KEY — no code changes needed.
 *
 * Key resolution (first hit wins, same order as tharoor.php):
 *   1. environment variable TYPESAFE_API_KEY
 *   2. config.php next to fantasy.php: define('TYPESAFE_API_KEY', '...');
 * No key is stored in this file or in the repo. config.php is gitignored.
 *
 * Score-scale gotcha (verified 2026-09-17 against jev-1.13.0, and again
 * in the jev-poker-reader 422): the Score answer comes back on the
 * CRITERIA-INDEX scale (0 to n-1), not the 0-100 range in the instruction
 * prose. Normalize to 0-100 here. Also: Score criteria cap is 10 levels
 * (Choice allows 255) — keep every Score criteria list at 3 entries.
 */

define('JEV_API_URL', 'https://api.typesafe.ai/v1/systemone');
define('JEV_LIVE_MODEL', defined('JEV_MODEL') ? JEV_MODEL : 'jev-latest');
define('JEV_STUB_MODEL', 'jev-stub');
define('JEV_TIMEOUT', 60);

/** Question builders (mirror the TypeSafe docs / jev-client.js). */
function jev_choice($instructions, $criteria) {
    return array('type' => 'choice', 'instructions' => $instructions, 'criteria' => $criteria);
}
function jev_score($instructions, $criteria) {
    return array('type' => 'score', 'instructions' => $instructions, 'criteria' => $criteria);
}
function jev_noul($instructions) {
    return array('type' => 'noul', 'instructions' => $instructions);
}

/** Resolve the TypeSafe API key (env first, then config.php). Never logs it. */
function jev_key() {
    $key = getenv('TYPESAFE_API_KEY');
    if ($key) return $key;
    if (file_exists(__DIR__ . '/../config.php')) {
        include_once __DIR__ . '/../config.php';
        if (defined('TYPESAFE_API_KEY')) return TYPESAFE_API_KEY;
    }
    return null;
}

function jev_is_live() {
    return (bool) jev_key();
}

/**
 * Stub engine — transparent numeric blend, same answer shapes as live.
 * $signals: ['projection' => float, 'pos_avg' => float, 'pos_rank' => int, 'pos_count' => int]
 * Score = projection percentile within the position, blended with the
 * projection's distance from the position average. Every number it uses
 * is returned in 'trace'.
 */
function jev_stub_decide($questions, $signals) {
    $proj = isset($signals['projection']) ? (float) $signals['projection'] : 0.0;
    $avg  = isset($signals['pos_avg']) ? (float) $signals['pos_avg'] : $proj;
    $rank = isset($signals['pos_rank']) ? (int) $signals['pos_rank'] : 50;
    $count = isset($signals['pos_count']) ? max(1, (int) $signals['pos_count']) : 100;

    // Percentile within position: rank 1 of 100 -> ~99.
    $pct = max(0.0, min(1.0, 1.0 - ($rank - 1) / $count));
    // Distance from position average, in points, scaled: +5 pts over avg -> +0.25.
    $edge = max(-0.5, min(0.5, ($proj - $avg) / 20.0));
    $combined = max(0.02, min(0.98, 0.5 * $pct + 0.5 * (0.5 + $edge)));
    $score = (int) round($combined * 100);

    $answers = array();
    foreach ($questions as $name => $q) {
        if ($q['type'] === 'choice') {
            $keys = array_keys($q['criteria']);
            // First key = strongest positive, last key = strongest negative.
            if ($combined >= 0.67) $choice = $keys[0];
            elseif ($combined <= 0.33) $choice = $keys[count($keys) - 1];
            else $choice = $keys[min(1, count($keys) - 2)];
            $probs = array();
            foreach ($keys as $i => $k) {
                $probs[$k] = ($k === $choice) ? round(0.5 + abs($combined - 0.5), 3) : round((1 - (0.5 + abs($combined - 0.5))) / max(1, count($keys) - 1), 3);
            }
            $answers[$name] = array('type' => 'choice', 'choice' => $choice, 'probabilities' => $probs);
        } elseif ($q['type'] === 'score') {
            $answers[$name] = array('type' => 'score', 'score' => $score, 'raw_score' => $score,
                'score_scale' => 'stub: projection percentile within position, 0-100');
        } elseif ($q['type'] === 'noul') {
            $answers[$name] = array('type' => 'noul', 'noul' => round(0.45 + 0.4 * abs($combined - 0.5), 3));
        }
    }
    return array(
        'model' => JEV_STUB_MODEL, 'stub' => true, 'answers' => $answers,
        'usage' => array('input_tokens' => 0, 'output_tokens' => 0),
        'trace' => array(
            'blend' => "projection {$proj} vs {$avg} pos avg; rank {$rank} of {$count}",
            'combined_pct' => $score,
        ),
    );
}

/** Normalize a live Score answer from the criteria-index scale to 0-100. */
function jev_normalize_score($questions, $answers) {
    foreach ($answers as $name => $a) {
        $q = isset($questions[$name]) ? $questions[$name] : null;
        if (!$q || $q['type'] !== 'score' || !isset($a['score']) || !is_numeric($a['score'])) continue;
        $n = (is_array($q['criteria']) && count($q['criteria']) > 1) ? count($q['criteria']) - 1 : 100;
        if ($n <= 0) continue;
        $raw = (float) $a['score'];
        $scaled = max(0, min(100, (int) round(($raw / $n) * 100)));
        $dist = null;
        if (isset($a['probabilities']) && is_array($a['probabilities'])) {
            $last = (float) (isset($a['probabilities'][(string) $n]) ? $a['probabilities'][(string) $n] : 0);
            $mid = 0.0;
            for ($i = 1; $i < $n; $i++) $mid += (float) (isset($a['probabilities'][(string) $i]) ? $a['probabilities'][(string) $i] : 0);
            $dist = max(0.0, min(1.0, $last + 0.5 * $mid));
        }
        $answers[$name] = array_merge($a, array(
            'raw_score' => $raw,
            'score_scale' => "0-{$n} criteria-index scale, normalized to 0-100",
            'score' => $scaled,
            'distribution_implied_pct' => ($dist === null) ? null : (int) round($dist * 100),
        ));
    }
    return $answers;
}

/**
 * Call System One. Returns ['model','answers','usage','stub'=>bool] or
 * ['error'=>...] on failure (caller decides: stub fallback or honest error).
 * Never prints or logs the key.
 */
function jev_system_one($state_text, $questions, $signals = array()) {
    $key = jev_key();
    if (!$key) {
        $r = jev_stub_decide($questions, $signals);
        $r['degraded'] = 'no TYPESAFE_API_KEY — stub verdict, not live Jev';
        return $r;
    }
    $body = json_encode(array(
        'state' => $state_text,
        'model' => JEV_LIVE_MODEL,
        'questions' => $questions,
    ));
    $ch = curl_init(JEV_API_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
    ));
    curl_setopt($ch, CURLOPT_TIMEOUT, JEV_TIMEOUT);
    $out = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($out === false || $out === '') {
        return array('error' => 'TypeSafe request failed: ' . ($err ? $err : 'empty response'));
    }
    $data = json_decode($out, true);
    if (!is_array($data) || !isset($data['answers'])) {
        return array('error' => "TypeSafe API HTTP {$code}: " . substr($out, 0, 200));
    }
    return array(
        'model' => isset($data['model']) ? $data['model'] : JEV_LIVE_MODEL,
        'answers' => jev_normalize_score($questions, $data['answers']),
        'usage' => isset($data['usage']) ? $data['usage'] : array(),
        'stub' => false,
    );
}

/* --- Fantasy question sets --- */

/** Start/sit call for one player in one week. */
function jev_lineup_questions() {
    return array(
        'call' => jev_choice('Should this player start this week?', array(
            'must_start' => 'Must start — clearly one of the best options at the position',
            'flex_lean' => 'Flex lean — startable, best as a flex or streamer',
            'must_sit' => 'Must sit — bench this week',
        )),
        'start_confidence' => jev_score('Confidence this player should start, 0 to 100', array(
            '0: certain sit', '50: pure toss-up', '100: certain start',
        )),
        'confidence' => jev_noul('How confident is this call, given matchup, projection and injury status'),
    );
}

/** Waiver pickup call for a trending player. */
function jev_waiver_questions() {
    return array(
        'call' => jev_choice('Should this trending player be picked up off waivers?', array(
            'add_now' => 'Add now — worth a roster spot immediately',
            'stash' => 'Stash — add only if you have a free bench spot',
            'skip' => 'Skip — not worth a pickup',
        )),
        'pickup_value' => jev_score('Pickup value, 0 to 100', array(
            '0: no value', '50: borderline', '100: must-add value',
        )),
        'confidence' => jev_noul('How confident is this pickup call, given role, matchup and add volume'),
    );
}

/** Trade verdict for a give/receive package. */
function jev_trade_questions() {
    return array(
        'verdict' => jev_choice('Should you accept this trade?', array(
            'accept' => 'Accept — the deal helps your team',
            'fair' => 'Fair — roughly even, take it only if it fits your needs',
            'decline' => 'Decline — the deal hurts your team',
        )),
        'edge' => jev_score('Value edge for your side, 0 to 100', array(
            '0: big loss for your side', '50: even', '100: big win for your side',
        )),
        'confidence' => jev_noul('How confident is this trade verdict, given projections and positional need'),
    );
}

/** Draft value check for one player on the board. */
function jev_draft_value_questions() {
    return array(
        'value' => jev_choice('Is this player good value at their ADP?', array(
            'steal' => 'Steal — great value at this ADP',
            'fair_value' => 'Fair value — priced about right',
            'reach' => 'Reach — poor value at this ADP',
        )),
        'value_score' => jev_score('Draft value, 0 to 100', array(
            '0: terrible value', '50: fair value', '100: huge steal',
        )),
        'confidence' => jev_noul('How confident is this value call, given ADP and projections'),
    );
}

/** Best draft strategy for a given draft slot. */
function jev_strategy_questions() {
    return array(
        'strategy' => jev_choice('Which draft strategy fits this draft slot best?', array(
            'best_player_available' => 'Best player available every round',
            'hero_rb' => 'Hero RB — one elite RB early, then hammer WR',
            'zero_rb' => 'Zero RB — load up on WR/TE early, find RBs late',
            'robust_rb' => 'Robust RB — two RBs in the first three rounds',
        )),
        'fit' => jev_score('How well this strategy fits the slot, 0 to 100', array(
            '0: poor fit', '50: workable', '100: ideal fit',
        )),
        'confidence' => jev_noul('How confident is this strategy pick, given the board and the slot'),
    );
}

/** Best first pick among the top candidates for a draft slot. */
function jev_first_pick_questions($candidates) {
    $criteria = array();
    foreach ($candidates as $c) {
        $criteria[$c] = "Draft {$c} first";
    }
    $criteria['trade_down'] = 'Trade down instead of picking here';
    return array(
        'pick' => jev_choice('Who should you take with your first pick?', $criteria),
        'pick_value' => jev_score('Value of the top pick, 0 to 100', array(
            '0: poor value', '50: fair value', '100: great value',
        )),
        'confidence' => jev_noul('How confident is this first-pick call, given ADP and projections'),
    );
}
