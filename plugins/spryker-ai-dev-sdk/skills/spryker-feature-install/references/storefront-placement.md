# Phase 5b — Storefront placement

Only when the feature has Yves code and the project has a storefront. Install guides register
widgets; every vendor template the project overrides has lost the vendor's calls to them.

1. `php $YI/yves-integration-scan.php --package=<vendor/package>,...` for the feature's Yves
   packages.
2. Present its suggestion table; ask which placements to apply (all, some, none). A
   `not_registered` item is an unfinished `widget` row: finish it in Phase 5 first.
3. On a pick, invoke `yves-twig-integration` (`/yves-twig-integration`, or
   `/spryker-ai-dev-sdk:yves-twig-integration`) with the picked items. On "none", record the table as
   a follow-up. In an unattended run, apply nothing: the table goes into the report.
