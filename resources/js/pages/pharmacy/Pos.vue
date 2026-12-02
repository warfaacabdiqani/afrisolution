<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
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
    <div class="space-y-4">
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

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <!-- Left: Medicine / Barcode Search -->
            <section class="clinic-panel lg:col-span-7 p-4 space-y-4">
                <div class="flex flex-wrap gap-2 items-center justify-between">
                    <h2 class="font-bold text-base">Counter Catalog</h2>
                    <button type="button" class="btn-secondary" @click="addCustomLine">+ Custom Item</button>
                </div>
                <form class="flex gap-2" @submit.prevent="loadCatalog">
                    <input v-model="search" class="filter-input flex-1" type="search" placeholder="Scan barcode, enter SKU or search medicine name..." aria-label="Search POS catalog" @input="scheduleCatalog" />
                    <button class="btn-secondary" type="submit">Search</button>
                </form>

                <p v-if="busy" class="text-sm text-slate-500" role="status">Loading medicines…</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr>
                                <th class="p-3">Medicine</th>
                                <th class="p-3">SKU / Barcode</th>
                                <th class="p-3">Stock</th>
                                <th class="p-3">Price</th>
                                <th class="p-3"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="med in catalog" :key="med.id" class="border-t border-slate-200">
                                <td class="p-3">
                                    <strong>{{ med.name }}</strong>
                                    <span v-if="med.is_controlled" class="ml-2 rounded bg-rose-100 px-1.5 py-0.5 text-xs font-semibold text-rose-700">Rx Controlled</span>
                                    <div class="text-xs text-slate-500">{{ [med.generic_name, med.strength, med.dosage_form].filter(Boolean).join(' · ') }}</div>
                                </td>
                                <td class="p-3 text-xs text-slate-600">{{ med.sku || med.barcode || '—' }}</td>
                                <td class="p-3">
                                    <span v-if="med.branch_stock !== null" :class="med.branch_stock <= 0 ? 'text-rose-700 font-semibold' : ''">{{ med.branch_stock }} {{ med.unit }}</span>
                                    <span v-else class="text-slate-400">—</span>
                                </td>
                                <td class="p-3 font-semibold">{{ currency }} {{ Number(med.default_selling_price || 0).toFixed(2) }}</td>
                                <td class="p-3 text-right">
                                    <button
                                        type="button"
                                        class="btn-secondary"
                                        :disabled="(med.is_controlled && checkout.customer_type === 'walk_in') || (med.track_inventory && !allowNegativeStock && med.branch_stock !== null && med.branch_stock <= 0)"
                                        @click="addMed(med)"
                                    >
                                        + Add
                                    </button>
                                </td>
                            </tr>
                            <tr v-if="!catalog.length">
                                <td colspan="5" class="p-6 text-slate-500">No matching active medications found.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Right: Customer, Cart & Payment -->
            <section class="clinic-panel lg:col-span-5 p-4 space-y-4">
                <h2 class="font-bold text-base">Checkout Cart</h2>

                <div class="flex gap-2">
                    <button type="button" :class="checkout.customer_type === 'walk_in' ? 'btn' : 'btn-secondary'" @click="checkout.customer_type = 'walk_in'">Walk-in Customer</button>
                    <button type="button" :class="checkout.customer_type === 'patient' ? 'btn' : 'btn-secondary'" @click="checkout.customer_type = 'patient'">Registered Patient</button>
                </div>

                <div v-if="checkout.customer_type === 'walk_in'" class="form-grid">
                    <label class="field">Customer name (optional)<input v-model.trim="checkout.customer_name" placeholder="Walk-in Customer" maxlength="150" /></label>
                    <label class="field">Phone (optional)<input v-model.trim="checkout.customer_phone" placeholder="+252..." maxlength="40" /></label>
                </div>

                <div v-else class="space-y-2">
                    <div class="flex gap-2">
                        <input v-model="patientSearch" class="filter-input flex-1" placeholder="Search patient name, ID or phone..." />
                        <button type="button" class="btn-secondary" @click="findPatients">Find</button>
                    </div>
                    <label class="field">Select Patient *
                        <select v-model="checkout.patient_id" required>
                            <option value="">Choose patient</option>
                            <option v-for="p in patients" :key="p.id" :value="p.id">{{ p.full_name }} ({{ p.patient_number }})</option>
                        </select>
                    </label>
                </div>

                <div class="space-y-2 border-t border-slate-200 pt-3">
                    <p v-if="!checkout.items.length" class="text-sm text-slate-500">Cart is empty. Add medicines from the catalog.</p>
                    <div v-for="(item, idx) in checkout.items" :key="idx" class="rounded-lg border border-slate-200 p-3 space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <input v-if="!item.medication_id" v-model.trim="item.description" class="filter-input flex-1" placeholder="Item description *" required />
                            <strong v-else class="text-sm">{{ item.description }}</strong>
                            <button type="button" class="btn-secondary" @click="checkout.items.splice(idx, 1)">×</button>
                        </div>
                        <div class="grid grid-cols-3 gap-2 items-end">
                            <label class="field">Qty<input v-model.number="item.quantity" type="number" step="0.01" min="0.01" required /></label>
                            <label class="field">Price<input v-model.number="item.unit_price" type="number" step="0.01" min="0" required /></label>
                            <div class="text-right font-semibold text-sm pb-2">{{ currency }} {{ (Number(item.quantity || 0) * Number(item.unit_price || 0)).toFixed(2) }}</div>
                        </div>
                    </div>
                </div>

                <div class="border-t border-slate-200 pt-3 space-y-3">
                    <div class="form-grid">
                        <label class="field">Discount ({{ currency }})<input v-model.number="checkout.discount" type="number" step="0.01" min="0" /></label>
                        <label class="field">Payment method
                            <select v-model="checkout.method">
                                <option v-for="m in paymentMethods" :key="m" :value="m">{{ m.replace('_', ' ') }}</option>
                            </select>
                        </label>
                        <label class="field">Reference (optional)<input v-model.trim="checkout.reference" maxlength="100" /></label>
                        <label class="toggle-row self-end"><input v-model="checkout.pay_now" type="checkbox" /> Record payment &amp; receipt now</label>
                    </div>

                    <dl class="text-sm space-y-1 bg-slate-50 rounded-lg p-3">
                        <div class="flex justify-between"><dt>Subtotal</dt><dd>{{ currency }} {{ subtotal.toFixed(2) }}</dd></div>
                        <div class="flex justify-between"><dt>Discount</dt><dd>- {{ currency }} {{ Number(checkout.discount || 0).toFixed(2) }}</dd></div>
                        <div class="flex justify-between"><dt>Tax ({{ taxRate }}%)</dt><dd>{{ currency }} {{ taxAmount.toFixed(2) }}</dd></div>
                        <div class="flex justify-between font-bold text-base border-t border-slate-200 pt-1"><dt>Total</dt><dd>{{ currency }} {{ grandTotal.toFixed(2) }}</dd></div>
                    </dl>

                    <button
                        type="button"
                        class="btn w-full"
                        :disabled="checkingOut || !checkout.items.length || (checkout.customer_type === 'patient' && !checkout.patient_id)"
                        @click="submitCheckout"
                    >
                        {{ checkingOut ? 'Processing…' : (checkout.pay_now ? `Complete & Pay ${currency} ${grandTotal.toFixed(2)}` : `Complete & Issue Invoice ${currency} ${grandTotal.toFixed(2)}`) }}
                    </button>
                </div>
            </section>
        </div>
    </div>
</template>
