# match-reference-design — consumer and `both` demos: hiding the business-only screens


When `audience` in `.ai-dev/demo-prep.md` is `consumer` or `both`, put each business surface behind **a logged-in company user**: nobody walked on a consumer demo is one, and on `both` only the business persona is.
`is_granted('ROLE_USER')` alone is not that test — a logged-in shopper passes it too:

```twig
{% set isCompanyUser = is_granted('ROLE_USER') and (app.user.customerTransfer.companyUserTransfer | default(null)) is not null %}
```

It relies on `CustomerTransferCompanyUserExpanderPlugin` in the project's `Zed/Customer/CustomerDependencyProvider.php`,
which fills `companyUserTransfer` at login — confirm it is registered. The demoshop's templates, under `src/<Ns>/Yves/`:

| surface | where it renders |
|---|---|
| company name, business-unit switch | `MenuItemCompanyWidget` in `ShopUi` `organisms/header`, `organisms/side-drawer`; `BusinessOnBehalfStatusWidget` in `CustomerPage` `molecules/navigation-sidebar` |
| quick order | `url('quick-order')` in `ShopUi` `organisms/header`, `organisms/side-drawer` |
| quotes (RFQ) | `url('quote-request')` in `ShopUi` `molecules/header-dropdown`, `organisms/account-navigation`; `QuoteRequestCreateWidget`, `QuoteRequestCartWidget` in `CartPage` `molecules/cart-summary` |
| approvals | `QuoteApprovalWidget` in `CartPage` `molecules/cart-summary`, `CheckoutPage` `views/summary` |
| shopping lists | `ShoppingListNavigationMenuWidget` in `ShopUi` `organisms/header`, `organisms/side-drawer`, `molecules/header-shopping-list-pill`; `AddToShoppingListWidget` in `ProductDetailPage` `molecules/product-configurator`; `ShoppingListMenuItemWidget` in `CustomerPage` `molecules/navigation-sidebar` |
| company-account menu | already behind `can('SeeCompanyMenuPermissionPlugin')` in `ShopUi` `molecules/header-dropdown`, `organisms/header`, `organisms/account-navigation` — keep that gate, verify it |

Run `php "$VALIDATE" business-screens` (exit 1 lists each file, line and token not under a guard); it replaces the grep per name. Wrap each listed include in the project override, or create one (`yves-atomic-frontend`), and run it again until exit 0. A finding with the note `check by hand` names a guard the check cannot decide (`|default(…)`, a ternary, a value read from the widget): rewrite the condition to `isCompanyUser` or `can('SeeCompanyMenuPermissionPlugin')`. A guard joined with `or` to another condition is no guard. A surface the project added outside the table needs a manual check.
**Never delete companies, lists or quotes**: the business persona and the imports still need them.
`boot-and-verify` asserts it per persona: nothing for a guest or shopper; on `both`, all of it for the company user.
