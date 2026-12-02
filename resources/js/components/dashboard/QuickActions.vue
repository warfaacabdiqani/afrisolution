<script setup>
import AppIcon from '../ui/AppIcon.vue';
import DashboardSection from './DashboardSection.vue';
defineProps({ actions: Array });
</script>
<template>
    <DashboardSection v-if="actions.length" title="Quick Actions" icon="activity">
        <div class="clinic-quick-actions">
            <RouterLink v-for="action in actions" :key="action.key" :to="action.to" :class="action.tone">
                <span class="clinic-quick-icon"><AppIcon :name="action.icon" :size="20" /></span>
                <strong>{{ action.label }}</strong>
                <small>{{ action.description }}</small>
            </RouterLink>
        </div>
    </DashboardSection>
</template>
