<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import api from '../../services/api';
import FormErrors from '../ui/FormErrors.vue';
import { whatsappParameterLabel } from '../../config/whatsappVariables';

const props = defineProps({
    templates: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    canSend: { type: Boolean, default: false },
    enabled: { type: Boolean, default: false },
});

const rules = ref([]);
const fields = ref([]);
const drafts = reactive({});
const loading = ref(true);
const busy = ref('');
const running = ref(false);
const error = ref(null);
const notice = ref('');

const sendableTemplates = computed(() => props.templates.filter(item => item.sendable));

function templateFor(templateId) {
    return props.templates.find(item => item.id === templateId) || null;
}

function initDraft(rule) {
    drafts[rule.event_key] = {
        enabled: Boolean(rule.enabled),
        platform_whatsapp_template_id: rule.platform_whatsapp_template_id || null,
        days_offset: rule.days_offset ?? 0,
        parameter_map: {
            header: [...(rule.parameter_map?.header || [])].map(item => ({ source: item.source || 'business_name', value: item.value || '' })),
            body: [...(rule.parameter_map?.body || [])].map(item => ({ source: item.source || 'customer_name', value: item.value || '' })),
        },
    };
    syncMapSlots(rule.event_key);
}

function syncMapSlots(eventKey) {
    const draft = drafts[eventKey];
    if (!draft) return;
    const schema = templateFor(draft.platform_whatsapp_template_id)?.parameter_schema;
    if (!schema) {
        draft.parameter_map = { header: [], body: [] };
        return;
    }
    const allowedKeys = new Set(fields.value.map(item => item.key));
    for (const part of ['header', 'body']) {
        const count = schema[part] || 0;
        const names = schema[`${part}_names`] || [];
        const current = draft.parameter_map[part] || [];
        draft.parameter_map[part] = Array.from({ length: count }, (_, index) => {
            if (current[index]?.source) return { ...current[index] };
            const autoSource = names[index] && allowedKeys.has(names[index]) && names[index] !== 'custom'
                ? names[index]
                : (index === 0 ? 'customer_name' : 'business_name');
            return { source: autoSource, value: '' };
        });
    }
}

async function load() {
    loading.value = true;
    error.value = null;
    try {
        const response = await api.get('/v1/platform/whatsapp/automations');
        fields.value = response.data.fields || [];
        rules.value = response.data.data || [];
        for (const rule of rules.value) initDraft(rule);
    } catch (e) {
        error.value = e;
    } finally {
        loading.value = false;
    }
}

async function save(rule) {
    if (busy.value) return;
    busy.value = rule.event_key;
    error.value = null;
    notice.value = '';
    try {
        const response = await api.put(`/v1/platform/whatsapp/automations/${rule.event_key}`, drafts[rule.event_key]);
        Object.assign(rule, response.data.data);
        initDraft(rule);
        notice.value = `${rule.label} automation saved.`;
    } catch (e) {
        error.value = e;
    } finally {
        busy.value = '';
    }
}

async function runNow() {
    if (running.value) return;
    running.value = true;
    error.value = null;
    notice.value = '';
    try {
        const response = await api.post('/v1/platform/whatsapp/automations/run');
        const counts = response.data.data;
        notice.value = `Reminder check finished: ${counts.trial_reminder} trial reminder(s) and ${counts.overdue} overdue notice(s) queued.`;
        await load();
    } catch (e) {
        error.value = e;
    } finally {
        running.value = false;
    }
}

onMounted(load);
</script>

<template>
    <section class="settings-card">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2>Automated Notifications</h2>
                <p>Link approved templates to business onboarding, trial reminders, and overdue notices.</p>
            </div>
            <button v-if="canSend" type="button" class="btn-secondary" :disabled="running || !enabled" @click="runNow">
                {{ running ? 'Checking...' : 'Run Reminders Now' }}
            </button>
        </header>

        <FormErrors :error="error" />
        <p v-if="notice" class="mb-4 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800" role="status">{{ notice }}</p>
        <p v-if="!enabled" class="mb-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">
            Enable WhatsApp in System Settings → Notifications before automated messages can send.
        </p>

        <div v-if="loading" class="text-sm text-slate-600">Loading automations...</div>
        <div v-else class="space-y-5">
            <form
                v-for="rule in rules"
                :key="rule.event_key"
                class="rounded-xl border border-slate-200 p-5"
                @submit.prevent="save(rule)"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">{{ rule.label }}</h3>
                        <p class="text-sm text-slate-600">{{ rule.description }}</p>
                        <p v-if="rule.last_run_at" class="mt-1 text-xs text-slate-500">
                            Last checked: {{ new Date(rule.last_run_at).toLocaleString() }}
                        </p>
                    </div>
                    <label class="toggle-row">
                        <input v-model="drafts[rule.event_key].enabled" type="checkbox" :disabled="!canManage">
                        Enabled
                    </label>
                </div>

                <div class="form-grid mt-4">
                    <label class="field">
                        Approved Template
                        <select
                            v-model.number="drafts[rule.event_key].platform_whatsapp_template_id"
                            :disabled="!canManage"
                            @change="syncMapSlots(rule.event_key)"
                        >
                            <option :value="null">None selected</option>
                            <option v-for="tpl in sendableTemplates" :key="tpl.id" :value="tpl.id">
                                {{ tpl.name }} ({{ tpl.language }})
                            </option>
                        </select>
                    </label>

                    <label v-if="rule.supports_days" class="field">
                        {{ rule.days_label }}
                        <input
                            v-model.number="drafts[rule.event_key].days_offset"
                            type="number"
                            min="0"
                            max="60"
                            :disabled="!canManage"
                        >
                    </label>
                </div>

                <div
                    v-if="templateFor(drafts[rule.event_key].platform_whatsapp_template_id)?.parameter_schema"
                    class="mt-4 rounded-lg border border-slate-200 bg-slate-50/70 p-4"
                >
                    <h4 class="text-sm font-semibold text-slate-900">Variable mapping</h4>
                    <div class="form-grid mt-3">
                        <template v-for="part in ['header', 'body']" :key="part">
                            <div
                                v-for="(entry, index) in drafts[rule.event_key].parameter_map[part]"
                                :key="`${rule.event_key}-${part}-${index}`"
                                class="space-y-2"
                            >
                                <label class="field">
                                    {{ whatsappParameterLabel(templateFor(drafts[rule.event_key].platform_whatsapp_template_id).parameter_schema, part, index) }}
                                    <select v-model="entry.source" :disabled="!canManage">
                                        <option v-for="field in fields" :key="field.key" :value="field.key">
                                            {{ field.label }}
                                        </option>
                                    </select>
                                </label>
                                <label v-if="entry.source === 'custom'" class="field">
                                    Custom text
                                    <input v-model="entry.value" maxlength="1000" :disabled="!canManage" required>
                                </label>
                            </div>
                        </template>
                    </div>
                </div>

                <div v-if="canManage" class="mt-4">
                    <button class="btn" :disabled="busy === rule.event_key">
                        {{ busy === rule.event_key ? 'Saving...' : 'Save Automation' }}
                    </button>
                </div>
            </form>

            <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs leading-5 text-slate-600">
                <strong>Scheduler note:</strong> Trial reminders and overdue notices run automatically via Laravel's scheduler
                (<code>php artisan schedule:run</code>) and require the recipient business/owner to have an international
                phone number starting with <code>+</code>.
            </div>
        </div>
    </section>
</template>
