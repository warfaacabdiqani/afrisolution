<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
import FormErrors from '../../components/ui/FormErrors.vue';

const context = useClinicContextStore();
const scope = computed(() => `${context.data?.clinic.id || ''}:${context.data?.branch?.id || ''}`);

const section = ref('medications');
const search = ref('');
const currency = ref('USD');
const medications = ref(null);
const batches = ref(null);
const movements = ref(null);
const error = ref(null);
const modalError = ref(null);
const notice = ref('');
const busy = ref(false);
const saving = ref(false);

const medModal = ref(false);
const medForm = reactive({
    id: null, name: '', generic_name: '', strength: '', dosage_form: '', sku: '', barcode: '',
    category: '', unit: 'unit', reorder_level: '', default_cost_price: '', default_selling_price: '',
    track_inventory: true, is_controlled: false, active: true,
});

const batchModal = ref(false);
const batchForm = reactive({
    medication_id: '', batch_number: '', expiry_date: '', quantity: '', unit_cost: '', selling_price: '', reason: '',
});

const adjustBatch = ref(null);
const adjustForm = reactive({ movement_type: 'adjustment_in', quantity: '', reason: '' });

let generation = 0;

async function load(page = 1) {
    const token = ++generation;
    busy.value = true;
    error.value = null;
    try {
        const branchId = context.data?.branch?.id;
        const [optRes, dataRes] = await Promise.all([
            pharmacyService.options(),
            section.value === 'medications'
                ? pharmacyService.medications({ search: search.value || undefined, branch_id: branchId, page })
                : section.value === 'batches'
                    ? pharmacyService.batches({ search: search.value || undefined, branch_id: branchId, page })
                    : pharmacyService.movements({ branch_id: branchId, page }),
        ]);
        if (token !== generation) return;
        currency.value = optRes.data.data.currency || 'USD';
        if (section.value === 'medications') medications.value = dataRes.data.data;
        else if (section.value === 'batches') batches.value = dataRes.data.data;
        else movements.value = dataRes.data.data;
    } catch (e) {
        if (token === generation) error.value = e;
    } finally {
        if (token === generation) busy.value = false;
    }
}

function openMed(row = null) {
    modalError.value = null;
    Object.assign(medForm, {
        id: null, name: '', generic_name: '', strength: '', dosage_form: '', sku: '', barcode: '',
        category: '', unit: 'unit', reorder_level: '', default_cost_price: '', default_selling_price: '',
        track_inventory: true, is_controlled: false, active: true,
    }, row || {});
    medModal.value = true;
}

async function saveMed() {
    if (saving.value) return;
    saving.value = true;
    modalError.value = null;
    try {
        await pharmacyService.saveMedication(medForm.id, {
            name: medForm.name,
            generic_name: medForm.generic_name || null,
            strength: medForm.strength || null,
            dosage_form: medForm.dosage_form || null,
            sku: medForm.sku || null,
            barcode: medForm.barcode || null,
            category: medForm.category || null,
            unit: medForm.unit || 'unit',
            reorder_level: medForm.reorder_level === '' ? null : Number(medForm.reorder_level),
            default_cost_price: medForm.default_cost_price === '' ? null : Number(medForm.default_cost_price),
            default_selling_price: medForm.default_selling_price === '' ? null : Number(medForm.default_selling_price),
            track_inventory: Boolean(medForm.track_inventory),
            is_controlled: Boolean(medForm.is_controlled),
            active: Boolean(medForm.active),
        });
        medModal.value = false;
        notice.value = medForm.id ? 'Medication updated.' : 'Medication added to catalog.';
        await load();
    } catch (e) {
        modalError.value = e;
    } finally {
        saving.value = false;
    }
}

function openAddBatch(medId = '') {
    modalError.value = null;
    Object.assign(batchForm, { medication_id: medId, batch_number: '', expiry_date: '', quantity: '', unit_cost: '', selling_price: '', reason: '' });
    batchModal.value = true;
}

async function saveBatch() {
    if (saving.value) return;
    saving.value = true;
    modalError.value = null;
    try {
        await pharmacyService.storeBatch({
            branch_id: context.data?.branch?.id,
            medication_id: Number(batchForm.medication_id),
            batch_number: batchForm.batch_number || null,
            expiry_date: batchForm.expiry_date || null,
            quantity: Number(batchForm.quantity),
            unit_cost: batchForm.unit_cost === '' ? null : Number(batchForm.unit_cost),
            selling_price: batchForm.selling_price === '' ? null : Number(batchForm.selling_price),
            reason: batchForm.reason || null,
        });
        batchModal.value = false;
        notice.value = 'Batch stock added.';
        await load();
    } catch (e) {
        modalError.value = e;
    } finally {
        saving.value = false;
    }
}

function openAdjust(batch) {
    modalError.value = null;
    adjustBatch.value = batch;
    Object.assign(adjustForm, { movement_type: 'adjustment_out', quantity: '', reason: '' });
}

async function submitAdjust() {
    if (!adjustBatch.value || saving.value) return;
    saving.value = true;
    modalError.value = null;
    try {
        await pharmacyService.adjustBatch(adjustBatch.value.id, {
            movement_type: adjustForm.movement_type,
            quantity: adjustForm.movement_type === 'quarantine' ? null : Number(adjustForm.quantity),
            reason: adjustForm.reason,
        });
        adjustBatch.value = null;
        notice.value = 'Batch stock adjusted.';
        await load();
    } catch (e) {
        modalError.value = e;
    } finally {
        saving.value = false;
    }
}

function switchSection(next) {
    section.value = next;
    load(1);
}

watch(scope, () => {
    ++generation;
    medications.value = null;
    batches.value = null;
    movements.value = null;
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

        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <div class="flex flex-wrap gap-2">
                <button type="button" :class="section === 'medications' ? 'btn' : 'btn-secondary'" @click="switchSection('medications')">Medicine Catalog</button>
                <button type="button" :class="section === 'batches' ? 'btn' : 'btn-secondary'" @click="switchSection('batches')">Batches (FEFO)</button>
                <button type="button" :class="section === 'movements' ? 'btn' : 'btn-secondary'" @click="switchSection('movements')">Stock Ledger</button>
            </div>
            <div class="flex flex-wrap gap-2">
                <button v-if="context.can('pharmacy.inventory.manage')" type="button" class="btn-secondary" @click="openAddBatch()">+ Add Batch Stock</button>
                <button v-if="context.can('pharmacy.inventory.manage')" type="button" class="btn" @click="openMed()">+ Add Medicine</button>
            </div>
        </div>

        <form v-if="section !== 'movements'" class="clinic-panel patient-filters mb-5" @submit.prevent="load(1)">
            <input v-model="search" class="filter-input" type="search" placeholder="Search medicine, generic, SKU, barcode or batch..." />
            <button class="btn-secondary" type="submit">Search</button>
        </form>

        <FormErrors :error="error" />

        <section class="clinic-panel overflow-x-auto">
            <p v-if="busy" class="p-6" role="status">Loading pharmacy inventory…</p>

            <template v-else-if="section === 'medications' && medications">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr>
                            <th class="p-4">Medicine</th>
                            <th class="p-4">SKU / Unit</th>
                            <th class="p-4">Branch Stock</th>
                            <th class="p-4">Selling Price</th>
                            <th class="p-4">Nearest Expiry</th>
                            <th class="p-4">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="med in medications.data" :key="med.id" class="border-t border-slate-200">
                            <td class="p-4">
                                <strong>{{ med.name }}</strong>
                                <div class="text-xs text-slate-500">{{ [med.generic_name, med.strength, med.dosage_form].filter(Boolean).join(' · ') || 'No specs' }}</div>
                            </td>
                            <td class="p-4">{{ med.sku || '—' }} / {{ med.unit }}</td>
                            <td class="p-4">
                                <span :class="med.low_stock ? 'font-bold text-rose-700' : 'font-semibold'">{{ med.branch_stock }}</span>
                                <span class="text-xs text-slate-500"> (Min {{ med.effective_reorder_level }})</span>
                            </td>
                            <td class="p-4">{{ med.default_selling_price !== null ? `${currency} ${Number(med.default_selling_price).toFixed(2)}` : '—' }}</td>
                            <td class="p-4">{{ med.nearest_expiry || '—' }}</td>
                            <td class="p-4">
                                <div class="flex flex-wrap gap-2">
                                    <button v-if="context.can('pharmacy.inventory.manage')" class="btn-secondary" type="button" @click="openMed(med)">Edit</button>
                                    <button v-if="context.can('pharmacy.inventory.manage')" class="btn-secondary" type="button" @click="openAddBatch(med.id)">+ Batch</button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!medications.data.length"><td colspan="6" class="p-6 text-slate-500">No medications found.</td></tr>
                    </tbody>
                </table>
            </template>

            <template v-else-if="section === 'batches' && batches">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr>
                            <th class="p-4">Medicine</th>
                            <th class="p-4">Batch</th>
                            <th class="p-4">Expiry</th>
                            <th class="p-4">On Hand</th>
                            <th class="p-4">Cost / Price</th>
                            <th class="p-4">Status</th>
                            <th class="p-4">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="b in batches.data" :key="b.id" class="border-t border-slate-200">
                            <td class="p-4 font-semibold">{{ b.medication?.name }}</td>
                            <td class="p-4">{{ b.batch_number || 'No batch' }}</td>
                            <td class="p-4">{{ b.expiry_date?.slice(0, 10) || '—' }}</td>
                            <td class="p-4 font-semibold">{{ b.quantity_on_hand }} / {{ b.quantity_received }}</td>
                            <td class="p-4">{{ currency }} {{ Number(b.unit_cost).toFixed(2) }} / {{ b.selling_price !== null ? Number(b.selling_price).toFixed(2) : '—' }}</td>
                            <td class="p-4 capitalize">{{ b.status }}</td>
                            <td class="p-4">
                                <button v-if="context.can('pharmacy.batches.adjust')" class="btn-secondary" type="button" @click="openAdjust(b)">Adjust</button>
                            </td>
                        </tr>
                        <tr v-if="!batches.data.length"><td colspan="7" class="p-6 text-slate-500">No batches recorded in this branch.</td></tr>
                    </tbody>
                </table>
            </template>

            <template v-else-if="section === 'movements' && movements">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr>
                            <th class="p-4">Date</th>
                            <th class="p-4">Medicine</th>
                            <th class="p-4">Batch</th>
                            <th class="p-4">Type</th>
                            <th class="p-4">Delta</th>
                            <th class="p-4">Balance After</th>
                            <th class="p-4">Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="m in movements.data" :key="m.id" class="border-t border-slate-200">
                            <td class="p-4">{{ m.created_at?.slice(0, 16).replace('T', ' ') }}</td>
                            <td class="p-4 font-semibold">{{ m.medication?.name }}</td>
                            <td class="p-4">{{ m.batch?.batch_number || '—' }}</td>
                            <td class="p-4 capitalize">{{ m.movement_type.replace('_', ' ') }}</td>
                            <td class="p-4" :class="Number(m.quantity_delta) < 0 ? 'text-rose-700' : 'text-emerald-700'">{{ m.quantity_delta }}</td>
                            <td class="p-4">{{ m.balance_after }}</td>
                            <td class="p-4">{{ m.reason || '—' }}</td>
                        </tr>
                        <tr v-if="!movements.data.length"><td colspan="7" class="p-6 text-slate-500">No stock movements yet.</td></tr>
                    </tbody>
                </table>
            </template>
        </section>

        <!-- Medicine Modal -->
        <div v-if="medModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <section class="clinic-panel w-full max-w-2xl p-6 max-h-[90vh] overflow-y-auto" role="dialog" aria-modal="true">
                <h2 class="text-lg font-bold mb-4">{{ medForm.id ? 'Edit Medicine' : 'New Medicine' }}</h2>
                <FormErrors :error="modalError" />
                <form class="form-grid" @submit.prevent="saveMed">
                    <label class="field">Name *<input v-model.trim="medForm.name" required maxlength="255" /></label>
                    <label class="field">Generic name<input v-model.trim="medForm.generic_name" maxlength="255" /></label>
                    <label class="field">Strength<input v-model.trim="medForm.strength" maxlength="100" /></label>
                    <label class="field">Dosage form<input v-model.trim="medForm.dosage_form" maxlength="100" /></label>
                    <label class="field">SKU<input v-model.trim="medForm.sku" maxlength="60" pattern="[A-Za-z0-9._-]+" /></label>
                    <label class="field">Unit *<input v-model.trim="medForm.unit" required maxlength="50" /></label>
                    <label class="field">Reorder level<input v-model="medForm.reorder_level" type="number" step="0.01" min="0" /></label>
                    <label class="field">Default cost price<input v-model="medForm.default_cost_price" type="number" step="0.01" min="0" /></label>
                    <label class="field">Default selling price<input v-model="medForm.default_selling_price" type="number" step="0.01" min="0" /></label>
                    <label class="toggle-row"><input v-model="medForm.track_inventory" type="checkbox" /> Track inventory</label>
                    <label class="toggle-row"><input v-model="medForm.is_controlled" type="checkbox" /> Controlled substance</label>
                    <label class="toggle-row"><input v-model="medForm.active" type="checkbox" /> Active</label>
                    <div class="col-span-full flex justify-end gap-2 pt-3">
                        <button type="button" class="btn-secondary" :disabled="saving" @click="medModal = false">Cancel</button>
                        <button type="submit" class="btn" :disabled="saving">{{ saving ? 'Saving…' : 'Save Medicine' }}</button>
                    </div>
                </form>
            </section>
        </div>

        <!-- Add Batch Modal -->
        <div v-if="batchModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <section class="clinic-panel w-full max-w-lg p-6" role="dialog" aria-modal="true">
                <h2 class="text-lg font-bold mb-4">Add Batch Stock</h2>
                <FormErrors :error="modalError" />
                <form class="space-y-3" @submit.prevent="saveBatch">
                    <label class="field">Medication *
                        <select v-model="batchForm.medication_id" required>
                            <option value="">Select medication</option>
                            <option v-for="m in medications?.data || []" :key="m.id" :value="m.id">{{ m.name }}</option>
                        </select>
                    </label>
                    <label class="field">Batch number<input v-model.trim="batchForm.batch_number" maxlength="80" /></label>
                    <label class="field">Expiry date<input v-model="batchForm.expiry_date" type="date" /></label>
                    <label class="field">Quantity *<input v-model="batchForm.quantity" type="number" step="0.01" min="0.01" required /></label>
                    <label class="field">Unit cost<input v-model="batchForm.unit_cost" type="number" step="0.01" min="0" /></label>
                    <label class="field">Selling price<input v-model="batchForm.selling_price" type="number" step="0.01" min="0" /></label>
                    <label class="field">Reason<input v-model="batchForm.reason" maxlength="500" /></label>
                    <div class="flex justify-end gap-2 pt-3">
                        <button type="button" class="btn-secondary" :disabled="saving" @click="batchModal = false">Cancel</button>
                        <button type="submit" class="btn" :disabled="saving">{{ saving ? 'Saving…' : 'Save Batch' }}</button>
                    </div>
                </form>
            </section>
        </div>

        <!-- Adjust Batch Modal -->
        <div v-if="adjustBatch" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <section class="clinic-panel w-full max-w-lg p-6" role="dialog" aria-modal="true">
                <h2 class="text-lg font-bold mb-2">Adjust Batch {{ adjustBatch.batch_number || adjustBatch.id }}</h2>
                <p class="text-sm text-slate-600 mb-4">{{ adjustBatch.medication?.name }} · On hand: {{ adjustBatch.quantity_on_hand }}</p>
                <FormErrors :error="modalError" />
                <form class="space-y-3" @submit.prevent="submitAdjust">
                    <label class="field">Adjustment type *
                        <select v-model="adjustForm.movement_type" required>
                            <option value="adjustment_in">Stock In Adjustment</option>
                            <option value="adjustment_out">Stock Out Adjustment</option>
                            <option value="expired_writeoff">Expired Write-off</option>
                            <option value="return_in">Return In</option>
                            <option value="quarantine">Quarantine Batch</option>
                        </select>
                    </label>
                    <label v-if="adjustForm.movement_type !== 'quarantine'" class="field">Quantity *<input v-model="adjustForm.quantity" type="number" step="0.01" min="0.01" required /></label>
                    <label class="field">Reason *<textarea v-model.trim="adjustForm.reason" required maxlength="500"></textarea></label>
                    <div class="flex justify-end gap-2 pt-3">
                        <button type="button" class="btn-secondary" :disabled="saving" @click="adjustBatch = null">Cancel</button>
                        <button type="submit" class="btn" :disabled="saving">{{ saving ? 'Applying…' : 'Apply Adjustment' }}</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
</template>
