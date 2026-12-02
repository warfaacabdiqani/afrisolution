# Pharmacy Module (Clinic & Dental)

The unified Pharmacy module serves both **Healthcare / Clinic** (`clinic`) and **Dental Clinic** (`dental`) business types with branch-scoped dispensing, FEFO inventory/batch control, stock alerts, suppliers, purchases, and shared billing integration.

## Files Created

- Migration: `database/migrations/2026_12_02_100000_create_pharmacy_module.php`, `database/migrations/2026_12_02_110000_add_walk_in_pos_to_pharmacy_sales.php`
- Models: `app/Models/PharmacyBatch.php`, `PharmacyStockMovement.php`, `PharmacyDispenseAllocation.php`, `PharmacySupplier.php`, `PharmacyPurchase.php`, `PharmacyPurchaseItem.php`, `PharmacySale.php`, `PharmacySaleItem.php`
- Services: `app/Services/PharmacyAccessService.php`, `PharmacyQueueService.php`, `PharmacyInventoryService.php`, `PharmacyProcurementService.php`, `PharmacySaleService.php`, `app/Services/Billing/PharmacySaleBillingAdapter.php`
- Controllers: `app/Http/Controllers/PharmacyQueueController.php`, `PharmacyInventoryController.php`, `PharmacyProcurementController.php`, `PharmacySaleController.php`
- Frontend: `resources/js/services/pharmacy.js`, `resources/js/pages/pharmacy/{Layout,Queue,Pos,Inventory,Alerts,Suppliers,Purchases,Sales}.vue`
- Tests: `tests/Feature/PharmacyModuleTest.php`, `tests/Browser/pharmacy.spec.js`
- Spec & Plan: `docs/superpowers/specs/2026-12-02-pharmacy-clinic-dental-design.md`, `docs/superpowers/plans/2026-12-02-pharmacy-clinic-dental.md`

## Files Modified

- `config/business_types.php`: enabled `'pharmacy' => true` and `'pharmacy'` navigation item under `Operations` for `dental`.
- `config/clinic.php`, `app/Http/Requests/MemberRequest.php`, `app/Http/Controllers/ClinicStaffController.php`, `resources/js/pages/staff/Index.vue`: added `pharmacy_permissions` and updated `pharmacist` role defaults.
- `config/billing.php`, `resources/js/pages/billing/Ledger.vue`: registered `'pharmacy_sale'` billing source adapter and ledger label.
- `app/Models/Medication.php`, `app/Services/PrescriptionDispensingService.php`: extended medication inventory metadata and hooked transactional FEFO deduction into dispensing.
- `routes/api.php`, `resources/js/router/index.js`: wired `/api/v1/pharmacy/*` endpoints and `/app/pharmacy/*` workspace routes.
- `tests/Feature/BusinessModuleAccessTest.php`, `tests/Browser/business.spec.js`: updated `dental` module/navigation assertions to include `pharmacy`.

## API Endpoints (`/api/v1/pharmacy`)

- **Queue & Context:** `GET /options`, `GET /stats`, `GET /patients`, `GET /queue`, `GET /queue/{prescription}`, `POST /queue/{prescription}/dispense`
- **Inventory & Alerts:** `GET|POST /medications`, `PUT /medications/{medication}`, `GET|POST /batches`, `POST /batches/{batch}/adjust`, `GET /movements`, `GET /alerts`
- **Suppliers & Purchases:** `GET|POST /suppliers`, `PUT /suppliers/{supplier}`, `POST /suppliers/{supplier}/archive`, `GET|POST /purchases`, `GET|PUT /purchases/{purchase}`, `POST /purchases/{purchase}/receive`, `POST /purchases/{purchase}/cancel`
- **Sales, Walk-in POS & Billing:** `GET /pos/catalog`, `POST /pos/checkout`, `GET|POST /sales`, `GET /sales/{sale}`, `POST /sales/{sale}/complete`, `POST /sales/{sale}/cancel`, `POST /sales/{sale}/invoice`
