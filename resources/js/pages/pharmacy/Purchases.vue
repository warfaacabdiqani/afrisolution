<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
import FormErrors from '../../components/ui/FormErrors.vue';

const context = useClinicContextStore();
const scope = computed(() => `${context.data?.clinic.id || ''}:${context.data?.branch?.id || ''}`);

const rows = ref(null);
const suppliers = ref([]);
const medications = ref([]);
const currency = ref('USD');
const search = ref('');
const status = ref('');
const error = ref(null);
const modalError = ref(null);
const notice = ref('');
const busy = ref(false);
const saving = ref(false);

const createModal = ref(false);
const poForm = reactive({ supplier_id: '', supplier_invoice_no: '', order_date: '', tax_amount: 0, notes: '', items: [] });

const receiveTarget = ref(null);
const receiveForm = reactive({ received_date: '', supplier_invoice_no: '', items: [] });

let generation = 0;

async function load(page = 1) {
    const token = ++generation;
    busy.value = true;
    error.value = null;
    try {
        const branchId = context.data?.branch?.id;
        const [optRes, poRes, supRes, medRes] = await Promise.all([
            pharmacyService.options(),
            pharmacyService.purchases({ search: search.value || undefined, status: status.value || undefined, branch_id: branchId, page }),
            context.data?.features?.suppliers ? pharmacyService.suppliers({ status: 'active', per_page: 100 }) : Promise.resolve({ data: { data: { data: [] } } }),
            context.data?.features?.medicine_inventory ? pharmacyService.medications({ active: 1, branch_id: branchId, per_page: 100 }) : Promise.resolve({ data: { data: { data: [] } } }),
        ]);
        if (token !== generation) return;
        currency.value = optRes.data.data.currency || 'USD';
        poForm.order_date = optRes.data.data.today || '';
        receiveForm.received_date = optRes.data.data.today || '';
        rows.value = poRes.data.data;
        suppliers.value = supRes.data.data.data || [];
        medications.value = medRes.data.data.data || [];
    } catch (e) {
        if (token === generation) error.value = e;
    } finally {
        if (token === generation) busy.value = false;
    }
}

function addLine() {
    poForm.items.push({ medication_id: '', ordered_quantity: 1, unit_cost: 0, selling_price: '' });
}

function onSelectMed(line) {
    const med = medications.value.find(m => m.id === Number(line.medication_id));
    if (med) {
        line.unit_cost = Number(med.default_cost_price || 0);
        line.selling_price = med.default_selling_price ?? '';
    }
}

function openCreate() {
    modalError.value = null;
    poForm.supplier_id = '';
    poForm.supplier_invoice_no = '';
    poForm.tax_amount = 0;
    poForm.notes = '';
    poForm.items = [{ medication_id: '', ordered_quantity: 1, unit_cost: 0, selling_price: '' }];
    createModal.value = true;
}

async function savePurchase() {
    if (saving.value) return;
    saving.value = true;
    modalError.value = null;
    try {
        await pharmacyService.savePurchase(null, {
            branch_id: context.data?.branch?.id,
            supplier_id: Number(poForm.supplier_id),
            supplier_invoice_no: poForm.supplier_invoice_no || null,
            order_date: poForm.order_date,
            status: 'ordered',
            tax_amount: Number(poForm.tax_amount || 0),
            notes: poForm.notes || null,
            items: poForm.items.map(i => ({
                medication_id: Number(i.medication_id),
                ordered_quantity: Number(i.ordered_quantity),
                unit_cost: Number(i.unit_cost),
                selling_price: i.selling_price === '' ? null : Number(i.selling_price),
            })),
        });
        createModal.value = false;
        notice.value = 'Purchase order created.';
        await load();
    } catch (e) {
        modalError.value = e;
    } finally {
        saving.value = false;
    }
}

function openReceive(po) {
    modalError.value = null;
    receiveTarget.value = po;
    receiveForm.supplier_invoice_no = po.supplier_invoice_no || '';
    receiveForm.items = po.items
        .filter(i => Number(i.ordered_quantity) > Number(i.received_quantity))
        .map(i => ({
            id: i.id,
            name: i.medication?.name,
            remaining: Number(i.ordered_quantity) - Number(i.received_quantity),
            receive_quantity: Number(i.ordered_quantity) - Number(i.received_quantity),
            batch_number: i.batch_number || '',
            expiry_date: i.expiry_date?.slice(0, 10) || '',
            selling_price: i.selling_price ?? '',
        }));
}

async function submitReceive() {
    if (!receiveTarget.value || saving.value) return;
    saving.value = true;
    modalError.value = null;
    try {
        await pharmacyService.receivePurchase(receiveTarget.value.id, {
            received_date: receiveForm.received_date,
            supplier_invoice_no: receiveForm.supplier_invoice_no || null,
            items: receiveForm.items.map(i => ({
                id: i.id,
                receive_quantity: Number(i.receive_quantity),
                batch_number: i.batch_number || null,
                expiry_date: i.expiry_date || null,
                selling_price: i.selling_price === '' ? null : Number(i.selling_price),
            })),
        });
        receiveTarget.value = null;
        notice.value = 'Stock received into branch batches.';
        await load();
    } catch (e) {
        modalError.value = e;
    } finally {
        saving.value = false;
    }
}

async function cancelPo(po) {
    error.value = null;
    try {
        await pharmacyService.cancelPurchase(po.id);
        notice.value = `Cancelled ${po.purchase_number}.`;
        await load();
    } catch (e) {
        error.value = e;
    }
}

watch(scope, () => {
    ++generation;
    rows.value = null;
    if (context.allowed('pharmacy')) load(1);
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
                <input v-model="search" class="filter-input" type="search" placeholder="Search PO number, invoice, or supplier..." />
                <select v-model="status" class="compact-select" @change="load(1)">
                    <option value="">All statuses</option>
                    <option value="ordered">Ordered</option>
                    <option value="partially_received">Partially Received</option>
                    <option value="received">Received</option>
                    <option value="cancelled">Cancelled</option>
                </select>
                <button class="btn-secondary" type="submit">Filter</button>
            </form>
            <button v-if="context.can('pharmacy.purchases.manage')" class="btn self-center" type="button" @click="openCreate()">+ New Purchase Order</button>
        </div>

        <FormErrors :error="error" />

        <section class="clinic-panel overflow-x-auto">
            <p v-if="busy" class="p-6" role="status">Loading purchases…</p>
            <table v-else-if="rows" class="w-full text-left text-sm">
                <thead>
                    <tr><th class="p-4">PO #</th><th class="p-4">Supplier</th><th class="p-4">Date</th><th class="p-4">Total</th><th class="p-4">Status</th><th class="p-4">Actions</th></tr>
                </thead>
                <tbody>
                    <tr v-for="po in rows.data" :key="po.id" class="border-t border-slate-200">
                        <td class="p-4 font-semibold">{{ po.purchase_number }}<div class="text-xs font-normal text-slate-500">{{ po.supplier_invoice_no || '—' }}</div></td>
                        <td class="p-4">{{ po.supplier?.name }}</td>
                        <td class="p-4">{{ po.order_date?.slice(0, 10) }}</td>
                        <td class="p-4">{{ currency }} {{ Number(po.total).toFixed(2) }}</td>
                        <td class="p-4 capitalize">{{ po.status.replace('_', ' ') }}</td>
                        <td class="p-4">
                            <div class="flex gap-2">
                                <button v-if="context.can('pharmacy.purchases.manage') && ['draft', 'ordered', 'partially_received'].includes(po.status)" class="btn" type="button" @click="openReceive(po)">Receive Stock</button>
                                <button v-if="context.can('pharmacy.purchases.manage') && ['draft', 'ordered'].includes(po.status)" class="btn-secondary" type="button" @click="cancelPo(po)">Cancel</button>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="!rows.data.length"><td colspan="6" class="p-6 text-slate-500">No purchase orders in this branch yet.</td></tr>
                </tbody>
            </table>
        </section>

        <!-- New PO Modal -->
        <div v-if="createModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <section class="clinic-panel w-full max-w-3xl p-6 max-h-[90vh] overflow-y-auto" role="dialog" aria-modal="true">
                <h2 class="text-lg font-bold mb-4">New Purchase Order</h2>
                <FormErrors :error="modalError" />
                <form class="space-y-4" @submit.prevent="savePurchase">
                    <div class="form-grid">
                        <label class="field">Supplier *
                            <select v-model="poForm.supplier_id" required>
                                <option value="">Select supplier</option>
                                <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </label>
                        <label class="field">Order date *<input v-model="poForm.order_date" type="date" required /></label>
                        <label class="field">Supplier invoice #<input v-model.trim="poForm.supplier_invoice_no" maxlength="80" /></label>
                        <label class="field">Tax amount<input v-model="poForm.tax_amount" type="number" step="0.01" min="0" /></label>
                    </div>
                    <div class="space-y-2">
                        <div class="flex items-center justify-between">
                            <h3 class="font-semibold text-sm">Order Items</h3>
                            <button type="button" class="btn-secondary" @click="addLine">+ Add Item</button>
                        </div>
                        <div v-for="(line, idx) in poForm.items" :key="idx" class="grid grid-cols-1 md:grid-cols-5 gap-2 items-end border border-slate-200 rounded-lg p-3">
                            <label class="field md:col-span-2">Medication *
                                <select v-model="line.medication_id" required @change="onSelectMed(line)">
                                    <option value="">Select medicine</option>
                                    <option v-for="m in medications" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </select>
                            </label>
                            <label class="field">Qty *<input v-model="line.ordered_quantity" type="number" step="0.01" min="0.01" required /></label>
                            <label class="field">Unit cost *<input v-model="line.unit_cost" type="number" step="0.01" min="0" required /></label>
                            <button type="button" class="btn-secondary" :disabled="poForm.items.length <= 1" @click="poForm.items.splice(idx, 1)">Remove</button>
                        </div>
                    </div>
                    <div class="flex justify-end gap-2 pt-3">
                        <button type="button" class="btn-secondary" :disabled="saving" @click="createModal = false">Cancel</button>
                        <button type="submit" class="btn" :disabled="saving">{{ saving ? 'Saving…' : 'Create Purchase Order' }}</button>
                    </div>
                </form>
            </section>
        </div>

        <!-- Receive Stock Modal -->
        <div v-if="receiveTarget" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <section class="clinic-panel w-full max-w-3xl p-6 max-h-[90vh] overflow-y-auto" role="dialog" aria-modal="true">
                <h2 class="text-lg font-bold mb-2">Receive {{ receiveTarget.purchase_number }}</h2>
                <FormErrors :error="modalError" />
                <form class="space-y-4" @submit.prevent="submitReceive">
                    <div class="form-grid">
                        <label class="field">Received date *<input v-model="receiveForm.received_date" type="date" required /></label>
                        <label class="field">Supplier invoice #<input v-model.trim="receiveForm.supplier_invoice_no" maxlength="80" /></label>
                    </div>
                    <div v-for="item in receiveForm.items" :key="item.id" class="grid grid-cols-1 md:grid-cols-4 gap-2 border border-slate-200 rounded-lg p-3">
                        <div class="md:col-span-4 font-semibold text-sm">{{ item.name }} (Remaining: {{ item.remaining }})</div>
                        <label class="field">Receive qty *<input v-model="item.receive_quantity" type="number" step="0.01" min="0.01" :max="item.remaining" required /></label>
                        <label class="field">Batch #<input v-model.trim="item.batch_number" maxlength="80" /></label>
                        <label class="field">Expiry date<input v-model="item.expiry_date" type="date" /></label>
                        <label class="field">Selling price<input v-model="item.selling_price" type="number" step="0.01" min="0" /></label>
                    </div>
                    <div class="flex justify-end gap-2 pt-3">
                        <button type="button" class="btn-secondary" :disabled="saving" @click="receiveTarget = null">Cancel</button>
                        <button type="submit" class="btn" :disabled="saving">{{ saving ? 'Receiving…' : 'Confirm Stock Receipt' }}</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
</template>
