<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
import FormErrors from '../../components/ui/FormErrors.vue';

const context = useClinicContextStore();
const route = useRoute();
const router = useRouter();
const scope = computed(() => `${context.data?.clinic.id || ''}:${context.data?.branch?.id || ''}`);

const rows = ref(null);
const medications = ref([]);
const patientResults = ref([]);
const patientSearch = ref('');
const currency = ref('USD');
const search = ref('');
const error = ref(null);
const modalError = ref(null);
const notice = ref('');
const busy = ref(false);
const saving = ref(false);

const createModal = ref(false);
const saleForm = reactive({
    customer_type: 'patient', patient_id: '', customer_name: '', customer_phone: '', prescription_id: null, patient_label: '', discount: 0, notes: '', complete: true, items: [],
});

let generation = 0;
let consumedPrescriptionId = null;

async function load(page = 1) {
    const token = ++generation;
    busy.value = true;
    error.value = null;
    try {
        const branchId = context.data?.branch?.id;
        const [optRes, salesRes, medRes] = await Promise.all([
            pharmacyService.options(),
            pharmacyService.sales({ search: search.value || undefined, branch_id: branchId, page }),
            context.data?.features?.medicine_inventory ? pharmacyService.medications({ active: 1, branch_id: branchId, per_page: 100 }) : Promise.resolve({ data: { data: { data: [] } } }),
        ]);
        if (token !== generation) return;
        currency.value = optRes.data.data.currency || 'USD';
        rows.value = salesRes.data.data;
        medications.value = medRes.data.data.data || [];
    } catch (e) {
        if (token === generation) error.value = e;
    } finally {
        if (token === generation) busy.value = false;
    }
}

async function searchPatients() {
    try {
        const res = await pharmacyService.patients({ search: patientSearch.value || undefined });
        patientResults.value = res.data.data || [];
    } catch { /* handled on submit */ }
}

function addLine() {
    saleForm.items.push({ medication_id: '', prescription_item_id: null, description: '', quantity: 1, unit_price: 0 });
}

function onSelectMed(line) {
    const med = medications.value.find(m => m.id === Number(line.medication_id));
    if (med) {
        line.description = med.name;
        line.unit_price = Number(med.default_selling_price || 0);
    }
}

async function openNewSale(prescriptionId = null) {
    modalError.value = null;
    saleForm.customer_type = 'patient';
    saleForm.patient_id = '';
    saleForm.customer_name = '';
    saleForm.customer_phone = '';
    saleForm.prescription_id = prescriptionId;
    saleForm.patient_label = '';
    saleForm.discount = 0;
    saleForm.notes = '';
    saleForm.complete = true;
    saleForm.items = [];
    if (prescriptionId) {
        try {
            const rx = (await pharmacyService.queueShow(prescriptionId)).data.data;
            saleForm.patient_id = rx.patient.id;
            saleForm.patient_label = `${rx.patient.full_name} (${rx.patient.patient_number}) · ${rx.prescription_number}`;
            saleForm.items = rx.items.map(i => ({
                medication_id: i.medication_id || '',
                prescription_item_id: i.id,
                description: i.medication_name,
                quantity: Number(i.dispensed_quantity || i.quantity || 1),
                unit_price: Number(i.default_selling_price || 0),
            }));
        } catch (e) {
            error.value = e;
            return;
        }
    } else {
        addLine();
        await searchPatients();
    }
    createModal.value = true;
}

async function saveSale() {
    if (saving.value) return;
    saving.value = true;
    modalError.value = null;
    try {
        await pharmacyService.createSale({
            branch_id: context.data?.branch?.id,
            customer_type: saleForm.prescription_id ? 'patient' : saleForm.customer_type,
            patient_id: saleForm.prescription_id || saleForm.customer_type === 'walk_in' ? undefined : Number(saleForm.patient_id),
            customer_name: !saleForm.prescription_id && saleForm.customer_type === 'walk_in' ? (saleForm.customer_name || null) : undefined,
            customer_phone: !saleForm.prescription_id && saleForm.customer_type === 'walk_in' ? (saleForm.customer_phone || null) : undefined,
            prescription_id: saleForm.prescription_id || undefined,
            discount: Number(saleForm.discount || 0),
            notes: saleForm.notes || null,
            complete: Boolean(saleForm.complete),
            items: saleForm.items.map(i => ({
                medication_id: i.medication_id ? Number(i.medication_id) : null,
                prescription_item_id: i.prescription_item_id || null,
                description: i.description,
                quantity: Number(i.quantity),
                unit_price: Number(i.unit_price),
            })),
        });
        createModal.value = false;
        notice.value = 'Pharmacy sale saved.';
        await load();
    } catch (e) {
        modalError.value = e;
    } finally {
        saving.value = false;
    }
}

async function completeSale(sale) {
    error.value = null;
    try {
        await pharmacyService.completeSale(sale.id);
        notice.value = `Completed ${sale.sale_number}.`;
        await load();
    } catch (e) {
        error.value = e;
    }
}

async function issueInvoice(sale) {
    error.value = null;
    try {
        const res = await pharmacyService.invoiceSale(sale.id);
        notice.value = `Invoice ${res.data.data.number} ready.`;
        await load();
    } catch (e) {
        error.value = e;
    }
}

watch(scope, () => {
    ++generation;
    rows.value = null;
    if (context.allowed('pharmacy')) {
        load(1);
        const rxId = route.query.prescription_id ? Number(route.query.prescription_id) : null;
        if (rxId && rxId !== consumedPrescriptionId && context.can('pharmacy.sales.create')) {
            consumedPrescriptionId = rxId;
            window.history.replaceState({}, '', '/app/pharmacy/sales');
            openNewSale(rxId);
        }
    }
}, { immediate: true });

onUnmounted(() => { ++generation; });
</script>

<template>
    <div>
        <p v-if="notice" class="clinic-trial mb-4" role="status">
            {{ notice }}
            <button type="button" class="ml-auto" aria-label="Dismiss notification" @click="notice = ''">×</button>
        </p>

        <div class="flex flex-wrap justify-between gap-3 mb-4">
            <form class="clinic-panel patient-filters flex-1" @submit.prevent="load(1)">
                <input v-model="search" class="filter-input" type="search" placeholder="Search sale number or patient..." />
                <button class="btn-secondary" type="submit">Filter</button>
            </form>
            <button v-if="context.can('pharmacy.sales.create')" class="btn self-center" type="button" @click="openNewSale()">+ New Pharmacy Sale</button>
        </div>

        <FormErrors :error="error" />

        <section class="clinic-panel overflow-x-auto">
            <p v-if="busy" class="p-6" role="status">Loading pharmacy sales…</p>
            <table v-else-if="rows" class="w-full text-left text-sm">
                <thead>
                    <tr><th class="p-4">Sale #</th><th class="p-4">Customer</th><th class="p-4">Prescription</th><th class="p-4">Total</th><th class="p-4">Status</th><th class="p-4">Invoice</th><th class="p-4">Actions</th></tr>
                </thead>
                <tbody>
                    <tr v-for="sale in rows.data" :key="sale.id" class="border-t border-slate-200">
                        <td class="p-4 font-semibold">{{ sale.sale_number }}<div class="text-xs font-normal text-slate-500">{{ sale.sale_date?.slice(0, 10) }}</div></td>
                        <td class="p-4">{{ sale.patient?.full_name || sale.customer_name || 'Walk-in Customer' }}<div v-if="sale.customer_type === 'walk_in'" class="text-xs text-slate-500">Walk-in{{ sale.customer_phone ? ` · ${sale.customer_phone}` : '' }}</div></td>
                        <td class="p-4">{{ sale.prescription?.prescription_number || 'Direct Sale' }}</td>
                        <td class="p-4 font-semibold">{{ sale.currency }} {{ Number(sale.total).toFixed(2) }}</td>
                        <td class="p-4 capitalize">{{ sale.status }}</td>
                        <td class="p-4">
                            <RouterLink v-if="sale.invoice" class="text-emerald-700 font-semibold" :to="`/app/billing/invoices/${sale.invoice.id}`">{{ sale.invoice.number }} ({{ sale.invoice.status }})</RouterLink>
                            <span v-else>—</span>
                        </td>
                        <td class="p-4">
                            <div class="flex flex-wrap gap-2">
                                <button v-if="sale.status === 'draft' && context.can('pharmacy.sales.create')" class="btn" type="button" @click="completeSale(sale)">Complete</button>
                                <button v-if="sale.status === 'completed' && !sale.invoice && context.can('pharmacy.sales.create') && context.can('billing.create')" class="btn" type="button" @click="issueInvoice(sale)">Create Invoice</button>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="!rows.data.length"><td colspan="7" class="p-6 text-slate-500">No pharmacy sales recorded in this branch yet.</td></tr>
                </tbody>
            </table>
        </section>

        <div v-if="createModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <section class="clinic-panel w-full max-w-3xl p-6 max-h-[90vh] overflow-y-auto" role="dialog" aria-modal="true">
                <h2 class="text-lg font-bold mb-4">{{ saleForm.prescription_id ? 'Bill Prescription' : 'New Pharmacy Sale' }}</h2>
                <FormErrors :error="modalError" />
                <form class="space-y-4" @submit.prevent="saveSale">
                    <div v-if="saleForm.prescription_id" class="rounded-lg bg-slate-50 p-3 text-sm font-semibold">{{ saleForm.patient_label }}</div>
                    <template v-else>
                        <div class="flex gap-2">
                            <button type="button" :class="saleForm.customer_type === 'patient' ? 'btn' : 'btn-secondary'" @click="saleForm.customer_type = 'patient'">Registered Patient</button>
                            <button type="button" :class="saleForm.customer_type === 'walk_in' ? 'btn' : 'btn-secondary'" @click="saleForm.customer_type = 'walk_in'">Walk-in Customer</button>
                        </div>
                        <div v-if="saleForm.customer_type === 'walk_in'" class="form-grid">
                            <label class="field">Customer name (optional)<input v-model.trim="saleForm.customer_name" placeholder="Walk-in Customer" maxlength="150" /></label>
                            <label class="field">Phone (optional)<input v-model.trim="saleForm.customer_phone" maxlength="40" /></label>
                        </div>
                        <div v-else class="form-grid">
                            <label class="field">Search patient
                                <div class="flex gap-2">
                                    <input v-model="patientSearch" placeholder="Name, ID or phone" />
                                    <button type="button" class="btn-secondary" @click="searchPatients">Find</button>
                                </div>
                            </label>
                            <label class="field">Patient *
                                <select v-model="saleForm.patient_id" required>
                                    <option value="">Select patient</option>
                                    <option v-for="p in patientResults" :key="p.id" :value="p.id">{{ p.full_name }} ({{ p.patient_number }})</option>
                                </select>
                            </label>
                        </div>
                    </template>
                    <div class="space-y-2">
                        <div class="flex items-center justify-between">
                            <h3 class="font-semibold text-sm">Items</h3>
                            <button type="button" class="btn-secondary" @click="addLine">+ Add Line</button>
                        </div>
                        <div v-for="(line, idx) in saleForm.items" :key="idx" class="grid grid-cols-1 md:grid-cols-5 gap-2 items-end border border-slate-200 rounded-lg p-3">
                            <label class="field">Catalog item
                                <select v-model="line.medication_id" @change="onSelectMed(line)">
                                    <option value="">Custom / manual</option>
                                    <option v-for="m in medications" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </select>
                            </label>
                            <label class="field">Description *<input v-model.trim="line.description" required maxlength="255" /></label>
                            <label class="field">Qty *<input v-model="line.quantity" type="number" step="0.01" min="0.01" required /></label>
                            <label class="field">Unit price ({{ currency }}) *<input v-model="line.unit_price" type="number" step="0.01" min="0" required /></label>
                            <button type="button" class="btn-secondary" :disabled="saleForm.items.length <= 1" @click="saleForm.items.splice(idx, 1)">Remove</button>
                        </div>
                    </div>
                    <div class="form-grid">
                        <label class="field">Discount ({{ currency }})<input v-model="saleForm.discount" type="number" step="0.01" min="0" /></label>
                        <label class="toggle-row self-end"><input v-model="saleForm.complete" type="checkbox" /> Complete immediately (deducts stock)</label>
                    </div>
                    <div class="flex justify-end gap-2 pt-3">
                        <button type="button" class="btn-secondary" :disabled="saving" @click="createModal = false">Cancel</button>
                        <button type="submit" class="btn" :disabled="saving">{{ saving ? 'Saving…' : 'Save Sale' }}</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
</template>
