# Close — go-live debt and the `/etc/hosts` line

Detail behind `SKILL.md` §5.

## The GO-LIVE DEBT list

- **The GO-LIVE DEBT list — write it into the state file (a `## Go-live debt` section) AND the summary.** Setup deliberately ships working placeholders for everything a customer kickoff actually decides; a green boot means none of these got chosen, so enumerate them explicitly instead of letting silence read as "handled" (the logo gets flagged — payments and mail deserve the same). Include what applies:
  - **Payments** — the shop runs on the inherited demo payment setup (Stripe demo wiring, no real PSP contract/credentials); a real provider is an integration project.
  - **Mail** — mail goes to the dev catcher only; no SMTP/transactional-mail service is configured.
  - **OMS** — the shipped default order processes are unreviewed for the customer's fulfillment.
  - **Tax** — placeholder rates, **especially when store countries changed** (new countries got pattern-generated rates; a wrong-country VAT computes silently).
  - **Legal content** — the demo GTC / Imprint / Privacy / Terms CMS pages and email sender copy are Spryker demo text; going live with them is a compliance risk.
  - **Git remote** — if pre-flight recorded `origin` still pointing at the demoshop upstream: "point origin at the customer's repository before pushing."
  - **Demo credentials & fallback secrets** — installer admin passwords, demo customers (if carried), and config fallback secrets (e.g. a hardcoded fallback encryption key in `config_default.php`).
  - The transformation warnings: English-copy locales, Spryker-CDN imagery (if adapt ran), the Spryker logo (if no logo was provided), unreferenced demo data awaiting cleanup, any lint backlog, the BO interface-language note below.
  - Closing pointer: **`curate-golive-data` is the skill that resolves the data half of this list before launch** — name it; the infra half (SMTP, PSP, real OMS) is project work outside this plugin.
  - **Back Office UI translations** (the deferrable half of the interface-language item — the *selectability* fix is not deferrable and is gated in §4's BO product-open check + define-stores' `getBackofficeUILocales()` override). Once the project locales are selectable, the admin UI *strings* still render English-fallback for them until Zed translation CSVs are added (`src/<Ns>/Zed/Translator/data/…`). Flag that remaining translation work here; don't present the whole item as optional.

## The `/etc/hosts` line at the close

- The `/etc/hosts` line was already surfaced as a `⚠ ACTION NEEDED` before the §4c gate (step 2), since the verifier's browser ACs need it. By this close the developer has either added it (browser verification ran) or declined (those ACs recorded BLOCKED, and the step closed as `done (browser ACs BLOCKED — /etc/hosts declined)` per §4c). Re-state the exact line in the summary for the developer's own browsing. It is a `sudo` line the developer runs in their own terminal — never run `sudo` yourself.
  - **Present the line exactly as `docker/sdk bootstrap` printed it, in a plain code block, with straight ASCII quotes** — copy it verbatim, never retype it (retyping or markdown-smartening turns a straight `'` into a curly one → `unexpected EOF while looking for matching quote`). The developer runs it **in their own terminal** — `sudo` cannot read a password in this session's non-interactive shell (`sudo: a terminal is required to read the password`), so do not try to run it yourself and never work around the password prompt. If they prefer, they can prefix it with `!` to run it in this session, but the sudo password gate still applies.
