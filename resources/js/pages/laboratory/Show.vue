<script setup>
import { ref, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useClinicContextStore } from '../../stores/clinicContext';
import { useLaboratoryStore } from '../../stores/laboratory';
import { laboratoryService as service } from '../../services/laboratory';
import { billingApi } from '../../services/billing';
import LabStatusBadge from '../../components/laboratory/LabStatusBadge.vue';
import LabOrderActions from '../../components/laboratory/LabOrderActions.vue';
import FormErrors from '../../components/ui/FormErrors.vue';
import '../../../css/prescriptions.css';

const route = useRoute();
const router = useRouter();
const context = useClinicContextStore();
const store = useLaboratoryStore();

const order = ref(null);
const options = ref(null);
const history = ref(null);
const error = ref(null);
const busy = ref(true);
const invoicing = ref(false);

async function createInvoice() {
    if (invoicing.value || !order.value) return;
    invoicing.value = true;
    error.value = null;
    try {
        const res = await billingApi.createFromLabOrder(order.value.id, { headers: context.headers() });
        await router.push(`/app/billing/invoices/${res.data.data.id}`);
    } catch (e) {
        error.value = e;
    } finally {
        invoicing.value = false;
    }
}

async function load(message) {
    busy.value = true;
    error.value = null;
    if (message) store.notice = message;
    try {
        const [record, config, activity] = await Promise.all([
            service.get(route.params.id),
            service.options(),
            service.activity(route.params.id),
        ]);
        order.value = record.data.data;
        options.value = config.data.data;
        history.value = activity.data.data;
    } catch (e) {
        error.value = e;
    } finally {
        busy.value = false;
    }
}

async function historyPage(page) {
    try {
        history.value = (await service.activity(order.value.id, page)).data.data;
    } catch (e) {
        error.value = e;
    }
}

onMounted(() => load());
</script>
<template>
    <p class="patient-breadcrumb"><RouterLink to="/app/laboratory">← Laboratory</RouterLink></p>
    <FormErrors :error="error" />
    <p v-if="busy" role="status">Loading laboratory order…</p>

    <template v-else-if="order">
        <div class="patient-page-header">
            <div>
                <h1>{{ order.order_number }}</h1>
                <div class="mt-2 flex items-center gap-2">
                    <LabStatusBadge :status="order.status" :labels="options?.statuses" />
                    <span class="rx-status">{{ options?.priorities?.[order.priority] || order.priority }}</span>
                </div>
            </div>
            <div class="rx-row-actions">
                <RouterLink v-if="order.invoice_id && context.allowed('billing')" class="btn-secondary" :to="`/app/billing/invoices/${order.invoice_id}`">View Invoice</RouterLink>
                <button
                    v-else-if="order.status === 'ordered' && context.allowed('billing') && context.can('billing.create')"
                    type="button"
                    class="btn-secondary"
                    :disabled="invoicing"
                    @click="createInvoice"
                >
                    {{ invoicing ? 'Creating Invoice…' : 'Create Invoice' }}
                </button>
                <RouterLink v-if="context.can('laboratory.print')" class="btn-secondary" :to="`/app/laboratory/${order.id}/print`">Print Request</RouterLink>
                <RouterLink v-if="order.editable && context.can('laboratory.update')" class="btn" :to="`/app/laboratory/${order.id}/edit`">Edit</RouterLink>
                <LabOrderActions :order="order" @changed="load" />
            </div>
        </div>

        <p v-if="store.notice" class="rx-notice" role="status">
            {{ store.notice }}
            <button aria-label="Dismiss notification" @click="store.notice = ''">×</button>
        </p>

        <div class="rx-grid mt-5">
            <section class="clinic-panel rx-section rx-detail-info">
                <h2>Patient Information</h2>
                <strong>{{ order.patient.full_name }}</strong>
                <p>{{ order.patient.patient_number }} · {{ order.patient.gender }} · {{ order.patient.age ?? '—' }} years</p>
                <p>{{ order.patient.phone || 'No phone recorded' }}</p>
                <RouterLink v-if="context.allowed('patients')" :to="`/app/patients/${order.patient_id}/laboratory`">View Patient Lab Tab</RouterLink>
            </section>
            <section class="clinic-panel rx-section rx-detail-info">
                <h2>Ordering Doctor</h2>
                <strong>{{ order.doctor.full_name }}</strong>
                <p>{{ order.doctor.specialty || 'Clinician' }}</p>
                <p>License: {{ order.doctor.license_number || '—' }}</p>
                <p>{{ order.branch.name }}</p>
            </section>
        </div>

        <section class="clinic-panel rx-section rx-detail-info mt-5">
            <h2>Order Information</h2>
            <p>Date Ordered: {{ order.order_date }}</p>
            <p>Priority: {{ options?.priorities?.[order.priority] || order.priority }}</p>
            <p v-if="order.clinical_indication">Clinical indication: {{ order.clinical_indication }}</p>
            <p v-if="order.notes">Notes: {{ order.notes }}</p>
            <p v-if="order.cancellation_reason">Cancellation reason: {{ order.cancellation_reason }}</p>
            <p v-if="order.appointment">
                Appointment:
                <RouterLink v-if="context.allowed('appointments')" :to="`/app/appointments/${order.appointment_id}`">{{ order.appointment.appointment_number }}</RouterLink>
                <span v-else>{{ order.appointment.appointment_number }}</span>
            </p>
        </section>

        <section class="clinic-panel rx-section mt-5">
            <h2>Requested Laboratory Tests</h2>
            <p class="text-xs text-slate-500 mb-3">Order record only — laboratory results are not recorded in this system.</p>
            <div class="table-scroll">
                <table class="rx-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Test Name</th>
                            <th>Code</th>
                            <th>Category</th>
                            <th>Specimen Type</th>
                            <th>Price</th>
                            <th>Instructions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(item, index) in order.items" :key="item.id">
                            <td>{{ index + 1 }}</td>
                            <td><strong>{{ item.test_name }}</strong></td>
                            <td>{{ item.test_code || '—' }}</td>
                            <td>{{ options?.categories?.[item.category] || item.category || '—' }}</td>
                            <td>{{ options?.specimen_types?.[item.specimen_type] || item.specimen_type || '—' }}</td>
                            <td>{{ Number(item.unit_price || 0).toFixed(2) }}</td>
                            <td>{{ item.instructions || '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="clinic-panel rx-section mt-5">
            <h2>Activity / History</h2>
            <p v-for="event in history?.data" :key="event.id" class="py-2">
                {{ event.action.replace('lab_order.', 'Lab Order ').replaceAll('_', ' ') }} · {{ event.actor_name }} · {{ event.created_at }}
            </p>
            <div v-if="history?.last_page > 1" class="rx-form-actions">
                <button class="btn-secondary" :disabled="history.current_page <= 1" @click="historyPage(history.current_page - 1)">Previous</button>
                <button class="btn-secondary" :disabled="history.current_page >= history.last_page" @click="historyPage(history.current_page + 1)">Next</button>
            </div>
        </section>
    </template>
</template>
