# demo-prep-wizard — logins for the build verification and the rehearsal

These steps run before each `spryker-verifier` call of phase 5 (the build ACs) and phase 6 (the beats).
`<runtime>` is `<skill-dir>/../spryker-runtime`. Run each command from the project root.

## 1 · List the actors first

Write a `## Logins` table in `.ai-dev/rehearsal.md`, one row per actor, before the walk starts:

```markdown
## Logins

| actor | app | account | beats | script login | browser |
|---|---|---|---|---|---|
| Buyer | yves | anna.buyer@example.com | B1, B2 | exit 0 | logged in |
| Approver | yves | otto.approver@example.com | B2 | exit 0 | after B2 step 2 |
| Back Office user | backoffice | admin@example.com | B5 | exit 0 | logged in |
```

- `actor` and `beats`: from the `actor` line of each beat under `## Needs` in `.ai-dev/demo-prep.md`. A guest beat has no row.
- `app`: `yves` (customer), `agent`, `backoffice`, `merchant-portal`; `glue`, `glue-storefront`, `glue-backend` for an API beat.
- `account`: the persona email of the needs list, else one line of `php <runtime>/scripts/runtime.php accounts --role <role>`.

For the build ACs of phase 5, the same table goes into the verifier prompt.

## 2 · Log in with the script, for every actor

```bash
php <runtime>/scripts/runtime.php accounts --role <role>
php <runtime>/scripts/runtime.php login <app> <user>
```

Write the exit code in the `script login` column.

- Exit 0: the account and its password work. The session is in `.ai-dev/runtime/sessions/<app>-<user>.cookies` (a token app: `.token`).
- Exit 1: the application refused the password. Every beat of the actor is `blocked: login (login <app> <user> exit 1)`. Name the account to the preparer.
- Exit 2 or 3: write the line the script printed (no password in the project, a host outside the deploy file, no answer).

## 3 · The browser session

The browser cannot load the session file (`<runtime>/references/browser.md` § A script session and the browser). For the browser walk:

- When the browser tool types the password, the verifier logs in there with the same account.
- When the browser tool refuses to type a password on the shop host, ask the preparer **once, before the walk**, to log in as each actor of the table. Send the whole table in one message: actor, login URL, account, and the switch points. Write `logged in` in the `browser` column after the preparer confirms.
- Two actors of one application share one session cookie in one browser. The `browser` column names the switch point of the second actor; the walk stops there for that one login.

The server check of a page behind the login needs no browser:

```bash
php <runtime>/scripts/runtime.php fetch <app> <path> --as <user> --find '<text>'
```

Exit 0: HTTP 200 and the text found. Exit 1: the login page, another status, or no text. It is server evidence only: `PASS (server only)`, not a beat `pass`.

## 4 · Hand the table to the verifier

Put the `## Logins` table into each verifier prompt, with the session file of each actor and the browser state. The verifier report has its own `## Logins` section with each `login` command and its exit code.

## 5 · `blocked: login`

A beat result `blocked: login …` needs a script login of the actor of the beat: the verifier report names the `login` command and its exit code. Write the command and the code in the result, for example `blocked: login (login yves anna.buyer@example.com exit 1)`. With exit 0 and no browser session, the result is `blocked: browser login (<actor>; script login exit 0)`.
