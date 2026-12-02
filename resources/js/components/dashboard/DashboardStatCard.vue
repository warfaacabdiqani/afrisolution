<script setup>
import { computed } from 'vue';
import AppIcon from '../ui/AppIcon.vue';
const props = defineProps({ widget: Object });
const value = computed(() => {
    if (!props.widget.available || props.widget.value === null) return 'Unavailable';
    if (props.widget.format === 'currency') return new Intl.NumberFormat(undefined, { style: 'currency', currency: props.widget.currency }).format(props.widget.value);
    if (props.widget.format === 'number') return new Intl.NumberFormat().format(props.widget.value);
    return props.widget.value;
});
</script>
<template>
    <section class="clinic-panel clinic-kpi" :class="`tone-${widget.tone || 'mint'}`" :data-widget="widget.key">
        <span class="clinic-kpi-icon" :class="widget.tone"><AppIcon :name="widget.icon" :size="24" /></span>
        <div class="clinic-kpi-body">
            <h2>{{ widget.label }}</h2>
            <strong>{{ value }}</strong>
            <p>{{ widget.description }}</p>
            <RouterLink v-if="widget.key === 'monthly_revenue' && widget.available" class="clinic-kpi-link" to="/app/billing/invoices">
                <span>View Billing</span>
                <AppIcon name="arrowRight" :size="13" />
            </RouterLink>
        </div>
    </section>
</template>
