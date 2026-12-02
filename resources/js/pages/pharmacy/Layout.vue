<script setup>
import { computed } from 'vue';
import { useClinicContextStore } from '../../stores/clinicContext';

const context = useClinicContextStore();
const features = computed(() => context.data?.features || {});

const tabs = computed(() => [
    { to: '/app/pharmacy/queue', label: 'Dispensing Queue', show: true },
    { to: '/app/pharmacy/pos', label: 'Walk-in POS', show: context.can('pharmacy.sales.create') && context.allowed('billing') },
    { to: '/app/pharmacy/inventory', label: 'Inventory & Batches', show: Boolean(features.value.medicine_inventory) },
    { to: '/app/pharmacy/alerts', label: 'Stock Alerts', show: Boolean(features.value.stock_alerts) },
    { to: '/app/pharmacy/suppliers', label: 'Suppliers', show: Boolean(features.value.suppliers) },
    { to: '/app/pharmacy/purchases', label: 'Purchases', show: Boolean(features.value.purchases) },
    { to: '/app/pharmacy/sales', label: 'Billing & Sales', show: true },
].filter(tab => tab.show));
</script>

<template>
    <div>
        <header class="patient-page-header">
            <div>
                <p class="patient-breadcrumb"><RouterLink to="/app/dashboard">Dashboard</RouterLink><span>/</span>Pharmacy</p>
                <h1>Pharmacy</h1>
                <p>Dispense clinic and dental prescriptions, manage FEFO stock, suppliers, and pharmacy billing.</p>
            </div>
            <div class="flex gap-2">
                <RouterLink v-if="context.allowed('prescriptions')" class="btn-secondary" to="/app/prescriptions">Prescriptions</RouterLink>
                <RouterLink v-if="context.allowed('settings')" class="btn-secondary" to="/app/settings/pharmacy">Pharmacy Settings</RouterLink>
            </div>
        </header>

        <nav class="clinic-tabs mb-6" aria-label="Pharmacy sections">
            <RouterLink v-for="tab in tabs" :key="tab.to" :to="tab.to">{{ tab.label }}</RouterLink>
        </nav>

        <RouterView />
    </div>
</template>
