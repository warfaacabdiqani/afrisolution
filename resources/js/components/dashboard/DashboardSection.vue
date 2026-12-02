<script setup>
import AppIcon from '../ui/AppIcon.vue';
defineProps({ title: String, icon: String });
</script>
<template>
    <section class="clinic-panel clinic-dashboard-card">
        <div class="clinic-card-heading">
            <div class="clinic-card-title">
                <span v-if="icon" class="clinic-card-icon"><AppIcon :name="icon" :size="17" /></span>
                <h2>{{ title }}</h2>
            </div>
            <slot name="action" />
        </div>
        <slot />
    </section>
</template>
