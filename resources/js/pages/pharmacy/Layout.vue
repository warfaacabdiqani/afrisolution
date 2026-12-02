<script setup>
import { computed } from 'vue';
import { useClinicContextStore } from '../../stores/clinicContext';
import AppIcon from '../../components/ui/AppIcon.vue';

const context = useClinicContextStore();
const features = computed(() => context.data?.features || {});

const tabs = computed(() => [
    { to: '/app/pharmacy/queue', label: 'Dispensing Queue', icon: 'members', show: true },
    { to: '/app/pharmacy/pos', label: 'Walk-in POS', icon: 'cart', show: context.can('pharmacy.sales.create') && context.allowed('billing') },
    { to: '/app/pharmacy/inventory', label: 'Inventory & Batches', icon: 'dashboard', show: Boolean(features.value.medicine_inventory) },
    { to: '/app/pharmacy/alerts', label: 'Stock Alerts', icon: 'bell', show: Boolean(features.value.stock_alerts) },
    { to: '/app/pharmacy/suppliers', label: 'Suppliers', icon: 'truck', show: Boolean(features.value.suppliers) },
    { to: '/app/pharmacy/purchases', label: 'Purchases', icon: 'basket', show: Boolean(features.value.purchases) },
    { to: '/app/pharmacy/sales', label: 'Billing & Sales', icon: 'reports', show: true },
].filter(tab => tab.show));
</script>

<template>
    <div class="pharmacy-shell">
        <header class="pharmacy-page-header">
            <div class="pharmacy-header-main">
                <p class="pharmacy-breadcrumb">
                    <RouterLink to="/app/dashboard" class="pharmacy-breadcrumb-home">
                        <AppIcon name="home" :size="14" />
                        <span>Dashboard</span>
                    </RouterLink>
                    <AppIcon name="chevronRight" :size="13" class="pharmacy-breadcrumb-sep" />
                    <span class="pharmacy-breadcrumb-current">Pharmacy</span>
                </p>
                <div class="pharmacy-title-row">
                    <span class="pharmacy-title-badge">
                        <AppIcon name="pill" :size="22" />
                    </span>
                    <div>
                        <h1>Pharmacy</h1>
                        <p class="pharmacy-subtitle">Dispense clinic and dental prescriptions, manage FEFO stock, suppliers, and pharmacy billing.</p>
                    </div>
                </div>
            </div>
            <div class="pharmacy-header-actions">
                <RouterLink v-if="context.allowed('prescriptions')" class="pharmacy-action-pill" to="/app/prescriptions">
                    <AppIcon name="audit" :size="16" />
                    <span>Prescriptions</span>
                </RouterLink>
                <RouterLink v-if="context.allowed('settings')" class="pharmacy-action-pill" to="/app/settings/pharmacy">
                    <AppIcon name="settings" :size="16" />
                    <span>Pharmacy Settings</span>
                </RouterLink>
            </div>
        </header>

        <nav class="pharmacy-tabs" aria-label="Pharmacy sections">
            <RouterLink v-for="tab in tabs" :key="tab.to" :to="tab.to" class="pharmacy-tab-pill">
                <AppIcon :name="tab.icon" :size="16" />
                <span>{{ tab.label }}</span>
            </RouterLink>
        </nav>

        <RouterView />
    </div>
</template>

<style scoped>
.pharmacy-shell {
    display: flex;
    flex-direction: column;
    gap: 18px;
}

.pharmacy-page-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px;
}

.pharmacy-header-main {
    display: flex;
    flex-direction: column;
    gap: 10px;
    min-width: 0;
}

.pharmacy-breadcrumb {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-size: 12.5px;
    color: #5c7c70;
}

.pharmacy-breadcrumb-home {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    color: #057a55;
    font-weight: 600;
    text-decoration: none;
}

.pharmacy-breadcrumb-home:hover {
    text-decoration: underline;
}

.pharmacy-breadcrumb-sep {
    color: #8ba89c;
}

.pharmacy-breadcrumb-current {
    color: #37574c;
    font-weight: 500;
}

.pharmacy-title-row {
    display: flex;
    align-items: center;
    gap: 14px;
}

.pharmacy-title-badge {
    display: grid;
    place-items: center;
    width: 46px;
    height: 46px;
    border-radius: 50%;
    background: linear-gradient(135deg, #10b981, #057a55);
    color: #ffffff;
    box-shadow: 0 6px 16px -4px rgba(5, 122, 85, 0.35);
    flex-shrink: 0;
}

.pharmacy-title-row h1 {
    font-size: 27px;
    font-weight: 800;
    letter-spacing: -0.025em;
    line-height: 1.15;
    color: #0a241b;
}

.pharmacy-subtitle {
    margin-top: 3px;
    font-size: 13.5px;
    color: #527266;
}

.pharmacy-header-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}

.pharmacy-action-pill {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 8px 15px;
    border-radius: 9999px;
    border: 1px solid #d5e5dd;
    background: #ffffff;
    color: #1e3a2f;
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
    box-shadow: 0 2px 6px rgba(6, 78, 59, 0.05);
    transition: border-color 0.15s ease, background 0.15s ease, color 0.15s ease;
}

.pharmacy-action-pill svg {
    color: #057a55;
}

.pharmacy-action-pill:hover {
    border-color: #10b981;
    background: #f0fdf7;
    color: #065f46;
}

.pharmacy-tabs {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 9px;
}

.pharmacy-tab-pill {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 8px 15px;
    border-radius: 9999px;
    border: 1px solid #d7e7df;
    background: #ffffff;
    color: #1e3a2f;
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
    white-space: nowrap;
    box-shadow: 0 2px 6px rgba(6, 78, 59, 0.04);
    transition: border-color 0.15s ease, background 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
}

.pharmacy-tab-pill svg {
    color: #057a55;
    flex-shrink: 0;
}

.pharmacy-tab-pill:hover {
    border-color: #6ee7b7;
    background: #f2fbf7;
}

.pharmacy-tab-pill.router-link-active {
    background: linear-gradient(135deg, #0b7a53, #056142);
    border-color: #056142;
    color: #ffffff;
    box-shadow: 0 5px 14px -4px rgba(5, 122, 85, 0.42);
}

.pharmacy-tab-pill.router-link-active svg {
    color: #ffffff;
}

@media (max-width: 600px) {
    .pharmacy-title-row h1 {
        font-size: 23px;
    }

    .pharmacy-tabs {
        flex-wrap: nowrap;
        overflow-x: auto;
        padding-bottom: 4px;
    }
}
</style>
