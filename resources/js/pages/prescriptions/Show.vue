<script setup>
import { ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { prescriptionStatus as status } from '../../config/prescriptions';
import { useClinicContextStore } from '../../stores/clinicContext';
import { usePrescriptionStore } from '../../stores/prescriptions';
import { prescriptionService as service } from '../../services/prescriptions';
import PrescriptionStatusBadge from '../../components/prescriptions/PrescriptionStatusBadge.vue';
import PrescriptionActions from '../../components/prescriptions/PrescriptionActions.vue';
import AppIcon from '../../components/ui/AppIcon.vue';
import FormErrors from '../../components/ui/FormErrors.vue';
import '../../../css/prescriptions.css';

const route = useRoute();
const context = useClinicContextStore();
const store = usePrescriptionStore();

const p = ref(null);
const options = ref(null);
const history = ref(null);
const error = ref(null);
const busy = ref(true);
const sending = ref(false);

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
        p.value = record.data.data;
        options.value = config.data.data;
        history.value = activity.data.data;
    } catch (e) {
        error.value = e;
    } finally {
        busy.value = false;
    }
}

async function sendToPharmacy() {
    if (sending.value || !p.value) return;
    sending.value = true;
    error.value = null;
    try {
        await service.action(p.value.id, 'send-to-pharmacy', {});
        await load('Prescription sent to Pharmacy.');
    } catch (e) {
        error.value = e;
    } finally {
        sending.value = false;
    }
}

async function historyPage(page) {
    try {
        history.value = (await service.activity(p.value.id, page)).data.data;
    } catch (e) {
        error.value = e;
    }
}

function initials(fullName = '') {
    return String(fullName)
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map(part => part[0]?.toUpperCase() || '')
        .join('') || 'PT';
}

function formatQty(val) {
    if (val === null || val === undefined || val === '') return '—';
    const num = Number(val);
    return Number.isInteger(num) ? String(num) : String(num);
}

function formatEventTitle(action = '') {
    return action.replace('prescription.', 'Prescription ').replaceAll('_', ' ');
}

function formatTimestamp(ts) {
    if (!ts) return '';
    return new Date(ts).toLocaleString();
}

onMounted(() => load());
</script>

<template>
    <div class="rx-show-page">
        <p class="patient-breadcrumb">
            <RouterLink to="/app/prescriptions">← Prescriptions</RouterLink>
        </p>

        <FormErrors :error="error" />
        <p v-if="busy" class="clinic-panel p-6 mt-4" role="status">Loading prescription…</p>

        <template v-else-if="p">
            <header class="rx-show-header">
                <div class="rx-show-title-block">
                    <div class="rx-show-title-row">
                        <h1>{{ p.prescription_number }}</h1>
                        <PrescriptionStatusBadge :status="p.status" :labels="options.statuses" />
                    </div>
                    <p class="rx-show-subtitle">
                        Issued {{ p.prescription_date }}
                        <span v-if="p.expires_on"> · Valid until {{ p.expires_on }}</span>
                        <span v-if="p.branch?.name"> · {{ p.branch.name }}</span>
                    </p>
                </div>

                <div class="rx-row-actions">
                    <RouterLink
                        v-if="context.can('prescriptions.print')"
                        class="btn-secondary inline-flex items-center gap-2"
                        :to="`/app/prescriptions/${p.id}/print`"
                    >
                        <AppIcon name="audit" :size="16" />
                        <span>Print</span>
                    </RouterLink>

                    <button
                        v-if="p.status === status.active && context.can('prescriptions.update') && context.allowed('pharmacy')"
                        type="button"
                        class="btn-secondary inline-flex items-center gap-2"
                        :disabled="sending"
                        @click="sendToPharmacy"
                    >
                        <AppIcon name="pill" :size="16" />
                        <span>{{ sending ? 'Sending…' : 'Send to Pharmacy' }}</span>
                    </button>

                    <RouterLink
                        v-if="p.editable && context.can('prescriptions.update')"
                        class="btn inline-flex items-center gap-2"
                        :to="`/app/prescriptions/${p.id}/edit`"
                    >
                        <AppIcon name="edit" :size="16" />
                        <span>Edit</span>
                    </RouterLink>

                    <PrescriptionActions :prescription="p" @changed="load" />
                </div>
            </header>

            <div v-if="store.notice" class="rx-notice" role="status">
                <span>{{ store.notice }}</span>
                <button type="button" aria-label="Dismiss notification" @click="store.notice = ''">×</button>
            </div>

            <div class="rx-grid mt-5">
                <section class="clinic-panel rx-info-card">
                    <div class="rx-info-head">
                        <span class="rx-avatar-lg">{{ initials(p.patient.full_name) }}</span>
                        <div class="min-w-0 flex-1">
                            <span class="rx-card-eyebrow">Patient Information</span>
                            <h2>{{ p.patient.full_name }}</h2>
                            <p class="text-sm text-slate-500">
                                {{ p.patient.patient_number }} · <span class="capitalize">{{ p.patient.gender }}</span> · {{ p.patient.age ?? '—' }} years
                            </p>
                        </div>
                    </div>
                    <div class="rx-info-meta">
                        <div>
                            <small>Phone</small>
                            <strong>{{ p.patient.phone || 'No phone recorded' }}</strong>
                        </div>
                        <div v-if="context.allowed('patients')" class="ml-auto self-end">
                            <RouterLink class="rx-text-link" :to="`/app/patients/${p.patient_id}/overview`">
                                View Patient →
                            </RouterLink>
                        </div>
                    </div>
                </section>

                <section class="clinic-panel rx-info-card">
                    <div class="rx-info-head">
                        <span class="rx-avatar-lg is-doctor"><AppIcon name="doctor" :size="20" /></span>
                        <div class="min-w-0 flex-1">
                            <span class="rx-card-eyebrow">Prescriber Information</span>
                            <h2>{{ p.doctor.full_name }}</h2>
                            <p class="text-sm text-slate-500">{{ p.doctor.specialty || 'Clinician' }}</p>
                        </div>
                    </div>
                    <div class="rx-info-meta">
                        <div>
                            <small>License</small>
                            <strong>{{ p.doctor.license_number || '—' }}</strong>
                        </div>
                        <div>
                            <small>Branch</small>
                            <strong>{{ p.branch.name }}</strong>
                        </div>
                    </div>
                </section>
            </div>

            <section class="clinic-panel rx-section mt-5">
                <div class="rx-section-title">
                    <AppIcon name="audit" :size="18" class="text-emerald-700" />
                    <h2>Prescription Details</h2>
                </div>
                <div class="rx-meta-grid">
                    <div class="rx-meta-item">
                        <small>Prescription Date</small>
                        <strong>{{ p.prescription_date }}</strong>
                    </div>
                    <div class="rx-meta-item">
                        <small>Valid Until</small>
                        <strong>{{ p.expires_on || '—' }}</strong>
                    </div>
                    <div class="rx-meta-item">
                        <small>Linked Appointment</small>
                        <strong v-if="p.appointment">
                            <RouterLink v-if="context.allowed('appointments')" class="rx-text-link" :to="`/app/appointments/${p.appointment_id}`">
                                {{ p.appointment.appointment_number }}
                            </RouterLink>
                            <span v-else>{{ p.appointment.appointment_number }}</span>
                        </strong>
                        <strong v-else>—</strong>
                    </div>
                    <div v-if="p.diagnosis" class="rx-meta-item rx-span-full">
                        <small>Clinical Indication / Diagnosis</small>
                        <p>{{ p.diagnosis }}</p>
                    </div>
                    <div v-if="p.notes" class="rx-meta-item rx-span-full">
                        <small>Patient Notes</small>
                        <p>{{ p.notes }}</p>
                    </div>
                    <div v-if="p.internal_notes" class="rx-meta-item rx-span-full is-muted">
                        <small>Internal Notes (Staff Only)</small>
                        <p>{{ p.internal_notes }}</p>
                    </div>
                    <div v-if="p.cancellation_reason" class="rx-meta-item rx-span-full is-danger">
                        <small>Cancellation Reason</small>
                        <p>{{ p.cancellation_reason }}</p>
                    </div>
                </div>
            </section>

            <section class="clinic-panel rx-section mt-5">
                <div class="rx-section-title">
                    <AppIcon name="pill" :size="18" class="text-emerald-700" />
                    <h2>Medication Orders</h2>
                    <span class="rx-count-pill">{{ p.items.length }} {{ p.items.length === 1 ? 'item' : 'items' }}</span>
                </div>

                <div class="rx-orders-wrap">
                    <table class="rx-orders-table">
                        <thead>
                            <tr>
                                <th>Medication</th>
                                <th>Dose</th>
                                <th>Route</th>
                                <th>Frequency</th>
                                <th>Duration</th>
                                <th>Qty</th>
                                <th>Instructions</th>
                                <th>Dispensing</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in p.items" :key="item.id">
                                <td>
                                    <div class="font-semibold text-slate-900">{{ item.medication_name }}</div>
                                    <div v-if="item.strength || item.dosage_form" class="text-xs text-slate-500 mt-0.5">
                                        {{ [item.strength, item.dosage_form].filter(Boolean).join(' · ') }}
                                    </div>
                                </td>
                                <td>{{ item.dose }}</td>
                                <td>{{ options.routes[item.route] }}</td>
                                <td>{{ item.frequency === 'custom' ? item.custom_frequency : options.frequencies[item.frequency] }}</td>
                                <td>{{ item.duration }}</td>
                                <td class="font-semibold text-slate-900">{{ formatQty(item.quantity) }}</td>
                                <td class="text-slate-600">{{ item.instructions || '—' }}</td>
                                <td>
                                    <div class="flex flex-col items-start gap-1">
                                        <PrescriptionStatusBadge :status="item.status" :labels="options.statuses" />
                                        <small class="text-[11px] text-slate-500 whitespace-nowrap">{{ formatQty(item.dispensed_quantity) }} dispensed</small>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="clinic-panel rx-section mt-5">
                <div class="rx-section-title">
                    <AppIcon name="activity" :size="18" class="text-emerald-700" />
                    <h2>Activity / History</h2>
                </div>

                <ul v-if="history?.data?.length" class="rx-timeline">
                    <li v-for="event in history.data" :key="event.id" class="rx-timeline-item">
                        <span class="rx-timeline-dot"></span>
                        <div class="min-w-0 flex-1">
                            <strong class="capitalize text-slate-900">{{ formatEventTitle(event.action) }}</strong>
                            <span class="text-slate-500"> by {{ event.actor_name || 'System' }}</span>
                        </div>
                        <time class="text-xs text-slate-400 whitespace-nowrap">{{ formatTimestamp(event.created_at) }}</time>
                    </li>
                </ul>
                <p v-else class="text-sm text-slate-500">No activity recorded yet.</p>

                <div v-if="history?.last_page > 1" class="rx-form-actions">
                    <button class="btn-secondary" :disabled="history.current_page <= 1" @click="historyPage(history.current_page - 1)">Previous</button>
                    <button class="btn-secondary" :disabled="history.current_page >= history.last_page" @click="historyPage(history.current_page + 1)">Next</button>
                </div>
            </section>
        </template>
    </div>
</template>

<style scoped>
.rx-show-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
    margin-top: 8px;
}
.rx-show-title-row {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.rx-show-title-row h1 {
    font-size: 26px;
    font-weight: 800;
    color: #0f172a;
    margin: 0;
}
.rx-show-subtitle {
    margin: 4px 0 0;
    font-size: 13.5px;
    color: #64748b;
}

.rx-info-card {
    padding: 20px 22px;
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.rx-info-head {
    display: flex;
    align-items: center;
    gap: 14px;
}
.rx-info-head h2 {
    font-size: 17px;
    font-weight: 700;
    color: #0f172a;
    margin: 2px 0;
}
.rx-card-eyebrow {
    display: block;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #067a56;
}
.rx-avatar-lg {
    width: 46px;
    height: 46px;
    border-radius: 12px;
    background: #ecfdf5;
    color: #067a56;
    font-weight: 700;
    font-size: 15px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
}
.rx-avatar-lg.is-doctor {
    background: #eff6ff;
    color: #1d4ed8;
}
.rx-info-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 20px;
    padding-top: 12px;
    border-top: 1px solid #f1f5f9;
}
.rx-info-meta small {
    display: block;
    font-size: 11.5px;
    color: #64748b;
}
.rx-info-meta strong {
    font-size: 13.5px;
    color: #0f172a;
}
.rx-text-link {
    font-size: 13px;
    font-weight: 600;
    color: #067a56;
}
.rx-text-link:hover {
    text-decoration: underline;
}

.rx-section-title {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 16px;
}
.rx-section-title h2 {
    font-size: 16px;
    font-weight: 700;
    margin: 0;
    color: #0f172a;
}
.rx-count-pill {
    margin-left: auto;
    font-size: 12px;
    font-weight: 600;
    padding: 3px 10px;
    border-radius: 999px;
    background: #f1f5f9;
    color: #334155;
}

.rx-meta-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
}
.rx-meta-item {
    padding: 12px 14px;
    border-radius: 9px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
}
.rx-meta-item.is-muted {
    background: #fffbeb;
    border-color: #fde68a;
}
.rx-meta-item.is-danger {
    background: #fff1f2;
    border-color: #fecdd3;
}
.rx-meta-item small {
    display: block;
    font-size: 11.5px;
    color: #64748b;
    margin-bottom: 3px;
}
.rx-meta-item strong,
.rx-meta-item p {
    font-size: 13.5px;
    color: #0f172a;
    margin: 0;
    white-space: pre-wrap;
}
.rx-span-full {
    grid-column: 1 / -1;
}

.rx-orders-wrap {
    overflow-x: auto;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
}
.rx-orders-table {
    width: 100%;
    border-collapse: collapse;
    text-align: left;
    font-size: 13.5px;
}
.rx-orders-table th {
    background: #f8fafc;
    color: #334155;
    font-size: 12px;
    font-weight: 700;
    padding: 12px 14px;
    border-bottom: 1px solid #e2e8f0;
    white-space: nowrap;
}
.rx-orders-table td {
    padding: 14px;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: top;
}
.rx-orders-table tbody tr:last-child td {
    border-bottom: 0;
}

.rx-timeline {
    list-style: none;
    padding: 0;
    margin: 0;
}
.rx-timeline-item {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 0;
    border-bottom: 1px solid #f1f5f9;
    font-size: 13.5px;
}
.rx-timeline-item:last-child {
    border-bottom: 0;
}
.rx-timeline-dot {
    width: 8px;
    height: 8px;
    border-radius: 999px;
    background: #067a56;
    flex-shrink: 0;
}

@media (max-width: 1280px) {
    .rx-orders-table {
        font-size: 12.5px;
    }
    .rx-orders-table th {
        white-space: normal;
        padding: 10px 8px;
        font-size: 11.5px;
    }
    .rx-orders-table td {
        padding: 10px 8px;
        overflow-wrap: anywhere;
    }
}
@media (max-width: 768px) {
    .rx-meta-grid {
        grid-template-columns: 1fr;
    }
}
</style>
