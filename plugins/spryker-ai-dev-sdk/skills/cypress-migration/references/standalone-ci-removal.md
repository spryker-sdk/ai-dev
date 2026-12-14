# Step 3 — standalone removal

- **Standalone (no ci-generator run):** do the removal per ci-generator's "a dropped suite's job
  pulls support files out with it" guidance — remove the old suites' CI jobs and the
  `.github/deploy/*.yml` / `config/install/*.yml` configs (and fixture dirs) they alone reference,
  honouring its two traps: near-identical kept-vs-dropped filenames (`…cypress-boilerplate.yml` kept
  vs `…cypress.yml` dropped — delete by which surviving job references it), and a `*_ROBOT.yml`
  fixture config that may be shared with the regular demodata import (grep the literal filename
  repo-wide and read the actual `source:`/`command:` lines before deleting).
