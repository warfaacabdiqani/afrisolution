<script setup>
import AppIcon from '../ui/AppIcon.vue';
defineProps({ business: Object, today: String });
</script>
<template>
    <div class="clinic-dashboard-header">
        <div class="clinic-dashboard-welcome">
            <p class="clinic-welcome-eyebrow">Welcome back,</p>
            <h1>{{ business.name }}</h1>
            <span class="clinic-welcome-subtitle">Here's what's happening at your {{ business.workspace_label }} today.</span>
        </div>
        <div class="clinic-header-actions">
            <div class="clinic-date-pill">
                <AppIcon name="calendar" :size="17" />
                <time>{{ new Date(today + 'T12:00:00').toLocaleDateString(undefined, { weekday: 'long', month: 'short', day: 'numeric', year: 'numeric' }) }}</time>
            </div>
        </div>
    </div>
</template>
