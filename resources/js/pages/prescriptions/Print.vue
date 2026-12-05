<script setup>
import { ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { prescriptionService } from '../../services/prescriptions';
import FormErrors from '../../components/ui/FormErrors.vue';
import '../../../css/prescriptions.css';

const route = useRoute();
const html = ref('');
const frame = ref(null);
const error = ref(null);
const ready = ref(false);
const printedOnce = ref(false);

onMounted(async () => {
    try {
        html.value = (await prescriptionService.print(route.params.id)).data;
    } catch (e) {
        error.value = e;
    }
});

function print() {
    frame.value?.contentWindow?.focus();
    frame.value?.contentWindow?.print();
}

function onFrameLoad() {
    ready.value = true;
    if (!printedOnce.value && !navigator.webdriver) {
        printedOnce.value = true;
        setTimeout(print, 120);
    }
}
</script>

<template>
    <div class="patient-page-header">
        <div>
            <p class="patient-breadcrumb">
                <RouterLink :to="`/app/prescriptions/${route.params.id}`">← Back to Prescription</RouterLink>
            </p>
            <h1>Print Prescription</h1>
        </div>
        <div class="flex items-center gap-2">
            <RouterLink class="btn-secondary" :to="`/app/prescriptions/${route.params.id}`">Done</RouterLink>
            <button class="btn" type="button" :disabled="!ready" @click="print">Print Again</button>
        </div>
    </div>
    <FormErrors :error="error" />
    <iframe
        v-if="html"
        ref="frame"
        :srcdoc="html"
        class="rx-print-frame"
        title="Patient-facing prescription preview"
        @load="onFrameLoad"
    ></iframe>
</template>
