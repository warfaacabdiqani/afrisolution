<script setup>
import { ref } from 'vue';
import { WHATSAPP_SAMPLE_VARIABLES } from '../../config/whatsappVariables';

const copied = ref('');

async function copyToken(token) {
    try {
        await navigator.clipboard?.writeText(token);
        copied.value = token;
        setTimeout(() => {
            if (copied.value === token) copied.value = '';
        }, 1800);
    } catch {
        // Clipboard permission may be unavailable in non-HTTPS contexts.
    }
}
</script>

<template>
    <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50/70 p-4 text-sm text-slate-700">
        <h3 class="font-semibold text-slate-900">Acceptable WhatsApp template variables</h3>
        <p class="mt-1 text-xs leading-5 text-slate-600">
            Use either <strong>named variables</strong> (lowercase letters, numbers, and underscores only, e.g.
            <code>&#123;&#123;customer_name&#125;&#125;</code>) or <strong>numbered variables</strong>
            (<code>&#123;&#123;1&#125;&#125;</code>, <code>&#123;&#123;2&#125;&#125;</code>) when creating templates in Meta.
            Do not mix both formats in the same template, and use Text or None headers without buttons.
        </p>
        <div class="mt-3 flex flex-wrap gap-2">
            <button
                v-for="item in WHATSAPP_SAMPLE_VARIABLES"
                :key="item.token"
                type="button"
                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-xs text-slate-700 transition hover:border-teal-600 hover:text-teal-800"
                :title="`Copy ${item.token} — ${item.label}`"
                @click="copyToken(item.token)"
            >
                <code class="font-semibold text-teal-800">{{ item.token }}</code>
                <span class="text-slate-500">{{ copied === item.token ? 'Copied' : item.label }}</span>
            </button>
        </div>
    </div>
</template>
