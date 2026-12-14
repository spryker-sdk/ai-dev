# demo-intake — handoff checklist (the wizard can verify every line)

- `platform:` is the literal `composer.json` `name`, `audience:` is read from the brief (`business`,
  `consumer` or `both`), and no word the platform lacks survives in the block.
- Every content line names a path that exists, with the row count read from that file.
- `dataset_mapping` gives a `file:column` for sku, name, category, price, image and each variant axis — or a
  `?`. Nothing guessed.
- Brand primary carries URL + element + property + date; brand logo carries the logo file's URL, or the
  line says "no logo".
- Every open question is a bare `?`. No value appears that nobody stated.
- The routing table exists, with a class and an owning skill on every briefing item — shown in the report on
  a standalone run, returned to the wizard's phase 2 otherwise — and nothing in the block belongs to a class
  other than setup or data.
- **No questionnaire IDs anywhere in the block** — the block summarises a brief; ID-tagged answers are the person's to write.
- Nothing else was written, no plan document exists, and the only repo file read was `composer.json`.
