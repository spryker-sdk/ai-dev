# demo-prep-wizard — the two consumer rows in phase 5

- **The two consumer rows** (phase 2) — only when `audience` is `consumer` or `both`. A `business` demo has
  neither, runs no customization before the first boot, and boots as usual. Guest access and guest checkout → **`spryker-customization`**, demo
  preset, following [the B2B guest-checkout recipe](../spryker-customization/references/b2b-guest-checkout.md)
  from its part 1 (the guest-access installer defaults) through the checkout changes. The installer writes
  those defaults only into an empty table, so the clone's state decides when the row runs:
  - **Unmodified clone:** run this row after `project-starter-wizard`'s pre-boot steps (1–7) and before its
    step 8, and tell the skill to use the demo preset's **pre-boot mode** (file edits only). `boot-and-verify`
    asserts the guest journey after the first boot; the phase-6 rehearsal walk supplies the screenshots.
  - **Clone already booted:** its report says "needs a reset": that reset is yours to order — invoke
    `boot-and-verify` for it (§3b, a trusted rebuild on a demo clone), which then asserts the guest journey per store.
  Hiding the business-only screens → **`match-reference-design`** §12 (shown only to a logged-in company user).
