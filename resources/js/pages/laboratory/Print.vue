<script setup>
import { ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import { laboratoryService } from '../../services/laboratory';
import FormErrors from '../../components/ui/FormErrors.vue';
import '../../../css/prescriptions.css';

const route = useRoute();
const html = ref('');
const frame = ref(null);
const error = ref(null);
const ready = ref(false);

onMounted(async () => {
    try {
        html.value = (await laboratoryService.print(route.params.id)).data;
    } catch (e) {
        error.value = e;
    }
});

function print() {
    frame.value?.contentWindow.focus();
    frame.value?.contentWindow.print();
}
</script>
<template>
    <div class="patient-page-header">
        <div>
            <p class="patient-breadcrumb">
                <RouterLink :to="`/app/laboratory/${route.params.id}`">← Laboratory Order</RouterLink>
            </p>
            <h1>Print Laboratory Request</h1>
        </div>
        <button class="btn" :disabled="!ready" @click="print">Print</button>
    </div>
    <FormErrors :error="error" />
    <iframe v-if="html" ref="frame" :srcdoc="html" class="rx-print-frame" title="Laboratory request preview" @load="ready = true"></iframe>
</template>
