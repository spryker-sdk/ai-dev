---
name: translate-content
description: "Translates the storefront content of a Spryker project (glossary, catalog, CMS, navigation) into one project locale at a time. Use for 'localize <locale>' or 'translate the shop content'."
---

# translate-content

Adapt-mode leaves every project locale as an **English copy** (fast boot, translation debt flagged). This skill is the opt-in that actually localizes a chosen locale. It is **never forced** — the default is English copies; the developer asks for it ("localize `uk_UA`").

You drive `spryker-import-tools`; you (and translator sub-agents) supply the translations. Invocation + command discipline: follow **`spryker-import-tools` → "Invocation & command discipline"** (the authoritative copy) — literal-path invocation from the project cwd (`$CSV`/`$VALIDATE` below = that path, substituted inline; never a shell variable, never `cd`), one op over many files in one command, no shell operators. Work from real files. When `.ai-dev/project-setup.md` or `.ai-dev/demo-prep.md` exists without `answers_confirmed_at`, do not start: its answers were never confirmed, and the wizard's Resume confirms them first.

## Scope (developer chooses, per locale)

- **glossary only** — UI strings (fastest, covers most visible text), or
- **glossary + catalog content** — categories, products, CMS, navigation, labels, merchant profiles.

One target locale at a time (e.g. `uk_UA`). Keep `en_US` as the untouched source/fallback.

**There is no third tier — do not offer one.** "Key customer-facing areas (Recommended)", "the important bits" and similar are not a scope: no defined boundary, no record of what stayed English, no coverage check — and never the recommended option. If the developer insists on a partial pass it becomes a measured number: name the covered glossary key families literally (`checkout.*`, `cart.*`, `customer.*`, …), **count** the uncovered keys and write that count to go-live debt, and run the coverage check below (`refs … --ref-file <map>`) against the chosen families so "partial" has a denominator. Failure signature: a closing report that says "key areas translated" with no count.

## Step 0 — harvest the translations that ALREADY EXIST, before dispatching any translator

**No translator agent is launched until you have looked for the answer.** Search three places for the target locale and apply what you find **by key**, then translate only the remainder:

- **Other branches of this repository** — `git branch -a`, then `git show <branch>:<path>` / `git grep -l '<locale>' <branch> -- data/import` over the glossary and the localized CSVs. This source usually yields the most: a sibling branch often already carries real translations for most glossary keys, and finding them **after translator agents have been launched** wastes the whole dispatch and adds a reconciliation.
- **The vendor demo data** — shipped modules carry real translations for the common locales (in-container, once `vendor/` exists: `grep -rl '<locale>' vendor/*/*/data/import`).
- **The project's own other locales and files** — a key already translated for one file is the answer for the same key elsewhere.

Feed the hits into the `source,target` map unchanged (it is the same map shape §Method builds), verify it with the `refs` coverage check below, and size the translator work against **what the map still misses** — not against the whole distinct set.

## Method — distinct → translate → map → apply (NOT whole-file rewrite)

The efficiency and safety rule: translate the **distinct values**, not every row. A column has far fewer distinct strings than rows, and `apply-translations` fans one map over all rows and files safely.

For each human-text column family `X.<locale>` (see targets below):
1. **Extract the distinct source values** — `php "$CSV" distinct <file>... --column X.en_US --plain` (multi-file in one call). This is the set to translate.
2. **Translate that set** — produce a `source,target` **CSV** map (keep it CSV — no JSON intermediates). **The worker builds it with `$CSV`, never by hand** — see "What every translator prompt must carry" below; a worker told merely to "write CSV with the file write tool" hand-rolls RFC4180 quoting and then reaches for python to check its own work. If the set is large, chunk the **distinct list** (not the files) across sub-agents; keep each agent's job small and re-runnable. Apply the preservation rules below.
   - **Every concurrent sub-agent gets a private scratch space and one uniquely-named output.** Each writes exactly one output path it owns — `map.<locale>.<NN>.csv` — and keeps every intermediate in its own subdirectory, `work/<locale>/<NN>/`. Never a shared output directory with generic temp names: with many translators in one directory, two can independently pick `raw1.txt`, read back each other's content, and delete each other's files. Failure signature: two chunks whose output contains each other's language, or a chunk output that vanished mid-run.
   - **Script-family gate on the assembled map, BEFORE any apply** — a cross-contaminated map is perfectly valid input to `apply-translations`, so nothing downstream catches it. Per locale, assert the expected script is present and the wrong ones absent: Cyrillic MUST appear in `uk_UA` and MUST NOT appear in `es_ES`/`pl_PL`/`cs_CZ` — `grep -c "[а-яА-ЯёЁіїєґІЇЄҐ]" <map.csv>` (BSD `grep` has no `-P`; use the literal ranges). Zero where required, or non-zero where forbidden, means a chunk landed in the wrong file. Also assert the assembled map's row count equals the sum of the chunk row counts (`php "$CSV" count <the assembled map> <each chunk file, listed literally> --plain` — one call).
   - **Verify map coverage with the tool, not by hand** — every distinct source value must have a map entry, or that value imports untranslated. Check with `php "$VALIDATE" refs <file> --column X.en_US --ref-file <map.csv> --ref-column source` — any finding is a source value missing from the map; extend the map and re-check. (This is a set-membership check; do **not** reinvent it in `python`/`jq` over JSON — `refs` already does exactly this.)
3. **Apply the map** — `php "$CSV" apply-translations <file>... --source-column X.en_US --target-column X.<locale> --map <map.csv> --in-place`. **Only `X.<locale>`'s values change** — no other column's values are altered, so it's safe by construction (this is why the tool exists — no fragile whole-file rewrite). The file is re-encoded canonically (quoting/line-endings normalized), so verify by *values* (spot-check the column), not a raw byte-diff. Unmapped values are left as-is (re-run after extending the map — idempotent).

Repeat per column family and per file group. Because apply is one command over many files, there is **no shell loop and no chunked file reassembly**.

## Targets — shape-driven, translate human text only

**Translate** every human-readable `.<locale>` column: `name`, `description`, `meta_title`/`meta_description`/`meta_keywords`, `title`, `content`, `alt_text`, `placeholder`/`placeholder.content` (incl. the `cms-block-email--*` bodies), glossary `translation`, **and BOTH product-attribute display families in `product_management_attribute.csv`:**
- **`key_translation.<locale>` — the attribute NAME/label shown on the PDP** ("Color", "Heat Recovery Output", "Body Material"). Easy to miss: if `key_translation.pl_PL` stays the English copy `"Color"`, the storefront shows English labels next to Polish values (`Rated Output: up to 150 kW`). **It is display text, not a key — translate it.**
- **`value_translations.<locale>` — the attribute VALUES** (often a comma-list, e.g. `weiß, schwarz, grau`). Translate the human words; **preserve the list structure — same item count and order, commas intact** (it's positionally aligned with the machine `values` column).
- Per-product attribute **values** as `.<locale>` columns/JSON: `value_N.<locale>` on `product_abstract`/`product_concrete` — **but NOT** the paired `attribute_key_N.<locale>` (see the exception below).

**NEVER touch** (they are not human prose): the **unsuffixed** machine columns `key` and `values` in `product_management_attribute.csv` (those ARE the system codes — do NOT confuse them with the `.<locale>`-suffixed `key_translation`/`value_translations`, which you MUST translate); **`attribute_key_N.<locale>` on `product_abstract`/`product_concrete`** (the load-bearing exception below); `is_searchable.<locale>`, `css_class`, `*imageUrl`/`*link`/asset URLs, any bare key/SKU/FK, and **any other locale's columns** (only the one `X.<locale>` you target).

**`url.<locale>` — never *translate* it, but it is NOT untouchable: two cases require you to RE-POINT it.** A slug is never machine-translated by this skill (slug structure is `project-data` adapt's business), but two triggers require a write. The sanctioned writes, both mechanical and both mandatory when their trigger fires: (a) **after translating a category `name`** — Spryker regenerates the URL from the localized name, so every stored reference to the old slug must be rebuilt from `spy_url_redirect` (§ *Category names regenerate URLs* below); (b) **before pointing a glossary path value at a CMS page** — a page with an empty `url.<locale>` must be localized first, which means writing `url.<locale>` in `cms_page.csv` (§ *Glossary*, path precondition). Outside those two triggers, leave the family alone.

> **The rule is NOT the suffix — it is whether the value is a foreign key.** Translating every `.<locale>`-suffixed column is right *most* of the time — but there is a load-bearing exception, and the suffix cannot detect it: `attribute_key_N.<locale>` on `product_abstract`/`product_concrete` is a **machine key** (its value equals the unsuffixed `attribute_key_N`, e.g. `material`/`size`, which must exist in `product_attribute_key.csv`) — translating it to `Materiał`/`Rozmiar` breaks the localized attributes map (keys must stay `{machine_key: value}`) and **500s the Back Office product-attribute page for every product**. The display label lives only in `product_management_attribute.csv` `key_translation.<locale>`. **Restated rule:** a `.<locale>`-suffixed column is translatable **unless its value must equal an identifier declared elsewhere** (a foreign key). `attribute_key_N.<locale>` is the named exception — leave it equal to the unsuffixed key; never translate it. (`key.<locale>` in `product_search_attribute.csv` and `key_translation.<locale>` in `product_management_attribute.csv`, despite the key-ish names, ARE display labels — translate those.)

**Completion is per FILE, not per column family — name the files or the sweep stops at the glossary.** The families above say *what* to translate and never say *where*, and a finished glossary leaves **the other link-bearing files still English** unless they are named. A locale is done only when all four are consistent for it — **label AND URL columns both**:
- `glossary.<locale>.csv` — `translation`, including the path values (§ Glossary).
- `navigation_node.csv` — `title.<locale>` **and** `url.<locale>`. Typical miss: English titles and `/en/` URLs left in the target-locale columns of the footer legal and "Sell on Spryker" nodes.
- `content_banner.csv` — `title`, `subtitle`, `click_url`, `imageUrl`, `altText`, **per locale**. Typical miss: `click_url.<locale>` left empty, which falls back silently to `/en/demo-landing-page`.
- `cms_page.csv` — `name.<locale>` **and** `url.<locale>`. The shipped file is `en_US`-only, so every localized footer legal link 404s until the page is localized (§ Glossary, path precondition).

**`project-data`'s catalog/category localization does not cover any of these** — it localizes catalog and category nodes only. Don't infer coverage from "adapt already localized things."

**`content_banner`'s per-locale column set is all-or-nothing.** Touching any single `X.<locale>` flips that locale bucket from absent to present, and the importer then rejects the row for the remaining blanks — filling only `click_url.it_IT` fails with `This value should not be blank`. Fill the complete set (`title`, `subtitle`, `click_url`, `imageUrl`, `altText`) or leave the locale entirely absent. Same shape as the `product-concrete` localized-attribute rule, which is the general case (`../project-data/references/generate.md`, C9).

## What every translator prompt must carry

Before you dispatch a translator sub-agent, read `references/translator-prompt.md` and paste its block into every dispatch.

## Preservation rules (bake into the translator prompt)

Keep intact, translating only the surrounding prose: `{{tokens}}` / `%s` / `%min%`-style placeholders, HTML markup + attributes (translate text nodes only), units and numbers, and brand / proper names. A translation that drops a token or breaks markup is a defect.

**Decide the preserve-list ONCE, up front, before any chunk is dispatched — and pass the same list to every worker and every target locale.** Enumerate it literally: brands, proper names, product codes, provider names. Left to each chunk worker's judgment the classification *splits* — for example, `checkout.payment.provider.DummyMarketplacePayment` translated in ES ("Pago de marketplace de prueba") and left English in IT. The coverage check cannot catch this — it is set membership, and both answers are members. Failure signature: the same source string verbatim in one locale's map and translated in another's (checked in § Verify).

## Glossary

**Check the shape first — the SHIPPED glossary is not the shape this skill's mechanics assume.** The distinct→map→apply flow works on `X.en_US`→`X.<locale>` column pairs, but the shipped `glossary.csv` is `key,translation,locale` — ONE `translation` column with locale as a ROW value. Two shapes, two paths:
- **Per-locale files** (`glossary.<locale>.csv` — the shape `project-data` adapt produces): the target locale's file still holds the English copies, so translate it in place with a **same-column apply**. Extract the distinct source values, build the map, then apply it back onto the same column: `distinct glossary.en_US.csv --column translation` → build map → `apply-translations glossary.<locale>.csv --source-column translation --target-column translation --map …` (the map's `source` side carries the English values the copy still holds).
- **Shipped interleaved shape** (standalone invocation on an un-adapted repo): first split per locale exactly as `project-data` adapt step 1 does (`filter --where locale=en_US --out` → `set --column locale` per project locale, repoint the config, delete the interleaved original) — then proceed as above. Never map onto the interleaved file directly (every other locale's rows sit in the same column). Store/currency-templated keys (`sales-order-threshold.<type>.<store>.<cur>.message`) are generated by the currency step — translate their text too; do not invent keys.

**Path values in the glossary are locale-specific too — re-prefix them, don't translate and don't leave verbatim** (applies to both shapes above). A few glossary keys hold **navigational paths**, not prose (`checkout.success.to_orders.url`, `page.terms.url`, `page.imprint.url`, `page.privacy.url`, `main_slider_*.url`). A glossary file is per-locale, so a path value must carry **that locale's** language prefix: rewrite `/<source-lang>/…` → `/<target-lang>/…` (e.g. `/en/gtc` → `/nb/gtc` for `nb_NO`). Asset paths (`/assets/…`) are exempt — not locale-scoped. Check how the path is consumed rather than guessing the form: here every `generatePath()` caller passes an already-language-prefixed path and relies on the store-prefix plugin to prepend the store (`/nb/customer/order` → `/NO/nb/customer/order`), and some keys (`page.terms.url`, `page.privacy.url`) are used as a raw `href` with no `generatePath()` — both mean the language prefix must live in the data. **Gate:** for every per-locale `url` column and every locale-row path value, assert it starts with that locale's `/<lang>/` prefix — but exempt `/assets/` and require a `/<lang>/` word boundary, or the naive sweep false-positives on `product_image.csv` asset paths and on plain-text email bodies that open with `/////` ASCII art.

**The rewrite is CONDITIONAL — the target must exist in that locale. The Gate above checks the path's *form*, never its *referent*, so a well-formed 404 passes it.** Rewriting `page.imprint.url` / `page.terms.url` / `page.privacy.url` to `/it/…` and `/es/…` produces 404s while `cms_page.csv` carries `en_US`-only columns, because those pages then exist in no other locale. Before rewriting a path value:
- **Assert the locale is actually served by the store** (`locale_store.csv`) — and check the same for any `/en/` link you were about to treat as a working fallback. A store with **no `en_US` locale at all** (for example, an ES-only store) has footer legal links pointing at an unserved locale before anything is rewritten.
- **Assert the referent exists** — for a CMS-page path, a populated `url.<locale>` in `cms_page.csv`: filter the path keys out first (`php "$CSV" filter glossary.<locale>.csv --where key=.url --match contains --out paths.csv`), then `php "$VALIDATE" refs paths.csv --column translation --ref-file cms_page.csv --ref-column url.<locale>`. Every finding is a path with nothing behind it in that locale — either a CMS page to localize, or a non-CMS route (`checkout.success.to_orders.url`, `main_slider_*.url`) that must be confirmed as a served route by hand.
- **If the page is missing in that locale, localize the CMS page — do not rewrite into a 404.** `php "$CSV" duplicate-columns cms_page.csv --from en_US --to <locale> --in-place`, translate `name.<locale>` and content, then set `url.<locale>`. This is one of the two sanctioned writes to `url.<locale>` (see § Targets).

## Category names regenerate URLs — the post-apply URL rebuild (catalog scope, mandatory)

When the catalog scope changes `name.<locale>` in `category.csv`, read `references/category-url-rebuild.md` and do its three steps after the apply.

## Apply live (running project)

When the project is booted, read `references/apply-live.md` before the import. Pre-boot, translate the CSVs only; the first boot imports them.

## Verify

- **DONE = a coverage sweep, never a hand-picked column list.** The locale is finished only when **no target-locale cell is still identical to its source cell**: `php "$VALIDATE" translation-coverage --from <source locale> --to <target locale> <manifest>` → zero findings, or every remaining finding named as a decided preserve-list entry. Naming the columns you checked is not coverage: it reports "translation complete" while product descriptions and facet values are still in the source language.


> **`translation-coverage` is blind to a per-locale glossary, and returns `ok` when it is.** It
> compares `<base>.<from>` / `<base>.<to>` **columns inside one file**. The glossary this plugin
> produces is one file per locale (`glossary.en_US.csv`, `glossary.pl_PL.csv`, shape
> `key,translation,locale`), so there is no such column pair and the check compares nothing:
>
> ```
> translation-coverage --from en_US --to pl_PL  →  "status":"ok", findingCount 0, columnsCompared 0, exit 0
> ```
>
> — even when every `translation` cell is byte-identical English. That is the defect this check exists to catch.
>
> **So: read `columnsCompared` before `findingCount`. `columnsCompared: 0` means the check did not
> run — it is not a pass.** For the glossary, the real check is a value diff between the two locale
> files: `php "$CSV" distinct glossary.<locale>.csv --column translation` against the same for
> `en_US`, and any key whose target value is byte-identical to the source is untranslated unless it
> is on the preserve-list.

- `apply-translations` changes only the target column's values (the file is re-encoded canonically) — verify by spot-checking the column's values, not a raw byte-diff.
- Sanity: the target column now contains target-language text where mapped (`distinct` spot-check), source and other locales unchanged.
- **Attribute labels specifically:** spot-check `key_translation.<locale>` in `product_management_attribute.csv` — if it still equals the English copy (e.g. `"Color"`, `"Heat Recovery Output"`), the attribute-name family was skipped. The PDP shows a translated value next to an English label until this column is translated too.
- On a running project: the storefront in `/<store>/<lang>` renders the translated strings after publish.
- **Cross-locale preserve consistency** — for each source string, compare across the per-locale maps whether it was left **verbatim** in some locales and changed in others, and report every disagreement. A source whose `target == source` in one map and `target != source` in another is an unresolved brand/proper-name classification (for example, `DummyMarketplacePayment` translated in ES and English in IT). The goal is **not** to force one answer — it is to make the split visible so it is decided once, in the shared preserve-list. The coverage check cannot see this; it is set membership and both answers are members.
- **Untranslatable-by-construction strings — sweep the SOURCE, not only the data.** This skill's completeness model is entirely data-side, so a template that never consults the glossary is invisible to it — and because the fallback is fluent English, a raw-key scan misses it too. Where a template passes the English *sentence* as the glossary key, the translator echoes the key: "Add asset", "Add comment", "Show details", "You can unsubscribe at any time." render English on a fully translated page with no raw keys anywhere (the demoshop carries dozens of these across `src/Pyz/`, about half customer-facing). Sweep the storefront only: `grep -rnoE "'[A-Z][^']{4,80}'\s*\|\s*trans" src/*/Yves/` — Back Office and Merchant Portal Twig use the English source sentence as the key by design (Zed translator), so hits under `src/*/Zed/` are not defects. Report **every** hit as **untranslatable-by-construction** — glossary changes alone cannot fix it (it needs a template change plus a glossary row), so it must be **reported, never silently left**. Refinement: where an existing glossary key already carries that same sentence as its *value*, propose that key as the swap-in. Prevention lives in the `yves-frontend` rule (`| trans` takes a glossary key, never a sentence) and the `yves-atomic-frontend` skill.
- **Shipment-type names are one global string. They need glossary rows and a template `| trans`.** `shipment_type.csv` `name` has no `.<locale>` column (the importer reads a single `name`), so "Delivery / Store pickup" is the same text in every store. Two surfaces render it:
  - **Cart/checkout group headers** already translate `'shipment_type.name.shipment_type_' ~ <shipment-type key>` (`SelfServicePortal` `list-items-by-shipment-type.twig`, `address-form-items-by-shipment-type.twig`). The core glossary ships that key only for `delivery`, `pickup`, `in-center-service` and `on-site-service`, in en_US/de_DE. Add a row in every project locale's glossary file for **each** shipment-type key the manifest imports, new keys included.
  - **The PDP shipment-type selector** prints the raw name (`service-point-shipment-types.twig` `label: shipmentType.label`, which `ShipmentTypeOptionsProvider` fills from the storage `name`). The option carries no shipment-type key, so translating it needs a template change: `| trans` on a key derived from the name, plus a glossary row per locale. Report it as untranslatable-by-construction and hand the template to `spryker-customization` / `yves-atomic-frontend`.
  - The same shape applies to any display column without a `.<locale>` suffix: before calling a locale done, check how its template renders it.

## Not here

The English-copy default (`project-data` adapt). URL localization (structural, `project-data` adapt). Back Office and Merchant Portal labels — a separate pipeline, not the glossary: `src/{ProjectNamespace}/Zed/Translator/data/{Module}/<locale>.csv` (`{ProjectNamespace}` = the project's custom namespace if one is defined — listed first in `KernelConstants::PROJECT_NAMESPACES`, `config/Shared/config_default.php` — otherwise `Pyz`; the Translator scans every project namespace) (`"source","translation"`) + `console translator:generate-cache`, one CSV per Back Office locale (`backoffice-frontend` skill § Translations; MP Twig `| trans` uses the same files). **The SEO half of localization is owned by no skill in this plugin — flag it:** localized URL slugs — **note that translating a category `name` regenerates its slug** from the localized name, which is why the URL rebuild above exists. Adapt changes only the prefix; a catalog-scope translation additionally produces localized **category** slugs (and owes the rebuild), while product, CMS and merchant slugs do stay English. Still unowned: sitemap regeneration, `hreflang` signals, robots — a "localized" store ships English slugs and no locale signals until the team addresses these. Name them in this skill's closing report whenever a locale is localized. Machine-translation quality is the translator's concern; this skill guarantees the *mechanics* are safe. Note a limit: the map is one target per distinct source string (whole-cell exact match), so context-dependent wording (same English string needing different translations by grammatical context) collapses to one — that's the translator's judgment to flag, not something the mechanics resolve.
