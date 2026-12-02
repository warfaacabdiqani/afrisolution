<script setup>
defineProps({
    status: String,
    labels: Object,
});
</script>
<template>
    <span class="rx-status" :class="status === 'cancelled' ? 'rx-status-cancelled' : 'rx-status-active'">
        {{ labels?.[status] || (status === 'cancelled' ? 'Cancelled' : 'Ordered / Sent') }}
    </span>
</template>
