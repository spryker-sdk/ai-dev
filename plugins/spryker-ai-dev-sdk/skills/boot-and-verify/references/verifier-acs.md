# The independent verifier — ACs and its verdict

Detail behind `SKILL.md` §4c.

## ACs to hand the verifier

**A script builds the list, so every run checks the same ACs.** Run `php <skill-dir>/scripts/verifier-acs.php write` from the project root before the verifier call. Run it again after a change to the stores, locales, currencies, applications, import data or the `translate-content` row. It reads `.ai-dev/project-setup.md`, `deploy.dev.yml`, the import data (the `full_*.yml` manifests that the gate reads; without one, every CSV under `data/import`) and the Cypress folder. It writes `.ai-dev/verifier-acs.md`: one line per AC, `` <n>. `<id>` | <owner> | <actor> | <pass condition> ``, then `## Left out` with the reason of each check that does not apply. Exit 0: written. Exit 2: no setup file, no store in it, or a symlinked target. Do not edit the file.

The owner is `script` or `verifier`. `scripts/verifier-run.php` checks the `script` ACs over HTTP and from the database and search data. `spryker-verifier` checks the `verifier` ACs: a browser flow or a judgement. An id that the script does not know belongs to the verifier.

The id comes from the check and its store, locale or currency, never from the position. `S` is a store, `L` a locale, `C` a currency of the store:

| Id | Owner | Per | What passes |
|---|---|---|---|
| `storefront.S.L` | script | store × locale | `/S/<lang>/` answers 200; `<html lang>` starts with the language |
| `listing.S.L` | script | store × locale | a category listing shows product tiles; the first tile image loads (200, body not empty) |
| `pdp-price.S.C` | script | store × currency | a PDP shows a price in that currency for a logged-in company user |
| `cart.S`, `checkout.S` | verifier | store | add to cart persists (the cart page loaded again holds it); a checkout places an order |
| `home-blocks.S.L` | script | store × locale | every content slot block of the home page renders |
| `auth.S.L` | script | store × locale | anonymous `/S/<lang>/customer/overview` answers 302 to the login page |
| `raw-keys.S.L` | script | store × locale | on the home page, a listing, a PDP, the login page and the cart: no raw glossary key or `%s`/`%d` in text nodes and in `aria-label`, `title`, `alt`, `placeholder`, `value` |
| `app.backoffice`, `app.merchant-portal`, `app.glue`, `app.glue-backend` | script | kept application | one functional probe each (login and a non-empty product list; login; `POST /access-tokens` and one resource; token and one registered backend resource) |
| `theme.colors`, `theme.logo` | verifier | when the setup sets them | the brand colours in the computed style; the project logo, not the Spryker logo |
| `db.stores`, `db.store.S` | script | database | only the declared stores; each store with exactly its locales and currencies |
| `search.S.L` | script | store × locale | the search index holds product documents for the locale |
| `type.<kind>.L` | script | each special product type in the import data × locale | the product of that type opens (configurable product with its configure button, bundle, configurable bundle, product set, gift card, packaging unit, measurement unit, product option, merchant offer) |
| `configurator.L` | verifier | locale, when the import data holds a configurable product | the configure button opens the configurator; a choice saved there returns to the PDP; add to cart puts the configured item in the cart |
| `translation.L` | script | translated locale, when `translate-content` is `done` | a fixed sample of glossary keys shows the text of the locale, not the `en_US` text |
| `cypress.full` or `cypress.smoke` | verifier | once | `purpose: project`: the full suite, once after the first green boot (the baseline of the generated CI); `purpose: demo`: the smoke spec. Exit 0, 0 failing; the reason gives the counts |

A check that does not apply (an application switched off or not in the deploy file, no product of a type, no logo) is in `## Left out` with its reason.

The product of a `type.<kind>.L` AC is the first one that can show the element of the type. It must be in the product data of the import (`product_abstract`, `product_concrete`, combined product files; not checked without them). A bundle needs a bundled quantity above 0 (`<sku>/<quantity>`, not `0`). An option product is the first SKU of the option rows in the catalog. A measurement unit product has 2 or more displayed sales units, else the first with one. An offer is active and approved. When the rows name only products outside the catalog, the type is left out with that reason. The id holds the type and the locale, not the SKU.

## Run the script ACs, then hand the rest to the verifier

Run these steps from the project root, in this order:

1. Copy the data script into the project: `cp <skill-dir>/scripts/verifier-data.php .ai-dev/verifier-data.php`.
2. Run it in the container: `script -q /dev/null docker/sdk cli php .ai-dev/verifier-data.php`. It reads the stores and the search counts into `.ai-dev/verifier-data.json` (read-only). Exit 0: all read. Exit 1: written, but a part was not read; the `errors` list names it. Exit 2: usage, not in `.ai-dev` of a project, or a symlinked result file. The search counts are the active product documents (`is-active:true`). Without a copy in the project, use `--stdout`: `docker exec -i <namespace>_cli_1 bash -c 'set -a; . ~/env/<region>.env; set +a; php -- --stdout' < <skill-dir>/scripts/verifier-data.php > <file>`.
3. With mutagen, run `mutagen sync flush --all`, so that the host sees the new file.
4. Run `php <skill-dir>/scripts/verifier-run.php`. It checks every `script` AC and writes `.ai-dev/verifier-script.json` (the verdicts with their time), `.ai-dev/verifier-script-report.md` (one `VERDICT <id>: …` line per script AC, and the ids for the verifier) and `.ai-dev/verifier-script-detail.md` (the evidence per id). What each id checks and when it is BLOCKED: [verifier-run.md](verifier-run.md).
5. Send each script FAIL to the fix batch first. After the fix, run `php <skill-dir>/scripts/verifier-run.php --only <id,…>` for those ids. The other verdicts stay with their own time.
6. Hand `spryker-verifier` the `verifier` ACs with their ids, and each script FAIL or BLOCKED that remains, with its line of `.ai-dev/verifier-script-detail.md`. The verdict line is `VERDICT <id>: PASS|FAIL|BLOCKED <reason>`. Add an AC when the run needs one (a new id, for example `wording.basket`); never drop one.

Do the steps again after a rebuild or a data import: a script verdict or a data file older than the last rebuild log (`.ai-dev/boot.log`, `.ai-dev/reset.log`) is out of date.

## What `done` checks

`wizard-step.php done boot-and-verify` (and `done build` of `demo-prep-wizard`) builds the list again. Each id needs a verdict of its owner:

- **`script`:** the verdict in `.ai-dev/verifier-script.json`, not older than the last rebuild log. A verdict of the verifier report alone does not count. Exception: after a script BLOCKED, the verifier verdict for that id counts. A verifier PASS does not replace a script FAIL.
- **`verifier`:** the verdict line of `.ai-dev/verifier-report.md`.
- **An added id** (in the report, not in the list): the verdict line of the report.

`done` refuses when the file holds other ids than the built list, when an id has no verdict of its owner, when a script verdict is out of date, and on a FAIL or BLOCKED. `AC <id>` in `--deviations` accepts a missing verdict or a FAIL or BLOCKED. `.ai-dev/evidence/boot-and-verify.md` lists each id with its verdict and its source (script or verifier), and the verdict of the Cypress AC.

**Facts for the verifier prompt, so that it does not fail on them:**

- Attributes count as visible text. A text-node walk misses `title="shopping_cart"` (the `font-icon.twig` default `title: data.name`) and `aria-label="Basket, 2 %d items in basket"`; `title` shows only on hover, so screenshots miss it too. Per page: `curl -s -o .ai-dev/pages/<page>.html <url>`, then the built-in content-search tool on that file, case-insensitive, for `(aria-label|title|alt|placeholder|value)="[^"]*<word>[^"]*"`.
- A printf placeholder that no template fills renders without an error. Search `%s|%d|%\w+%` under `data/import/` with the glob `glossary*.csv` (the built-in content-search tool; a zsh `**` glob fails and reads as "no placeholders"), then confirm that the template of each key passes parameters (`trans` with a params map, or `|format`).
- `406` on the `glue` root and `404` on the `glue-backend` root are correct. The token of `glue` comes from `POST /access-tokens`, not the raw OAuth `/token`.
- An empty `src/Generated/Api/<App>` can be the shipped default of that application: not a defect.
- A listing with only broken thumbnails satisfies "tiles render"; fetch the first image.

## A verifier FAIL/BLOCKED is a hypothesis

- **A verifier FAIL/BLOCKED is a hypothesis until first-party evidence agrees — spend ONE query before acting on it.** Query the persisted state the claimed action would have written: add-to-cart / place-order → `SELECT id_sales_order, order_reference, created_at FROM spy_sales_order ORDER BY id_sales_order DESC LIMIT 5` (via `docker/sdk` per the recipes; `spy_quote` for the cart), a claimed 500 → the exception log. Browser-driven agents fail for browser reasons — a stale inherited tab, a cert interstitial, unbound JS — and a verdict that contradicts the persisted state is an agent problem, not a product defect (for example, "add to basket has no effect" while `spy_sales_order` holds a complete order in the right OMS process is a browser problem, which one query shows). **Act on the verifier's own caveats first:** if its report flags inherited tab state, re-run it from a clean tab BEFORE investigating anything.
