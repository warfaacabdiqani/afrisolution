<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
import AppIcon from '../../components/ui/AppIcon.vue';
import FormErrors from '../../components/ui/FormErrors.vue';

const context = useClinicContextStore();
const scope = computed(() => `${context.data?.clinic.id || ''}:${context.data?.branch?.id || ''}`);

const catalog = ref([]);
const patients = ref([]);
const search = ref('');
const patientSearch = ref('');
const currency = ref('USD');
const taxRate = ref(0);
const paymentMethods = ref(['cash']);
const allowNegativeStock = ref(false);
const error = ref(null);
const busy = ref(false);
const checkingOut = ref(false);
const lastReceipt = ref(null);

const checkout = reactive({
    customer_type: 'walk_in',
    patient_id: '',
    customer_name: '',
    customer_phone: '',
    discount: 0,
    method: 'cash',
    reference: '',
    notes: '',
    pay_now: true,
    items: [],
});

let generation = 0;
let searchTimer;

async function loadCatalog() {
    const token = ++generation;
    busy.value = true;
    error.value = null;
    try {
        const [optRes, catRes] = await Promise.all([
            pharmacyService.options(),
            pharmacyService.posCatalog({ search: search.value || undefined, branch_id: context.data?.branch?.id }),
        ]);
        if (token !== generation) return;
        const opt = optRes.data.data;
        currency.value = opt.currency || 'USD';
        taxRate.value = Number(opt.billing?.tax_rate || 0);
        paymentMethods.value = opt.billing?.payment_methods?.length ? opt.billing.payment_methods : ['cash'];
        if (!paymentMethods.value.includes(checkout.method)) checkout.method = paymentMethods.value[0];
        allowNegativeStock.value = Boolean(opt.settings?.allow_negative_stock);
        catalog.value = catRes.data.data || [];
    } catch (e) {
        if (token === generation) error.value = e;
    } finally {
        if (token === generation) busy.value = false;
    }
}

function scheduleCatalog() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(loadCatalog, 220);
}

async function findPatients() {
    try {
        const res = await pharmacyService.patients({ search: patientSearch.value || undefined });
        patients.value = res.data.data || [];
    } catch { /* surfaced on checkout */ }
}

function addMed(med) {
    error.value = null;
    if (checkout.customer_type === 'walk_in' && med.is_controlled) {
        error.value = { response: { data: { message: `${med.name} is a controlled medication. Switch to Registered Patient to dispense/sell.` } } };
        return;
    }
    const existing = checkout.items.find(i => i.medication_id === med.id);
    if (existing) {
        existing.quantity = Number((Number(existing.quantity) + 1).toFixed(2));
        return;
    }
    checkout.items.push({
        medication_id: med.id,
        description: med.name,
        unit: med.unit,
        available_stock: med.branch_stock,
        is_controlled: med.is_controlled,
        quantity: 1,
        unit_price: Number(med.default_selling_price || 0),
    });
}

function addCustomLine() {
    checkout.items.push({
        medication_id: null,
        description: '',
        unit: 'unit',
        available_stock: null,
        is_controlled: false,
        quantity: 1,
        unit_price: 0,
    });
}

function clearCart() {
    checkout.items = [];
    checkout.discount = 0;
    checkout.reference = '';
    checkout.notes = '';
    error.value = null;
}

function stockBadgeClass(med) {
    if (med.branch_stock === null) return 'is-muted';
    if (med.branch_stock <= 0) return 'is-out';
    if (med.branch_stock <= 15) return 'is-low';
    return 'is-ok';
}

function medVisualKind(med) {
    const form = String(med.dosage_form || '').toLowerCase();
    if (form.includes('capsule')) return 'capsule';
    if (form.includes('inhaler') || form.includes('spray')) return 'inhaler';
    if (form.includes('syrup') || form.includes('liquid') || form.includes('solution')) return 'bottle';
    return 'tablet';
}

const subtotal = computed(() => checkout.items.reduce((sum, item) => sum + (Number(item.quantity || 0) * Number(item.unit_price || 0)), 0));
const taxable = computed(() => Math.max(0, subtotal.value - Number(checkout.discount || 0)));
const taxAmount = computed(() => Number((taxable.value * (taxRate.value / 100)).toFixed(2)));
const grandTotal = computed(() => Number((taxable.value + taxAmount.value).toFixed(2)));

async function submitCheckout() {
    if (checkingOut.value || !checkout.items.length) return;
    const key = scope.value;
    checkingOut.value = true;
    error.value = null;
    lastReceipt.value = null;
    try {
        const res = await pharmacyService.posCheckout({
            branch_id: context.data?.branch?.id,
            customer_type: checkout.customer_type,
            patient_id: checkout.customer_type === 'patient' ? Number(checkout.patient_id) : null,
            customer_name: checkout.customer_type === 'walk_in' ? (checkout.customer_name || null) : null,
            customer_phone: checkout.customer_type === 'walk_in' ? (checkout.customer_phone || null) : null,
            discount: Number(checkout.discount || 0),
            notes: checkout.notes || null,
            pay_now: Boolean(checkout.pay_now),
            method: checkout.method,
            reference: checkout.reference || null,
            items: checkout.items.map(i => ({
                medication_id: i.medication_id,
                description: i.description,
                quantity: Number(i.quantity),
                unit_price: Number(i.unit_price),
            })),
        });
        if (key !== scope.value) return;
        const { sale, invoice } = res.data.data;
        const payment = invoice.payments?.[0] || null;
        lastReceipt.value = {
            saleNumber: sale.sale_number,
            invoiceId: invoice.id,
            invoiceNumber: invoice.number,
            total: invoice.total,
            currency: invoice.currency,
            status: invoice.status,
            paymentId: payment?.id || null,
            receiptNumber: payment?.receipt?.number || null,
        };
        checkout.items = [];
        checkout.discount = 0;
        checkout.reference = '';
        checkout.notes = '';
        checkout.customer_name = '';
        checkout.customer_phone = '';
        await loadCatalog();
    } catch (e) {
        if (key === scope.value) error.value = e;
    } finally {
        if (key === scope.value) checkingOut.value = false;
    }
}

watch(scope, () => {
    ++generation;
    catalog.value = [];
    checkout.items = [];
    lastReceipt.value = null;
    if (context.allowed('pharmacy')) {
        loadCatalog();
        findPatients();
    }
}, { immediate: true });

onUnmounted(() => {
    ++generation;
    clearTimeout(searchTimer);
});
</script>

<template>
    <div class="pos-page">
        <div v-if="lastReceipt" class="clinic-trial flex flex-wrap items-center justify-between gap-3" role="status">
            <div>
                <strong>Sale {{ lastReceipt.saleNumber }} completed</strong> · Invoice {{ lastReceipt.invoiceNumber }}
                <span v-if="lastReceipt.receiptNumber"> · Receipt {{ lastReceipt.receiptNumber }}</span>
                ({{ lastReceipt.currency }} {{ Number(lastReceipt.total).toFixed(2) }} · {{ lastReceipt.status }})
            </div>
            <div class="flex gap-2">
                <RouterLink v-if="lastReceipt.paymentId" class="btn" :to="`/app/billing/payments/${lastReceipt.paymentId}/receipt`">Print Receipt</RouterLink>
                <RouterLink class="btn-secondary" :to="`/app/billing/invoices/${lastReceipt.invoiceId}`">View Invoice</RouterLink>
            </div>
        </div>

        <FormErrors :error="error" />

        <div class="pos-layout">
            <!-- Left: Counter Catalog -->
            <section class="pos-card pos-catalog-card">
                <header class="pos-card-header">
                    <div class="pos-card-title">
                        <AppIcon name="basket" :size="19" />
                        <h2>Counter Catalog</h2>
                    </div>
                    <button type="button" class="pos-custom-btn" @click="addCustomLine">+ Custom Item</button>
                </header>

                <div class="pos-card-body">
                    <form class="pos-search-bar" @submit.prevent="loadCatalog">
                        <div class="pos-search-input-wrap">
                            <AppIcon name="search" :size="16" class="pos-search-icon" />
                            <input
                                v-model="search"
                                class="pos-search-input"
                                type="search"
                                placeholder="Scan barcode, enter SKU or search medicine name..."
                                aria-label="Search POS catalog"
                                @input="scheduleCatalog"
                            />
                        </div>
                        <button class="pos-search-btn" type="submit">Search</button>
                    </form>

                    <p v-if="busy" class="pos-loading" role="status">Loading medicines…</p>
                    <div v-else class="pos-table-wrap">
                        <table class="pos-table">
                            <thead>
                                <tr>
                                    <th>Medicine</th>
                                    <th>SKU / Barcode</th>
                                    <th class="pos-col-center">Stock</th>
                                    <th>Price</th>
                                    <th class="pos-col-right">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="med in catalog" :key="med.id">
                                    <td>
                                        <div class="pos-med-cell">
                                            <span class="pos-med-avatar" :class="`kind-${medVisualKind(med)}`" aria-hidden="true">
                                                <svg v-if="medVisualKind(med) === 'capsule'" width="22" height="22" viewBox="0 0 24 24" fill="none">
                                                    <g transform="rotate(-35 12 12)">
                                                        <rect x="4" y="8" width="8" height="8" rx="4" fill="#ef4444" />
                                                        <rect x="10" y="8" width="10" height="8" rx="4" fill="#facc15" />
                                                        <rect x="4" y="8" width="16" height="8" rx="4" stroke="#d97706" stroke-opacity="0.25" />
                                                    </g>
                                                </svg>
                                                <svg v-else-if="medVisualKind(med) === 'inhaler'" width="22" height="22" viewBox="0 0 24 24" fill="none">
                                                    <path d="M9 4h6v10l4 2v4H8v-5l1-1V4Z" fill="#0284c7" />
                                                    <path d="M10 3h4v3h-4V3Z" fill="#38bdf8" />
                                                </svg>
                                                <svg v-else-if="medVisualKind(med) === 'bottle'" width="22" height="22" viewBox="0 0 24 24" fill="none">
                                                    <rect x="9" y="3" width="6" height="3" rx="1" fill="#059669" />
                                                    <rect x="7" y="7" width="10" height="14" rx="3" fill="#d1fae5" stroke="#059669" stroke-width="1.5" />
                                                </svg>
                                                <svg v-else width="22" height="22" viewBox="0 0 24 24" fill="none">
                                                    <ellipse cx="12" cy="12" rx="8" ry="6" fill="#e2e8f0" stroke="#cbd5e1" stroke-width="1.2" />
                                                    <path d="M7 12h10" stroke="#94a3b8" stroke-width="1.2" stroke-linecap="round" />
                                                </svg>
                                            </span>
                                            <div class="pos-med-info">
                                                <div class="pos-med-name-row">
                                                    <strong>{{ med.name }}</strong>
                                                    <span v-if="med.is_controlled" class="pos-rx-badge">Rx Controlled</span>
                                                </div>
                                                <div class="pos-med-meta">{{ [med.generic_name, med.strength, med.dosage_form].filter(Boolean).join(' · ') || med.unit }}</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="pos-sku-cell">{{ med.sku || med.barcode || '—' }}</td>
                                    <td class="pos-col-center">
                                        <span
                                            v-if="med.branch_stock !== null"
                                            class="pos-stock-pill"
                                            :class="stockBadgeClass(med)"
                                            :title="`${med.branch_stock} ${med.unit || ''}`.trim()"
                                        >
                                            {{ med.branch_stock }}
                                        </span>
                                        <span v-else class="pos-muted">—</span>
                                    </td>
                                    <td class="pos-price-cell">{{ currency }} {{ Number(med.default_selling_price || 0).toFixed(2) }}</td>
                                    <td class="pos-col-right">
                                        <button
                                            type="button"
                                            class="pos-add-btn"
                                            :disabled="(med.is_controlled && checkout.customer_type === 'walk_in') || (med.track_inventory && !allowNegativeStock && med.branch_stock !== null && med.branch_stock <= 0)"
                                            @click="addMed(med)"
                                        >
                                            + Add
                                        </button>
                                    </td>
                                </tr>
                                <tr v-if="!catalog.length">
                                    <td colspan="5" class="pos-empty-table">No matching active medications found.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Right: Checkout Cart -->
            <section class="pos-card pos-cart-card">
                <header class="pos-card-header">
                    <div class="pos-card-title">
                        <AppIcon name="cart" :size="19" />
                        <h2>Checkout Cart</h2>
                    </div>
                    <button
                        type="button"
                        class="pos-clear-btn"
                        :disabled="!checkout.items.length"
                        @click="clearCart"
                    >
                        <AppIcon name="trash" :size="15" />
                        <span>Clear Cart</span>
                    </button>
                </header>

                <div class="pos-cart-body">
                    <!-- Segmented Customer Type Toggle -->
                    <div class="pos-customer-switch" role="group" aria-label="Customer type">
                        <button
                            type="button"
                            class="pos-switch-btn"
                            :class="{ 'is-active': checkout.customer_type === 'walk_in' }"
                            @click="checkout.customer_type = 'walk_in'"
                        >
                            <AppIcon name="user" :size="15" />
                            <span>Walk-in Customer</span>
                        </button>
                        <button
                            type="button"
                            class="pos-switch-btn"
                            :class="{ 'is-active': checkout.customer_type === 'patient' }"
                            @click="checkout.customer_type = 'patient'"
                        >
                            <AppIcon name="idCard" :size="15" />
                            <span>Registered Patient</span>
                        </button>
                    </div>

                    <!-- Customer Inputs -->
                    <div v-if="checkout.customer_type === 'walk_in'" class="pos-two-col">
                        <label class="pos-field">
                            <span>Customer name (optional)</span>
                            <input v-model.trim="checkout.customer_name" placeholder="Walk-in Customer" maxlength="150" />
                        </label>
                        <label class="pos-field">
                            <span>Phone (optional)</span>
                            <input v-model.trim="checkout.customer_phone" placeholder="+252..." maxlength="40" />
                        </label>
                    </div>

                    <div v-else class="pos-patient-picker">
                        <div class="pos-patient-search">
                            <input v-model="patientSearch" class="pos-input" placeholder="Search patient name, ID or phone..." />
                            <button type="button" class="pos-find-btn" @click="findPatients">Find</button>
                        </div>
                        <label class="pos-field">
                            <span>Select Patient *</span>
                            <select v-model="checkout.patient_id" required>
                                <option value="">Choose patient</option>
                                <option v-for="p in patients" :key="p.id" :value="p.id">{{ p.full_name }} ({{ p.patient_number }})</option>
                            </select>
                        </label>
                    </div>

                    <!-- Cart Items -->
                    <div class="pos-cart-items">
                        <div v-if="!checkout.items.length" class="pos-empty-alert">
                            <AppIcon name="info" :size="17" />
                            <span>Cart is empty. Add medicines from the catalog.</span>
                        </div>
                        <div v-for="(item, idx) in checkout.items" :key="idx" class="pos-cart-item">
                            <div class="pos-cart-item-top">
                                <input v-if="!item.medication_id" v-model.trim="item.description" class="pos-input flex-1" placeholder="Item description *" required />
                                <strong v-else class="pos-cart-item-name">{{ item.description }}</strong>
                                <button type="button" class="pos-remove-item" aria-label="Remove item" @click="checkout.items.splice(idx, 1)">×</button>
                            </div>
                            <div class="pos-cart-item-metrics">
                                <label class="pos-field">
                                    <span>Qty</span>
                                    <input v-model.number="item.quantity" type="number" step="0.01" min="0.01" required />
                                </label>
                                <label class="pos-field">
                                    <span>Price</span>
                                    <input v-model.number="item.unit_price" type="number" step="0.01" min="0" required />
                                </label>
                                <div class="pos-line-total">{{ currency }} {{ (Number(item.quantity || 0) * Number(item.unit_price || 0)).toFixed(2) }}</div>
                            </div>
                        </div>
                    </div>

                    <!-- Payment Controls -->
                    <div class="pos-two-col">
                        <label class="pos-field">
                            <span>Discount ({{ currency }})</span>
                            <input v-model.number="checkout.discount" type="number" step="0.01" min="0" />
                        </label>
                        <label class="pos-field">
                            <span>Payment method</span>
                            <select v-model="checkout.method">
                                <option v-for="m in paymentMethods" :key="m" :value="m">{{ m.replace('_', ' ') }}</option>
                            </select>
                        </label>
                        <label class="pos-field">
                            <span>Reference (optional)</span>
                            <input v-model.trim="checkout.reference" placeholder="Enter reference..." maxlength="100" />
                        </label>
                        <label class="pos-check-field">
                            <input v-model="checkout.pay_now" type="checkbox" />
                            <span>Record payment &amp; receipt now</span>
                        </label>
                    </div>

                    <!-- Totals Summary -->
                    <dl class="pos-summary-box">
                        <div class="pos-summary-row">
                            <dt>Subtotal</dt>
                            <dd>{{ currency }} {{ subtotal.toFixed(2) }}</dd>
                        </div>
                        <div class="pos-summary-row">
                            <dt>Discount</dt>
                            <dd>- {{ currency }} {{ Number(checkout.discount || 0).toFixed(2) }}</dd>
                        </div>
                        <div class="pos-summary-row">
                            <dt>Tax ({{ taxRate }}%)</dt>
                            <dd>{{ currency }} {{ taxAmount.toFixed(2) }}</dd>
                        </div>
                        <div class="pos-summary-total">
                            <dt>Total</dt>
                            <dd>{{ currency }} {{ grandTotal.toFixed(2) }}</dd>
                        </div>
                    </dl>

                    <!-- Primary Submit Button -->
                    <button
                        type="button"
                        class="pos-submit-btn"
                        :disabled="checkingOut || !checkout.items.length || (checkout.customer_type === 'patient' && !checkout.patient_id)"
                        @click="submitCheckout"
                    >
                        <AppIcon name="payment" :size="18" />
                        <span>{{ checkingOut ? 'Processing…' : (checkout.pay_now ? `Complete & Pay ${currency} ${grandTotal.toFixed(2)}` : `Complete & Issue Invoice ${currency} ${grandTotal.toFixed(2)}`) }}</span>
                    </button>
                </div>
            </section>
        </div>
    </div>
</template>

<style scoped>
.pos-page {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.pos-layout {
    display: grid;
    grid-template-columns: minmax(0, 1.42fr) minmax(0, 1fr);
    gap: 20px;
    align-items: start;
}

.pos-card {
    background: #ffffff;
    border: 1px solid #d5e5dd;
    border-radius: 16px;
    box-shadow: 0 6px 24px -6px rgba(6, 78, 59, 0.09);
    overflow: hidden;
    min-width: 0;
}

.pos-card-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 13px 18px;
    background: linear-gradient(90deg, #065f46 0%, #057a55 100%);
    color: #ffffff;
}

.pos-card-title {
    display: flex;
    align-items: center;
    gap: 9px;
}

.pos-card-title h2 {
    font-size: 15.5px;
    font-weight: 700;
    letter-spacing: -0.01em;
    color: #ffffff;
}

.pos-custom-btn {
    padding: 6px 14px;
    border-radius: 9999px;
    background: #ffffff;
    color: #065f46;
    font-size: 12.5px;
    font-weight: 700;
    border: 0;
    box-shadow: 0 2px 6px rgba(2, 44, 34, 0.14);
    transition: background 0.15s ease, transform 0.15s ease;
}

.pos-custom-btn:hover {
    background: #ecfdf5;
    transform: translateY(-1px);
}

.pos-clear-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 10px;
    border-radius: 9999px;
    color: #d1fae5;
    font-size: 12.5px;
    font-weight: 600;
    transition: background 0.15s ease, color 0.15s ease;
}

.pos-clear-btn:hover:not(:disabled) {
    background: rgba(255, 255, 255, 0.14);
    color: #ffffff;
}

.pos-clear-btn:disabled {
    opacity: 0.55;
    cursor: default;
}

.pos-card-body {
    padding: 14px 18px 18px;
    display: flex;
    flex-direction: column;
    gap: 14px;
}

/* Search Bar */
.pos-search-bar {
    display: flex;
    gap: 10px;
    align-items: center;
}

.pos-search-input-wrap {
    position: relative;
    flex: 1;
    min-width: 0;
}

.pos-search-icon {
    position: absolute;
    left: 13px;
    top: 50%;
    transform: translateY(-50%);
    color: #789589;
    pointer-events: none;
}

.pos-search-input {
    width: 100%;
    height: 40px;
    padding: 0 14px 0 38px;
    border-radius: 10px;
    border: 1px solid #d5e5dd;
    background: #f8fbf9;
    color: #0f241d;
    font-size: 13px;
    outline: none;
    transition: border-color 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
}

.pos-search-input:focus {
    background: #ffffff;
    border-color: #10b981;
    box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.14);
}

.pos-search-btn {
    height: 40px;
    padding: 0 18px;
    border-radius: 10px;
    background: #057a55;
    color: #ffffff;
    font-size: 13px;
    font-weight: 600;
    flex-shrink: 0;
    transition: background 0.15s ease;
}

.pos-search-btn:hover {
    background: #046c4e;
}

.pos-loading {
    padding: 20px 8px;
    font-size: 13px;
    color: #5c7c70;
}

/* Catalog Table */
.pos-table-wrap {
    overflow-x: auto;
    margin: 0 -18px -18px;
}

.pos-table {
    width: 100%;
    min-width: 580px;
    border-collapse: collapse;
    text-align: left;
    font-size: 13px;
}

.pos-table thead th {
    background: #f8fbf9;
    border-top: 1px solid #e7f1ec;
    border-bottom: 1px solid #e1ece6;
    padding: 11px 14px;
    font-size: 12px;
    font-weight: 700;
    color: #1e3a2f;
    white-space: nowrap;
}

.pos-table thead th:first-child {
    padding-left: 18px;
}

.pos-table thead th:last-child {
    padding-right: 18px;
}

.pos-table tbody tr {
    border-top: 1px solid #edf4f0;
    transition: background 0.12s ease;
}

.pos-table tbody tr:hover {
    background: #f7fcfa;
}

.pos-table tbody td {
    padding: 11px 14px;
    vertical-align: middle;
}

.pos-table tbody td:first-child {
    padding-left: 18px;
}

.pos-table tbody td:last-child {
    padding-right: 18px;
}

.pos-col-center {
    text-align: center;
}

.pos-col-right {
    text-align: right;
}

.pos-med-cell {
    display: flex;
    align-items: center;
    gap: 11px;
    min-width: 210px;
}

.pos-med-avatar {
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    border-radius: 10px;
    background: #f4f8f6;
    flex-shrink: 0;
}

.pos-med-info {
    min-width: 0;
}

.pos-med-name-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}

.pos-med-name-row strong {
    font-size: 13.5px;
    font-weight: 700;
    color: #0f241d;
}

.pos-rx-badge {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 9999px;
    background: #ffe4e6;
    color: #be123c;
    font-size: 10.5px;
    font-weight: 700;
}

.pos-med-meta {
    margin-top: 2px;
    font-size: 11.5px;
    color: #6b877c;
}

.pos-sku-cell {
    font-size: 12px;
    color: #4b6a5e;
    white-space: nowrap;
}

.pos-stock-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 36px;
    padding: 3px 10px;
    border-radius: 9999px;
    font-size: 12px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}

.pos-stock-pill.is-ok {
    background: #dcfce7;
    color: #065f46;
}

.pos-stock-pill.is-low {
    background: #fef3c7;
    color: #b45309;
}

.pos-stock-pill.is-out {
    background: #ffe4e6;
    color: #be123c;
}

.pos-muted {
    color: #94a3b8;
}

.pos-price-cell {
    font-size: 13px;
    font-weight: 700;
    color: #0f241d;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

.pos-add-btn {
    padding: 5px 14px;
    border-radius: 9999px;
    border: 1.5px solid #10b981;
    background: #ffffff;
    color: #057a55;
    font-size: 12.5px;
    font-weight: 700;
    white-space: nowrap;
    transition: background 0.15s ease, color 0.15s ease, border-color 0.15s ease;
}

.pos-add-btn:hover:not(:disabled) {
    background: #057a55;
    border-color: #057a55;
    color: #ffffff;
}

.pos-add-btn:disabled {
    opacity: 0.42;
    cursor: not-allowed;
    border-color: #cbd5e1;
    color: #94a3b8;
}

.pos-empty-table {
    padding: 28px 18px;
    text-align: center;
    color: #6b877c;
}

/* Right Cart Card */
.pos-cart-body {
    padding: 16px 18px 18px;
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.pos-customer-switch {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 4px;
    padding: 4px;
    border-radius: 9999px;
    background: #f1f6f3;
    border: 1px solid #dce9e2;
}

.pos-switch-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    padding: 8px 12px;
    border-radius: 9999px;
    font-size: 12.5px;
    font-weight: 600;
    color: #37574c;
    transition: background 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
}

.pos-switch-btn.is-active {
    background: #064e3b;
    color: #ffffff;
    box-shadow: 0 3px 8px rgba(6, 78, 59, 0.24);
}

.pos-two-col {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}

.pos-field {
    display: flex;
    flex-direction: column;
    gap: 5px;
    min-width: 0;
}

.pos-field > span {
    font-size: 12px;
    font-weight: 600;
    color: #1e3a2f;
}

.pos-field input,
.pos-field select,
.pos-input {
    width: 100%;
    height: 38px;
    padding: 0 12px;
    border-radius: 10px;
    border: 1px solid #d5e5dd;
    background: #f8fbf9;
    color: #0f241d;
    font-size: 13px;
    outline: none;
    transition: border-color 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
}

.pos-field input:focus,
.pos-field select:focus,
.pos-input:focus {
    background: #ffffff;
    border-color: #10b981;
    box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.14);
}

.pos-patient-picker {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.pos-patient-search {
    display: flex;
    gap: 8px;
}

.pos-find-btn {
    height: 38px;
    padding: 0 14px;
    border-radius: 10px;
    border: 1px solid #d5e5dd;
    background: #ffffff;
    color: #065f46;
    font-size: 13px;
    font-weight: 600;
}

.pos-find-btn:hover {
    background: #ecfdf5;
    border-color: #10b981;
}

.pos-check-field {
    display: flex;
    align-items: center;
    gap: 8px;
    align-self: end;
    height: 38px;
    font-size: 12.5px;
    font-weight: 600;
    color: #1e3a2f;
    cursor: pointer;
}

.pos-check-field input {
    width: 16px;
    height: 16px;
    accent-color: #057a55;
    border-radius: 4px;
    flex-shrink: 0;
}

.pos-cart-items {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.pos-empty-alert {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 11px 14px;
    border-radius: 10px;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    color: #1e40af;
    font-size: 12.5px;
    font-weight: 500;
}

.pos-empty-alert svg {
    color: #2563eb;
    flex-shrink: 0;
}

.pos-cart-item {
    border: 1px solid #dce9e2;
    border-radius: 12px;
    background: #f9fcfa;
    padding: 12px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.pos-cart-item-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.pos-cart-item-name {
    font-size: 13.5px;
    font-weight: 700;
    color: #0f241d;
}

.pos-remove-item {
    width: 28px;
    height: 28px;
    display: grid;
    place-items: center;
    border-radius: 8px;
    border: 1px solid #dce9e2;
    background: #ffffff;
    color: #64748b;
    font-size: 16px;
    line-height: 1;
}

.pos-remove-item:hover {
    border-color: #fda4af;
    background: #fff1f2;
    color: #be123c;
}

.pos-cart-item-metrics {
    display: grid;
    grid-template-columns: 1fr 1fr auto;
    gap: 10px;
    align-items: end;
}

.pos-line-total {
    font-size: 13.5px;
    font-weight: 700;
    color: #065f46;
    padding-bottom: 9px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

/* Summary Box */
.pos-summary-box {
    background: #f3f7f5;
    border: 1px solid #e1ece6;
    border-radius: 12px;
    padding: 13px 15px;
    display: flex;
    flex-direction: column;
    gap: 7px;
    font-size: 13px;
    color: #37574c;
}

.pos-summary-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.pos-summary-row dd {
    font-weight: 600;
    color: #0f241d;
    font-variant-numeric: tabular-nums;
}

.pos-summary-total {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-top: 1px solid #d5e5dd;
    margin-top: 3px;
    padding-top: 9px;
}

.pos-summary-total dt {
    font-size: 15px;
    font-weight: 700;
    color: #0a241b;
}

.pos-summary-total dd {
    font-size: 17px;
    font-weight: 800;
    color: #057a55;
    font-variant-numeric: tabular-nums;
}

/* Submit CTA */
.pos-submit-btn {
    width: 100%;
    height: 46px;
    border-radius: 12px;
    background: linear-gradient(135deg, #0b7a53, #056142);
    color: #ffffff;
    font-size: 14px;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    box-shadow: 0 6px 16px -4px rgba(5, 122, 85, 0.4);
    transition: transform 0.15s ease, box-shadow 0.15s ease, filter 0.15s ease;
}

.pos-submit-btn:hover:not(:disabled) {
    filter: brightness(1.04);
    transform: translateY(-1px);
    box-shadow: 0 8px 20px -4px rgba(5, 122, 85, 0.48);
}

.pos-submit-btn:disabled {
    opacity: 0.55;
    cursor: not-allowed;
    box-shadow: none;
}

@media (max-width: 1120px) {
    .pos-layout {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 600px) {
    .pos-two-col {
        grid-template-columns: 1fr;
    }

    .pos-check-field {
        height: auto;
        padding-top: 4px;
    }

    .pos-search-bar {
        flex-direction: column;
        align-items: stretch;
    }

    .pos-search-btn {
        width: 100%;
    }
}
</style>
