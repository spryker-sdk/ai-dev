---
name: demo-run-sheet
description: "Writes the demo handover report from the running system: links, accounts, products, one demo point per requirement, risks. Use for a run sheet, cheat sheet, or to prepare the customer call."
---

# demo-run-sheet

The last step of a demo build. The deliverable is the **demo handover report**: the document the
presenter opens on a second screen during the call, and the document the team takes over with the
demo. It names the hosts, the logins, the products and categories, every requirement of the brief
with its status and how to show it, the traps to stay away from on stage, and how each part is built.

Two rules govern everything below:

> **Rule 1 — the demo points come from the brief.** One row per requirement, in the brief's order and
> wording. A requirement the demo does not support stays in the report with its status and the
> reason. Nothing is dropped, and nothing is reworded into what the demo happens to do well.
>
> **Rule 2 — nothing in the report is composed, inferred or remembered. Every line is read from the
> running system, and every line is tested before it ships.** A URL assembled from a category name
> is usually wrong, so no URL is composed.

In a demo run, "the person" below is usually a demo preparer, not an engineer (`demo-prep-wizard` →
"Who runs this"): plain words, your recommended option first, and every technical judgement yours.

## 0. Ask the format — once, first, before writing a single line

**If `.ai-dev/demo-prep.md` records `up_front.handover_format`, the question was already asked in the
wizard's one sitting — use that answer and do not ask again.** Otherwise ask one question, before the
research, and never again:

1. **HTML for a paste into a Google Doc or Confluence (Recommended)** — token `html`. Write
   `.ai-dev/demo-handover-report.html` by [references/output-format.md](references/output-format.md)
   and open it in the browser: the person selects all, copies and pastes. Headings, tables, links and
   the status labels survive the paste.
2. **Markdown** — token `markdown`. Write `.ai-dev/demo-handover-report.md`: the template in § 6, plain
   CommonMark with pipe tables.

An unanswered or vague answer means `html`. A Markdown table pasted into a rich-text document arrives
as rows of pipe characters, so a person who pastes into a document gets HTML. When the person says
the formatting is wrong, the next file changes the format, not the wording.

State in one line where the file is and what to do with it ("open this, select all, copy, paste into
your doc"). Never print the report into chat as the deliverable.

## 1. Where each fact is read from — the source table

| Report part | Read it from | Never |
|---|---|---|
| Hosts / URLs base | the project's **deploy file** — `groups.<region>.applications.<app>.endpoints` in `deploy.dev.yml` (or the deployed env's own deploy file / the URL the person gave) | a remembered `*.spryker.local`, a host pattern, or "probably yves.eu.…" |
| Store + locale path prefix | the store rows + the project's locales; the URL contract is `/<STORE>/<lang>/…` | a bare `/<lang>/…` — it silently falls back to the default store |
| Product URLs | the **url table** (`spy_url`) for the product's abstract, or the storefront itself (navigate and copy the address) | composing `/en/` + the product name |
| Category URLs | the **url table** (`spy_url`) for the category node, or clicking the category in the rendered navigation | composing a slug from `category_key` or from the category name — slugs are generated from the *localized name* (`/category-a/sub-category`, not `/shorts-3-4-shorts`) |
| Prices | the **price rows for the store and currency actually being demoed** (`spy_price_product_store` joined to store+currency), and the rendered PDP | a price from another store, another currency, or the CSV before the import changed it |
| Contract / customer-specific price | the merchant-relationship or customer price rows for the **persona's** company, asserted while logged in as that persona | assuming the guest price is what the persona sees (the B2B clone hides guest prices unless the customer-access import opens them) |
| Stock / in-stock variants | the **stock rows** (`product_stock.csv` pre-boot; `spy_stock_product` / the availability rows post-boot — `DESCRIBE` before writing the query, don't guess columns) **and** the rendered variant selector | "it's a demo, everything is in stock" |
| Demo accounts | the **customer** and **company-user** data with their **roles and role permissions** (`company_user.csv`, `company_role.csv`, `company_role_permission.csv`; `spy_company_role*` at runtime) | the shipped demo logins from memory, or a role's name as evidence of what it can do |
| Facet values | the **search result on that category page** — the facets the page actually renders, with their counts | the attribute names, or the attribute's full value list (a value declared on the attribute may appear on no product) |
| Product counts per category | **counting the rendered product tiles** on the fetched page | the `N Items` string on the category page — it prints `0 Items` regardless of content |
| Demo points | the **brief's requirements**: the confirmed routing table from `demo-intake` (in a demo run, `.ai-dev/demo-prep.md`), or the requirement list the person gave — their order, their wording | a narrative you find more logical, or only the requirements the demo does well |
| Status of a demo point | the rehearsal (`.ai-dev/rehearsal.md`) and the tests in § 3 | a status from memory, or "built" taken as "tested" |
| How each part is built | the project's changes against the demoshop it started from (`git diff`), the decision log in `.ai-dev/demo-prep.md`, and the records of the build steps | a guess from the feature name |

**Run `demo-facts.php` for these four facts** (`<skill-dir>/scripts/demo-facts.php`; `--help` lists the flags):

- `hosts [--deploy-file <f>] [--region <r>]` — the absolute URLs of the storefront per store, Back Office, Merchant Portal and Glue.
- `products --sku <a,b> --store <S> --currency <C>`, `categories --key <k> --locale <l>` and `accounts --email <e,e>` read the database, so copy the script to `.ai-dev/` and run it as `docker/sdk cli php .ai-dev/demo-facts.php <mode> …`. They print the URL from `spy_url`, the gross price of the default price row (not a merchant-relationship or offer price; two default rows that differ give exit 1), the stock per warehouse per concrete, and the roles with their permission keys; `place-order MISSING` marks an account that cannot check out. No password is printed.
- Exit 0: every fact found. Exit 1: a fact is missing (named in the last line, full list in `.ai-dev/demo-facts/<mode>.json`). Exit 2: usage or no database.
- Write the printed values into the report; do not retype or correct them. A cloud URL the person named overrides `hosts`.

**The host is required and is not asked for.** A demo environment host lives in the deploy file for
that environment; read it. If the demo runs on a cloud/staging env the person named, that URL wins
over anything local — but it is still read from what they gave, not guessed.

## 2. The sections of the report

Title: `<Customer> × Spryker demo`. Then the seven sections in this order: the presenter reads
top-to-bottom during the call.

**2.1 Environment.** A table: what, link, note. The storefront per store, the Back Office, and any
other app the demo touches (agent login, Merchant Portal, API), each a clickable, fetched link. State
the `/<STORE>/<lang>/` prefix so nobody hand-edits a URL on stage. Below the table: what the presenter
must do before the call, for example a site password or a mail-redirect setting, and how to undo it
after.

**2.2 Demo accounts.** A table: person, login, company / role, use for, do not. One row per account
the demo uses. Write no password: say in one line how the password is handed over. On a consumer demo
(`audience: consumer` in `.ai-dev/demo-prep.md`), the accounts are a guest (no login) and a shopper
account, with no company or role. On `audience: both`, those two plus the business accounts. The "do
not" column prevents a wrong turn on stage: *"cannot place an order; switch to X before checkout"*.
Every account listed was logged in as and walked through the path the demo points ask of it.

**2.3 Products.** A table: product (name and SKU), link, why (the point it makes), stock per
warehouse, price. Name out-of-stock variants too — *"sizes L and XL are out of stock, pick M"*.
Never write "in stock" about an abstract product: stock is per concrete. Prices in the demoed
currency; say which price a persona sees after login.

**2.4 Categories.** A table: category, link, note. In the note: the products the customer sees
(counted from rendered tiles), and the facets that narrow the result, with the values that give a
non-empty result. A facet with one value inside the category narrows nothing: say so.

**2.5 Demo points.** First the status legend. Then a table: point, how to show, status. One group row
per section of the brief, in the brief's order; under it, one row per requirement, in the brief's
wording. **Every requirement of the brief appears exactly once.**

- **How to show** — the clicks, in order: the account (name and login), the product or page as a
  link, the values to enter, what the customer sees. Name the buttons as the shop labels them.
- **Status** — one of:

  | Status | Means |
  |---|---|
  | `Ready` | tested in the shop, end to end |
  | `Ready, with a note` | tested; the row names the one point to know |
  | `Not yet tested` | built, not tested; the row says why |
  | `Not built yet` | planned for this demo |
  | `Not built` | not part of this demo build; the row says why |

- The last group is **Environment**: how to reset the demo data before the rehearsal and before the
  meeting, and what the reset restores. Its rows are not requirements of the brief and need no beat
  in the rehearsal.

**2.6 Watch out during the demo.** A list: everything found while testing that would derail a live
run — the account that cannot check out, the filter that empties the page, the slow cart, the
message that looks like an error but is standard behavior. Each item with what the presenter does
instead.

**2.7 How each part is built.** A table: feature, how it is done. One group row per area (stores and
content, companies and users, catalogue and prices, stock and delivery, cart and ordering, approval,
mails, service — only the areas the demo has). Start each "how" with one of:

| Label | Means |
|---|---|
| `Standard` | Spryker as shipped |
| `Configured` | Spryker as shipped, set up with data or configuration; name what |
| `Custom` | new code; name what it does |
| `Custom (small)` | a small code change; name what it does |
| `Custom (mocked)` | new code that simulates an outside system, for example an ERP; name what it simulates |
| `Content page only (mocked)` | a page that describes the feature; nothing works behind it |

Name what the code does, not the class or file. A team that takes over the demo reads this section to
know what is Spryker and what it must maintain.

## 3. Every claim is tested before it ships

The presenter does not re-check anything in the report, so:

- **Every URL is fetched** and expected to return a page **with at least one product tile** (for
  product and category URLs). A 200 alone does not pass: a category page renders 200 with zero
  products. Count anchored product-tile elements, not the `N Items` string.
- **Every login is exercised.** **Delegate the login runs to the `spryker-verifier` agent** rather
  than typing credentials in the main session — hand it the ACs ("persona P can log in, reach
  `<url>`, add `<sku>` to cart, and place the order"), let it return PASS / FAIL / BLOCKED with
  evidence, and use its verdicts for the status. Hand it the list of accounts with their
  application. It logs each in with `php <skill-dir>/../spryker-runtime/scripts/runtime.php login <app> <user>`
  first (accounts: `php <skill-dir>/../spryker-runtime/scripts/runtime.php accounts --role <role>`), and its
  report names each command and exit code. Exit 0 proves the account; the browser cannot load that session
  (`spryker-runtime/references/browser.md` § A script session and the browser). When the browser refuses
  the password, ask the person once, before the verifier call, to log in as every account of the list.
  A status "Not yet tested" for a login names the `login` command and its exit code. Treat a verifier FAIL as a hypothesis: cross-check
  it against the persisted state (`spy_sales_order`, `spy_quote`) before writing it down.
- **Every facet is clicked** and confirmed to **change the result count**. A facet that leaves the
  count unchanged, or drops it to zero, is not listed as a working filter.
- **Every demoed account completes the path its demo points ask of it, end to end, including placing
  an order** where a point places one. On a `business` or `both` demo, holding a role does not prove
  the permission — a role can lack the place-order permission. Read the permission rows for the role
  (`company_role_permission`), then *prove it by placing an order*. On a `consumer` or `both` demo,
  prove the guest path the same way — prices visible and an order placed without logging in — and
  the shopper's order from their own account.
- **`Ready` means tested.** A point that could not be tested is `Not yet tested`, with the reason. It
  is neither dropped (the presenter would improvise it) nor marked `Ready` (the presenter would rely
  on it).

## 4. Count gate — never write a count without naming the members

The plugin's convention, and it applies to every number in this report: **no bare "N items" in
prose unless the members are enumerated right there.** "Three categories are hidden for this
persona" gives the presenter nothing to act on without the names. Write "three categories are hidden
for Buyer: Category A, Category B, Seasonal" — or drop the sentence. Same for "several products", "a
few sizes", "most filters".

## 5. Scope — the report describes what exists

- The report is **descriptive**. It says what the demo *can* show, not what the product *should* do.
- **A requirement that does not work is a status, not a silence.** It keeps its row in § 2.5 with
  `Not built`, `Not built yet` or `Ready, with a note`, and the reason.
- **Design opinions are not gaps.** "The tile spacing is tight", "the hero image is weak", "the facet
  labels could be clearer" — these do not go into the report. A gap is something that does not work:
  a 500, a dead link, an empty category, an account that cannot transact.

## 6. Template

Before you write the report file, in either format, read `references/template.md`: the Markdown form with invented values. The HTML form has the same content: [references/output-format.md](references/output-format.md).

**Start the file with the skeleton.** After the rehearsal, run from the project root:

```bash
php <skill-dir>/scripts/handover-check.php skeleton
```

- It writes `.ai-dev/demo-handover-report.html` (`.md` when `handover_format: markdown`; `--out <file>` names another file). An existing file stays unless `--force`.
- It writes the seven sections, the status legend and one demo point per beat of `.ai-dev/rehearsal.md`.
- The status comes from the beat result and its verdict. The verdicts are in `.ai-dev/rehearsal-verifier-report.md` (the first walk) and `.ai-dev/rehearsal-rewalk-report.md` (the re-walk, when it exists). A re-walk verdict wins.
- A need of `## Needs` in `.ai-dev/demo-prep.md` with no beat gets a marker row, and the output names it.
- Everything else is a `<write: …>` marker. Replace each marker with a value read by § 1 and keep the point text as written. `handover-check.php` refuses a report with a marker.

## Verify & close

Before you hand the report over, read `references/verify-and-close.md` and confirm each line of it, in one line each.
