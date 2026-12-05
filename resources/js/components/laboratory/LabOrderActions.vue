<script setup>
import { ref, watch, nextTick } from 'vue';
import { useClinicContextStore } from '../../stores/clinicContext';
import { laboratoryService } from '../../services/laboratory';
import { useDetailsMenu } from '../../composables/useDetailsMenu';
import FormErrors from '../ui/FormErrors.vue';

const props = defineProps({ order: Object });
const emit = defineEmits(['changed']);
const context = useClinicContextStore();
const { menuRef, closeMenu } = useDetailsMenu();
const cancel = ref(false);
const reason = ref('');
const busy = ref(false);
const error = ref(null);
const reasonInput = ref(null);

watch(cancel, async open => {
    if (open) {
        await nextTick();
        reasonInput.value?.focus();
    }
});

function trap(event) {
    const elements = [...event.currentTarget.querySelectorAll('button:not(:disabled),textarea')];
    const first = elements[0];
    const last = elements.at(-1);
    if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last?.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first?.focus();
    }
}

async function submitCancel() {
    if (busy.value) return;
    busy.value = true;
    error.value = null;
    try {
        await laboratoryService.cancel(props.order.id, reason.value);
        cancel.value = false;
        reason.value = '';
        emit('changed', 'Laboratory order cancelled.');
    } catch (e) {
        error.value = e;
    } finally {
        busy.value = false;
    }
}
</script>
<template>
    <details ref="menuRef" class="rx-actions">
        <summary aria-label="Laboratory order actions">⋮</summary>
        <div class="rx-menu" @click="closeMenu">
            <RouterLink v-if="order.editable && context.can('laboratory.update')" :to="`/app/laboratory/${order.id}/edit`">Edit Order</RouterLink>
            <RouterLink v-if="context.can('laboratory.print')" :to="`/app/laboratory/${order.id}/print`">Print Request</RouterLink>
            <RouterLink v-if="context.can('laboratory.create')" :to="`/app/laboratory/create?duplicate=${order.id}`">Duplicate</RouterLink>
            <RouterLink v-if="context.allowed('patients')" :to="`/app/patients/${order.patient_id}/laboratory`">Patient Lab Tab</RouterLink>
            <RouterLink v-if="order.appointment_id && context.allowed('appointments')" :to="`/app/appointments/${order.appointment_id}`">View Appointment</RouterLink>
            <button v-if="order.status === 'ordered' && context.can('laboratory.cancel')" type="button" @click="cancel = true; error = null">Cancel Order</button>
        </div>
    </details>
    <FormErrors v-if="!cancel" :error="error" />
    <Teleport to="body">
        <div v-if="cancel" class="rx-modal-backdrop" @keydown.esc="!busy && (cancel = false)">
            <section class="clinic-panel rx-modal" role="dialog" aria-modal="true" @keydown.tab="trap" :aria-labelledby="`cancel-lab-title-${order.id}`">
                <h2 :id="`cancel-lab-title-${order.id}`">Cancel {{ order.order_number }}?</h2>
                <p>The laboratory order record will be retained for clinical audit history.</p>
                <form @submit.prevent="submitCancel">
                    <label class="field">
                        Cancellation Reason *
                        <textarea ref="reasonInput" v-model="reason" required maxlength="2000" autofocus></textarea>
                    </label>
                    <FormErrors :error="error" />
                    <div class="rx-form-actions">
                        <button type="button" class="btn-secondary" :disabled="busy" @click="cancel = false">Keep Order</button>
                        <button class="btn" :disabled="busy || !reason.trim()">{{ busy ? 'Cancelling…' : 'Cancel Order' }}</button>
                    </div>
                </form>
            </section>
        </div>
    </Teleport>
</template>
