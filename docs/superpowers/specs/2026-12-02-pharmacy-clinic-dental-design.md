# Pharmacy Module (Clinic & Dental)

## Intent and scope
Deliver a unified, branch-scoped Pharmacy module shared identically by **Healthcare / Clinic** (`clinic`) and **Dental Clinic** (`dental`) business types across three phases:
1. **Phase 1 — Business-Type Alignment & Dispensing Queue:** Enable `pharmacy` for `dental`, replace the `/app/pharmacy` placeholder with a Pharmacy workspace, and provide a live Dispensing Queue backed by `prescriptions` and `PrescriptionDispensingService`.
2. **Phase 2 — Medicine Inventory, Batches (FEFO) & Stock Alerts:** Extend the tenant `medications` catalog with pharmacy metadata/pricing, track branch-scoped batches and immutable stock movements, and deduct stock transactionally on dispensing using stored Pharmacy settings.
3. **Phase 3 — Suppliers, Purchases (Stock-In) & Pharmacy Billing:** Add supplier management, purchase orders/goods receiving, and Pharmacy billing/OTC sales integrated into the shared `BillingService` ledger.

Non-healthcare business types (`beauty-salon`, `stadium`) keep `'pharmacy' => false` and continue returning `403 BUSINESS_MODULE_UNAVAILABLE`.

---

## Shared Clinic & Dental Design
- **One shared module:** Clinical prescriptions from both general clinic doctors and dental clinicians enter the same branch-scoped Pharmacy Dispensing Queue (`prescriptions.status` in `pending`, `partially_dispensed`, `dispensed`), use the same tenant `medications` catalog, and deduct from the same branch `pharmacy_batches`.
- **Business-type enablement:** Update `config/business_types.php` under `dental`:
  - Set `'pharmacy' => true` in `modules`.
  - Add `'pharmacy'` to the `Operations` section in `navigation_profile` (`['label' => 'Operations', 'items' => ['pharmacy', 'billing']]`).
  - Existing `PrescriptionActions.vue` (`Send to Pharmacy`), `ClinicSettingsService::businessAllowed(..., 'pharmacy')`, and sidebar navigation (`ClinicLayout.vue`) automatically activate for `dental` once this config is enabled.
- **No duplication:** Do not create separate `dental_pharmacy` tables, routes, or controllers; `/api/v1/pharmacy/*` serves all healthcare business types where `business_modules.pharmacy` is true.

---

## Access Control, Plan Features & Settings

### Plan feature gating (`config/plan_features.php`)
- `pharmacy`: Required for Pharmacy workspace, Dispensing Queue, and `/api/v1/pharmacy/*` base access.
- `medicine_inventory`: Required for inventory catalog pricing/stock fields, batches, stock adjustments, and stock movement ledger.
- `stock_alerts`: Required for low-stock and near-expiry alert feeds/counters.
- `suppliers`: Required for supplier directory endpoints and UI.
- `purchases`: Required for purchase orders and stock receiving endpoints and UI.
- `billing` (existing): Required when creating Pharmacy invoices through `BillingService`.

### Permissions (`config/clinic.php` & `app/Http/Requests/MemberRequest.php`)
Define `pharmacy_permissions`:
- `pharmacy.view` — view Pharmacy workspace, dispensing queue, stock overview, and alerts.
- `pharmacy.manage` — manage general pharmacy operations and catalog inventory metadata.
- `pharmacy.inventory.manage` — create/edit medicine stock attributes and view movement ledger.
- `pharmacy.batches.adjust` — record manual stock adjustments and expired/quarantine write-offs.
- `pharmacy.suppliers.manage` — create/update/archive suppliers.
- `pharmacy.purchases.manage` — create purchase orders and receive stock into batches.
- `pharmacy.sales.create` — create Pharmacy sales/dispense charges and issue invoices.

Role defaults:
- `owner` / `admin`: retain `*` wildcard.
- `pharmacist`: `dashboard.view`, `pharmacy.view`, `pharmacy.manage`, `pharmacy.inventory.manage`, `pharmacy.batches.adjust`, `pharmacy.suppliers.manage`, `pharmacy.purchases.manage`, `pharmacy.sales.create`, `prescriptions.view`, `prescriptions.view_all_doctors`, `prescriptions.dispense`, `prescriptions.print`, `billing.view`, `billing.create`, `support.*`.
- `doctor`: retains clinical prescribing (`prescriptions.create/update/cancel/print`) without `pharmacy.*` inventory or purchase mutations by default.

### Settings integration (`config/clinic_settings.php`)
Honor the existing `pharmacy` settings section per tenant:
- `low_stock_threshold`: fallback reorder threshold when `medications.reorder_level` is null.
- `expiry_warning_days`: window in days for near-expiry alerts.
- `stock_method`: `FEFO` (First-Expired, First-Out; null expiry batches sort after dated batches).
- `allow_negative_stock`: when `false`, dispensing/sales fail with `422` if branch available stock is insufficient.
- `require_batch` / `require_expiry`: enforced when receiving purchases or adding batches.
- `deduct_on_dispensing`: when `true` and `medicine_inventory` feature is enabled, dispensing a catalog-linked prescription item deducts branch stock transactionally.

---

## Data Model & Integrity

All tables are tenant-owned with composite foreign keys `(tenant_id, ...)` referencing `tenants`, `branches`, `medications`, `prescriptions`, `prescription_items`, and `users`, using SQLite-compatible migrations.

### Phase 2 Tables
1. **`medications` (additive columns):**
   - `sku` (string, nullable), `barcode` (string, nullable), `category` (string, nullable), `unit` (string(50), default `'unit'`).
   - `reorder_level` (decimal(12,2), nullable), `default_cost_price` (decimal(12,2), nullable), `default_selling_price` (decimal(12,2), nullable).
   - `track_inventory` (boolean, default `true`), `is_controlled` (boolean, default `false`).
   - Unique index `(tenant_id, sku)` (nullable SKUs permitted).
2. **`pharmacy_batches`:**
   - `id`, `tenant_id`, `branch_id`, `medication_id`, `batch_number` (nullable), `expiry_date` (date, nullable).
   - `quantity_received` (decimal(12,2)), `quantity_on_hand` (decimal(12,2)), `unit_cost` (decimal(12,2)), `selling_price` (decimal(12,2), nullable).
   - `status` (`active`, `depleted`, `expired`, `quarantined`), `received_at`, `created_by`, timestamps.
   - Index `(tenant_id, branch_id, medication_id, status, expiry_date)` for FEFO locking and allocation.
3. **`pharmacy_stock_movements` (append-only):**
   - `id`, `tenant_id`, `branch_id`, `medication_id`, `batch_id` (nullable if negative-stock fallback occurs), `movement_type` (`purchase_receive`, `prescription_dispense`, `direct_sale`, `adjustment_in`, `adjustment_out`, `expired_writeoff`, `return_in`).
   - `quantity_delta` (decimal(12,2)), `balance_after` (decimal(12,2)), `reference_type`, `reference_id`, `reason` (nullable), `actor_id`, `created_at`.
   - No update or delete endpoints.
4. **`pharmacy_dispense_allocations`:**
   - Links `prescription_item_id` (or `pharmacy_sale_item_id`) to `batch_id`, `quantity`, `unit_cost`, `unit_price`, and `created_at` so every dispensed unit is traceable to exact batches.

### Phase 3 Tables
5. **`pharmacy_suppliers`:**
   - `id`, `tenant_id`, `name`, `code` (nullable), `contact_name`, `phone`, `email`, `address`, `tax_number`, `status` (`active`, `archived`), `notes`, timestamps.
6. **`pharmacy_purchases` & `pharmacy_purchase_items`:**
   - Tenant sequence `tenants.pharmacy_purchase_sequence` generating `PO-000001`.
   - `pharmacy_purchases`: `tenant_id`, `branch_id`, `supplier_id`, `purchase_number`, `supplier_invoice_no`, `order_date`, `received_date`, `status` (`draft`, `ordered`, `partially_received`, `received`, `cancelled`), `subtotal`, `tax_amount`, `total`, `notes`, `created_by`, `received_by`.
   - `pharmacy_purchase_items`: `medication_id`, `ordered_quantity`, `received_quantity`, `unit_cost`, `selling_price`, `batch_number`, `expiry_date`.
   - Receiving a purchase runs under DB transaction + batch lock, creating `pharmacy_batches` and `purchase_receive` movements.
7. **`pharmacy_sales` & `pharmacy_sale_items`:**
   - Tenant sequence `tenants.pharmacy_sale_sequence` generating `PHM-000001`.
   - Supports prescription-linked dispensing charges (`prescription_id` set, `patient_id` from prescription) and direct patient pharmacy sales (`patient_id` required via `BillingCustomerResolver`; if walk-in OTC sales without patient registration are later needed, add a dedicated `walk_in` customer mode in `config/billing.php` without relaxing patient branch checks).
   - `status`: `draft`, `completed`, `cancelled`. Completed sales lock prices/allocations and cannot be edited.

---

## Dispensing & Billing Integration Rules
- **Prescription Dispensing (`PrescriptionDispensingService`):**
  - Keeps existing absolute-total idempotency (`dispensed_quantity` monotonically increases up to `quantity`).
  - Delta to deduct = `new_dispensed_quantity - previous_dispensed_quantity`.
  - When `deduct_on_dispensing` is true, `medicine_inventory` is enabled, and `prescription_item.medication_id` is present (`track_inventory = true`):
    - Lock active non-expired batches in the prescription's `branch_id` ordered by `expiry_date ASC NULLS LAST, id ASC` (FEFO).
    - Deduct delta across batches, create `pharmacy_stock_movements` (`prescription_dispense`) and `pharmacy_dispense_allocations`, and mark depleted batches as `depleted`.
    - If stock is insufficient and `allow_negative_stock` is false, throw `ValidationException` (`422`) and roll back the entire dispensing transaction.
  - Free-text prescriptions without `medication_id` still dispense cleanly without touching inventory.
- **Billing Adapter (`PharmacySaleBillingAdapter` implementing `InvoiceSource`):**
  - Registered in `config/billing.php` under `'pharmacy_sale'`.
  - Uses `BillingLock::acquire()`, enforces `billing.view` + `billing.create`, verifies `pharmacy_sale` belongs to an accessible branch and is `completed`.
  - Resolves patient via `BillingCustomerResolver`, snapshots server-computed item prices, tax (`billing.tax_rate`), and currency (`billing.currency`), and prevents duplicate invoices via `(tenant_id, source_type, source_id)`.
  - Payments and receipts reuse `POST /api/v1/billing/invoices/{id}/payments` and `GET /api/v1/billing/payments/{id}/receipt`.

---

## API & Frontend Architecture

### API Endpoints (`/api/v1/pharmacy/*`, middleware: `auth:sanctum`, `email.verified`, `platform.available`, `tenant`)
- **Phase 1:** `GET /options`, `GET /queue`, `GET /queue/{prescription}`, `POST /queue/{prescription}/dispense`, `GET /stats`.
- **Phase 2:** `GET|POST /medications`, `PUT /medications/{medication}`, `GET /medications/{medication}/batches`, `GET /batches`, `POST /batches`, `POST /batches/{batch}/adjust`, `GET /movements`, `GET /alerts`.
- **Phase 3:** `GET|POST /suppliers`, `PUT /suppliers/{supplier}`, `POST /suppliers/{supplier}/archive`, `GET|POST /purchases`, `GET|PUT /purchases/{purchase}`, `POST /purchases/{purchase}/receive`, `POST /purchases/{purchase}/cancel`, `GET|POST /sales`, `GET /sales/{sale}`, `POST /sales/{sale}/complete`, `POST /sales/{sale}/invoice`.

### Frontend (`resources/js/`)
- Replace the `ModuleAccess` placeholder in `resources/js/router/index.js` with `/app/pharmacy` nested/tabbed routes:
  - `/app/pharmacy` → Dispensing Queue (default tab)
  - `/app/pharmacy/inventory` → Medicine Inventory & Batches (`medicine_inventory`)
  - `/app/pharmacy/alerts` → Low Stock & Expiry Alerts (`stock_alerts`)
  - `/app/pharmacy/suppliers` → Suppliers (`suppliers`)
  - `/app/pharmacy/purchases` → Purchases & Receiving (`purchases`)
  - `/app/pharmacy/sales` → Pharmacy Billing / POS (`pharmacy.sales.create` + `billing`)
- Add `pharmacy_sale: 'Pharmacy'` label in `resources/js/pages/billing/Ledger.vue`.
- Keep patient/branch switch race guards (`onBeforeUnmount` cancellation / request token) consistent with `Dental` and `Billing` pages.

---

## Verification & Regression Updates
- **Existing tests to update for `dental` pharmacy enablement:**
  - `tests/Feature/BusinessModuleAccessTest.php`: include `pharmacy` in expected modules for both `clinic` and `dental`.
  - `tests/Browser/business.spec.js`: expect `Pharmacy` sidebar link for both `clinic` and `dental` (`healthcare ? 1 : 0`).
- **New test suites:**
  - Feature tests covering: clinic + dental parity, non-healthcare rejection, plan feature & permission isolation, branch scoping, FEFO batch selection & negative-stock rejection, concurrent dispensing locks, immutable movement ledger, purchase receiving -> batch creation, and `pharmacy_sale` invoice idempotency/payment.
  - Playwright browser tests covering: clinic/dental dispensing queue, inventory/batch stock-in, alerts, purchase receive, and invoice creation + ledger visibility on desktop and mobile viewports.
