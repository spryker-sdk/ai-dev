# Fixture catalog for pitfalls.test.php

## Contents

- [Boot aborts](#boot-aborts)
- [Data import](#data-import)

Not an entry: the introduction before the first section. <!-- sig: introduction -->

## Boot aborts

| Signature | Cause | Fix |
|---|---|---|
| `port is already allocated` | another project holds 80/443 | the developer stops it <!-- sig: port is already allocated --><!-- sig: address already in use --> |

- **Timeout in the build phase.** The step dies at 600 s. <!-- sig: exceeded the timeout | In Process.php -->
- **Wildcard signature.** Matches a line with text between the parts. <!-- sig: Overall Import status:*Failed -->

## Data import

- **The named importer is not the culprit.** An earlier importer loaded nothing. <!-- sig: () on null -->
  A continuation line of the same entry.
- **An entry without a marker.** It mentions the phrase quiet failure only in its text.
