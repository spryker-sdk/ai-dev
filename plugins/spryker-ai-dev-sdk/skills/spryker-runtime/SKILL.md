---
name: spryker-runtime
description: "Runs and operates the Spryker app: logs in to storefront, Back Office and Merchant Portal, drives the UI, runs console commands, calls Glue. Use for manual tests, bug reproduction or checks."
---

# Spryker Local Runtime — Run, Log In, Operate

This skill executes against the **local Docker environment**. Three operating modes: **console (CLI)**, **HTTP/API**, and **browser (Chrome)**. Pick the lightest mode that answers the question — only drive Chrome when you genuinely need rendered UI or a real login session.

## Manual testing / QA

Beyond ad-hoc inspection, use this skill to **manually test and QA a feature against the running app** — walking a flow end-to-end as the right actor and recording what actually happened. A QA pass here is:

1. **Pick the actor** the scenario targets and log in as them (Back Office user / Customer / Agent / Merchant user / Merchant Agent — see the login reference below). Test each actor the feature touches, not just admin.
2. **Walk the flow step by step** — drive the UI (Mode 3) for rendered/JS behavior, or replay the requests fast with browser-seeded curl (Mode 4) for multi-step/CSRF flows. Cover the **happy path and the obvious negative paths** (missing input, wrong permissions, empty state).
3. **Observe concrete evidence** at each step: HTTP status, response/key fields, the rendered result, console errors (`read_console_messages`), and the real endpoint hit (`read_network_requests`).
4. **Report pass/fail per step** with the evidence — what you did, what you expected, what actually happened, and the URL/endpoint. For a fix being verified, confirm the bug no longer reproduces. Capture a `gif_creator` recording for flows worth sharing.
5. **Note anything blocked** (missing credentials, feature not installed, env not booted) instead of marking it passed — and ask the user when a real account/password is needed (see the DB-fallback rule below).

Keep findings factual and reproducible: someone should be able to repeat your steps from the report. This makes the skill the manual-test/QA stage that complements automated tests (Codeception/Cypress live in their own skills).

## Environments

**Hosts are NOT hard-coded truth — resolve them from the active deploy file first.**

Also: **if the user names a specific endpoint to use — e.g. a real cloud URL like `https://<env>.cloud.spryker.com` or a staging host — use that instead of the local one.** A user-provided target always wins over the local default.

**Locations.** `$RT` is `<skill-dir>/scripts`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute it inline as a literal path; never set a shell variable and never `cd`. Run the script from the project root. `php $RT/runtime.php --help` gives the flags, output and exit codes.

**Resolve the environment at the start of the session** with `php $RT/runtime.php env --app <app>` (`--region <store>` for one store and the services), and reuse the values for every request.
The notation `<host:yves>` below means "the URL the env call prints for the `yves` application" (for a multi-store project, the line of the target store); `<cookie:yves>` is the cookie name on that line. Substitute the real values before issuing any request.

| Surface | Deploy application | Authentication |
|---------|--------------------|----------------|
| Yves storefront | `yves` | session (login form) |
| Back Office (Zed) | `backoffice` | session (login form) |
| Glue REST API | `glue` | token via `/access-tokens`, customer account |
| Glue Storefront | `glue-storefront` | token via `/token`, customer account |
| Glue Backend | `glue-backend` | token via `/token`, Back Office user |
| Backend API (Zed) | `zed` (entry-point `BackendApi`) | Back Office user |
| Merchant Portal | `merchant-portal` | session (login form), merchant user |

**Fallback for a host that `env` does not list** (a user-provided target):
- Session cookie name: the host with every `.` replaced by `-` (`backoffice.de.shop.local` → `backoffice-de-shop-local`).
- Token request: legacy Glue (`glue`) takes `POST <host>/access-tokens` with `Content-Type: application/vnd.api+json` and `{"data":{"type":"access-tokens","attributes":{"username":"<user>","password":"<password>"}}}`; the Storefront API and the Backend API take `POST <host>/token` with the form `grant_type=password&username=<user>&password=<password>`.

## Login per role — full reference

All demo accounts share the **same default password: `change123`**. Each actor has its own login URL and entry point — using the wrong one fails silently. Combine the login path with the **host from the env call** (or the user-specified target).

**Default accounts.** Use the default account of the actor in the table below first. For another account, and when a default account fails: `php $RT/runtime.php accounts --role <role>` (`--user <text>` for one user).

| Actor | Default account | Login URL (`<host>` + path) | Role in `runtime.php accounts` | Lands on |
|-------|-----------------|------------------------------|--------------------------------|----------|
| **Back Office user (admin)** | `admin@spryker.com` | `<host:backoffice>/security-gui/login` | `backoffice-user` | Back Office dashboard |
| **Customer** | `sonia@acme.com` | `<host:yves>/DE/en/login` | `customer` | `/DE/en/customer/overview` |
| **Agent** (customer assist) | `agent123@spryker.com` | `<host:yves>/agent/login` | `backoffice-user, agent` | Agent dashboard; can then impersonate a customer |
| **Merchant user** | `harald@spryker.com` | `<host:merchant-portal>/security-merchant-portal-gui/login` | `merchant-user (<merchant reference>)` | Merchant Portal — **one** merchant only |
| **Merchant Agent** | from the accounts call | `<host:merchant-portal>/security-merchant-portal-gui/login` | `merchant-agent` (else see the DB lookup below) | Merchant Portal — **across multiple** merchants |

**Log in without a browser:** `php $RT/runtime.php login <app> <user>` first, before a login in the browser. It sends requests only to hosts of the deploy file: `--path` takes a path on that host with one leading `/`, never a host or a URL. `login`, `fetch` and `smoke` refuse a deploy file with a host that is not local (exit 2). Local: `localhost`, `127.0.0.0/8`, `::1`, `*.local`, `*.localhost`, `*.test`, or a name whose addresses are all loopback addresses. A private address (a VPN or LAN host) and `host.docker.internal` are not local. For a cloud or staging host that the person names, log in with the browser. It leaves the session or the token in a file under `.ai-dev/runtime/sessions/`. No call prints a password, a cookie value or a token. Exit 1 is a refused login: a credentials question (see the next section). The browser cannot load that session: check a server-rendered page with it by `php $RT/runtime.php fetch <app> <path> --as <user> --find '<text>'` (GET only), and read [references/browser.md](references/browser.md) § A script session and the browser before a browser check.

> **Merchant user vs Merchant Agent** share the same login URL; the difference is **scope**. A Merchant user is bound to exactly one merchant via `spy_merchant_user.fk_merchant` (e.g. `harald@spryker.com` → "Spryker", `michele@sony-experts.com` → "Sony Experts") and sees only that seller's data. A Merchant Agent acts across many merchants. Pick the account by the scope the task needs.

### When the default credentials don't work

Demo data differs across installs and the default password may have been changed. If a login fails, **don't guess** — find the real account in the database, and if you still can't authenticate, **ask the user** for credentials.

Find real accounts (read-only):
```bash
# Back Office users
docker/sdk cli "mariadb -h database -u spryker -psecret -D eu-docker -e \
  'SELECT username, first_name, last_name, is_active FROM spy_user LIMIT 20;'"

# Customers (storefront / Glue)
docker/sdk cli "mariadb -h database -u spryker -psecret -D eu-docker -e \
  'SELECT email, first_name, last_name FROM spy_customer LIMIT 20;'"

# Merchant users (Merchant Portal)
docker/sdk cli "mariadb -h database -u spryker -psecret -D eu-docker -e \
  'SELECT mu.username, m.name AS merchant FROM spy_merchant_user mu \
   JOIN spy_merchant m ON m.id_merchant = mu.fk_merchant LIMIT 20;'"
```
Passwords are hashed in the DB and cannot be read back. Use a known account with the default password; if none works, **ask the user which account and password to use** before proceeding.

To see which roles/users exist and their permissions on this install: log in to the Back Office and open `/user` (users) and `/acl` (roles).

## Mode 1 — Console (CLI)

Fastest way to inspect/operate without a browser. Run inside the CLI container:

```bash
docker/sdk cli console <command>                 # run a console command
docker/sdk cli console                           # list all commands (short)
docker/sdk cli console list                      # list ALL available commands — run this first to discover what's available for the task
docker/sdk cli console cache:empty-all           # clear caches
docker/sdk cli console cache:class-resolver:build # rebuild the class-resolver cache (after adding/moving classes, factories, plugins)
docker/sdk cli composer dump-autoload -o         # regenerate the optimized Composer autoloader (after new classes/namespaces not yet autoloaded)
docker/sdk cli console transfer:generate         # regenerate transfers
docker/sdk cli console propel:install            # apply DB schema
```

> **`console list`** prints the full command catalogue (grouped by namespace) — use it to find the exact command name for a task instead of guessing. **`cache:class-resolver:build`** and **`composer dump-autoload -o`** resolve "class not found" / "method not found on resolved class" errors after adding new classes, factories, or plugins: dump the autoloader first so PHP can find the file, then rebuild the class-resolver cache so Spryker's runtime resolution picks it up.

Database / Redis / queue inspection (read-only checks for "does X exist / how is it stored"):

```bash
docker/sdk cli "mariadb -h database -u spryker -psecret -D eu-docker -e 'SELECT 1 as test;'"
docker/sdk cli redis-cli -h key_value_store -n 1
docker exec <broker container from the env call> rabbitmqadmin -u spryker -p secret list queues
```

## Mode 2 — HTTP / API (with a real session)

Use this to call an endpoint and see exactly what it returns, without rendering UI.

**Storefront / Back Office (cookie session)** — first obtain a session (the login call, or log in via Mode 3 once and copy the cookie), then:

```bash
php $RT/runtime.php login yves <user>
curl -s -b <cookie jar> <host:yves>/DE/en/customer/overview
```
The env call prints the session cookie name of each application (`<cookie:yves>`, `<cookie:backoffice>`); never hard-code it. With a cookie copied from the browser: `curl -s -b '<cookie:yves>=<session_id>' <host:yves>/DE/en/customer/overview`.

**Glue REST API (token)**:

```bash
# 1) get an access token in a file
php $RT/runtime.php login glue <customer user>

# 2) call a resource with the token
curl -s <host:glue>/<resource> \
  -H "Authorization: Bearer $(cat <token file>)"
```

Capture the **HTTP status, response shape, and key fields** — that's what downstream requirements/verification care about.

## Mode 3 — Browser

Use only when you need rendered UI, JS behavior, or to establish a login session.

### Browser tool map
Before the first browser call, read [references/browser.md](references/browser.md) § Browser tool map for the tool name of each capability in your setup, and the auth cookie format for Mode 2.
## Mode 4 — Browser-seeded curl (hybrid) — FAST PATH for complex scenarios
When a scenario needs many requests, repeated runs, or auth that is painful to reproduce by hand, read [references/browser-modes.md](references/browser-modes.md) § Mode 4.
## Mode 5 — Page-context fetch (prove the server behind a broken control)
When a UI control that calls a CSRF-protected or session-bound endpoint is broken and you must prove the server, read [references/browser-modes.md](references/browser-modes.md) § Mode 5. A blocked or denied action is never reached another way: on a blocked cookie or token read, run `runtime.php login` or ask the person.
### Instrument the network at the browser layer BEFORE the action
When you must prove that a click fired a request, read [references/browser.md](references/browser.md) § Instrument the network at the browser layer BEFORE the action.
### Chrome safety rules
- **Never trigger `alert`/`confirm`/`prompt` or modal dialogs** — they freeze the extension. Avoid clicking destructive buttons that confirm.
- If a tool errors or the extension is unresponsive after 2–3 tries, **stop and ask the user** — don't loop.
- Record multi-step flows with `gif_creator` when the user may want to review/share; capture a few frames before and after each action.

### ⚠️ ALWAYS hard-reload / clear cache after rebuilding assets
After any frontend asset build, read [references/troubleshooting.md](references/troubleshooting.md) § ALWAYS hard-reload / clear cache after rebuilding assets before you test.
## Choosing a mode

- "Does this console command / data exist?" → **Mode 1**.
- "What does this endpoint return / what status?" → **Mode 2**.
- "How does the UI actually behave / what endpoint does this button call / log me in as actor X" → **Mode 3** (then often hand the cookie to Mode 2).
- "Complex/multi-step or repeated scenario behind a login or CSRF form, and I want it fast & scriptable" → **Mode 4** — log in once in Chrome, harvest the real headers/cookie/CSRF token, replay with `curl`.
- "The button that calls a CSRF/session endpoint is broken and I need to prove the server" → **Mode 5** — page-context `fetch` (and remember: it proves the server, not the user flow).
- "The browser blocks or denies reading the cookie/token" → stop that path: `runtime.php login`, or ask the person. Never Mode 5 or another tool for it.

Report what you observed concretely: command output, HTTP status + key response fields, the resolved endpoint path, or the rendered behavior — not a paraphrase.

## Troubleshooting — when the app misbehaves
When a page 500s, a change does not take effect, navigation looks stale, a route 404s or behaviour seems cached, read [references/troubleshooting.md](references/troubleshooting.md) § Symptoms and commands.
### ⚠️ Inert Zed JS controller — buttons render but do nothing
When Zed panel or widget HTML renders but its buttons do nothing, read [references/troubleshooting.md](references/troubleshooting.md) § Inert Zed JS controller.
