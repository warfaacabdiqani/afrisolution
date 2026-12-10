<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api from '../../services/api';
import FormErrors from '../ui/FormErrors.vue';
import { WHATSAPP_SAMPLE_VARIABLES, parseTemplateVariables } from '../../config/whatsappVariables';

const props = defineProps({
    endpoint: { type: String, required: true },
    headers: { type: Object, default: () => ({}) },
    purposes: { type: Array, default: null },
    disabled: { type: Boolean, default: false },
});

const emit = defineEmits(['created', 'cancel']);

const languages = [
    ['en_US', 'English (US) — en_US'],
    ['en', 'English — en'],
    ['so', 'Somali — so'],
    ['ar', 'Arabic — ar'],
];

const form = reactive({
    name: '',
    category: 'UTILITY',
    language: 'en_US',
    purpose: 'general',
    header_text: '',
    body_text: '',
    footer_text: '',
    examples: { header: [], body: [] },
});

const busy = ref(false);
const error = ref(null);
const parsed = computed(() => parseTemplateVariables(form.header_text, form.body_text));

function syncExampleSlots(kind, tokens) {
    const current = form.examples[kind];
    form.examples[kind] = tokens.map((_, index) => current[index] ?? '');
}

watch(() => parsed.value.header, tokens => syncExampleSlots('header', tokens), { immediate: true });
watch(() => parsed.value.body, tokens => syncExampleSlots('body', tokens), { immediate: true });

function normalizeName() {
    form.name = form.name.toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '');
}

function insertBodyToken(token) {
    const spacer = form.body_text && !form.body_text.endsWith(' ') && !form.body_text.endsWith('\n') ? ' ' : '';
    form.body_text = `${form.body_text}${spacer}${token}`;
}

async function submit() {
    if (busy.value || props.disabled || parsed.value.error) return;
    busy.value = true;
    error.value = null;
    try {
        const payload = {
            name: form.name,
            category: form.category,
            language: form.language,
            header_text: form.header_text || null,
            body_text: form.body_text,
            footer_text: form.footer_text || null,
            examples: {
                header: form.examples.header,
                body: form.examples.body,
            },
        };
        if (props.purposes?.length) payload.purpose = form.purpose;
        const response = await api.post(props.endpoint, payload, { headers: props.headers });
        emit('created', response.data.data);
    } catch (e) {
        error.value = e;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <form class="mt-4 mb-6 rounded-xl border border-slate-200 bg-slate-50/60 p-5" @submit.prevent="submit">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h3 class="text-base font-semibold text-slate-900">Create WhatsApp Template</h3>
                <p class="text-xs text-slate-600">Submits directly to Meta for approval. Meta usually approves Utility templates within minutes.</p>
            </div>
            <button type="button" class="btn-secondary" @click="emit('cancel')">Cancel</button>
        </div>

        <FormErrors :error="error" />
        <p v-if="parsed.error" role="alert" class="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800">{{ parsed.error }}</p>

        <div class="form-grid mt-4">
            <label class="field">
                Template Name
                <input v-model.trim="form.name" required maxlength="200" pattern="[a-z0-9_]+" placeholder="appointment_reminder" @blur="normalizeName">
                <small>Lowercase letters, numbers, and underscores only.</small>
            </label>
            <label class="field">
                Category
                <select v-model="form.category" required>
                    <option value="UTILITY">UTILITY</option>
                    <option value="MARKETING">MARKETING</option>
                </select>
            </label>
            <label class="field">
                Language
                <select v-model="form.language" required>
                    <option v-for="[code, label] in languages" :key="code" :value="code">{{ label }}</option>
                </select>
            </label>
            <label v-if="purposes?.length" class="field">
                Afriso Purpose
                <select v-model="form.purpose" required>
                    <option v-for="purpose in purposes" :key="purpose" :value="purpose">{{ purpose }}</option>
                </select>
            </label>
            <label class="field sm:col-span-2">
                Header Text (optional)
                <input v-model="form.header_text" maxlength="60" placeholder="Update from {{business_name}}">
                <small>Text only (up to 60 characters). Image headers and buttons are not supported.</small>
            </label>
            <div class="field sm:col-span-2">
                <label class="field">
                    Body Text
                    <textarea v-model="form.body_text" rows="4" required maxlength="1024" placeholder="Hello {{customer_name}}, your appointment with {{staff_name}} is on {{appointment_date}} at {{appointment_time}}." />
                </label>
                <div class="mt-2 flex flex-wrap items-center gap-1.5">
                    <span class="text-xs font-medium text-slate-600">Insert variable:</span>
                    <button
                        v-for="item in WHATSAPP_SAMPLE_VARIABLES"
                        :key="item.token"
                        type="button"
                        class="rounded-md border border-slate-200 bg-white px-2 py-0.5 text-xs text-teal-800 hover:border-teal-600"
                        :title="item.label"
                        @click="insertBodyToken(item.token)"
                    >
                        {{ item.token }}
                    </button>
                    <button
                        type="button"
                        class="rounded-md border border-slate-200 bg-white px-2 py-0.5 text-xs text-slate-700 hover:border-teal-600"
                        @click="insertBodyToken(`{{${parsed.body.length + 1}}}`)"
                    >
                        &#123;&#123;{{ parsed.body.length + 1 }}&#125;&#125;
                    </button>
                </div>
            </div>
            <label class="field sm:col-span-2">
                Footer Text (optional)
                <input v-model="form.footer_text" maxlength="60" placeholder="Afriso">
            </label>
        </div>

        <div v-if="parsed.header.length || parsed.body.length" class="mt-4 rounded-lg border border-slate-200 bg-white p-4">
            <h4 class="text-sm font-semibold text-slate-900">Sample values for Meta review</h4>
            <p class="text-xs text-slate-500">Meta requires one example value for each variable before accepting a template.</p>
            <div class="form-grid mt-3">
                <label v-for="(token, index) in parsed.header" :key="`ex-h-${token}`" class="field">
                    Header sample ({{ token }})
                    <input v-model="form.examples.header[index]" required maxlength="200" placeholder="Example value">
                </label>
                <label v-for="(token, index) in parsed.body" :key="`ex-b-${token}`" class="field">
                    Body sample ({{ token }})
                    <input v-model="form.examples.body[index]" required maxlength="200" placeholder="Example value">
                </label>
            </div>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-3">
            <button class="btn" :disabled="busy || disabled || Boolean(parsed.error)">
                {{ busy ? 'Submitting to Meta...' : 'Create & Submit Template' }}
            </button>
        </div>
    </form>
</template>
