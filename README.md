# Fantasy Football Cheat App — box version

Weekly lineup optimizer, draft cheat sheet, waiver wire and trade
analyzer — all with Jev start/sit + value calls. Multi-user by name
picker: each person gets their own roster, draft board, settings and
trade history (no login — the picker is not authentication).

This is the server-side replacement for the Muse artifact
`fantasy-football-cheat-app`, which ran on platform inference and drew
on the owner's Muse tokens. The artifact's hosted code cannot be
exported, so this is a fresh implementation of the same features in
the tharoor-app pattern: static `index.html` + this PHP backend +
JSON files in `data/`. Same behaviour: Sleeper player data, Jev
decisions, Tuesday-morning refresh.

## Files

- `index.html` — the page (Lineup / Draft / Waiver / Trades / Settings tabs, swipeable)
- `fantasy.php` — backend: all actions, Sleeper pull, Jev calls, lineup math
- `lib/jev.php` — TypeSafe System One client (live + transparent stub)
- `lib/sleeper.php` — Sleeper public API fetchers (no key)
- `lib/store.php` — JSON data store, flock-locked writes
- `data/` — live state (created automatically; gitignored, never committed)
- `config.example.php` — copy to `config.php` on the box with the real key

## Endpoints (`fantasy.php?action=...`, JSON in/out)

| Action | Method | Body | Notes |
|---|---|---|---|
| `getState` | GET | — | settings + roster + week + Jev live/stub |
| `listProfiles` | GET | — | known profiles for the name picker |
| `createProfile` | POST | `{"name"}` | create a profile (migrates legacy data) |
| `refreshPlayers` | GET | — | Sleeper pool + projections for this week |
| `refreshAll` | GET | — | cron: refreshPlayers + Jev lineup verdicts for the roster |
| `saveRoster` | POST | `{"players":[ids]}` | replace the roster |
| `getLineup` | GET | `?force=1` re-runs Jev | Jev start/sit verdicts, cached per week |
| `draftBoard` | GET | — | ADP board (top 300) with tiers + mine/gone marks |
| `markDraft` | POST | `{"id","mark":"mine"\|"gone"\|"clear"}` | |
| `resetDraft` | POST | — | clear all mine/gone marks |
| `draftValue` | POST | `{"id"}` | Jev value check for one board player |
| `applyAutoDraft` | POST | `{"players":[ids]}` | apply the auto-drafted team (roster + mine marks) |
| `draftOptions` | GET | `?run=1` for Jev | auto-draft team + best strategy + best first pick |
| `waiverList` | GET | `?force=1` re-runs Jev | trending adds + Jev pickup calls (top 10) |
| `analyzeTrade` | POST | `{"give":[ids],"receive":[ids]}` | Jev verdict + fairness meter |
| `saveSettings` | POST | `{"scoring","slots","week","draft_slot","teams"}` | |

Rate limit: 20 Jev actions per IP per hour (file-based, fails open),
same approach as `tharoor.php`.

Every action that reads or writes per-profile state accepts a
`profile` parameter: `?profile=<slug>` on GETs, `{"profile": ...}`
in POST bodies. A supplied-but-invalid profile is a 400, never a
silent read of someone else's (or the legacy) data.

## Multiple users (name picker)

First visit shows "Who's playing?" — pick an existing name or type
a new one. The choice is remembered in `localStorage`; the header
shows who is playing as, with a Switch button. Per-profile data
(roster, settings, Jev lineup verdicts, draft marks, trade history)
lives under `data/profiles/<slug>/`, where the slug is the lowercase
name with anything but letters/numbers turned into dashes (max 32
chars). Players, projections, meta and the waiver cache are shared
by everyone.

**Legacy migration:** the app started single-user, with
`data/roster.json`, `data/settings.json`, `data/verdicts.json`,
`data/draft.json` and `data/trades.json` at the top level. Those
files are never deleted. The first time a profile is created, any
legacy files that exist are copied into the new profile — so the
original single-user roster and draft marks move with the first name
entered. A profile with no file of its own also falls back to
reading the legacy file. (Note: while the legacy files still exist,
every new profile starts as a copy of that old data. To stop that,
delete the legacy `data/*.json` files on the box once everyone has
a profile — per-profile files under `data/profiles/` are untouched.)

**This is not authentication.** Anyone who picks a name sees that
profile's data, and there is no password. It is a friends-and-family
picker. The profile slug is strictly validated server-side (letters,
numbers and dashes only) so a profile can never escape
`data/profiles/`, and the `.htaccess` rule blocking `data/` covers
`data/profiles/` too — no profile file is ever served directly.

The Tuesday `refreshAll` cron takes an optional `?profile=<slug>`
to warm that profile's lineup verdicts; without it, it warms the
legacy roster as before.

## Data sources

- **Players, projections, ADP, injuries, trending adds:** Sleeper public
  API (`api.sleeper.app`, no key). Current week comes from Sleeper's
  `/v1/state/nfl` — never date math. ADP is Sleeper's `search_rank`
  (labelled "ADP proxy" in the UI); projections convert to fantasy
  points for the configured scoring (PPR / Half PPR / Standard).
- **Decisions:** TypeSafe System One (`api.typesafe.ai/v1/systemone`,
  model `jev-latest` by default). Question sets mirror the workspace
  Jev clients (`bin/jev-decide`, `bin/jev-sports-pick`,
  `chunav-odds/lib/jev-client.js`): Choice + Score + Noul. The Score
  answer comes back on the criteria-index scale (0 to n-1) and is
  normalized to 0-100 here; Score criteria lists stay at 3 entries
  (the 10-level cap bit the jev-poker-reader with an HTTP 422).

## Jev key

First hit wins (same order as `tharoor.php`'s OpenRouter key):

1. environment variable `TYPESAFE_API_KEY`
2. `config.php` next to `fantasy.php`:
   `<?php define('TYPESAFE_API_KEY', '...');`

Use the same key already in the Vercel project env and
`chunav-odds/.env` — paste that value, never commit it, never put it
in a file that gets pushed. **The Muse authd surrogate exchange
(`hsurr:` tokens via `/run/hatch/auth/authd.sock`) does NOT exist on
the box** — the box build uses the real key with a plain
`Authorization: Bearer` header. Without a key the app still works,
but every Jev call is a transparent stub verdict labelled `jev-stub`
(projection-based, not live Jev).

## Deploy (fantasy.socialnews.xyz)

No container, no port — plain PHP in a Plesk subdomain docroot,
exactly like tharoor (tharoor.socialnews.xyz) and webcam-ask.

1. Create subdomain `fantasy.socialnews.xyz` in Plesk. (The name
   already resolves in DNS — likely wildcard — but the subdomain and
   its docroot still need to exist in Plesk.)
2. Clone this repo into its docroot. A fresh Plesk docroot is never
   empty (it holds Plesk's default `index.html`), so clone to a temp
   dir and move it in — never `git clone <url> .`. The docroot path
   below is Plesk's default for subdomains — confirm it in Plesk
   (Subdomains > fantasy.socialnews.xyz > Document root) and use the
   path Plesk shows if it differs:
   ```bash
   cd /var/www/vhosts/socialnews.xyz/fantasy.socialnews.xyz
   git clone https://github.com/agk4444/fantasy-football-cheat-app.git tmp
   mv tmp/.git . && mv tmp/* . && mv tmp/.htaccess . && rmdir tmp
   git checkout fantasy-football-cheat-app-20261228
   ```
   (`mv tmp/* .` skips dotfiles — without the explicit `mv tmp/.htaccess .`
   the pagespeed-off rule never lands in the docroot and mod_pagespeed
   serves the homepage as HTTP 200 with an empty body, exactly as it did
   for tharoor-app before its fix.)
   Later updates: `git pull` in the same directory. Note: `data/`
   holds live state on the box and is gitignored, so `git pull` stays
   clean.
3. Make `data/` writable by the web server (it is created
   automatically if missing, but check the first request succeeds).
4. Put the Jev key in `config.php` next to `fantasy.php` (copy
   `config.example.php` and fill in `TYPESAFE_API_KEY`). Or set the
   `TYPESAFE_API_KEY` environment variable for the subdomain in Plesk.
   Never commit `config.php` — it is gitignored.
5. If the page misbehaves, add `ModPagespeed off` to `.htaccess`
   (already in the repo's `.htaccess`, same as the palm app).
6. Weekly refresh — Plesk scheduled task (cron), once a week on
   Tuesday around 9:49 AM ET:
   `curl -s --max-time 300 "https://fantasy.socialnews.xyz/fantasy.php?action=refreshAll"`
   Set the time in the server's local timezone: 09:49 if the box runs
   America/New_York, 14:49 if it runs UTC (check with `date`). The
   endpoint pulls Sleeper data and re-runs Jev lineup verdicts for the
   roster if one exists; a second run the same week is a no-op for the
   player pull but re-runs Jev only if forced — the page also refreshes
   lazily, so the cron is a warm-up, not a hard requirement.
7. Daily 8:00–8:10 PM ET box backup window takes the app down with
   the rest of the box, same as the main site — expected, not an alert.

## First live test (on the box — the key lives there)

0. Lint the PHP first (no PHP on the build machine, so this is the
   first syntax check — do it before opening the page):
   ```bash
   cd /var/www/vhosts/socialnews.xyz/fantasy.socialnews.xyz
   php -l fantasy.php && php -l lib/jev.php && php -l lib/sleeper.php && php -l lib/store.php
   ```
   All four must print "No syntax errors detected". If one fails,
   stop and fix it before going further — do not guess at the fix.

1. Open `https://fantasy.socialnews.xyz/` — the header should show
   "Jev live · jev-latest" (or "Jev stub" if the key is missing) and
   "Week 16 · 2026 season".
2. `curl "https://fantasy.socialnews.xyz/fantasy.php?action=getState"`
   — JSON with `settings`, `week`, `jev_live`.
3. `curl "https://fantasy.socialnews.xyz/fantasy.php?action=refreshPlayers"`
   — JSON with `ok:true`, `players` ~800-900.
4. Add a player to the roster in the page, then "Get Jev lineup
   calls" — verdicts should appear with a model stamp (live Jev, not
   stub). A 10-player roster takes ~1 minute of Jev calls.
5. Draft tab — board loads with tiers; run "all three draft options"
   — auto-draft team, best strategy, best first pick all appear.
6. Waiver tab — trending adds list with Jev pickup calls.
7. Trades tab — pick a player on each side, Analyze — verdict +
   fairness meter appear.
8. If a Jev call fails, the error is honest (no fake verdict); check
   that `config.php` holds the key and that the box can reach
   `api.typesafe.ai`.

## Notes

- No database, no login. Profiles are a name picker, not auth — see
  "Multiple users" above.
- Defaults match the artifact's stored state: Standard scoring, draft
  slot 1, 12 teams, slots QB 1 / RB 2 / WR 2 / TE 1 / FLEX 1 / K 1 /
  DEF 1. Draft slot range is 1–16, league size 6–16, slots 0–4 each.
- Draft tab parity with the artifact (verified by inspection Dec 28):
  all three best-draft options (Rank picks, Get strategy, Auto-draft),
  per-player Jev value check (Steal / Fair value / Reach), Mine/Gone
  marks with Reset board, and "Use this team" — applying the
  auto-drafted team puts its players on the roster and marks them Mine.
  Trades keep a past-trades history (newest 20).
- The week follows Sleeper's state endpoint. The artifact's build
  labelled Dec 28 as "Week 17 (championship week)"; Sleeper says Week
  16 — the box app follows Sleeper, and the week is overridable in
  Settings if a league plays a different week.
- OUT/IR players are never started and never count toward the
  projected total (same fix as the artifact's audit).
- Known gaps (honest, not hidden): Sleeper has no public schedule
  endpoint, so Jev state text carries projection, rank and injury —
  but no opponent/matchup. Draft order uses Sleeper `search_rank` as
  the ADP proxy, not a consensus ADP. Both are future improvements,
  not blockers.
- Jev calls are the slow step (~5s each). Lineup verdicts cache per
  week; the page reuses them until you hit force or the week changes.

## Updates afterwards

While this work is on the branch, pull the branch:

```bash
cd /var/www/vhosts/socialnews.xyz/fantasy.socialnews.xyz
git pull origin fantasy-football-cheat-app-20261228
```

After the branch merges to `main`, the deploy source becomes `main`
(replace the branch name with `main` in the `git pull`). No rebuild
step — PHP serves the files as they are.
