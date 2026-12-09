# harvest-source-materials — verify and close

Run `php harvest.php verify --root <harvest-root>` (the demo-prep wizard runs it through `wizard-step.php done`): exit 0 every item of the needs list is harvested or on the README `## Gaps` list; exit 1 names the uncovered items and each near-miss `key:` line of a beat that it does not read (`out/coverage-check.txt`). An item counts as harvested only when it equals a whole value: a product name, title, key, SKU, master or master-variant (`products.csv` key); a category name, key or path (`Women > Jackets`, also a product breadcrumb); a colour, size, detail, brand or material value for a facet; whole words of a harvested text for a block; for an image, the `<what>` of `select --as <what>` (a ratio such as `16:9` after it is ignored). A gap matches the item of a `## Gaps` line: the text before its first `:` or dash, or the item of `<id> needs <item> — …`. Prose lines around the `key:` lines are ignored; a key that looks like a read key (`product list:`) is named.

Confirm each, in one line each:

- [ ] Every fetched thing appears on the confirmed fetch list, and the fetch list cites a demo
      beat or spec panel per row. The margin is stated.
- [ ] The harvest root is outside the project clone; nothing was written to `data/import/**` or to a
      published assets directory.
- [ ] `coverage.json` exists and names source, date, visited listings and pages, every cap with its
      value, what was skipped and what failed. Caps that were actually hit are flagged.
- [ ] `report.md` anomalies were read, not just written — every hero not found, parse failure and
      404 is either resolved or listed in the README.
- [ ] Gaps are in the README with all three options and no ranking (autonomous: the recommended one
      in the decision log, for the final review); no attribute was invented or borrowed.
- [ ] Image roles are in the path, and the live product page's rendered `<img src>` was read for at
      least each hero before any wiring.
- [ ] Derivatives that entered the repo were resized (dimensions and byte size asserted), both URL
      columns and both alt-text columns are filled, destination is the tracked static directory, and
      the total against the logged budget is reported (any overrun carried to the final review).
- [ ] Editorial selection matches the composition spec's panel count and aspect ratios; both
      `manifest.csv` and `selected/index.csv` resolve every selected file to a source URL.
- [ ] Every portrait cropped to a wider box was cropped from the top third and looked at — no head
      or face cut; output dimensions asserted.
- [ ] The README's opening paragraph carries the illustrative-demo-data label and the price basis.
- [ ] The handoff block was printed, with column names read from the written files.
