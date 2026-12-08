# demo-run-sheet — verify and close

Run `php <skill-dir>/scripts/handover-check.php [structure|points|status|all] [<report>]` from the project root.
Exit 0: no finding. Exit 1: findings (the first lines are printed, the rest are in `.ai-dev/handover-check.txt`).
`structure` checks the seven sections, columns, statuses and labels; `points` compares the demo points
with the `as in the brief` column of `.ai-dev/rehearsal.md`; `status` compares each status with its
beat result. In a demo run, `wizard-step.php done demo-run-sheet` runs it.

Before handing it over, confirm each of these and say so in one line:

- [ ] The format question was asked at most once (never when `up_front.handover_format` is set) and
      `.ai-dev/demo-handover-report.html` or `.md` exists; it was opened, or its path was given.
- [ ] Every requirement of the brief has exactly one row in § 2.5, in the brief's order and wording,
      with a status; every status other than `Ready` carries its reason.
- [ ] Every URL in the report was fetched; every product/category URL rendered ≥ 1 product tile.
- [ ] Every login was exercised (verifier report referenced), including the order-placing path for
      every account a demo point asks to transact.
- [ ] Every facet listed was clicked and changed the count; dead facets are named as dead.
- [ ] Every count in the report enumerates its members.
- [ ] Stock is per concrete, and out-of-stock variants of every demoed product are named.
- [ ] Every feature in § 2.7 carries one of the labels, and no design opinion is in the report.
