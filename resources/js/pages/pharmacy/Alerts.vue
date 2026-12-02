<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
import FormErrors from '../../components/ui/FormErrors.vue';

const context = useClinicContextStore();
const scope = computed(() => `${context.data?.clinic.id || ''}:${context.data?.branch?.id || ''}`);
const data = ref(null);
const error = ref(null);
const busy = ref(false);
let generation = 0;

async function load() {
    const token = ++generation;
    busy.value = true;
    error.value = null;
    try {
        const res = await pharmacyService.alerts({ branch_id: context.data?.branch?.id });
        if (token !== generation) return;
        data.value = res.data.data;
    } catch (e) {
        if (token === generation) error.value = e;
    } finally {
        if (token === generation) busy.value = false;
    }
}

watch(scope, () => {
    ++generation;
    data.value = null;
    if (context.allowed('pharmacy')) load();
}, { immediate: true });

onUnmounted(() => { ++generation; });
</script>

<template>
    <div class="space-y-6">
        <FormErrors :error="error" />
        <p v-if="busy" class="clinic-panel p-6" role="status">Loading stock alerts…</p>

        <template v-else-if="data">
            <section class="clinic-panel overflow-x-auto">
                <div class="p-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h2 class="font-bold">Low & Out-of-Stock Medications</h2>
                        <p class="text-xs text-slate-500">Default threshold: {{ data.low_stock_threshold }} units</p>
                    </div>
                    <RouterLink v-if="context.data?.features?.purchases" class="btn-secondary" to="/app/pharmacy/purchases">Restock via Purchase</RouterLink>
                </div>
                <table class="w-full text-left text-sm">
                    <thead><tr><th class="p-4">Medicine</th><th class="p-4">SKU</th><th class="p-4">On Hand</th><th class="p-4">Reorder Level</th><th class="p-4">Status</th></tr></thead>
                    <tbody>
                        <tr v-for="item in data.low_stock" :key="item.medication_id" class="border-t border-slate-200">
                            <td class="p-4 font-semibold">{{ item.name }}</td>
                            <td class="p-4">{{ item.sku || '—' }}</td>
                            <td class="p-4 font-bold text-rose-700">{{ item.stock_on_hand }} {{ item.unit }}</td>
                            <td class="p-4">{{ item.reorder_level }}</td>
                            <td class="p-4">{{ item.out_of_stock ? 'Out of Stock' : 'Low Stock' }}</td>
                        </tr>
                        <tr v-if="!data.low_stock.length"><td colspan="5" class="p-6 text-slate-500">All tracked medications are above reorder levels.</td></tr>
                    </tbody>
                </table>
            </section>

            <section class="clinic-panel overflow-x-auto">
                <div class="p-4 border-b border-slate-200">
                    <h2 class="font-bold">Near-Expiry & Expired Batches</h2>
                    <p class="text-xs text-slate-500">Warning window: {{ data.expiry_warning_days }} days</p>
                </div>
                <table class="w-full text-left text-sm">
                    <thead><tr><th class="p-4">Medicine</th><th class="p-4">Batch</th><th class="p-4">Expiry Date</th><th class="p-4">Remaining Qty</th><th class="p-4">State</th></tr></thead>
                    <tbody>
                        <tr v-for="b in data.expiring_batches" :key="b.batch_id" class="border-t border-slate-200">
                            <td class="p-4 font-semibold">{{ b.medication_name }}</td>
                            <td class="p-4">{{ b.batch_number || '—' }}</td>
                            <td class="p-4">{{ b.expiry_date }}</td>
                            <td class="p-4">{{ b.quantity_on_hand }}</td>
                            <td class="p-4" :class="b.expired ? 'font-bold text-rose-700' : 'text-amber-700'">{{ b.expired ? 'Expired' : 'Expiring Soon' }}</td>
                        </tr>
                        <tr v-if="!data.expiring_batches.length"><td colspan="5" class="p-6 text-slate-500">No batches expiring within {{ data.expiry_warning_days }} days.</td></tr>
                    </tbody>
                </table>
            </section>
        </template>
    </div>
</template>
