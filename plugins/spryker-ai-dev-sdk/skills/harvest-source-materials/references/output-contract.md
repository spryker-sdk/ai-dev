# harvest-source-materials — output contract: the harvest root layout

```
<harvest-root>/                         # beside the project, never inside it
  README.md                             # §10 legal paragraph · §2 survey · hero table (price + why it is in the demo)
                                        # · editorial picks mapped to demo beats · §5 gaps · §9 coverage in prose · caveats
  fetch-list.md                         # §3, with the confirming "ok" dated — or, autonomous: "recommended list taken", dated + logged
  harvest.json                          # §4 the scope: source, heroes, listings, caps, margin, editorial, brand
  source.php                            # §4 how this source's pages are read
  harvest.log                           # the log of the most recent run
  out/
    products.json                       # one record per master × variant — name, colour, prices (gross/net, tiers),
                                        #   sizes with the source's own variant keys, breadcrumb, copy, structured
                                        #   details, source image URLs + local paths
    products.csv                        # flat summary, one row per record, one column per demo-relevant attribute
    sizes.csv                           # one row per size variant, keyed by the source's variant key
    categories.json                     # breadcrumb chains seen
    relations.json                      # related-product relations, for a related-products beat
    coverage.json                       # §9 — source, visited, caps, skipped, failed
    report.md                           # totals, hero listing with URLs, anomalies, caps, the handoff block
    images/<master>/<variant>/<role>-<n>.<ext>     # roles: main (packshot) · action (lifestyle) · secondary (back) · detail
    editorial/                          # campaign imagery + manifest.csv (file → source page + URL)
      selected/<NN>-<beat-slug>/        # curated picks per demo beat + index.csv back to the harvest
    brand/                              # logo, wordmark, favicon, fonts + source.csv
```

Entity names bend to the source: a source with no colour axis has no `<variant>` level, a source with
no related products has no `relations.json`. `README.md`, `coverage.json`, `report.md`, the role-named
image tree and the two editorial manifests do not bend — they are what a later session and the data
step read.
