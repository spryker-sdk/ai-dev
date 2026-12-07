# Intake rule — work that is not customization

- **Not customization → name the skill that owns it and hand over.** Do not do it here because the file is already open. Adding products, categories, CMS or banner rows is `project-data`; making a page look a certain way is `match-reference-design` (with `yves-atomic-frontend` for the component); stores, locales, currencies and project identity are `project-starter-wizard`. Something the platform already does is a demo-script line and needs no work at all.
- **A request that spans classes is split, each part named with its class and owner, and confirmed before the first edit** — do the customization part here and hand the rest over; never silently do the adjacent one.

Without this step, a sizing change can turn into a new Twig organism, PHP overrides and an importer change — rebuilds and a rollback for a few lines of stylesheet. A question about why customization files are being added at all indicates that the class was misread.
