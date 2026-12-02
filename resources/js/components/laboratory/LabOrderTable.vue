<script setup>
import LabStatusBadge from './LabStatusBadge.vue';
import LabOrderActions from './LabOrderActions.vue';

defineProps({
    rows: Array,
    labels: Object,
    priorities: Object,
    hidePatient: Boolean,
});
defineEmits(['changed']);

const formatDate = value => new Date(`${value}T12:00:00`).toLocaleDateString(undefined, {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
});
</script>
<template>
    <div class="rx-desktop table-scroll">
        <table class="rx-table">
            <thead>
                <tr>
                    <th>Order ID</th>
                    <th v-if="!hidePatient">Patient</th>
                    <th>Tests Ordered</th>
                    <th>Ordered By</th>
                    <th>Date</th>
                    <th>Priority</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="order in rows" :key="order.id">
                    <td>
                        <RouterLink :to="`/app/laboratory/${order.id}`">{{ order.order_number }}</RouterLink>
                    </td>
                    <td v-if="!hidePatient">
                        <div class="rx-patient">
                            <span class="rx-avatar">{{ order.patient.full_name.split(' ').map(n => n[0]).slice(0, 2).join('') }}</span>
                            <div>
                                <strong>{{ order.patient.full_name }}</strong>
                                <small>{{ order.patient.patient_number }}</small>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div class="flex flex-wrap gap-1.5">
                            <span v-for="item in order.items" :key="item.id" class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">
                                {{ item.test_name }}
                            </span>
                        </div>
                        <small v-if="order.clinical_indication">{{ order.clinical_indication }}</small>
                    </td>
                    <td>
                        {{ order.doctor.full_name }}
                        <small>{{ order.doctor.specialty }}</small>
                    </td>
                    <td class="rx-nowrap">{{ formatDate(order.order_date) }}</td>
                    <td class="capitalize">{{ priorities?.[order.priority] || order.priority }}</td>
                    <td><LabStatusBadge :status="order.status" :labels="labels" /></td>
                    <td>
                        <div class="rx-row-actions">
                            <RouterLink class="btn-secondary" :to="`/app/laboratory/${order.id}`">View</RouterLink>
                            <LabOrderActions :order="order" @changed="$emit('changed', $event)" />
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    <div class="rx-mobile">
        <article v-for="order in rows" :key="order.id" class="rx-mobile-card">
            <div class="rx-row-actions">
                <strong>{{ order.order_number }}</strong>
                <LabStatusBadge :status="order.status" :labels="labels" />
            </div>
            <h3 v-if="!hidePatient">{{ order.patient.full_name }}</h3>
            <p class="mt-2">
                <strong>Tests:</strong> {{ order.items.map(i => i.test_name).join(', ') }}
            </p>
            <p>{{ order.doctor.full_name }} · {{ formatDate(order.order_date) }} · {{ priorities?.[order.priority] || order.priority }}</p>
            <div class="rx-row-actions">
                <RouterLink class="btn-secondary" :to="`/app/laboratory/${order.id}`">View</RouterLink>
                <LabOrderActions :order="order" @changed="$emit('changed', $event)" />
            </div>
        </article>
    </div>
</template>
