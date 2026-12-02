# Pharmacy Module (Clinic & Dental) Implementation Plan

> **For agentic workers:** Use superpowers:executing-plans. Track steps below.

**Goal:** Deliver the unified Pharmacy module for both `clinic` and `dental` business types across Dispensing Queue, FEFO Inventory/Batches/Alerts, and Suppliers/Purchases/Billing.
**Architecture:** Tenant- and branch-isolated Pharmacy domain tables and services integrated with `ClinicAccessService`, `ClinicSettingsService`, `PrescriptionDispensingService`, and `BillingService` (`InvoiceSource`).
**Tech Stack:** Laravel 12, SQLite-compatible migrations, Vue 3, Pinia, PHPUnit, Playwright.
**Spec:** `docs/superpowers/specs/2026-12-02-pharmacy-clinic-dental-design.md`

---

## Global Constraints
- Shared healthcare-only module: enabled for `clinic` and `dental`; blocked (`403 BUSINESS_MODULE_UNAVAILABLE`) for `beauty-salon` and `stadium`.
- Tenant and branch isolation on every query, batch lock, movement, purchase, and sale.
- No hard deletion of stock movements, dispensing allocations, received purchases, or completed sales.
- All stock changes happen inside `DB::transaction()` with row locks (`lockForUpdate()`).
- Billing totals, taxes, and currency are always resolved server-side via `BillingService` + `PharmacySaleBillingAdapter`.

## Review Focus
- Cross-tenant or unauthorized-branch medication, batch, supplier, purchase, or prescription IDs must never expose or mutate records.
- Dispensing retries (identical `dispensed_quantity`) must remain idempotent and never double-deduct stock.
- FEFO allocation must skip expired/quarantined batches and honor `allow_negative_stock`, `require_batch`, and `require_expiry`.
- Plan feature gates (`pharmacy`, `medicine_inventory`, `stock_alerts`, `suppliers`, `purchases`, `billing`) and granular permissions must stay strictly separated.
- Frontend context/branch switches must clear stale data and discard out-of-order responses.

---

## Phase 1: Business-Type Alignment, Permissions & Dispensing Queue (MVP)

### Task 1.1: Enable `dental` pharmacy & register permissions
Files:
- `config/business_types.php` (enable `'pharmacy' => true` and `'pharmacy'` in `navigation_profile` for `dental`)
- `config/clinic.php` (add `pharmacy_permissions` and assign defaults to `pharmacist`)
- `app/Http/Requests/MemberRequest.php` (allow `pharmacy_permissions` in custom member overrides)
- `tests/Feature/BusinessModuleAccessTest.php` (update `dental` expected module list)
- `tests/Browser/business.spec.js` (update `Pharmacy` nav expectation for `dental`)

Steps:
- [ ] Update `BusinessModuleAccessTest` first and confirm failure while `dental` has `pharmacy => false`.
- [ ] Update `config/business_types.php`, `config/clinic.php`, and `MemberRequest.php`.
- [ ] Run `php artisan test --compact --filter=BusinessModuleAccessTest`.

### Task 1.2: Pharmacy access service & Dispensing Queue API
Files:
- `app/Services/PharmacyAccessService.php`
- `app/Services/PharmacyQueueService.php`
- `app/Http/Controllers/PharmacyQueueController.php`
- `routes/api.php` (`/api/v1/pharmacy/options`, `/queue`, `/queue/{prescription}`, `/queue/{prescription}/dispense`, `/stats`)
- `tests/Feature/PharmacyQueueTest.php`

Steps:
- [ ] Write failing feature tests for `clinic` & `dental` queue access, non-healthcare `403`, feature/permission denials, branch isolation, search/status filters, and dispensing transitions.
- [ ] Implement `PharmacyAccessService`, `PharmacyQueueService` (delegating dispensing state updates to `PrescriptionDispensingService`), and `PharmacyQueueController`.
- [ ] Run `php artisan test --compact --filter=PharmacyQueueTest`.

### Task 1.3: Pharmacy shell & Dispensing Queue UI
Files:
- `resources/js/services/pharmacy.js`
- `resources/js/stores/pharmacy.js`
- `resources/js/pages/pharmacy/Layout.vue` (tab navigation gated by `features` and `permissions`)
- `resources/js/pages/pharmacy/Queue.vue` (queue table, status/search filters, dispense drawer/modal with item quantity inputs and print link)
- `resources/js/router/index.js` (replace `ModuleAccess` placeholder at `/app/pharmacy` with Pharmacy routes)
- `tests/Browser/pharmacy.spec.js`

Steps:
- [ ] Build `pharmacy.js`, `Layout.vue`, `Queue.vue`, and wire `/app/pharmacy` routes in `router/index.js`.
- [ ] Verify doctors/dentists can send prescriptions to Pharmacy and pharmacists can dispense partial/full quantities from the queue.

---

## Phase 2: Medicine Inventory, Batches (FEFO) & Stock Alerts

### Task 2.1: Inventory, Batches & Stock Movements schema + models
Files:
- `database/migrations/*_create_pharmacy_inventory.php` (`medications` extensions, `pharmacy_batches`, `pharmacy_stock_movements`, `pharmacy_dispense_allocations`)
- `app/Models/Medication.php`
- `app/Models/PharmacyBatch.php`
- `app/Models/PharmacyStockMovement.php`
- `app/Models/PharmacyDispenseAllocation.php`

Steps:
- [ ] Create SQLite- & MySQL-compatible migration with composite `(tenant_id, ...)` foreign keys and FEFO index.
- [ ] Add Eloquent models and tenant/branch relationships.

### Task 2.2: FEFO Inventory Service & Dispensing Hook
Files:
- `app/Services/PharmacyInventoryService.php`
- `app/Services/PrescriptionDispensingService.php` (deduct delta via `PharmacyInventoryService` when `deduct_on_dispensing` & `medicine_inventory` are active)
- `app/Http/Controllers/PharmacyInventoryController.php`
- `app/Http/Requests/PharmacyInventoryRequest.php`
- `routes/api.php` (`/medications`, `/batches`, `/batches/{batch}/adjust`, `/movements`, `/alerts`)
- `tests/Feature/PharmacyInventoryTest.php`

Steps:
- [ ] Write failing feature tests covering FEFO ordering, multi-batch split deduction, expired batch skipping, `allow_negative_stock=false` rollback, `require_batch`/`require_expiry` settings, idempotent dispense retries, and low-stock/near-expiry alerts.
- [ ] Implement `PharmacyInventoryService` with `lockForUpdate()`, update `PrescriptionDispensingService`, and wire controller/routes.
- [ ] Run `php artisan test --compact --filter=PharmacyInventoryTest` and `--filter=PrescriptionManagementTest`.

### Task 2.3: Inventory, Batches & Alerts UI
Files:
- `resources/js/pages/pharmacy/Inventory.vue` (catalog pricing/reorder levels, branch stock summary, add batch modal, adjust stock modal, movement history drawer)
- `resources/js/pages/pharmacy/Alerts.vue` (low-stock and near-expiry tables using `clinic_settings.pharmacy` thresholds)
- `resources/js/pages/pharmacy/Queue.vue` (display branch stock availability and batch deduction warnings per prescribed item)

Steps:
- [ ] Implement `Inventory.vue`, `Alerts.vue`, and stock visibility in `Queue.vue`.
- [ ] Enforce feature gates (`medicine_inventory`, `stock_alerts`) and permission gates (`pharmacy.inventory.manage`, `pharmacy.batches.adjust`).

---

## Phase 3: Suppliers, Purchases (Stock-In) & Pharmacy Billing

### Task 3.1: Suppliers & Purchases schema, services & API
Files:
- `database/migrations/*_create_pharmacy_operations.php` (`tenants.pharmacy_purchase_sequence`, `tenants.pharmacy_sale_sequence`, `pharmacy_suppliers`, `pharmacy_purchases`, `pharmacy_purchase_items`, `pharmacy_sales`, `pharmacy_sale_items`)
- `app/Models/PharmacySupplier.php`, `PharmacyPurchase.php`, `PharmacyPurchaseItem.php`, `PharmacySale.php`, `PharmacySaleItem.php`
- `app/Services/PharmacyProcurementService.php`
- `app/Http/Controllers/PharmacyProcurementController.php`
- `routes/api.php` (`/suppliers`, `/purchases`, `/purchases/{purchase}/receive`, `/purchases/{purchase}/cancel`)
- `tests/Feature/PharmacyProcurementTest.php`

Steps:
- [ ] Write failing feature tests for supplier CRUD/archive, purchase draft/ordered/received lifecycle, batch creation + `purchase_receive` movements on receive, and `require_batch`/`require_expiry` enforcement.
- [ ] Implement procurement service, controller, and routes.
- [ ] Run `php artisan test --compact --filter=PharmacyProcurementTest`.

### Task 3.2: Pharmacy Sales & Billing Adapter
Files:
- `app/Services/PharmacySaleService.php`
- `app/Services/Billing/PharmacySaleBillingAdapter.php`
- `app/Http/Controllers/PharmacySaleController.php`
- `config/billing.php` (register `'pharmacy_sale' => PharmacySaleBillingAdapter::class`)
- `routes/api.php` (`/sales`, `/sales/{sale}/complete`, `/sales/{sale}/invoice`)
- `tests/Feature/PharmacyBillingTest.php`

Steps:
- [ ] Write failing feature tests for prescription-linked & direct patient sales, FEFO stock deduction on completion, `PharmacySaleBillingAdapter` server-side pricing/tax/currency snapshots, duplicate invoice idempotency, and payments/receipts via `/api/v1/billing/invoices/{id}/payments`.
- [ ] Implement `PharmacySaleService`, `PharmacySaleBillingAdapter`, and `PharmacySaleController`.
- [ ] Run `php artisan test --compact --filter=PharmacyBillingTest`.

### Task 3.3: Suppliers, Purchases & Sales UI + Full Regression
Files:
- `resources/js/pages/pharmacy/Suppliers.vue`
- `resources/js/pages/pharmacy/Purchases.vue`
- `resources/js/pages/pharmacy/Sales.vue`
- `resources/js/pages/billing/Ledger.vue` (add `pharmacy_sale: 'Pharmacy'` source label)
- `tests/Browser/pharmacy.spec.js`
- `docs/pharmacy-module.md`

Steps:
- [ ] Implement `Suppliers.vue`, `Purchases.vue`, `Sales.vue`, and `Ledger.vue` label update.
- [ ] Expand `tests/Browser/pharmacy.spec.js` to cover clinic & dental prescription -> pharmacy queue -> batch deduction -> purchase receive -> invoice & payment ledger flow (desktop & mobile).
- [ ] Run full regression suite:
  - `C:/php84/php.exe artisan test --compact`
  - `npm run build`
  - `npx playwright test tests/Browser/pharmacy.spec.js tests/Browser/business.spec.js tests/Browser/z_prescriptions.spec.js`
  - `git diff --check`
- [ ] Update documentation in `docs/pharmacy-module.md`.
