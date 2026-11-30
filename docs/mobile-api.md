# RR ERP — Mobile App API (v1)

Base URL: `https://<your-domain>/api/v1`

## Conventions

| Header | Value | When |
|---|---|---|
| `Accept` | `application/json` | always |
| `Authorization` | `Bearer <token>` | every call except login |
| `X-Branch-Id` | branch id from `/me` or `/branches` | every **branch-level** call (marked 🏬) |

- Success: `{ "data": ..., "message"?: "...", "meta"?: {...} }`
- Lists are paginated: `?page=2&per_page=20` (max 100). `meta` has `current_page`, `last_page`, `per_page`, `total`.
- Errors: `{ "message": "...", "errors"?: { "field": ["..."] } }`
  - `400` branch header missing · `401` bad/expired token · `403` no permission / branch not allowed · `404` not in this branch · `409` duplicate · `422` validation · `429` too many requests
- Dates are `YYYY-MM-DD` (India time). Money is a number in rupees with 2 decimals.
- Permissions are the same roles/permissions as the web app (Company → Roles). `/me` returns the list so the app can hide buttons.
- Platform Super Admin accounts cannot use the mobile API.

---

## 1. Login & account

### POST `/auth/login`
```json
{ "login": "owner@shop.com" , "password": "secret", "device_name": "Owner's Pixel 8" }
```
`login` can be the email **or** mobile number. 5 wrong attempts → locked for a minute.

Response `data`: `token`, `token_type`, `user` (`name`, `roles`, `permissions`, `is_company_admin`), `company`, `branches[]` (`id`, `code`, `name`, `is_default`).

### POST `/auth/logout`
Revokes the token of this device.

### GET `/me`
Same `user`, `company`, `branches` as login — call on app start to refresh permissions.

---

## 2. Branch management (company level — no `X-Branch-Id`)

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `/branches` | everyone | Branches you can open (+ `today_sales`). Company Admin also sees inactive / pending ones. |
| GET | `/branches/{id}` | everyone with access | Details + `figures`: `today`, `this_month` (sales totals), `expenses_this_month`, `receivable`, `payable`, `stock`. |
| POST | `/branches` | Company Admin | `store_name`*, `contact_person`, `phone`, `email`, `address`, `city`, `state`, `country`, `pincode`. New branch is **inactive until Super Admin approves**. |
| PUT | `/branches/{id}` | Company Admin | Same fields. |

---

## 3. Dashboard & lookups 🏬

### GET `/dashboard?date=YYYY-MM-DD` (permission `dashboard.view`)
```json
{
  "date": "2026-11-26",
  "sales": { "bills": 12, "total": 48250, "paid_at_sale": 30000, "credit_given": 18250,
             "gst": 7360, "gross_profit": 9100, "dues_collected": 5000 },
  "expenses": 1200,
  "receivable": 85000,        // customers owe you
  "payable": 42000,           // you owe suppliers
  "stock": { "products": 340, "units": 5120, "value": 1820500, "low_stock": 8, "out_of_stock": 2 },
  "last_7_days": [ { "date": "2026-11-20", "total": 31000 }, ... ],
  "restock_preview": [ { "id": 7, "name": "Clutch Plate", "current_stock": 2, "minimum_stock": 6 } ],
  "recent_invoices": [ { "id": 91, "invoice_no": "...", "customer": "...", "grand_total": 5664, "balance_amount": 0, "payment_status": "Paid" } ]
}
```

### GET `/lookups`
Dropdown data: `categories`, `brands`, `units`, `godowns`, `accounts` (cash/bank with `payment_mode`), `sale_payment_modes`, `receipt_payment_modes`, `expense_payment_modes`, `expense_categories`, `walk_in_customer_id`.

---

## 4. Inventory 🏬

### Products
| Method | Path | Permission |
|---|---|---|
| GET | `/products?search=&category_id=&brand_id=&stock_status=in_stock\|low_stock\|out_of_stock` | `product.view` or `stock.view` |
| GET | `/products/{id}` → details, `stock_locations[]` (shop/godowns), `last_purchase` | same |
| GET | `/products/{id}/movements` → stock ledger (sale, purchase, adjustment…) | same |
| POST | `/products` | `product.create` |
| PUT | `/products/{id}` | `product.edit` |

`search` matches name, code, part number, manufacturer, or exact barcode (use it for barcode scanning).

Create/update body (same as web): `product_name`*, `category_id`*, `unit_id`*, `brand_id`, `supplier_id`, `product_code` (auto if empty), `barcode`, `part_number`, `manufacturer`, `rack_location`, `hsn_code`, `gst_percent`*, `purchase_price`*, `selling_price`*, `wholesale_price`*, `mechanic_price`*, `mrp`*, `minimum_stock`*, `maximum_stock`, `description`, `status`*, and on create only `opening_stock`, `opening_location` (`shop`|`godown`), `opening_godown_id`. Send as multipart to include an `image`.
Editing never changes stock — use purchases or stock adjustments.

### Stock
| Method | Path | Notes |
|---|---|---|
| GET | `/stock/summary` | value, units, low/out counts |
| GET | `/stock/restock` | items at/below minimum: `current_stock`, `minimum_stock`, `suggested_order_qty`, `last_supplier_id`, `last_supplier`, `last_purchase_price` |
| GET | `/stock-adjustments` | history |
| POST | `/stock-adjustments` | correct physical count |

```json
POST /stock-adjustments
{ "adjustment_date": "2026-11-26", "type": "decrease", "remarks": "Damaged",
  "items": [ { "product_id": 7, "godown_id": null, "qty": 2, "unit_cost": 1320 } ] }
```

### Suppliers & purchases (stock in)
| Method | Path | Permission |
|---|---|---|
| GET | `/suppliers?search=` → includes `payable` (you owe) | `purchase.view` or `purchase.create` |
| GET | `/purchases?search=&supplier_id=&from=&to=` | `purchase.view` |
| GET | `/purchases/{id}` | `purchase.view` |
| POST | `/purchases` | `purchase.create` |

```json
POST /purchases
{
  "supplier_id": 3,
  "purchase_date": "2026-11-26",
  "invoice_no": "BOS/7902",          // supplier's bill no — duplicates are rejected
  "tax_type": "gst",                  // gst | non_gst
  "other_charges": 0,
  "items": [
    { "product_id": 7, "quantity": 10, "purchase_price": 1250, "gst_percent": 18,
      "free_quantity": 0, "discount": 0, "godown_id": null }
  ]
}
```
Stock goes up immediately and the bill is added to what you owe the supplier.
Payment to suppliers is recorded separately (web Supplier Payments) — `paid_amount` must be 0.

---

## 5. Sales & invoices 🏬

| Method | Path | Permission |
|---|---|---|
| GET | `/sales?search=&customer_id=&payment_status=Paid\|Partially Paid\|Unpaid&status=&billing_type=&from=&to=` | `sales.view` |
| GET | `/sales/summary?from=&to=` → `totals`, `expenses`, `daily[]`, `top_products[]` | `sales.view` or `reports.view` |
| GET | `/sales/{id}` → full invoice: items, `payments_at_sale`, `later_receipts` | `sales.view` |
| GET | `/sales/{id}/pdf?paper=a4\|a5` → PDF file (same as web) | `sales.view` or `sales.print` |
| POST | `/sales` | `sales.create` |

`/sales` list `meta.totals` = `bills`, `grand_total`, `balance_amount` for the filter.

### POST `/sales`
```json
{
  "customer_id": 12,                 // omit for walk-in (walk-in must pay in full)
  "invoice_date": "2026-11-26",      // default today
  "billing_type": "gst",             // gst | non_gst
  "price_includes_gst": false,
  "items": [
    { "product_id": 7, "quantity": 2, "sale_price": 2400,      // price defaults to product selling price
      "discount_type": "percentage", "discount_value": 5, "godown_id": null }
  ],
  "final_discount": 0,
  "payments": [ { "account_id": 1, "payment_mode": "upi", "amount": 2000, "reference_no": "UPI/4301" } ],
  "remarks": "Collected by Rajesh"
}
```
- Stock goes down. Paid amount = sum of `payments`; **the rest is added to the customer's outstanding**.
- Not enough stock / bad item → `422` with keys like `items.0.quantity`.
- Response `data` = full invoice (`invoice_no`, totals, `balance_amount`, `payment_status`).

---

## 6. Customers & collecting dues 🏬

| Method | Path | Permission |
|---|---|---|
| GET | `/customers?search=&has_due=1&sort=due\|name\|recent` → each has `outstanding`; `meta.total_receivable` | `customer.view` |
| GET | `/customers/{id}` → details, `outstanding`, `stats`, `unpaid_invoices[]` | `customer.view` |
| GET | `/customers/{id}/ledger?from=&to=` → statement with running balance | `customer.view` |
| POST | `/customers` | `customer.create` |
| PUT | `/customers/{id}` | `customer.edit` |
| POST | `/customers/{id}/add-to-branch` | `customer.create` |

Create body: `customer_name`*, `mobile`, `phone`, `email`, `contact_person`, `billing_address`, `shipping_address`, `city`, `state`, `pincode`, `gst_number`, `pan_number`, `credit_limit`, `credit_days`, `opening_balance` + `balance_type` (`Dr` = customer already owes you), `remarks`.
If the GST / mobile / email already exists in your company you get **409** with `existing_customer` — call `add-to-branch` instead of creating a duplicate.

### Collect due — POST `/customer-payments` (`customer-payment.create`)
```json
{ "customer_id": 12, "account_id": 1, "payment_mode": "Cash", "amount": 5000,
  "payment_date": "2026-11-26", "reference_no": null, "remarks": null }
```
- `payment_mode`: `Cash`, `GPay`, `PhonePe`, `UPI`, `Card`, `Bank Transfer`, `Cheque` (must match the account).
- Without `allocations` the amount settles the **oldest unpaid invoices first**; extra stays as advance.
- Or choose invoices: `"allocations": [ { "sale_id": 91, "amount": 3000 } ]`.

Also: `GET /customer-payments?customer_id=&from=&to=`, `GET /customer-payments/{id}`, `GET /customer-payments/{id}/pdf` (receipt).

---

## 7. Expenses 🏬

| Method | Path | Permission |
|---|---|---|
| GET | `/expenses?from=&to=&category=&account_id=&status=all\|Completed\|Cancelled&search=` (default: this month) | `expense.view` |
| GET | `/expenses/categories` → suggestions + payment modes | `expense.view` or `expense.create` |
| GET | `/expenses/{id}` | `expense.view` |
| POST | `/expenses` | `expense.create` |
| POST | `/expenses/{id}/cancel` `{ "remarks"?: "..." }` | `expense.delete` |

```json
POST /expenses
{ "account_id": 1, "expense_date": "2026-11-26", "expense_category": "Electricity",
  "amount": 3200, "payment_mode": "cash", "payee_name": "BESCOM", "reference_no": null, "remarks": null }
```
`payment_mode`: `cash`, `gpay`, `bank_transfer`, `card`, `cheque`. The amount is paid from the chosen account — fails with 422 if the balance is too low. List `meta.totals` gives `completed_total` and `by_category[]`.

---

## Not in v1 (use the web app)
Editing / cancelling invoices, sales returns, purchase returns, supplier payments, quotations, stock transfers, mechanics & commission, vouchers, day book.
