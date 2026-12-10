# translate-content — apply live

## Apply live (running project)

If the project is booted, make the translations visible: assemble a **temporary** import config listing only the localized entities, `docker/sdk console data:import --config=<temp>` (this emits the publish events), then **drain the queue workers** so read-model/search reflect it. **Delete the temp config immediately** — never leave stray `data/import/local/*.yml` artifacts. (Pre-boot use: just translate the CSVs; the first boot imports them — no live apply needed.)


**Rung check before that import.** `project-data` forbids rung 1 (a plain `data:import`) only
after a **value** change on `product-price`, `product-price-schedule`, `discount-amount`, and
`cms-block` when the template changes — those importers look an existing row up by its values, so a
changed value adds a row or trips a unique constraint instead of updating in place. This skill
changes `placeholder`/`placeholder.content` text (including the `cms-block-email--*` bodies) on the
same template, which `cms-block` updates in place, so a CMS translation stays on rung 2 (the same
`data:import -c <config>` applied for real). `*_store` relation rows never duplicate; removing one
needs a `reset` or a relation-row delete (`project-data` → add-only importers).

**Post-drain gate — "import succeeded + queues drained" is not evidence the read model updated. Prove it per locale, by reading KV.** When several locales are imported in one `data:import` and the queues drain to zero, one locale can still fail to publish: its `kv:translation:<loc>:*` entries keep the **boot-time** `_timestamp` and English values, so that storefront renders English UI ("Sign in") beside correctly translated category names while the DB is correct. Only a KV read detects it. A manual `publish:trigger-events` is for a read model that is out of sync; this is the check that shows it is:
- Pick one key you actually changed. Read `kv:translation:<locale_lower>:<key_lower>` for **every** locale you imported, and compare `_timestamp` and `value` **across locales** — not for one locale in isolation. Sampling a single locale proves nothing about the others: three of four locales can publish while the fourth keeps its boot-time values.
- **BOTH the locale AND the key are lowercased in the KV key.** `checkout.payment.provider.DummyPayment` for `en_GB` is stored as `kv:translation:en_gb:checkout.payment.provider.dummypayment`; reading `…:en_gb:checkout.payment.provider.DummyPayment` returns nothing and reads as MISSING. A mixed-case lookup reports present keys as missing — even one the storefront visibly renders (`DummyPaymentCreditCard`). **Before concluding a key is missing, scan for it:** `docker exec <ns>_key_value_store_1 valkey-cli -n <N> --scan --pattern 'kv:translation:<loc>:*<lowercased fragment>*'`. **A "missing" key the storefront visibly renders means the lookup is wrong, not the data** — stop and fix the lookup before touching the import. Other `kv:` families may be case-normalised the same way; scan before asserting absence on any of them.
- A locale whose sample still shows the **pre-import** timestamp (or the English value) did not publish → `docker/sdk console publish:trigger-events -r translation`, drain again, re-read the same keys.
- Same gate, same way, for `navigation`, `category_node` and `url` after the URL rebuild above (`-r <that resource>`).
- Route the KV read per `../boot-and-verify/references/verify-recipes.md`: the client lives in the **KV container** (`docker exec <ns>_key_value_store_1 valkey-cli -n <N> …`, not `docker/sdk cli`), and `-n` must be the project's **numbered** Redis DB from the deploy `key_value_store` config — `db 0` is usually empty and reads as missing data.
