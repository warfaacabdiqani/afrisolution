<script setup>
import { ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { useClinicContextStore } from '../../../stores/clinicContext';
import { usePatientStore } from '../../../stores/patients';
import { laboratoryService } from '../../../services/laboratory';
import LabOrderTable from '../../../components/laboratory/LabOrderTable.vue';
import FormErrors from '../../../components/ui/FormErrors.vue';
import '../../../../css/prescriptions.css';

const props = defineProps({ doctor: Boolean });
const route = useRoute();
const context = useClinicContextStore();
const patientStore = usePatientStore();

const rows = ref([]);
const meta = ref(null);
const options = ref(null);
const error = ref(null);
const busy = ref(false);
const notice = ref('');

async function load(page = 1, message = '') {
    busy.value = true;
    error.value = null;
    if (message) notice.value = message;
    try {
        const [list, config] = await Promise.all([
            laboratoryService.list({ [props.doctor ? 'doctor_id' : 'patient_id']: route.params.id, page, per_page: 20 }),
            options.value ? Promise.resolve({ data: { data: options.value } }) : laboratoryService.options(),
        ]);
        rows.value = list.data.data;
        meta.value = list.data.meta;
        options.value = config.data.data;
    } catch (e) {
        error.value = e;
    } finally {
        busy.value = false;
    }
}

onMounted(() => load());
</script>
<template>
    <section class="clinic-panel rx-section">
        <div class="clinic-card-heading">
            <div>
                <h2>Laboratory Orders</h2>
                <p class="text-xs text-slate-500 mt-1">
                    {{ doctor ? 'Laboratory tests ordered by this doctor.' : 'Laboratory tests ordered / sent for this patient (order tracking only; lab results are not recorded).' }}
                </p>
            </div>
            <RouterLink
                v-if="!doctor && context.can('laboratory.create') && patientStore.patient?.status !== 'archived'"
                class="btn"
                :to="`/app/laboratory/create?patient_id=${route.params.id}`"
            >
                ＋ Order Lab Tests
            </RouterLink>
        </div>

        <p v-if="notice" class="rx-notice" role="status">
            {{ notice }}
            <button aria-label="Dismiss notification" @click="notice = ''">×</button>
        </p>

        <FormErrors :error="error" />
        <p v-if="busy" role="status">Loading laboratory orders…</p>
        <LabOrderTable
            v-else-if="rows.length"
            :rows="rows"
            :labels="options?.statuses"
            :priorities="options?.priorities"
            :hide-patient="!doctor"
            @changed="load(meta?.current_page || 1, $event)"
        />
        <p v-else class="mt-4 text-slate-500">
            {{ doctor ? 'No laboratory orders have been created by this doctor yet.' : 'No laboratory tests have been ordered for this patient yet.' }}
        </p>

        <div v-if="meta?.last_page > 1" class="patient-pagination">
            <button class="btn-secondary" :disabled="meta.current_page <= 1" @click="load(meta.current_page - 1)">Previous</button>
            <span>{{ meta.current_page }} / {{ meta.last_page }}</span>
            <button class="btn-secondary" :disabled="meta.current_page >= meta.last_page" @click="load(meta.current_page + 1)">Next</button>
        </div>
    </section>
</template>
