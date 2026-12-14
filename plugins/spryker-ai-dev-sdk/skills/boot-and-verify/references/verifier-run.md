# The verifier script — the mechanical ACs

Detail behind `SKILL.md` §4c and `references/verifier-acs.md`.

`verifier-acs.php write` gives each AC an owner: `script` or `verifier`. `scripts/verifier-run.php` checks the `script` ACs. spryker-verifier checks the rest: the browser flows (cart, checkout, configurator), the judgements (theme), the Cypress run and every id that the script does not know.

## Run it

Run it from the project root, after `verifier-acs.php write` and after the stack is up:

```
php <skill-dir>/scripts/verifier-run.php [--only <id,...>] [--insecure]
```

- `--only <id,...>`: check these script ids again. The other verdicts stay with their own time.
- `--insecure`: accept a self-signed certificate.

Every host of `deploy.dev.yml` must be local, or the run stops before any request (exit 2, one line with the host and what it resolves to). Local: `localhost`, `127.0.0.0/8`, `::1`, `*.local`, `*.localhost`, `*.test`, or a name whose addresses are all loopback addresses. A private address and `host.docker.internal` are not local. Each request connects to the checked address, never through a proxy. The first tile image of `listing.S.L` is the exception (see the table).

Before the run, write the database and search data: `cp <skill-dir>/scripts/verifier-data.php .ai-dev/verifier-data.php`, then `script -q /dev/null docker/sdk cli php .ai-dev/verifier-data.php`. With mutagen, run `mutagen sync flush --all` before `verifier-run.php` reads the file. The search counts are the active product documents (`type:product_abstract`, `is-active:true`). Without a copy in the project, `--stdout` prints the JSON: `docker exec -i <namespace>_cli_1 bash -c 'set -a; . ~/env/<region>.env; set +a; php -- --stdout' < <skill-dir>/scripts/verifier-data.php > <file>`.

The script sends GET requests only, plus the logins of `spryker-runtime/scripts/runtime.php` (a login form or a token request). It writes nothing to the shop. It sends requests only to the hosts of `deploy.dev.yml`, and one image request to the host that the `img src` of the first listing tile names (a CDN is normal).

## What each script id checks

`S` is a store, `L` a locale, `C` a currency. The HTTP checks read the server-rendered HTML. Text that JavaScript adds later is not covered.

| Id | Actor | PASS when |
|---|---|---|
| `storefront.S.L` | guest | `/S/<lang>/` answers 200 and `<html lang>` starts with the language |
| `auth.S.L` | guest | `/S/<lang>/customer/overview` answers 302 to a `/login` path |
| `listing.S.L` | guest | the first navigation link of the home page that opens a catalog page (a view mode switch, a sort or a filter) shows more than 0 product tiles, and the first tile image answers 200 or 206 with an `image/*` content type and bytes. The image request goes to the host of the `img src`: a GET of the first 1 KiB (`Range`), no cookies, no credentials, a 10 s timeout, a redirect followed on the same host only |
| `home-blocks.S.L` | guest | every block that the import data assigns to the home page slots (`cms_slot_block` rows of `@HomePage/views/home/home.twig`, active slot, active block, block of the store) is in the HTML: the title or content text of the locale; for a carousel block, the title of each `content_banner` slide |
| `type.<kind>.L` | company user | the page of the product of the list opens (200) and holds the element of the type (see below) |
| `pdp-price.S.C` | company user | after the currency switch, the PDP of the first listing tile shows a price with the currency code or symbol, or `itemprop="priceCurrency"` with the code |
| `translation.L` | guest, company user | each sample key of `verifier-acs.php` shows its text of the locale on the home page, the listing, a PDP, the login page or the cart (text and the attributes `aria-label`, `title`, `alt`, `placeholder`, `value`; whole words). A sample key whose text of the locale and en_US text are both missing is not used on these pages: another glossary key of the locale takes its place, the one with the longest text (5 characters or more, not the en_US text) that the pages show. FAIL when a page shows the en_US text of a sample key in place of its text of the locale; BLOCKED when no key can be checked |
| `raw-keys.S.L` | guest, company user | the home page, the listing, a PDP, the login page and the cart show no bare dotted glossary key and no `%s`/`%d` in text or in the attributes `aria-label`, `title`, `alt`, `placeholder`, `value` |
| `db.stores` | data file | the database holds exactly the stores of the setup |
| `db.store.S` | data file | the store has exactly the locales and the currencies of the setup |
| `search.S.L` | data file | the search index holds more than 0 active product documents for the locale |
| `app.backoffice` | Back Office user | the login works and `/product-management/index/table` reports more than 0 products |
| `app.merchant-portal` | merchant user | the login works and `/dashboard-merchant-portal-gui/dashboard` answers 200 |
| `app.glue` | customer | the token of `POST /access-tokens` gets 200 on `GET /carts` |
| `app.glue-backend` | Back Office user | the token of `POST /token` gets 200 on a GET path without a parameter of the generated backend OpenAPI document (else `/categories`, `/customers`) |

The element of each product type:

| Kind | Page | Element |
|---|---|---|
| `configurable` | PDP | the configure button (`configuration-form`) |
| `bundle` | PDP | the bundled items (`bundle-items`) |
| `configurable-bundle` | `/configurable-bundle/configurator/template-selection` | a template of the list (`template-list__item`) |
| `product-set` | the `url.<locale>` of `product_set.csv` | `product-set-details` |
| `gift-card` | PDP | the value choices (`variant-configurator`) |
| `packaging-unit` | PDP of the concrete | the amount field (`name="amount[<sku>]"`); `packaging-unit-quantity-selector` alone does not count, every PDP has it |
| `measurement-unit` | PDP | `measurement-quantity-selector`, or the sales unit field `name="id-product-measurement-sales-unit"` in the packaging unit selector |
| `product-option` | PDP | the option select (`name="product-option[...]"`) |
| `product-offer` | PDP of the concrete | `merchant-product-offer-item`, or a seller list item with an offer reference (`offer-reference`, `product_offer_reference` with a value) |

The patterns accept single and double quotes. The PDP URL comes from the `url.<locale>` column of the abstract product in the import data (a concrete SKU goes to its abstract SKU). Without one, the first tile of a storefront search for the SKU gives it. When the abstract PDP shows a variant choice (`attribute[<key>]` selects), the check requests the page of the concrete: `?attribute[<key>]=<value>` from the attribute columns of the concrete row.

The product of each type comes from `verifier-acs.php` (`va_types()`, see `references/verifier-acs.md`).

The accounts: the first seeded company user with a password (customer of `company_user.csv`) for the storefront and Glue, the first Back Office user for the Back Office and the Glue backend, the first merchant user for the Merchant Portal (`runtime.php accounts`). `SPRYKER_RUNTIME_PASSWORD` sets the password for all of them.

## BLOCKED

A script verdict BLOCKED means that the script cannot decide. The verifier checks the id instead. BLOCKED when:

- a login fails: the reason gives the login command and its exit code;
- `.ai-dev/verifier-data.json` is missing, is not the JSON of `verifier-data.php`, or is older than the last rebuild or data import (the newest of `.ai-dev/boot.log` and `.ai-dev/reset.log`): the reason gives the copy and run command;
- a home page block renders only by JavaScript (its text is only in a script, a template or an attribute), or the import data gives no text, image or link to look for;
- the first tile image redirects to another host (the redirect is not followed);
- the raw key sweep misses a page (no listing, no login for the cart);
- the translation check finds no key whose text the pages show;
- an id names a store or a locale that the setup does not hold (write the list again).

## Output

- `.ai-dev/verifier-script.json`: `{"verdicts": {"<id>": {"verdict": "PASS|FAIL|BLOCKED", "reason": "<one line>", "at": "<ISO 8601 UTC>"}}, "forVerifier": ["<id>", ...]}`.
- `.ai-dev/verifier-script-report.md`: one `VERDICT <id>: PASS|FAIL|BLOCKED <reason>` line per script id, then the ids for the verifier.
- `.ai-dev/verifier-script-detail.md`: the evidence per id: the URL, the status, the value found.

The ids for the verifier: the ids with the owner `verifier`, the ids that the script does not know (no verdict), and the script ids with BLOCKED. Hand them to spryker-verifier with their AC lines. Its verdict for a script id with BLOCKED counts instead of the script verdict.

Exit codes: 0 every script id PASS; 1 a FAIL or a BLOCKED; 2 usage, no list, no setup, no deploy file, a host that is not local, a symlinked `.ai-dev` folder or output file (nothing written).
