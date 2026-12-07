# Troubleshooting — when the app misbehaves

## ALWAYS hard-reload / clear cache after rebuilding assets

**After ANY frontend asset compilation — `docker/sdk cli npm run zed`, `npm run yves`, `yves:watch`, `npm run mp:build`, or any build that regenerates JS/CSS bundles — you MUST hard-reload the browser (cache-bypassing) before testing the UI. Always do this; do not skip it.**

Why this bites silently: Spryker serves bundles at a **stable URL** (e.g. `/assets/js/<bundle>.js?v=current` — the `?v=current` does **not** change across builds). So a normal reload keeps serving the **old cached bundle** from the browser's HTTP disk cache, and your JS/CSS change appears to "not take effect" even though the server has the new code. This is the #1 cause of "I rebuilt but nothing changed" — it's stale cache, not a broken build.

What to do, every time after a rebuild:
- **Hard reload bypassing cache** — `Cmd+Shift+R` (Mac) / `Ctrl+Shift+R`. Via the Chrome MCP, send the `computer` `key` action `cmd+shift+r` (Mac) on the tab, or re-`navigate` the tab which also refetches.
- **Verify the server actually has the new code** (rules out "build didn't run"): fetch the real bundle URL with cache disabled and grep for a new symbol you just added, e.g.
  ```bash
  curl -s '<host:backoffice>/assets/js/spryker-zed-<name>.js?v=current' | grep -c '<new-symbol-you-added>'
  ```
  If the server has it but the page doesn't show it → cache; hard-reload. If the server doesn't have it → the build didn't run / wrong entry; rebuild.
- This is **HTTP disk cache**, not service workers / CacheStorage (those are empty here) — a hard reload is sufficient; no need to clear site data.

When QA-testing a frontend change, treat "rebuild assets → hard reload → then test" as a single inseparable sequence. Skipping the reload makes you test the old bundle and report a false negative.

## Symptoms and commands

When a page 500s, a change "doesn't take effect", navigation/menu looks stale, a route 404s, or behaviour seems cached, the cause is usually **stale generated code or cache**, not the feature itself. Clear the relevant cache, re-test, *then* conclude. These are the project's commands (run via `docker/sdk cli`):

| Symptom | Command |
| --- | --- |
| General "my change isn't showing" / stale app cache | `docker/sdk cli console cache:empty-all` |
| Twig template change / new `.twig` not picked up, or template-not-found | `docker/sdk cli console twig:cache:warmer` |
| Back Office menu / navigation looks wrong or stale | `docker/sdk cli console navigation:cache:remove` → `navigation:build-cache` |
| Route 404 / new controller-action URL not resolving (Zed) | `docker/sdk cli console router:cache:warm-up` (regenerate Zed router cache) |
| Route 404 specifically in Back Office / Merchant Portal / Backend Gateway (each has its OWN router cache — the generic warm-up does not cover them) | `docker/sdk cli console router:cache:warm-up:backoffice` / `router:cache:warm-up:merchant-portal` / `router:cache:warm-up:backend-gateway` |
| Diagnose a 404: confirm whether a route is actually registered / which one matches a path | `docker/sdk cli console router:match <path>`, or `debug:router` / `router:debug:backoffice` / `router:debug:backend-gateway` to dump registered routes |
| Newly added class/namespace "class not found" (file exists but not autoloaded) | `docker/sdk cli composer dump-autoload -o` |
| New factory/plugin not picked up, or "method not found" on a resolved class | `docker/sdk cli console cache:class-resolver:build` (after `dump-autoload -o`) |
| New/changed transfer not available (missing getter, `Generated\…` error) | `docker/sdk cli console transfer:generate` |
| DB schema change / Propel entity not reflecting a column | `docker/sdk cli console propel:install` |
| Frontend JS/CSS change not visible | rebuild assets (`npm run yves` / `zed` / `mp:build`) **then hard-reload the browser** — see the asset-cache warning in Mode 3 |
| A Zed panel/widget renders but its buttons do nothing (no JS error, no request) | the JS controller was likely **never constructed** — see the inert-controller note below |
| Published data missing from storefront (Redis/Elasticsearch) | ensure the P&S worker runs: `docker/sdk cli console queue:worker:start` (and/or `publish:trigger-events`) |

## Inert Zed JS controller — buttons render but do nothing

A common, **silent** Spryker Zed-JS failure: the panel/widget HTML renders correctly, the bundle loads (200), `window.*Config` data is present, there are **no console errors** — yet clicking a button fires **no request and shows no state change**. The cause is usually that the **controller class was never instantiated**, so `#init()` never ran and no event listeners were bound. Typical trigger: the entry constructs the controller inside `document.addEventListener('DOMContentLoaded', …)`, but the bundle executes **after** `DOMContentLoaded` has already fired in that runtime → the callback never runs.

> ⚠️ **This `DOMContentLoaded` bootstrap is a RACE, not a deterministic failure.** Whether the listener fires depends on load order, which can differ between a fresh load, a re-navigation, a hard reload, and a slow module resolution. So the SAME page can be inert on one load and fully working on the next. **A single dead load proves nothing on its own** — it is the most-faked "blocker" in Spryker QA. Treat "buttons do nothing" as *unconfirmed* until you have reproduced it across reloads (see step 0).

**Do not conclude "the backend is broken" — OR even "the button is broken" — from a dead button on ONE load.** Diagnose at the client, reload-first:
0. **RELOAD AND RE-TEST FIRST — at least 3 fresh loads** (hard reload `cmd+shift+r`, and at least one full `navigate` away-and-back, since they exercise different load orders). Drive the *real control* each time and watch `read_network_requests` (primed with `clear:true` immediately before the click). If it works on any load, it is **NOT a hard blocker** — it is an **intermittent bootstrap race** (report as a *minor/flaky* finding with the `readyState`-guard fix, not a blocker). Only if it is dead on **every** reload do you have a consistent failure worth deeper diagnosis. Do not skip this step because the first load looked broken — that is exactly how an intermittent race gets mis-reported as a blocker.
1. **Before claiming the controller never constructed, prove it positively:** check that a control sharing the same `#init()` binding (e.g. a collapse/expand toggle) is *also* dead. If the toggle WORKS, the controller DID initialize on this load → the Ask button issue is a per-handler bug (early-return guard, wrong selector, disabled state) or your click method, NOT an uninitialized controller — go re-examine how you drove the button. If the toggle is also dead AND it stays dead across reloads (step 0), then the controller genuinely wasn't constructed.
2. **Re-check your own click method before blaming the code.** `form_input` sets `.value` without firing the `input`/`change` events some handlers gate on; an MCP `.click()` may land before the bundle finished initializing. Drive a *genuine* user sequence (real `computer left_click` on the located ref, after confirming the control is enabled and the panel's controller is live per step 1), and prime the network monitor right before the click. A "no request" result is only meaningful once you've ruled out your own input path.
3. **Confirm a handler is actually bound** in the page context (wrap `window.fetch`/`XMLHttpRequest`, click, check it's hit) — but treat the **server-side log as ground truth**, since a `window.fetch` monkey-patch can miss a request the bundle made via its own captured reference. "No new server-side row after a *real* click, across multiple reloads" is the conclusive proof.
4. Once isolated to the client AND confirmed reproducible, you can **verify the server endpoint independently** via Mode 5 — but Mode 5 is a *workaround to prove the server*, NEVER a substitute for driving the real button. A green Mode 5 fetch must not let you stop investigating the client: keep pushing the real UI click to completion. Report clearly which layer you actually proved.

Sequence to recover from a confusing state: **`cache:empty-all`** first (cheapest, fixes most), then the targeted one for the symptom (twig / navigation / router), then re-run the test. If a code change still isn't reflected after `cache:empty-all`, suspect the **generated artifact** — regenerate transfers (`transfer:generate`) or, for Zed Twig overrides, the template path cache may need clearing beyond `cache:empty-all` (`rm -f src/Generated/Zed/Twig/codeBucket/.pathCache` then `twig:cache:warmer`).

**Verify the command names on this install** if any is rejected — list them with `docker/sdk cli console` (no args). Command names can differ slightly across Spryker versions; don't keep retrying a name that errors — list and match.

Other quick probes (read-only) for diagnosing during a test:
- App logs: `read_console_messages` (Chrome) for client-side; container logs / `data/logs/*` for server-side (see the `ai-runtime-debugging` skill for deeper runtime inspection).
- Network: `read_network_requests` to confirm which endpoint a UI action actually hit and its status.
- Storage: `redis-cli`/`mariadb` (Mode 1) to confirm whether data was persisted vs. served stale.
