# Browser modes 4 and 5

## Mode 4 — Browser-seeded curl (hybrid) — FAST PATH for complex scenarios

When a scenario needs **many requests, repeated runs, or auth that's painful to reproduce by hand** (CSRF-protected Back Office forms, multi-step flows, anything behind a logged-in session), don't click through the UI every time. **Log in ONCE in the browser, harvest every header the request actually needs, then replay with `curl`.** This is far faster than driving Chrome per request and gives you exact, scriptable repro.

**Step 1 — Log in once (Mode 3).** Establish the session for the right actor.

**Step 2 — Perform the real action once in the browser, then read the actual request it sent.** This is the reliable way to learn *exactly* which headers/tokens the endpoint requires — guessing them leads to 302-redirects-to-login or 403s.

Read the network requests (`read_network_requests`, or `browser_network_requests`) and inspect the
matching request for:
- **Method + full URL** (including query string)
- **`Cookie`** header — the whole thing (session cookie + any others like `last-visit`)
- **CSRF / form token** — Back Office Zed forms post a `_token` field (or `X-CSRF-Token` header); Glue may need none beyond the bearer token
- **`Content-Type`** and the **request body** (form-encoded vs JSON)
- Any custom headers the app sets (`X-Requested-With: XMLHttpRequest` for AJAX endpoints, `Referer` for some POSTs)

> Tip: trigger the action via an actual button/form submit so the captured request carries the real, server-accepted token — tokens read out of the static HTML can be stale or scoped to a different form.

**Step 3 — Replay with curl using the harvested headers.**

GET (read an endpoint with the live session):
```bash
curl -s -i \
  -H 'Cookie: <cookie:backoffice>=<session_id>; last-visit=<ts>' \
  -H 'X-Requested-With: XMLHttpRequest' \
  '<host:backoffice>/<module>/<controller>/<action>?<query>'
```

POST a CSRF-protected Back Office form (token + cookie from Step 2):
```bash
curl -s -i -X POST \
  -H 'Cookie: <cookie:backoffice>=<session_id>' \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  --data-urlencode '<form>[field]=value' \
  --data-urlencode '<form>[_token]=<csrf_token>' \
  '<host:backoffice>/<module>/<controller>/<action>'
```

Glue (bearer token from `/access-tokens`, no cookie/CSRF):
```bash
curl -s -i <host:glue>/<resource> \
  -H 'Authorization: Bearer <accessToken>' \
  -H 'Content-Type: application/json'
```

**Step 4 — Iterate in the shell.** Now loop / vary inputs / run the whole scenario via curl. Re-harvest from the browser only if you get a `302` to login (session expired — Yves session ~30 min) or a `403`/CSRF error (token consumed/rotated — re-trigger the action in the browser and grab a fresh `_token`).

**Reuse the cookie across modes:** the `Cookie` header you harvest here is the same one Mode 2 uses — capture once, drive both. Save it to a shell variable for the session:
```bash
COOKIE='<cookie:backoffice>=<session_id>; last-visit=<ts>'
curl -s -H "Cookie: $COOKIE" '<host:backoffice>/<...>'
```

**When NOT to use Mode 4:** if the behavior under test is client-side (JS rendering, in-page validation, redirects the browser follows automatically), curl won't exercise it — stay in Mode 3. Mode 4 tests the *server* response, not the rendered page.

> **A blocked or denied action is never reached another way.** Some browser setups block page scripts that read a cookie or a token: in Claude in Chrome, `document.cookie` and any DOM read whose key or value contains `token` return `[BLOCKED]`. Then do not get the value, or the request that needs it, another way: not with Mode 5, another tool, a script or a copied request. This rule applies to every blocked or denied action. For a session or a token, run `php $RT/runtime.php login <app> <user>` (`SKILL.md` § Log in without a browser). When that does not work, ask the person. Choose the browser tool for the capabilities that the check needs, not for fewer prompts or blocks.

## Mode 5 — Page-context fetch (prove the server behind a broken control)

Use this when a UI control that should call a **CSRF-protected / session-bound endpoint** is broken (see "Inert Zed JS controller") and you want to verify the *server* independently of the dead button. The browser setup must allow the page script: a blocked read or request stops the check (see above). You run the page's own `fetch` through the run-JavaScript tool (`javascript_tool`, or `browser_evaluate`), reusing the live session implicitly.

```js
// Runs in the logged-in page; cookie is attached automatically, token is read from the page's own config — never printed.
(async () => {
  const cfg = window.SomeFeatureConfig;            // the inline config the panel renders (endpoint + csrfToken + context)
  const t0 = performance.now();
  const r = await fetch(cfg.endpoint, {
    method: 'POST', redirect: 'manual',
    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    body: JSON.stringify({ _token: cfg.csrfToken, /* …real payload… */ }),
  });
  const text = await r.text();
  return { status: r.status, ms: Math.round(performance.now() - t0), body: text.slice(0, 1500) };
})()
```
This gives you the **real HTTP status + response body** (e.g. 200 with the structured JSON, 403 `disabled`, 422 validation) for negative cases (missing/invalid `_token` → 403), toggle-off (→ 403, and confirm **0** downstream side effects via a storage/log check), and entity-context correctness — all without touching the secret.

> **Mode 5 proves the *server*, NOT the *user flow*.** A 200 from a page-context fetch is **not** evidence that clicking the button works — the JS that builds the payload, fires the request, and applies the response is exactly the part you bypassed. When you use Mode 5 because a control is broken, say so explicitly and keep the UI-flow case marked FAIL/BLOCKED. Only let a synthesized request stand in for the real one when the *client* path is independently confirmed working (or is genuinely not what's under test).
