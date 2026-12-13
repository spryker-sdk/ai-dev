# The verifier script — the mechanical ACs

Detail behind `SKILL.md` §4c and `references/verifier-acs.md`.

`verifier-acs.php write` gives each AC an owner: `script` or `verifier`. `scripts/verifier-run.php` checks the `script` ACs. spryker-verifier checks the rest: the browser flows (cart, checkout, configurator), the judgements (theme), the Cypress run and every id that the script does not know.

## Run it

Run it from the project root, after `verifier-acs.php write` and after the stack is up:

```
php <skill-dir>/scripts/verifier-run.php [--only <id,...>] [--allow-remote] [--insecure]
```

- `--only <id,...>`: check these script ids again. The other verdicts stay with their own time.
- `--allow-remote`: send requests to hosts that are not local. Without it, a deploy file host that is not local stops the run (exit 2), and a product image on such a host gives BLOCKED.
- `--insecure`: accept a self-signed certificate.

Before the run, write the database and search data: `cp <skill-dir>/scripts/verifier-data.php .ai-dev/verifier-data.php`, then `script -q /dev/null docker/sdk cli php .ai-dev/verifier-data.php`. With mutagen, run `mutagen sync flush --all` before `verifier-run.php` reads the file.

The script sends GET requests only, plus the logins of `spryker-runtime/scripts/runtime.php` (a login form or a token request). It writes nothing to the shop. It sends requests only to the hosts of `deploy.dev.yml`.

## What each script id checks

`S` is a store, `L` a locale, `C` a currency. The HTTP checks read the server-rendered HTML. Text that JavaScript adds later is not covered.

| Id | Actor | PASS when |
|---|---|---|
| `storefront.S.L` | guest | `/S/<lang>/` answers 200 and `<html lang>` starts with the language |
| `auth.S.L` | guest | `/S/<lang>/customer/overview` answers 302 to a `/login` path |
| `listing.S.L` | guest | the first navigation link of the home page that opens a catalog page (a view mode switch, a sort or a filter) shows more than 0 product tiles, and the first tile image answers 200 with an `image/*` content type |
| `home-blocks.S.L` | guest | every block that the import data assigns to the home page slots (`cms_slot_block` rows of `@HomePage/views/home/home.twig`, active slot, active block, block of the store) is in the HTML: the title or content text of the locale; for a carousel block, the title of each `content_banner` slide |
| `type.<kind>.L` | company user | the page of the product of the list opens (200) and holds the element of the type (see below) |
| `pdp-price.S.C` | company user | after the currency switch, the PDP of the first listing tile shows a price with the currency code or symbol, or `itemprop="priceCurrency"` with the code |
| `translation.L` | guest, company user | each sample key of `verifier-acs.php` shows its text of the locale on the home page, the listing, a PDP, the login page or the cart (text and the attributes `aria-label`, `title`, `alt`, `placeholder`, `value`) |
| `raw-keys.S.L` | guest, company user | the home page, the listing, a PDP, the login page and the cart show no bare dotted glossary key and no `%s`/`%d` in text or in the attributes `aria-label`, `title`, `alt`, `placeholder`, `value` |
| `db.stores` | data file | the database holds exactly the stores of the setup |
| `db.store.S` | data file | the store has exactly the locales and the currencies of the setup |
| `search.S.L` | data file | the search index holds more than 0 product documents for the locale |
| `app.backoffice` | Back Office user | the login works and `/product-management/index/table` reports more than 0 products |
| `app.merchant-portal` | merchant user | the login works and `/dashboard-merchant-portal-gui/dashboard` answers 200 |
| `app.glue` | customer | the token of `POST /access-tokens` gets 200 on `GET /carts` |
| `app.glue-backend` | Back Office user | the token of `POST /token` gets 200 on a GET path without a parameter of the generated backend OpenAPI document (else `/categories`, `/customers`) |

The element of each product type:

| Kind | Page | Element |
|---|---|---|
| `configurable` | PDP | the configure button (`configuration-form`) |
| `bundle` | PDP | the bundled items (`bundle-items`) |
| `configurable-bundle` | `/configurable-bundle/configurator/template-selection` | the template list (`template-list`) |
| `product-set` | the `url.<locale>` of `product_set.csv` | `product-set-details` |
| `gift-card` | PDP | the value choices (`variant-configurator`) |
| `packaging-unit` | PDP | `packaging-unit-quantity-selector` |
| `measurement-unit` | PDP | `measurement-quantity-selector` |
| `product-option` | PDP | the option select (`name="product-option[...]"`) |
| `product-offer` | PDP | `merchant-product-offer-item` |

The PDP URL comes from the `url.<locale>` column of the abstract product in the import data (a concrete SKU goes to its abstract SKU). Without one, the first tile of a storefront search for the SKU gives it.

The accounts: the first seeded company user with a password (customer of `company_user.csv`) for the storefront and Glue, the first Back Office user for the Back Office and the Glue backend, the first merchant user for the Merchant Portal (`runtime.php accounts`). `SPRYKER_RUNTIME_PASSWORD` sets the password for all of them.

## BLOCKED

A script verdict BLOCKED means that the script cannot decide. The verifier checks the id instead. BLOCKED when:

- a login fails: the reason gives the login command and its exit code;
- `.ai-dev/verifier-data.json` is missing, is not the JSON of `verifier-data.php`, or is older than the last rebuild or data import (the newest of `.ai-dev/boot.log` and `.ai-dev/reset.log`): the reason gives the copy and run command;
- a home page block renders only by JavaScript (its text is only in a script, a template or an attribute), or the import data gives no text, image or link to look for;
- the first tile image is on a host that is not local, without `--allow-remote`;
- the raw key sweep or the translation check misses a page (no listing, no login for the cart);
- an id names a store or a locale that the setup does not hold (write the list again).

## Output

- `.ai-dev/verifier-script.json`: `{"verdicts": {"<id>": {"verdict": "PASS|FAIL|BLOCKED", "reason": "<one line>", "at": "<ISO 8601 UTC>"}}, "forVerifier": ["<id>", ...]}`.
- `.ai-dev/verifier-script-report.md`: one `VERDICT <id>: PASS|FAIL|BLOCKED <reason>` line per script id, then the ids for the verifier.
- `.ai-dev/verifier-script-detail.md`: the evidence per id: the URL, the status, the value found.

The ids for the verifier: the ids with the owner `verifier`, the ids that the script does not know (no verdict), and the script ids with BLOCKED. Hand them to spryker-verifier with their AC lines. Its verdict for a script id with BLOCKED counts instead of the script verdict.

Exit codes: 0 every script id PASS; 1 a FAIL or a BLOCKED; 2 usage, no list, no setup, no deploy file, a host that is not local without `--allow-remote`, a symlinked `.ai-dev` folder or output file (nothing written).
