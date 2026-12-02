<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
import AppIcon from '../../components/ui/AppIcon.vue';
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

const activePageData = computed(() => {
    if (section.value === 'medications') return medications.value;
    if (section.value === 'batches') return batches.value;
    return movements.value;
});

const paginationNoun = computed(() => {
    if (section.value === 'medications') return 'medicines';
    if (section.value === 'batches') return 'batches';
    return 'movements';
});

function medVisualKind(med) {
    const form = String(med?.dosage_form || '').toLowerCase();
    if (form.includes('capsule')) return 'capsule';
    if (form.includes('inhaler') || form.includes('spray')) return 'inhaler';
    if (form.includes('syrup') || form.includes('liquid') || form.includes('solution')) return 'bottle';
    return 'tablet';
}

function batchStatusClass(status) {
    const normalized = String(status || '').toLowerCase();
    if (normalized === 'active' || normalized === 'available') return 'is-ok';
    if (normalized === 'quarantined' || normalized === 'expired') return 'is-low';
    return 'is-muted';
}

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
    <div class="inv-page">
        <p v-if="notice" class="clinic-trial" role="status">
            <span>{{ notice }}</span>
            <button type="button" class="ml-auto font-bold px-2" aria-label="Dismiss notification" @click="notice = ''">×</button>
        </p>

        <!-- Sub-navigation & Primary Actions -->
        <div class="inv-toolbar">
            <div class="inv-subtabs" role="tablist" aria-label="Inventory views">
                <button type="button" class="inv-subtab" :class="{ 'is-active': section === 'medications' }" @click="switchSection('medications')">Medicine Catalog</button>
                <button type="button" class="inv-subtab" :class="{ 'is-active': section === 'batches' }" @click="switchSection('batches')">Batches (FEFO)</button>
                <button type="button" class="inv-subtab" :class="{ 'is-active': section === 'movements' }" @click="switchSection('movements')">Stock Ledger</button>
            </div>
            <div class="inv-actions">
                <button v-if="context.can('pharmacy.inventory.manage')" type="button" class="inv-btn-outline" @click="openAddBatch()">+ Add Batch Stock</button>
                <button v-if="context.can('pharmacy.inventory.manage')" type="button" class="inv-btn-primary" @click="openMed()">+ Add Medicine</button>
            </div>
        </div>

        <!-- Search Bar Card -->
        <form v-if="section !== 'movements'" class="inv-search-card" @submit.prevent="load(1)">
            <div class="inv-search-wrap">
                <AppIcon name="search" :size="16" class="inv-search-icon" />
                <input
                    v-model="search"
                    class="inv-search-input"
                    type="search"
                    placeholder="Search medicine, generic, SKU, barcode or batch..."
                    aria-label="Search inventory"
                />
            </div>
            <button class="inv-search-btn" type="submit">Search</button>
        </form>

        <FormErrors :error="error" />

        <!-- Data Table Card -->
        <section class="inv-table-card">
            <p v-if="busy" class="inv-loading" role="status">Loading pharmacy inventory…</p>

            <template v-else-if="section === 'medications' && medications">
                <div class="inv-table-scroll">
                    <table class="inv-table">
                        <thead>
                            <tr>
                                <th><span class="inv-th"><AppIcon name="pill" :size="15" />Medicine</span></th>
                                <th><span class="inv-th"><AppIcon name="box" :size="15" />SKU / Unit</span></th>
                                <th><span class="inv-th"><AppIcon name="layers" :size="15" />Branch Stock</span></th>
                                <th><span class="inv-th"><AppIcon name="tag" :size="15" />Selling Price</span></th>
                                <th><span class="inv-th"><AppIcon name="calendar" :size="15" />Nearest Expiry</span></th>
                                <th class="inv-col-right"><span class="inv-th inv-th-right"><AppIcon name="settings" :size="15" />Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="med in medications.data" :key="med.id">
                                <td>
                                    <div class="inv-med-cell">
                                        <span class="inv-med-avatar" aria-hidden="true">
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
                                        <div class="inv-med-info">
                                            <div class="inv-med-title">
                                                <strong>{{ med.name }}</strong>
                                                <span v-if="med.is_controlled" class="inv-rx-badge">Rx Controlled</span>
                                            </div>
                                            <div class="inv-med-meta">{{ [med.generic_name, med.strength, med.dosage_form].filter(Boolean).join(' · ') || 'No specs' }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="inv-sku-cell">{{ med.sku || '—' }} / {{ med.unit }}</td>
                                <td>
                                    <div class="inv-stock-wrap">
                                        <span class="inv-stock-pill" :class="med.low_stock ? 'is-low' : 'is-ok'">{{ med.branch_stock }}</span>
                                        <span class="inv-min-pill" :class="med.low_stock ? 'is-low' : 'is-ok'">(Min {{ med.effective_reorder_level }})</span>
                                    </div>
                                </td>
                                <td class="inv-price-cell">{{ med.default_selling_price !== null ? `${currency} ${Number(med.default_selling_price).toFixed(2)}` : '—' }}</td>
                                <td class="inv-date-cell">{{ med.nearest_expiry || '—' }}</td>
                                <td class="inv-col-right">
                                    <div class="inv-row-actions">
                                        <button v-if="context.can('pharmacy.inventory.manage')" class="inv-row-btn" type="button" @click="openMed(med)">
                                            <AppIcon name="edit" :size="14" />
                                            <span>Edit</span>
                                        </button>
                                        <button v-if="context.can('pharmacy.inventory.manage')" class="inv-row-btn" type="button" @click="openAddBatch(med.id)">
                                            <AppIcon name="box" :size="14" />
                                            <span>+ Batch</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!medications.data.length">
                                <td colspan="6" class="inv-empty">No medications found.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <template v-else-if="section === 'batches' && batches">
                <div class="inv-table-scroll">
                    <table class="inv-table">
                        <thead>
                            <tr>
                                <th><span class="inv-th"><AppIcon name="pill" :size="15" />Medicine</span></th>
                                <th><span class="inv-th"><AppIcon name="box" :size="15" />Batch</span></th>
                                <th><span class="inv-th"><AppIcon name="calendar" :size="15" />Expiry</span></th>
                                <th><span class="inv-th"><AppIcon name="layers" :size="15" />On Hand</span></th>
                                <th><span class="inv-th"><AppIcon name="tag" :size="15" />Cost / Price</span></th>
                                <th><span class="inv-th"><AppIcon name="info" :size="15" />Status</span></th>
                                <th class="inv-col-right"><span class="inv-th inv-th-right"><AppIcon name="settings" :size="15" />Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="b in batches.data" :key="b.id">
                                <td class="font-semibold text-slate-900">{{ b.medication?.name }}</td>
                                <td class="inv-sku-cell">{{ b.batch_number || 'No batch' }}</td>
                                <td class="inv-date-cell">{{ b.expiry_date?.slice(0, 10) || '—' }}</td>
                                <td>
                                    <span class="inv-stock-pill is-ok">{{ b.quantity_on_hand }} / {{ b.quantity_received }}</span>
                                </td>
                                <td class="inv-price-cell">{{ currency }} {{ Number(b.unit_cost).toFixed(2) }} / {{ b.selling_price !== null ? Number(b.selling_price).toFixed(2) : '—' }}</td>
                                <td>
                                    <span class="inv-status-pill" :class="batchStatusClass(b.status)">{{ b.status }}</span>
                                </td>
                                <td class="inv-col-right">
                                    <div class="inv-row-actions">
                                        <button v-if="context.can('pharmacy.batches.adjust')" class="inv-row-btn" type="button" @click="openAdjust(b)">
                                            <AppIcon name="edit" :size="14" />
                                            <span>Adjust</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!batches.data.length">
                                <td colspan="7" class="inv-empty">No batches recorded in this branch.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <template v-else-if="section === 'movements' && movements">
                <div class="inv-table-scroll">
                    <table class="inv-table">
                        <thead>
                            <tr>
                                <th><span class="inv-th"><AppIcon name="calendar" :size="15" />Date</span></th>
                                <th><span class="inv-th"><AppIcon name="pill" :size="15" />Medicine</span></th>
                                <th><span class="inv-th"><AppIcon name="box" :size="15" />Batch</span></th>
                                <th><span class="inv-th"><AppIcon name="layers" :size="15" />Type</span></th>
                                <th><span class="inv-th"><AppIcon name="activity" :size="15" />Delta</span></th>
                                <th><span class="inv-th"><AppIcon name="check" :size="15" />Balance After</span></th>
                                <th><span class="inv-th"><AppIcon name="info" :size="15" />Reason</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="m in movements.data" :key="m.id">
                                <td class="inv-date-cell">{{ m.created_at?.slice(0, 16).replace('T', ' ') }}</td>
                                <td class="font-semibold text-slate-900">{{ m.medication?.name }}</td>
                                <td class="inv-sku-cell">{{ m.batch?.batch_number || '—' }}</td>
                                <td class="capitalize text-slate-700">{{ m.movement_type.replace('_', ' ') }}</td>
                                <td>
                                    <span class="inv-stock-pill" :class="Number(m.quantity_delta) < 0 ? 'is-low' : 'is-ok'">
                                        {{ Number(m.quantity_delta) > 0 ? `+${m.quantity_delta}` : m.quantity_delta }}
                                    </span>
                                </td>
                                <td class="inv-price-cell">{{ m.balance_after }}</td>
                                <td class="text-slate-600">{{ m.reason || '—' }}</td>
                            </tr>
                            <tr v-if="!movements.data.length">
                                <td colspan="7" class="inv-empty">No stock movements yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <!-- Footer Summary & Pagination -->
            <footer v-if="!busy && activePageData && activePageData.total !== undefined" class="inv-table-footer">
                <span class="inv-showing">
                    Showing {{ activePageData.from || 0 }}–{{ activePageData.to || 0 }} of {{ activePageData.total }} {{ paginationNoun }}
                </span>
                <div v-if="activePageData.last_page > 0" class="inv-pagination">
                    <button
                        type="button"
                        class="inv-page-btn"
                        aria-label="Previous page"
                        :disabled="activePageData.current_page <= 1"
                        @click="load(activePageData.current_page - 1)"
                    >
                        <AppIcon name="chevronLeft" :size="15" />
                    </button>
                    <button
                        type="button"
                        class="inv-page-btn is-current"
                        :aria-current="'page'"
                    >
                        {{ activePageData.current_page }}
                    </button>
                    <button
                        type="button"
                        class="inv-page-btn"
                        aria-label="Next page"
                        :disabled="activePageData.current_page >= activePageData.last_page"
                        @click="load(activePageData.current_page + 1)"
                    >
                        <AppIcon name="chevronRight" :size="15" />
                    </button>
                </div>
            </footer>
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

<style scoped>
.inv-page {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.inv-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.inv-subtabs {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.inv-subtab {
    padding: 8px 16px;
    border-radius: 10px;
    border: 1px solid #d5e5dd;
    background: #ffffff;
    color: #1e3a2f;
    font-size: 13px;
    font-weight: 600;
    box-shadow: 0 2px 6px rgba(6, 78, 59, 0.04);
    transition: background 0.15s ease, color 0.15s ease, border-color 0.15s ease, box-shadow 0.15s ease;
}

.inv-subtab:hover {
    background: #f2fbf7;
    border-color: #6ee7b7;
}

.inv-subtab.is-active {
    background: linear-gradient(135deg, #065f46, #047857);
    border-color: #047857;
    color: #ffffff;
    box-shadow: 0 4px 12px -3px rgba(5, 122, 85, 0.35);
}

.inv-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}

.inv-btn-outline {
    padding: 8px 16px;
    border-radius: 10px;
    border: 1px solid #d5e5dd;
    background: #ffffff;
    color: #065f46;
    font-size: 13px;
    font-weight: 600;
    box-shadow: 0 2px 6px rgba(6, 78, 59, 0.05);
    transition: background 0.15s ease, border-color 0.15s ease;
}

.inv-btn-outline:hover {
    background: #ecfdf5;
    border-color: #10b981;
}

.inv-btn-primary {
    padding: 8px 18px;
    border-radius: 10px;
    border: 1px solid #047857;
    background: linear-gradient(135deg, #065f46, #057a55);
    color: #ffffff;
    font-size: 13px;
    font-weight: 700;
    box-shadow: 0 4px 12px -3px rgba(5, 122, 85, 0.38);
    transition: filter 0.15s ease, transform 0.15s ease;
}

.inv-btn-primary:hover {
    filter: brightness(1.06);
    transform: translateY(-1px);
}

/* Search Bar Card */
.inv-search-card {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    background: #ffffff;
    border: 1px solid #d5e5dd;
    border-radius: 14px;
    box-shadow: 0 3px 12px -4px rgba(6, 78, 59, 0.06);
}

.inv-search-wrap {
    position: relative;
    flex: 1;
    min-width: 0;
}

.inv-search-icon {
    position: absolute;
    left: 13px;
    top: 50%;
    transform: translateY(-50%);
    color: #789589;
    pointer-events: none;
}

.inv-search-input {
    width: 100%;
    height: 40px;
    padding: 0 14px 0 38px;
    border-radius: 10px;
    border: 1px solid #d5e5dd;
    background: #f9fcfa;
    color: #0f241d;
    font-size: 13px;
    outline: none;
    transition: border-color 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
}

.inv-search-input:focus {
    background: #ffffff;
    border-color: #10b981;
    box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.14);
}

.inv-search-btn {
    height: 40px;
    padding: 0 20px;
    border-radius: 10px;
    background: #057a55;
    color: #ffffff;
    font-size: 13px;
    font-weight: 600;
    flex-shrink: 0;
    transition: background 0.15s ease;
}

.inv-search-btn:hover {
    background: #046c4e;
}

/* Table Card */
.inv-table-card {
    background: #ffffff;
    border: 1px solid #d5e5dd;
    border-radius: 16px;
    box-shadow: 0 6px 24px -6px rgba(6, 78, 59, 0.08);
    overflow: hidden;
}

.inv-loading {
    padding: 24px 20px;
    font-size: 13.5px;
    color: #5c7c70;
}

.inv-table-scroll {
    overflow-x: auto;
}

.inv-table {
    width: 100%;
    min-width: 780px;
    border-collapse: collapse;
    text-align: left;
    font-size: 13px;
}

.inv-table thead th {
    background: #e7f6ee;
    border-bottom: 1px solid #d2ebde;
    padding: 13px 16px;
    font-size: 12.5px;
    font-weight: 700;
    color: #0f241d;
    white-space: nowrap;
}

.inv-th {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}

.inv-th svg {
    color: #057a55;
    flex-shrink: 0;
}

.inv-th-right {
    justify-content: flex-end;
}

.inv-col-right {
    text-align: right;
}

.inv-table tbody tr {
    border-top: 1px solid #edf4f0;
    transition: background 0.12s ease;
}

.inv-table tbody tr:hover {
    background: #f7fcfa;
}

.inv-table tbody td {
    padding: 12px 16px;
    vertical-align: middle;
}

.inv-med-cell {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 220px;
}

.inv-med-avatar {
    display: grid;
    place-items: center;
    width: 36px;
    height: 36px;
    border-radius: 10px;
    background: #f4f8f6;
    flex-shrink: 0;
}

.inv-med-info {
    min-width: 0;
}

.inv-med-title {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}

.inv-med-title strong {
    font-size: 13.5px;
    font-weight: 700;
    color: #0f241d;
}

.inv-rx-badge {
    display: inline-flex;
    padding: 2px 8px;
    border-radius: 9999px;
    background: #ffe4e6;
    color: #be123c;
    font-size: 10.5px;
    font-weight: 700;
}

.inv-med-meta {
    margin-top: 2px;
    font-size: 11.5px;
    color: #6b877c;
}

.inv-sku-cell {
    font-size: 12.5px;
    color: #37574c;
    white-space: nowrap;
}

.inv-stock-wrap {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    white-space: nowrap;
}

.inv-stock-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 38px;
    padding: 3px 11px;
    border-radius: 9999px;
    font-size: 12.5px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}

.inv-stock-pill.is-ok {
    background: #dcfce7;
    color: #065f46;
}

.inv-stock-pill.is-low {
    background: #ffe4e6;
    color: #be123c;
}

.inv-min-pill {
    display: inline-flex;
    align-items: center;
    padding: 3px 9px;
    border-radius: 9999px;
    font-size: 11.5px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.inv-min-pill.is-ok {
    background: #ecfbf3;
    color: #057a55;
}

.inv-min-pill.is-low {
    background: #fff1f2;
    color: #be123c;
}

.inv-status-pill {
    display: inline-flex;
    align-items: center;
    padding: 3px 10px;
    border-radius: 9999px;
    font-size: 11.5px;
    font-weight: 600;
    text-transform: capitalize;
}

.inv-status-pill.is-ok {
    background: #dcfce7;
    color: #065f46;
}

.inv-status-pill.is-low {
    background: #ffe4e6;
    color: #be123c;
}

.inv-status-pill.is-muted {
    background: #f1f5f9;
    color: #475569;
}

.inv-price-cell {
    font-size: 13px;
    font-weight: 700;
    color: #0f241d;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

.inv-date-cell {
    font-size: 12.5px;
    color: #37574c;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}

.inv-row-actions {
    display: inline-flex;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
}

.inv-row-btn {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 5px 12px;
    border-radius: 9999px;
    border: 1px solid #d5e5dd;
    background: #ffffff;
    color: #1e3a2f;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
    transition: border-color 0.15s ease, background 0.15s ease, color 0.15s ease;
}

.inv-row-btn svg {
    color: #057a55;
}

.inv-row-btn:hover {
    border-color: #10b981;
    background: #ecfdf5;
    color: #065f46;
}

.inv-empty {
    padding: 30px 18px;
    text-align: center;
    color: #6b877c;
}

/* Footer & Pagination */
.inv-table-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 13px 18px;
    border-top: 1px solid #e7f1ec;
    background: #fbfdfc;
}

.inv-showing {
    font-size: 12.5px;
    color: #5c7c70;
    font-weight: 500;
}

.inv-pagination {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

.inv-page-btn {
    display: grid;
    place-items: center;
    width: 30px;
    height: 30px;
    border-radius: 50%;
    border: 1px solid #d5e5dd;
    background: #ffffff;
    color: #37574c;
    font-size: 12.5px;
    font-weight: 600;
    transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.inv-page-btn:hover:not(:disabled):not(.is-current) {
    background: #ecfdf5;
    border-color: #10b981;
    color: #065f46;
}

.inv-page-btn:disabled {
    opacity: 0.45;
    cursor: default;
}

.inv-page-btn.is-current {
    background: #057a55;
    border-color: #057a55;
    color: #ffffff;
}

@media (max-width: 600px) {
    .inv-search-card {
        flex-direction: column;
        align-items: stretch;
    }

    .inv-search-btn {
        width: 100%;
    }
}
</style>
