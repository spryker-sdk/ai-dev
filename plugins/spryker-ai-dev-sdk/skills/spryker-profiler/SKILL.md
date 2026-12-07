---
name: spryker-profiler
description: "Reads and configures the Spryker WebProfiler: slow requests, query counts, N+1, Redis, search and HTTP calls, exceptions. Use for performance questions or to prove a performance fix."
---

# Reading Spryker profiler data

Spryker ships Symfony's WebProfiler with extra Spryker collectors, and it records
**every** request automatically. That history is the cheapest source of truth for
performance work: instead of guessing which code is slow, read what actually ran.

The bundled script reduces a stored profile to the numbers that matter and prints
JSON, so you never have to scrape the profiler's HTML or open a browser.

## Running it

Always run through `docker/sdk cli` (PHP and the collector classes only resolve inside
the container) and always **from the Spryker project root** — the script locates the
project from the working directory, not from its own path.

The container mounts only the project directory, so first set `SCRIPT` based on where
this skill actually lives. `<skill-dir>` below is the path reported as
`Base directory for this skill:` when this skill loaded — do **not** hardcode an install
path, since the location varies by harness and install method.

Then pick the matching case:

- **`<skill-dir>` is inside the project** (a copy under the project's own skills folder):
  use the script in place.

  ```bash
  SCRIPT=<skill-dir>/scripts/profiler-read.php
  ```

- **`<skill-dir>` is outside the project** (installed as a plugin, so it lives in the
  harness's plugin cache): PHP inside the container cannot open that path — running it
  directly fails with "Could not open input file". Copy the script into the project once
  and use the copy (it is disposable; recreate it any time):

  ```bash
  mkdir -p .ai-dev/tmp
  cp "<skill-dir>/scripts/profiler-read.php" .ai-dev/tmp/
  SCRIPT=.ai-dev/tmp/profiler-read.php
  ```

Everything else is identical in both cases:

```bash
docker/sdk cli php $SCRIPT --list --limit=10
docker/sdk cli php $SCRIPT --url=/en/cart --verbose
docker/sdk cli php $SCRIPT --token=85a44b
docker/sdk cli php $SCRIPT --worst=queries --scan=200 --limit=10
```

The SDK prints a `--> DEVELOPMENT MODE` banner before the JSON. Strip it when piping
into a parser:

```bash
docker/sdk cli php $SCRIPT --token=85a44b 2>&1 | sed -n '/^{/,$p'
```

Errors also arrive as JSON on stdout (`{"error": "..."}`), so they survive that filter —
an empty result after the `sed` means the command itself failed before PHP ran.

### Modes

| Mode | Use it for |
|---|---|
| `--list` | See what requests were recorded, newest first |
| `--url=<substring>` | Metrics for the most recent request matching a URL |
| `--token=<token>` | Metrics for one specific profile |
| `--worst=<metric>` | Rank recent profiles to find the outlier |
| `--trace=<token>` | **The full picture for one page load** — entry request + its Zed calls + related AJAX |
| `--help` | Usage: every mode, option and rankable metric |
| `--project-root=<path>` | Project root holding `vendor/autoload.php`, when the cwd is not inside it |

Unrecognised flags are rejected with the valid list — a typo can never silently fall
through to "describe the newest profile" and hand you the wrong request's numbers.

Options: `--limit` (results), `--scan` (profiles to examine in `--worst`, default 100),
`--verbose` (adds the top repeated SQL statements), `--dir` (override the profiler
directory), `--window=<seconds>` (sibling grouping window for `--trace`, default 10),
`--no-siblings` (restrict `--trace` to the proven Zed chain only).

**`--url` matches by substring, newest first.** `--url=/sales` happily returns
`/sales/index/table` if that was requested more recently — the wrong request, silently.
When routes share a prefix, run `--list` first and pick the exact row's `--token`.
Rows flagged `"expired": true` in `--list` are pruned from disk and can no longer be
read — reproduce the request instead of picking their token.

Rankable metrics: `queries`, `duplicate_queries`, `redis`, `elasticsearch`,
`zed_requests`, `external_http`, `memory_mb`, `duration_ms`.

## One user action is many profiles — always establish the tree first

**This is the single most common way to reach a wrong conclusion.** A profile is one
*HTTP request*, not one *user action*. A single page load or button click routinely
produces several profiles across two or more applications:

```
User clicks "Login"                      ← one action
└── POST /login_check          (Yves)    ← the entry profile: 0 queries, "collector absent"
    ├── Zed call → customer/gateway/get-customer-for-authentication   45 queries
    ├── Zed call → multi-factor-auth/gateway/validate-...              1 query
    ├── Zed call → persistent-cart/gateway/sync-storage-quote        147 queries ← the real cost
    └── Zed call → customer/gateway/customer                          45 queries
    (separate top-level profiles, same page load)
    ├── GET /newsletter/subscribe   ← ESI/widget sub-request
    └── GET /...                    ← AJAX fired by the browser
```

Read only the Yves profile and you report **0 queries**. The action actually ran **238**.

Three separate mechanisms produce these profiles, and they link differently:

| Relationship | How it is linked | Recoverable? |
|---|---|---|
| **Yves/Glue → Zed** (server-side, blocking) | The callee returns `X-Debug-Token`; the caller stores it in the `zed_request` log | **Yes — exactly.** `--trace` follows it |
| **ESI / widget sub-requests** | Separate top-level profiles, no parent link stored | Heuristic: same time window |
| **Browser AJAX** (`/cart/quantity`, widgets, JSON) | Issued by the browser, so PHP records no relation at all | Heuristic: same time window |

**Parent and children live in different directories.** Yves **and Glue** write to
`data/cache/codeBucket/profiler`; Zed/Backend Gateway writes to `data/tmp/profiler`.
`--trace` searches both automatically — this is why reading a child by hand needs the
right `--dir` and why the linked profiles carry a `source` field.

### Use `--trace` whenever the question is about a page or an action

```bash
docker/sdk cli php $SCRIPT --trace=c7cac1              # entry + Zed calls + likely-related requests
docker/sdk cli php $SCRIPT --trace=c7cac1 --no-siblings  # only the proven Zed chain
```

It returns `entry_request`, `zed_calls[]`, `related_requests[]`, and `totals` for the
whole tree. **Every profile in the tree carries its own `token` and `profiler_url`** —
the entry request and each Zed call — so link them all when you report. Zed-call URLs
come from the callee's `X-Debug-Token-Link` header, which is why they resolve on the
Backend Gateway host rather than the caller's.

Interpreting it honestly:

- **`zed_calls` are proven.** The token came from the actual response header — this is a
  real causal link, safe to state as fact.
- **`related_requests` are a heuristic.** Time-window grouping cannot distinguish a
  page's own AJAX from unrelated concurrent traffic, and `likely_ajax` is a URL guess.
  Say "recorded within Ns of the entry request", not "this page fired these calls",
  unless the URL makes it obvious. Confirm by reproducing the action in isolation.
- **`summed_duration_ms` double-counts.** Zed time is nested inside the Yves request's
  own duration. Use it to compare branches, never as wall-clock for the action.
- **A missing link is informative.** `"not linked"` means the callee returned no debug
  token — usually the profiler is off for that application (see `references/setup.md`).
  `"expired"` means the child was pruned; reproduce the action to get a fresh tree.

Where a slow action's cost actually lives, in rough order of likelihood: a single heavy
Zed gateway call, many chatty Zed calls that should be one, or an AJAX endpoint the page
fires per item. The entry profile alone shows none of these.

## Reading the output

```json
{
  "source": "/data/data/cache/codeBucket/profiler",
  "newest_profile": "35s ago",
  "url": "http://yves.eu.spryker.local/en",
  "profiler_url": "http://yves.eu.spryker.local/_profiler/85a44b",
  "duration_ms": 302.8,
  "memory_mb": 36,
  "database": {"queries": 0, "unique": 0, "duplicates": 0, "collector": "absent"},
  "redis": {"calls": 5},
  "zed_requests": {"calls": 0},
  "logs": {"errors": 2, "total": 14},
  "audit_log": {"entries": 1, "channels": ["security"]},
  "exception": {"thrown": true, "message": "…", "status_code": 500},
  "twig": {"templates": 39, "render_ms": 13.4},
  "events": {"called_listeners": 53},
  "http": {"controller": "…::indexAction", "route": "home"},
  "session": {"attributes": 15, "bytes": 100978},
  "runtime": {"debug": true}
}
```

**Diagnostic blocks appear only when they carry signal.** `logs`, `audit_log`,
`exception`, `session`, and `runtime` are omitted entirely when there is nothing to
report — no `exception` key means nothing was thrown, no `runtime` means neither debug
mode nor Xdebug was on, and zero counts inside `logs`/`audit_log` are dropped rather
than printed. An absent diagnostic key is good news, not missing data. (`http` also
skips `method`/`path` — the envelope above already shows them.)

### Beyond the I/O counters

When the I/O counters alone do not explain the number, and before you compare timings (`runtime`), read [references/output-fields.md](references/output-fields.md): the `logs`, `audit_log`, `exception`, `twig`, `events`, `http`, `session` and `runtime` fields, and what `--verbose` adds.

Three fields protect you from the most common ways this analysis goes wrong:

**`collector: "absent"` is not zero.** It means that collector did not run for this
application, so the metric is unknown. Yves has no `propel` collector, and Back Office
has no `redis`/`zed_request` collectors. Reporting "0 queries, great!" from an absent
collector is a false conclusion — say "not measured on this application" instead, and
if you need that number, profile the application that actually does the work.

Only the I/O metrics report themselves when absent, because a missing one is itself the
finding. The rest are simply omitted when the application never registered them, so an
absent key means "not measured here", never "measured as zero".

**`collector: "incompatible"` is a different problem.** The collector *is* recording, but
its API is not the one this reader expects — almost always a Spryker or Symfony upgrade
that renamed a method. It reports the offending class so you can fix the reader. Never
read it as an absent collector: the data exists, the script just cannot see it. Open the
`profiler_url` to read that panel in the browser meanwhile.

**`external_http` is opt-in and easily misread.** Unlike SQL and Redis, external calls
are only recorded when the calling code uses `ExternalHttpInMemoryLoggerTrait`. A Guzzle
client that does not is invisible, so `external_http: 0` means "no *instrumented* calls",
never "no calls". Before concluding a slow request makes none, check whether the client
instruments itself — see `references/setup.md`.

**`newest_profile` guards against stale data.** If the newest profile is hours old and
you just reproduced something, the request was not recorded and you are reading history.
Check this before drawing conclusions.

**`expired_or_missing` guards against a hollow ranking.** Symfony deletes stored
profiles after two days but never trims `index.csv`, so the index routinely lists
thousands of requests when only a few dozen files survive. `--worst` reports how many
it could actually analyse; if that number is small, you are ranking a thin recent slice,
not "everything recorded". Reproduce the requests you care about and re-run.

### Each application writes to its own directory

This is the single most common way to waste time here.

| Application | Directory |
|---|---|
| Yves, **Glue (storefront + backend)** | `data/cache/codeBucket/profiler` |
| Zed, Back Office, Backend Gateway, Merchant Portal | `data/tmp/profiler` |

**Glue lives with Yves, not with Zed** — `Spryker\Glue\WebProfiler\WebProfilerConfig`
defaults to the codeBucket path. Pointing a Glue investigation at `data/tmp/profiler` either
errors ("no profile matched") or, worse, silently ranks Back Office requests and reports them
as the Glue endpoint's cost.

The script auto-picks whichever directory was written most recently, which is often not the
one you want — a Back Office investigation can silently read Yves data and find nothing.

Check `source` in the output, and pass `--dir` when you know which application you are
investigating. Note `source` only echoes back the directory you asked for, so it confirms
rather than catches a wrong `--dir` — verify the `url` host too:

```bash
docker/sdk cli php $SCRIPT --dir=/data/data/tmp/profiler --worst=queries              # Zed / BO / BG / MP
docker/sdk cli php $SCRIPT --dir=/data/data/cache/codeBucket/profiler --url=/en       # Yves
docker/sdk cli php $SCRIPT --dir=/data/data/cache/codeBucket/profiler --url=glue      # Glue
```

Paths are container paths (`/data/...`) because the script runs inside the container.

## The workflow that works

1. **Reproduce the request first**, then read the profile. Hit the URL (curl or the
   browser), then immediately `--url=<path>` and confirm `age` is seconds, not hours.
2. **Trace before you conclude.** If the question is about a *page* or an *action* rather
   than one specific HTTP request, run `--trace=<token>` on the entry profile. On Yves and
   Glue the entry request is usually the cheap part; the cost sits in its Zed calls, and
   Yves reports no SQL at all. Skip this only when you are deliberately measuring one
   isolated endpoint.
3. **Start with counts, not time.** Wall-clock duration is noisy locally — cold caches,
   container warmup, and Xdebug all distort it. I/O counts are stable and are what
   actually scales badly in production.
4. **Compare against a baseline.** One number means little. The useful comparisons are
   the same URL before vs. after a change, or one URL against a similar one. A finding
   is only real when you can state both numbers.
5. **Escalate only if counts look fine.** If I/O counts are reasonable but the request
   is genuinely slow, the cost is in userland CPU and you need an actual profiler
   (Xdebug `profile` mode) — this script cannot see function-level cost.

### Situations that need more steps

Read the section of [references/situations.md](references/situations.md) that matches:

- the page is behind a login (Zed, Back Office, Merchant Portal) → § Pages behind a login record the redirect, not the page;
- a Back Office list screen → § Back Office list screens are two requests;
- a slow shop without a named page → § Finding a problem you cannot name;
- several code paths could own the query count → § Attributing queries to a code path;
- many queries, and the question is whether they grow with the item count → § Separating fixed waste from a real N+1.

## The script is a starting point, not a boundary

When the question needs data the script does not print, read [references/extending-the-script.md](references/extending-the-script.md) before you change the script or write a throwaway one.

## Presenting results

Match the output to why you are profiling. Most of the time a short answer in the
conversation is the right call; a document is for when someone needs to read, keep, or
circulate the findings.

### Always give the user the live profiler links

**Non-negotiable, in every mode of presentation — inline answers included.** Any time you
state a profiling number, give the user the URL of the profile it came from. They cannot
verify, explore, or act on a number whose source they cannot open, and the rendered
profiler page always shows more than you reported.

The script hands you these — never hand-build them:

- every profile carries `profiler_url`
- each entry in `zed_calls` carries its own `profiler_url` (from the response header)
- deep-link a panel with `?panel=<collector>`: `propel`, `redis`, `elasticsearch`,
  `zed_request`, `external_http`, `time`, `memory`, `logger`, `audit_log`, `exception`,
  `twig`, `events`, `request`, `router`, `session`, `config`

Even a one-line answer includes the link:

> Cart page runs **147 queries**, 33 duplicated — http://yves.eu.spryker.local/_profiler/9d3251?panel=propel

**Write link text that says where it goes.** A bare token like `2f5356` tells the reader
nothing and hides the URL in plain-text views. Use `2f5356 → propel panel`, or the plain
URL. When a trace spans applications, link **every** profile in the tree, not just the
entry — the entry is usually the least interesting one.

**Default — answer inline.** When profiling is a step inside a larger task (checking a
change did no harm, confirming a suspicion, gathering a number you needed anyway), report
the handful of figures that matter and move on. A full report for a two-number answer
buries the point and wastes the reader's time — but it still carries its links.

When the user asks for a report, doc, summary or something to share, or the finding deserves attention on its own, read [references/report.md](references/report.md) before you write it.

## Interpreting findings

Report the metric, the number, and the rule it violates — the project's performance
rules live in the harness's rules folder (the `performance` rule for Claude Code,
`.github/instructions/` for GitHub Copilot) and are the reference for what "too many"
means. In short: per-item work inside a loop is the core anti-pattern, whether that is
a query, a storage read, or an HTTP call.

Be careful about what a single local profile can support. Cold-start effects, an empty
cache, and a dev container all inflate numbers, so distinguish "this request did 239
queries" (a fact from the data) from "this page is broken in production" (a claim
needing more evidence). Say which one you are making.

## When there is no data, or a metric is missing

When there are no profiles, one application records nothing, a metric reports `collector: "absent"`, or the question is about a console command, queue worker or cron job, read [references/no-data.md](references/no-data.md).
