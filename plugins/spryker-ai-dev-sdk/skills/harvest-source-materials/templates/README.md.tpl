# {{CUSTOMER}} harvest

Source: `{{BASE_URL}}` (`<which storefront, which language, which currency, what tax basis>`). All data is
`{{CUSTOMER}}`'s public product data — label it **illustrative demo data** in the demo; do not imply
live `<target market>` assortment or pricing.

## Survey

<Pass A: the eight answers, each with the URL it was read from.>

## Heroes

| master | name | price | why it is in the demo | URL |
|---|---|---|---|---|

## Editorial picks

<selected/<NN>-<beat>/ files mapped to demo beats; where the source has no campaign imagery for a beat, say so and name what was used instead.>

## Gaps

<one line each: what the beat needs, what the source has, and the three options.>

## Coverage

<out/coverage.json in prose: source, visited, caps (hit ones flagged), skipped, failed.>

## Caveats

Re-run: `php <harvest.php> run --root {{ROOT}}` (`--export-only` rebuilds the CSV files and the report from out/products.json without the network).
