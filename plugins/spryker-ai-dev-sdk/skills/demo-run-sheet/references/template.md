# demo-run-sheet — the report template

The Markdown form. The HTML form has the same content: [references/output-format.md](references/output-format.md).
All values below are invented; substitute the real ones and keep the structure.

```markdown
# ACME × Spryker demo

## 1. Environment

| What | Link | Note |
|---|---|---|
| Shop Germany | https://www.demo.acme.example/DE/de | Always keep /DE/de or /DE/en at the start of a link |
| Back Office | https://backoffice.demo.acme.example | Mail redirect setting |

The environment asks for a site password first (browser pop-up). Have it ready.

Mails: before the meeting, open Back Office → Configuration → E-Mail → Delivery and enter your
address. Every shop mail then reaches that inbox. Empty the field after the demo.

## 2. Demo accounts

All demo accounts share one password, handed over separately.

| Person | Login | Company / role | Use for | Do not |
|---|---|---|---|---|
| Anna Buyer | anna.buyer@acme-retail.example | ACME Retail · buyer, €500 limit | Use case 1 buyer: direct order up to €500, approval above | — |
| Paul Approver | paul.approver@acme-retail.example | ACME Retail · approver | Use case 1 approver | Do not place orders: the role cannot |

## 3. Products

| Product | Link | Why | Stock Berlin / Munich | Price |
|---|---|---|---|---|
| Drill X200 (ACME-DR-200) | [open](https://www.demo.acme.example/DE/de/drill-x200-acme-dr-200) | List price and customer price on one product | 24 / 6 | List €249.00; Anna sees €199.20 after login |
| Battery pack B5 (ACME-BP-005) | [open](https://www.demo.acme.example/DE/de/battery-pack-b5-acme-bp-005) | Red stock example — do not add to a cart | 0 / 0 | €59.00 |

## 4. Categories

| Category | Link | Note |
|---|---|---|
| Power tools | [open](https://www.demo.acme.example/DE/de/power-tools) | 24 products. Brand narrows (ACME, Volt); Color does not (one value) |

## 5. Demo points

Ready = tested in the shop · Ready, with a note = tested; one point is named in the row · Not yet
tested · Not built yet = planned · Not built = not part of this demo build; the row says why

| Point | How to show | Status |
|---|---|---|
| **Use case 1 — ACME Retail** | | |
| Anna orders up to €500: placed directly | Log in as Anna Buyer (anna.buyer@acme-retail.example) → [Drill X200](https://www.demo.acme.example/DE/de/drill-x200-acme-dr-200), add 2 → checkout → *Buy now*. The order is placed without approval. | Ready |
| Anna orders above €500: approval by Paul | Anna: 3 × Drill X200 → last checkout page: *Buy now* is disabled → select Paul Approver → *Send request*. Paul: cart list → the cart → checkout → *Approve*. | Ready, with a note: Paul gets no mail; he sees the request in his cart list |
| **Delivery** | | |
| Delivery cost per item | The brief asks for it "where possible". Spryker calculates delivery cost per delivery, not per item; per item needs surcharge amounts per product that the brief does not give. | Not built |
| **Environment** | | |
| Reset before the rehearsal and before the meeting | Run the full install of the demo environment: the accounts, prices and prepared carts come back, and everything created while testing is gone. | Ready |

## 6. Watch out during the demo

- Paul cannot place orders. Switch back to Anna before the checkout point.
- Do not add Battery pack B5 to a cart: it is the out-of-stock example.

## 7. How each part is built

| Feature | How it is done |
|---|---|
| **Companies and users** | |
| Buyers and approvers with a €500 limit | Configured: standard roles and approval permissions |
| **Stock and delivery** | |
| Stock per warehouse on the product page | Custom: extension of the standard availability widget |
| Estimated delivery date per item | Custom (mocked): a date rule by product type and stock, in place of the ERP |
```
