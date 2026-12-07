# Phase 5 — a module moved

2. When any module moved, check the project's customisations against it:
   ```bash
   SPRYKER_UPGRADE_STATE_DIR=$STATE/baseline php $UP/check-typed-members.php
   SPRYKER_UPGRADE_STATE_DIR=$STATE/baseline php $UP/check-dead-overrides.php verify
   SPRYKER_UPGRADE_STATE_DIR=$STATE/baseline php $UP/twig-shadow-map.php diff
   ```
   A finding is damage from the module move: resolve it as `spryker-upgrade` Lanes 1 and 2
   describe, before the first guide section.
