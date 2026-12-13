# The independent verifier — ACs and its verdict

Detail behind `SKILL.md` §4c.

## ACs to hand the verifier

**A script builds the list, so every run checks the same ACs.** Run `php <skill-dir>/scripts/verifier-acs.php write` from the project root before the verifier call. Run it again after a change to the stores, locales, currencies, applications, import data or the `translate-content` row. It reads `.ai-dev/project-setup.md`, `deploy.dev.yml`, the import data (the `full_*.yml` manifests that the gate reads; without one, every CSV under `data/import`) and the Cypress folder. It writes `.ai-dev/verifier-acs.md`: one line per AC, `` <n>. `<id>` | <actor> | <pass condition> ``, then `## Left out` with the reason of each check that does not apply. Exit 0: written. Exit 2: no setup file, no store in it, or a symlinked target. Do not edit the file.

The id comes from the check and its store, locale or currency, never from the position. `S` is a store, `L` a locale, `C` a currency of the store:

| Id | Per | What passes |
|---|---|---|
| `storefront.S.L` | store × locale | `/S/<lang>/` answers 200; `<html lang>` starts with the language |
| `listing.S.L` | store × locale | a category listing shows product tiles; the first tile image loads (200, body not empty) |
| `pdp-price.S.C` | store × currency | a PDP shows a price in that currency for a logged-in company user |
| `cart.S`, `checkout.S` | store | add to cart persists (the cart page loaded again holds it); a checkout places an order |
| `home-blocks.S.L` | store × locale | every content slot block of the home page renders |
| `auth.S.L` | store × locale | anonymous `/S/<lang>/customer/overview` answers 302 to the login page |
| `raw-keys.S.L` | store × locale | on the home page, a listing, a PDP, the login page and the cart: no raw glossary key or `%s`/`%d` in text nodes and in `aria-label`, `title`, `alt`, `placeholder`, `value` |
| `app.backoffice`, `app.merchant-portal`, `app.glue`, `app.glue-backend` | kept application | one functional probe each (login and a non-empty product list; login; `POST /access-tokens` and one resource; token and one registered backend resource) |
| `theme.colors`, `theme.logo` | when the setup sets them | the brand colours in the computed style; the project logo, not the Spryker logo |
| `db.stores`, `db.store.S` | database | only the declared stores; each store with exactly its locales and currencies |
| `search.S.L` | store × locale | the search index holds product documents for the locale |
| `type.<kind>.L` | each special product type in the import data × locale | the product of that type opens (configurable product with its configurator, bundle, configurable bundle, product set, gift card, packaging unit, measurement unit, product option, merchant offer) |
| `translation.L` | translated locale, when `translate-content` is `done` | a fixed sample of glossary keys shows the text of the locale, not the `en_US` text |
| `cypress.full` or `cypress.smoke` | once | `purpose: project`: the full suite, once after the first green boot (the baseline of the generated CI); `purpose: demo`: the smoke spec. Exit 0, 0 failing; the reason gives the counts |

A check that does not apply (an application switched off or not in the deploy file, no product of a type, no logo) is in `## Left out` with its reason.

**Hand the verifier every AC with its id.** The verdict line is `VERDICT <id>: PASS|FAIL|BLOCKED <reason>`. Add an AC when the run needs one (a new id, for example `wording.basket`); never drop one. `wizard-step.php done boot-and-verify` builds the list again. It refuses `done` when the file holds other ids than the built list, and when an id has no verdict line and `--deviations` does not name it as `AC <id>`. An id of the report that the list does not hold is an added AC and is accepted; its FAIL or BLOCKED still needs `--deviations`. `done` writes the verdict of the Cypress AC to `.ai-dev/evidence/boot-and-verify.md`.

**Facts for the verifier prompt, so that it does not fail on them:**

- Attributes count as visible text. A text-node walk misses `title="shopping_cart"` (the `font-icon.twig` default `title: data.name`) and `aria-label="Basket, 2 %d items in basket"`; `title` shows only on hover, so screenshots miss it too. Per page: `curl -s -o .ai-dev/pages/<page>.html <url>`, then the built-in content-search tool on that file, case-insensitive, for `(aria-label|title|alt|placeholder|value)="[^"]*<word>[^"]*"`.
- A printf placeholder that no template fills renders without an error. Search `%s|%d|%\w+%` under `data/import/` with the glob `glossary*.csv` (the built-in content-search tool; a zsh `**` glob fails and reads as "no placeholders"), then confirm that the template of each key passes parameters (`trans` with a params map, or `|format`).
- `406` on the `glue` root and `404` on the `glue-backend` root are correct. The token of `glue` comes from `POST /access-tokens`, not the raw OAuth `/token`.
- An empty `src/Generated/Api/<App>` can be the shipped default of that application: not a defect.
- A listing with only broken thumbnails satisfies "tiles render"; fetch the first image.

## A verifier FAIL/BLOCKED is a hypothesis

- **A verifier FAIL/BLOCKED is a hypothesis until first-party evidence agrees — spend ONE query before acting on it.** Query the persisted state the claimed action would have written: add-to-cart / place-order → `SELECT id_sales_order, order_reference, created_at FROM spy_sales_order ORDER BY id_sales_order DESC LIMIT 5` (via `docker/sdk` per the recipes; `spy_quote` for the cart), a claimed 500 → the exception log. Browser-driven agents fail for browser reasons — a stale inherited tab, a cert interstitial, unbound JS — and a verdict that contradicts the persisted state is an agent problem, not a product defect (for example, "add to basket has no effect" while `spy_sales_order` holds a complete order in the right OMS process is a browser problem, which one query shows). **Act on the verifier's own caveats first:** if its report flags inherited tab state, re-run it from a clean tab BEFORE investigating anything.
