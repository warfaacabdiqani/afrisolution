<script setup>
import { ref, reactive, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useClinicContextStore } from '../../stores/clinicContext';
import { useLaboratoryStore } from '../../stores/laboratory';
import { laboratoryService as service } from '../../services/laboratory';
import LabPatientSelector from '../../components/laboratory/LabPatientSelector.vue';
import LabTestRow from '../../components/laboratory/LabTestRow.vue';
import FormErrors from '../../components/ui/FormErrors.vue';
import '../../../css/prescriptions.css';

const route = useRoute();
const router = useRouter();
const context = useClinicContextStore();
const store = useLaboratoryStore();

const editing = Boolean(route.params.id);
const busy = ref(false);
const loading = ref(true);
const error = ref(null);
const options = ref(null);
const appointments = ref([]);
const readonly = ref(false);
let key = 0;

const emptyItem = (preset = {}) => ({
    _key: ++key,
    lab_test_id: null,
    test_name: preset.name || '',
    test_code: preset.code || '',
    category: preset.category || '',
    specimen_type: preset.specimen_type || '',
    unit_price: preset.price ?? '',
    instructions: '',
});

const form = reactive({
    branch_id: Number(route.query.branch_id) || context.data.branch.id,
    patient_id: route.query.patient_id || '',
    doctor_id: route.query.doctor_id || '',
    appointment_id: route.query.appointment_id || '',
    order_date: context.data.today,
    priority: 'routine',
    clinical_indication: '',
    notes: '',
    items: [emptyItem()],
});

function isSelectedPreset(test) {
    return form.items.some(item => item.test_name.trim().toLowerCase() === test.name.toLowerCase());
}

function togglePreset(test) {
    const existingIndex = form.items.findIndex(item => item.test_name.trim().toLowerCase() === test.name.toLowerCase());
    if (existingIndex >= 0) {
        if (form.items.length > 1) {
            form.items.splice(existingIndex, 1);
        } else {
            form.items[0] = emptyItem();
        }
        return;
    }
    if (form.items.length === 1 && !form.items[0].test_name.trim()) {
        form.items[0] = emptyItem(test);
    } else if (form.items.length < 50) {
        form.items.push(emptyItem(test));
    }
}

async function loadAppointments() {
    if (!form.patient_id || !form.doctor_id) {
        appointments.value = [];
        return;
    }
    try {
        appointments.value = (await service.appointments({
            branch_id: form.branch_id,
            patient_id: form.patient_id,
            doctor_id: form.doctor_id,
        })).data.data;
    } catch (e) {
        error.value = e;
    }
}

async function loadOptions() {
    options.value = (await service.options(form.branch_id)).data.data;
    if (!form.doctor_id) {
        form.doctor_id = options.value.doctors.find(d => d.is_self)?.id || '';
    }
}

watch(() => form.branch_id, async () => {
    if (loading.value) return;
    form.doctor_id = '';
    form.appointment_id = '';
    try {
        await loadOptions();
    } catch (e) {
        error.value = e;
    }
});

watch(() => [form.patient_id, form.doctor_id], () => {
    if (!loading.value) {
        form.appointment_id = '';
        loadAppointments();
    }
});

async function save(print = false) {
    if (busy.value) return;
    busy.value = true;
    error.value = null;

    const fields = ['lab_test_id', 'test_name', 'test_code', 'category', 'specimen_type', 'unit_price', 'instructions'];
    const data = {
        ...form,
        appointment_id: form.appointment_id || null,
        items: form.items.map(item => Object.fromEntries(fields.map(field => [field, item[field] === '' ? null : item[field]]))),
    };

    try {
        const order = (await service.save(editing ? route.params.id : null, data)).data.data;
        store.notice = editing ? 'Laboratory order updated successfully.' : 'Laboratory order created successfully.';
        await router.push(`/app/laboratory/${order.id}${print ? '/print' : ''}`);
    } catch (e) {
        error.value = e;
        window.scrollTo({ top: 0, behavior: 'smooth' });
    } finally {
        busy.value = false;
    }
}

onMounted(async () => {
    try {
        if (editing || route.query.duplicate) {
            const order = (await service.get(route.params.id || route.query.duplicate)).data.data;
            readonly.value = editing && !order.editable;
            for (const field of ['branch_id', 'patient_id', 'doctor_id', 'appointment_id', 'order_date', 'priority', 'clinical_indication', 'notes']) {
                form[field] = order[field] || '';
            }
            form.items = order.items.map(item => ({ ...emptyItem(), ...item }));
            if (!editing) {
                form.order_date = context.data.today;
                form.appointment_id = '';
            }
        }
        await loadOptions();
        await loadAppointments();
    } catch (e) {
        error.value = e;
    } finally {
        loading.value = false;
    }
});
</script>
<template>
    <div class="patient-page-header">
        <div>
            <p class="patient-breadcrumb">
                <RouterLink to="/app/laboratory">← Laboratory</RouterLink>
            </p>
            <h1>{{ editing ? 'Edit Laboratory Order' : 'Order Laboratory Tests' }}</h1>
            <p>Request the laboratory tests needed for a patient. Only ordered tests are recorded (no lab results entry).</p>
        </div>
    </div>

    <FormErrors :error="error" />
    <p v-if="loading" class="clinic-panel p-6" role="status">Loading laboratory order form…</p>
    <p v-else-if="readonly" class="clinic-panel p-6">
        This laboratory order is cancelled and cannot be edited.
        <RouterLink :to="`/app/laboratory/${route.params.id}`">View order</RouterLink>
    </p>

    <form v-else-if="options" class="rx-form" @submit.prevent="save(false)">
        <fieldset :disabled="busy">
            <section class="clinic-panel rx-section">
                <h2>Patient &amp; Ordering Doctor</h2>
                <div class="rx-grid">
                    <LabPatientSelector v-model="form.patient_id" />
                    <div class="space-y-4">
                        <label class="field">
                            Branch *
                            <select v-model="form.branch_id" aria-label="Branch *" required>
                                <option v-for="b in context.data.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </select>
                        </label>
                        <label class="field">
                            Ordering Doctor *
                            <select v-model="form.doctor_id" aria-label="Ordering Doctor *" required>
                                <option value="">Select active doctor</option>
                                <option v-for="d in options.doctors" :key="d.id" :value="d.id">{{ d.full_name }} · {{ d.specialty }}</option>
                            </select>
                        </label>
                        <label class="field">
                            Appointment (optional)
                            <select v-model="form.appointment_id">
                                <option value="">No linked appointment</option>
                                <option v-for="a in appointments" :key="a.id" :value="a.id">{{ a.appointment_number }} · {{ a.starts_at.slice(0, 10) }}</option>
                            </select>
                        </label>
                    </div>
                </div>
            </section>

            <section class="clinic-panel rx-section mt-5">
                <h2>Request Details</h2>
                <div class="rx-grid">
                    <label class="field">
                        Order Date *
                        <input v-model="form.order_date" type="date" required>
                    </label>
                    <label class="field">
                        Priority *
                        <select v-model="form.priority" required>
                            <option v-for="(label, key) in options.priorities" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </label>
                    <label class="field">
                        Clinical Indication / Reason
                        <input v-model="form.clinical_indication" maxlength="4000" placeholder="e.g. Suspected malaria / fever workup">
                    </label>
                    <label class="field">
                        Lab / Patient Instructions (optional)
                        <textarea v-model="form.notes" maxlength="4000" placeholder="e.g. Collect fasting morning sample"></textarea>
                    </label>
                </div>
            </section>

            <section class="clinic-panel rx-section mt-5">
                <h2>Laboratory Tests Requested</h2>
                <div v-if="options.common_tests?.length" class="mb-5">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 mb-2">Quick-pick common tests</p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="test in options.common_tests"
                            :key="test.name"
                            type="button"
                            class="rounded-full border px-3 py-1 text-xs font-medium transition"
                            :class="isSelectedPreset(test) ? 'border-teal-600 bg-teal-50 text-teal-800' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'"
                            @click="togglePreset(test)"
                        >
                            {{ isSelectedPreset(test) ? '✓ ' : '+ ' }}{{ test.name }}
                        </button>
                    </div>
                </div>

                <p v-if="!form.items.length">No laboratory tests added yet.</p>
                <LabTestRow
                    v-for="(item, index) in form.items"
                    :key="item._key"
                    :item="item"
                    :index="index"
                    :options="options"
                    @remove="form.items.splice(index, 1)"
                />
                <button class="btn-secondary" type="button" :disabled="form.items.length >= 50" @click="form.items.push(emptyItem())">
                    ＋ Add Another Test
                </button>
            </section>

            <div class="rx-form-actions">
                <RouterLink class="btn-secondary" :to="form.patient_id ? `/app/patients/${form.patient_id}/laboratory` : '/app/laboratory'">Cancel</RouterLink>
                <button class="btn" :disabled="busy">{{ busy ? 'Saving…' : (editing ? 'Update Lab Order' : 'Send Lab Order') }}</button>
                <button v-if="context.can('laboratory.print')" type="button" class="btn-secondary" :disabled="busy" @click="save(true)">
                    Save &amp; Print Request
                </button>
            </div>
        </fieldset>
    </form>
</template>
