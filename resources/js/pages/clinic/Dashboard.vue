<script setup>
import { onMounted } from 'vue';
import { useClinicDashboardStore } from '../../stores/clinicDashboard';
import AppIcon from '../../components/ui/AppIcon.vue';
import FormErrors from '../../components/ui/FormErrors.vue';
import AppointmentCalendar from '../../components/clinic/AppointmentCalendar.vue';
import DashboardHeader from '../../components/dashboard/DashboardHeader.vue';
import DashboardStatsGrid from '../../components/dashboard/DashboardStatsGrid.vue';
import DashboardSection from '../../components/dashboard/DashboardSection.vue';
import BusinessInformation from '../../components/dashboard/BusinessInformation.vue';
import QuickActions from '../../components/dashboard/QuickActions.vue';
const dashboard = useClinicDashboardStore();
function initials(name) {
    return String(name || '')
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map(part => part[0]?.toUpperCase() || '')
        .join('') || 'P';
}
onMounted(() => dashboard.load());
</script>
<template>
    <FormErrors :error="dashboard.error" />
    <div v-if="dashboard.error" class="clinic-panel" role="alert"><h2>Unable to load dashboard</h2><p class="my-3">Please try again to load current business information.</p><button class="btn" @click="dashboard.load">Try again</button></div>
    <div v-else-if="dashboard.busy || !dashboard.data" class="clinic-skeleton-grid" role="status" aria-label="Loading dashboard"><div v-for="n in 7" :key="n" class="clinic-skeleton"></div></div>
    <template v-else>
        <DashboardHeader :business="dashboard.business" :today="dashboard.data.today" />
        <DashboardStatsGrid :widgets="dashboard.widgets" />
        <div class="clinic-dashboard-middle">
            <DashboardSection v-if="dashboard.sections.appointments" :title="dashboard.sections.appointments.title" icon="calendar">
                <template #action><RouterLink class="clinic-card-action-link" to="/app/appointments">View all →</RouterLink></template>
                <div v-if="dashboard.sections.appointments.items.length" class="clinic-dashboard-list">
                    <RouterLink v-for="a in dashboard.sections.appointments.items" :key="a.id" :to="`/app/appointments/${a.id}`" class="clinic-list-row">
                        <time class="clinic-time-badge">{{ a.starts_at.slice(11, 16) }}</time>
                        <span class="clinic-row-main">
                            <strong>{{ a.patient.full_name }}</strong>
                            <small>{{ a.doctor.full_name }} · {{ a.type || 'Appointment' }}</small>
                        </span>
                        <span class="clinic-status-chip" :class="`status-${a.status}`">{{ a.status.replaceAll('_', ' ') }}</span>
                    </RouterLink>
                </div>
                <div v-else class="clinic-empty">
                    <span class="clinic-empty-icon mint"><AppIcon name="calendar" :size="24" /></span>
                    <strong>No appointments scheduled for today.</strong>
                    <p>Your daily schedule will appear here.</p>
                </div>
            </DashboardSection>
            <DashboardSection v-if="dashboard.sections.recent_customers" :title="dashboard.sections.recent_customers.title" icon="members">
                <template #action><RouterLink class="clinic-card-action-link" to="/app/patients">View all →</RouterLink></template>
                <div v-if="dashboard.sections.recent_customers.items.length" class="clinic-dashboard-list">
                    <RouterLink v-for="patient in dashboard.sections.recent_customers.items" :key="patient.id" :to="`/app/patients/${patient.id}`" class="clinic-list-row">
                        <span class="clinic-patient-avatar">{{ initials(patient.full_name) }}</span>
                        <span class="clinic-row-main">
                            <strong>{{ patient.full_name }}</strong>
                            <small class="capitalize">{{ patient.gender }} · {{ patient.age === null ? 'Age unknown' : `${patient.age} years` }}</small>
                        </span>
                        <time class="clinic-date-chip">{{ new Date(patient.registered_at).toLocaleDateString() }}</time>
                    </RouterLink>
                </div>
                <div v-else class="clinic-empty">
                    <span class="clinic-empty-icon mint"><AppIcon name="patient" :size="24" /></span>
                    <strong>No patients have been registered yet.</strong>
                    <p>Recent registrations will appear here.</p>
                </div>
            </DashboardSection>
            <BusinessInformation v-if="dashboard.sections.business_information" :section="dashboard.sections.business_information" :business="dashboard.business" />
        </div>
        <div class="clinic-dashboard-bottom">
            <QuickActions :actions="dashboard.quickActions" />
            <AppointmentCalendar v-if="dashboard.sections.calendar" :today="dashboard.sections.calendar.today" :dates="dashboard.sections.calendar.dates" :enabled="true" />
        </div>
    </template>
</template>

<style scoped>
.clinic-dashboard-middle, .clinic-dashboard-bottom { grid-template-columns: repeat(auto-fit, minmax(min(100%, 300px), 1fr)); }
.clinic-dashboard-middle > :only-child { max-width: 760px; width: 100%; }
@media (max-width: 600px) { .clinic-dashboard-middle, .clinic-dashboard-bottom { grid-template-columns: 1fr; } }
</style>
