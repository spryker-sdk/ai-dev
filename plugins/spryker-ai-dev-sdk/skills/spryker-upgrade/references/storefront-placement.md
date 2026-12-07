# Phase 6.1 — Storefront placement

Lane 2 merges vendor changes into templates the project shadows, but only into files whose vendor
version changed. Integration guides never place widgets in Twig. So after the lanes and Phase 6, the
storefront can still miss widgets the upgrade added: a vendor template gained a widget call in a block
the project replaced, or a newly registered widget is called only in vendor templates the project
overrides. Skip this phase when the project has no Yves storefront.

1. `php $YI/yves-integration-scan.php diff` (against the Phase 0 snapshot). It lists only the gaps that
   are new since Phase 0; the omissions the project lived with before stay out.
2. Present its suggestion table to the developer: place now / defer / never, per item. This is a
   suggestion, not damage: a project may leave a new widget out on purpose.
3. For the picked items, follow the `yves-twig-integration` skill (vendor reference for what and where,
   the project's design for how), in its own commit; render each changed page.
4. Unpicked and deferred items go to the handover report (3.5), with their vendor reference.
