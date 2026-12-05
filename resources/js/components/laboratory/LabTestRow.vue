<script setup>
import { ref, onUnmounted } from 'vue';
import { useClinicContextStore } from '../../stores/clinicContext';
import { laboratoryService } from '../../services/laboratory';
import FormErrors from '../ui/FormErrors.vue';

const props = defineProps({
    item: Object,
    index: Number,
    options: Object,
});
defineEmits(['remove']);

const context = useClinicContextStore();
const results = ref([]);
const error = ref(null);
const savingCatalog = ref(false);
let timer;
let sequence = 0;

function searchTests() {
    props.item.lab_test_id = null;
    clearTimeout(timer);
    timer = setTimeout(async () => {
        const current = ++sequence;
        error.value = null;
        const term = (props.item.test_name || '').trim().toLowerCase();
        try {
            const catalog = (await laboratoryService.tests(props.item.test_name)).data.data;
            if (current !== sequence) return;
            const presets = (props.options?.common_tests || [])
                .filter(t => !term || t.name.toLowerCase().includes(term) || (t.code || '').toLowerCase().includes(term))
                .filter(t => !catalog.some(c => c.name.toLowerCase() === t.name.toLowerCase()))
                .map(t => ({ ...t, id: null, preset: true }));
            results.value = [...catalog, ...presets].slice(0, 15);
        } catch (e) {
            if (current === sequence) error.value = e;
        }
    }, 220);
}

function chooseTest(test) {
    props.item.lab_test_id = test.id || null;
    props.item.test_name = test.name;
    props.item.test_code = test.code || '';
    props.item.category = test.category || '';
    props.item.specimen_type = test.specimen_type || '';
    if (test.price !== undefined && test.price !== null) {
        props.item.unit_price = test.price;
    }
    results.value = [];
}

async function addToCatalog() {
    if (!props.item.test_name || savingCatalog.value) return;
    savingCatalog.value = true;
    error.value = null;
    try {
        const saved = (await laboratoryService.createTest({
            name: props.item.test_name,
            code: props.item.test_code || null,
            category: props.item.category || null,
            specimen_type: props.item.specimen_type || null,
            price: props.item.unit_price ? Number(props.item.unit_price) : 0,
        })).data.data;
        chooseTest(saved);
    } catch (e) {
        error.value = e;
    } finally {
        savingCatalog.value = false;
    }
}

onUnmounted(() => {
    clearTimeout(timer);
    sequence++;
});
</script>
<template>
    <div class="rx-medication">
        <div class="rx-row-actions">
            <strong>Test #{{ index + 1 }}</strong>
            <button type="button" class="btn-secondary" @click="$emit('remove')">Remove</button>
        </div>
        <div class="rx-med-grid">
            <div class="md:col-span-2">
                <label class="field">
                    Laboratory Test Name *
                    <input v-model="item.test_name" required maxlength="255" placeholder="Search or type lab test (e.g. Complete Blood Count)" autocomplete="off" @input="searchTests" @focus="searchTests">
                </label>
                <div v-if="results.length" class="rx-search-results">
                    <button v-for="t in results" :key="`${t.id ?? 'preset'}-${t.name}`" type="button" @click="chooseTest(t)">
                        {{ t.name }} <span v-if="t.code">({{ t.code }})</span> · {{ options?.categories?.[t.category] || t.category || 'General' }}
                    </button>
                </div>
                <button v-if="context.can('laboratory.tests.manage') && item.test_name && !item.lab_test_id" type="button" class="btn-secondary mt-2" :disabled="savingCatalog" @click="addToCatalog">
                    {{ savingCatalog ? 'Saving…' : '+ Save to clinic lab catalog' }}
                </button>
            </div>
            <label class="field">
                Test Code
                <input v-model="item.test_code" maxlength="50" placeholder="e.g. CBC">
            </label>
            <label class="field">
                Category
                <select v-model="item.category">
                    <option value="">Select category</option>
                    <option v-for="(label, key) in options?.categories" :key="key" :value="key">{{ label }}</option>
                </select>
            </label>
            <label class="field">
                Specimen Type
                <select v-model="item.specimen_type">
                    <option value="">Select specimen</option>
                    <option v-for="(label, key) in options?.specimen_types" :key="key" :value="key">{{ label }}</option>
                </select>
            </label>
            <label class="field">
                Price
                <input v-model="item.unit_price" type="number" min="0" step="0.01" max="9999999.99" placeholder="0.00">
            </label>
            <label class="field md:col-span-2">
                Instructions / Specimen Notes (optional)
                <input v-model="item.instructions" maxlength="2000" placeholder="e.g. Fasting sample required">
            </label>
        </div>
        <FormErrors :error="error" />
    </div>
</template>
