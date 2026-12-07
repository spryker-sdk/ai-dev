# Step 7 — conditional adaptations

## Back Office locales

- **BO/MP specs depend on the `getBackofficeUILocales()` override** on any project whose store locales
  exclude `en_US`/`de_DE` — without it a BO admin on the project locale sees empty product lists. It's a
  general Back Office requirement owned by `define-stores` (see its Back Office interface-language rule),
  not a cypress one; if BO/MP specs are kept it's a prerequisite for them to pass.

## Fixture data

- **Fixture data:** the converted specs provision their own data per run via `POST /dynamic-fixtures`
  (merchant/warehouse/product/price/customer created with the resolved store facts), so they do **not**
  assert on the project's demodata — nothing to match against `data/import`. The demodata check below
  applies **only** to any spec still on the legacy static path (reading `cypress/fixtures/*-data.json`):
  ```bash
  grep -rl "<fixture-customer-email>" data/import/common/ 2>/dev/null
  grep -rl "<fixture-product-sku>" data/import/common/ 2>/dev/null
  ```
  If a static spec's values aren't in the project's demodata, replace them with values that are — or
  convert the spec to a dynamic fixture. (B2B Purchasing Control has no Glue REST support — a customer
  whose business unit requires cost-center/budget selection makes Glue-API setup 422 regardless of the
  code under test; avoid such customers in fixtures.)
