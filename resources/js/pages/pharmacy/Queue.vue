<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
import AppIcon from '../../components/ui/AppIcon.vue';
import FormErrors from '../../components/ui/FormErrors.vue';

const context = useClinicContextStore();
const router = useRouter();
const scope = computed(() => `${context.data?.clinic.id || ''}:${context.data?.branch?.id || ''}`);

const rows = ref(null);
const stats = ref(null);
const options = ref(null);
const activeRx = ref(null);
const dispenseQty = reactive({});
const error = ref(null);
const modalError = ref(null);
const notice = ref('');
const busy = ref(false);
const saving = ref(false);

const filters = reactive({ search: '', status: '', page: 1 });
let generation = 0;
let searchTimer;

async function load(page = filters.page) {
    const token = ++generation;
    filters.page = page;
    busy.value = true;
    error.value = null;
    try {
        const [queueRes, statsRes, optRes] = await Promise.all([
            pharmacyService.queue({
                search: filters.search || undefined,
                status: filters.status || undefined,
                branch_id: context.data?.branch?.id,
                page,
            }),
            pharmacyService.stats({ branch_id: context.data?.branch?.id }),
            options.value ? Promise.resolve({ data: { data: options.value } }) : pharmacyService.options(),
        ]);
        if (token !== generation) return;
        rows.value = queueRes.data.data;
        stats.value = statsRes.data.data;
        options.value = optRes.data.data;
    } catch (e) {
        if (token === generation) error.value = e;
    } finally {
        if (token === generation) busy.value = false;
    }
}

function scheduleSearch() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => load(1), 250);
}

function openDispense(rx) {
    activeRx.value = rx;
    modalError.value = null;
    Object.keys(dispenseQty).forEach(k => delete dispenseQty[k]);
    for (const item of rx.items) {
        dispenseQty[item.id] = item.quantity !== null ? Number(item.quantity) : Number(item.dispensed_quantity || 0);
    }
}

async function submitDispense() {
    if (!activeRx.value || saving.value) return;
    const key = scope.value;
    saving.value = true;
    modalError.value = null;
    try {
        const items = activeRx.value.items
            .filter(item => item.quantity !== null && Number(dispenseQty[item.id]) >= Number(item.dispensed_quantity || 0))
            .map(item => ({ id: item.id, dispensed_quantity: Number(dispenseQty[item.id]) }));
        const res = await pharmacyService.dispense(activeRx.value.id, items);
        if (key !== scope.value) return;
        activeRx.value = null;
        notice.value = `Dispensing updated for ${res.data.data.prescription_number}.`;
        await load(filters.page);
    } catch (e) {
        if (key === scope.value) modalError.value = e;
    } finally {
        if (key === scope.value) saving.value = false;
    }
}

function createBill(rx) {
    router.push({ path: '/app/pharmacy/sales', query: { prescription_id: rx.id } });
}

watch(scope, () => {
    ++generation;
    rows.value = null;
    stats.value = null;
    options.value = null;
    activeRx.value = null;
    filters.search = '';
    filters.status = '';
    filters.page = 1;
    if (context.allowed('pharmacy')) load(1);
}, { immediate: true });

onUnmounted(() => {
    ++generation;
    clearTimeout(searchTimer);
});
</script>

<template>
    <div>
        <p v-if="notice" class="clinic-trial mb-4" role="status">
            {{ notice }}
            <button type="button" class="ml-auto" aria-label="Dismiss notification" @click="notice = ''">×</button>
        </p>

        <div class="clinic-kpis mb-5">
            <section v-for="card in [
                ['Pending Queue', 'pending', 'storage', 'patient-rose', 'Awaiting dispensing'],
                ['Partially Dispensed', 'partially_dispensed', 'activity', 'violet', 'In progress'],
                ['Dispensed', 'dispensed', 'audit', 'mint', 'Completed in branch'],
                ['Today', 'today', 'calendar', 'blue', 'Sent today'],
            ]" :key="card[1]" class="clinic-panel clinic-kpi">
                <span class="clinic-kpi-icon" :class="card[3]"><AppIcon :name="card[2]" :size="26" /></span>
                <div>
                    <h2>{{ card[0] }}</h2>
                    <strong>{{ stats?.[card[1]] ?? '—' }}</strong>
                    <p>{{ card[4] }}</p>
                </div>
            </section>
        </div>

        <form class="clinic-panel patient-filters mb-5" @submit.prevent="load(1)">
            <input v-model="filters.search" class="filter-input" type="search" placeholder="Search RX number, patient, clinician, medication..." aria-label="Search pharmacy queue" @input="scheduleSearch" />
            <select v-model="filters.status" class="compact-select" aria-label="Queue status" @change="load(1)">
                <option value="">All queue statuses</option>
                <option value="pending">Pending</option>
                <option value="partially_dispensed">Partially Dispensed</option>
                <option value="dispensed">Dispensed</option>
            </select>
            <button class="btn-secondary" type="submit">Filter</button>
        </form>

        <FormErrors :error="error" />

        <section class="clinic-panel overflow-x-auto">
            <p v-if="busy" class="p-6" role="status">Loading dispensing queue…</p>
            <template v-else-if="rows">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr>
                            <th class="p-4">Prescription</th>
                            <th class="p-4">Patient</th>
                            <th class="p-4">Prescriber</th>
                            <th class="p-4">Items</th>
                            <th class="p-4">Status</th>
                            <th class="p-4">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="rx in rows.data" :key="rx.id" class="border-t border-slate-200">
                            <td class="p-4 font-semibold">
                                {{ rx.prescription_number }}
                                <div class="text-xs font-normal text-slate-500">{{ rx.prescription_date }}</div>
                            </td>
                            <td class="p-4">
                                {{ rx.patient.full_name }}
                                <div class="text-xs text-slate-500">{{ rx.patient.patient_number }}</div>
                            </td>
                            <td class="p-4">
                                Dr. {{ rx.doctor.full_name }}
                                <div class="text-xs text-slate-500">{{ rx.doctor.specialty || 'Clinician' }}</div>
                            </td>
                            <td class="p-4">
                                <ul class="space-y-1">
                                    <li v-for="item in rx.items" :key="item.id">
                                        <strong>{{ item.medication_name }}</strong>
                                        <span class="text-slate-600"> · {{ item.dispensed_quantity }}/{{ item.quantity ?? '—' }}</span>
                                        <span v-if="item.available_stock !== null" class="text-xs text-slate-500"> (Stock: {{ item.available_stock }})</span>
                                    </li>
                                </ul>
                            </td>
                            <td class="p-4 capitalize">{{ rx.status.replace('_', ' ') }}</td>
                            <td class="p-4">
                                <div class="flex flex-wrap gap-2">
                                    <button v-if="context.can('prescriptions.dispense') && rx.status !== 'dispensed'" class="btn" type="button" @click="openDispense(rx)">Dispense</button>
                                    <button v-if="context.can('pharmacy.sales.create') && !rx.pharmacy_sale" class="btn-secondary" type="button" @click="createBill(rx)">Bill Items</button>
                                    <RouterLink v-if="rx.pharmacy_sale" class="btn-secondary" to="/app/pharmacy/sales">{{ rx.pharmacy_sale.sale_number }}</RouterLink>
                                    <RouterLink v-if="context.can('prescriptions.print')" class="btn-secondary" :to="`/app/prescriptions/${rx.id}/print`">Print</RouterLink>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!rows.data.length">
                            <td colspan="6" class="p-6 text-slate-500">No prescriptions in the Pharmacy queue for this branch.</td>
                        </tr>
                    </tbody>
                </table>
                <div class="patient-pagination">
                    <span>Showing {{ rows.from || 0 }} to {{ rows.to || 0 }} of {{ rows.total }}</span>
                    <button class="btn-secondary" :disabled="rows.current_page <= 1" @click="load(rows.current_page - 1)">Previous</button>
                    <span>{{ rows.current_page }} / {{ rows.last_page }}</span>
                    <button class="btn-secondary" :disabled="rows.current_page >= rows.last_page" @click="load(rows.current_page + 1)">Next</button>
                </div>
            </template>
        </section>

        <div v-if="activeRx" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @keydown.esc="!saving && (activeRx = null)">
            <section class="clinic-panel w-full max-w-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="dispense-modal-title">
                <h2 id="dispense-modal-title" class="text-lg font-bold mb-1">Dispense {{ activeRx.prescription_number }}</h2>
                <p class="text-sm text-slate-600 mb-4">{{ activeRx.patient.full_name }} ({{ activeRx.patient.patient_number }}) · {{ activeRx.branch.name }}</p>
                <FormErrors :error="modalError" />
                <form class="space-y-4" @submit.prevent="submitDispense">
                    <div v-for="item in activeRx.items" :key="item.id" class="rounded-lg border border-slate-200 p-3 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <div class="font-semibold">{{ item.medication_name }} <span v-if="item.strength">{{ item.strength }}</span></div>
                            <div class="text-xs text-slate-600">{{ item.dose }} · {{ item.route }} · {{ item.frequency }} · {{ item.duration }}</div>
                            <div v-if="item.available_stock !== null" class="text-xs text-slate-500">Branch FEFO stock available: {{ item.available_stock }}</div>
                        </div>
                        <label class="field w-40">
                            <span>Total dispensed (max {{ item.quantity ?? 0 }})</span>
                            <input
                                v-model.number="dispenseQty[item.id]"
                                type="number"
                                step="0.01"
                                :min="Number(item.dispensed_quantity || 0)"
                                :max="Number(item.quantity || 0)"
                                :disabled="!item.quantity || saving"
                                required
                            />
                        </label>
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button class="btn-secondary" type="button" :disabled="saving" @click="activeRx = null">Cancel</button>
                        <button class="btn" type="submit" :disabled="saving">{{ saving ? 'Dispensing…' : 'Confirm Dispense' }}</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
</template>
