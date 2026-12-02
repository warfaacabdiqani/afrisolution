<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { pharmacyService } from '../../services/pharmacy';
import { useClinicContextStore } from '../../stores/clinicContext';
import FormErrors from '../../components/ui/FormErrors.vue';

const context = useClinicContextStore();
const scope = computed(() => `${context.data?.clinic.id || ''}`);

const rows = ref(null);
const search = ref('');
const status = ref('');
const error = ref(null);
const modalError = ref(null);
const notice = ref('');
const busy = ref(false);
const saving = ref(false);
const modal = ref(false);

const form = reactive({
    id: null, name: '', code: '', contact_name: '', phone: '', email: '', address: '', tax_number: '', notes: '',
});

let generation = 0;

async function load(page = 1) {
    const token = ++generation;
    busy.value = true;
    error.value = null;
    try {
        const res = await pharmacyService.suppliers({ search: search.value || undefined, status: status.value || undefined, page });
        if (token !== generation) return;
        rows.value = res.data.data;
    } catch (e) {
        if (token === generation) error.value = e;
    } finally {
        if (token === generation) busy.value = false;
    }
}

function open(row = null) {
    modalError.value = null;
    Object.assign(form, { id: null, name: '', code: '', contact_name: '', phone: '', email: '', address: '', tax_number: '', notes: '' }, row || {});
    modal.value = true;
}

async function save() {
    if (saving.value) return;
    saving.value = true;
    modalError.value = null;
    try {
        await pharmacyService.saveSupplier(form.id, {
            name: form.name,
            code: form.code || null,
            contact_name: form.contact_name || null,
            phone: form.phone || null,
            email: form.email || null,
            address: form.address || null,
            tax_number: form.tax_number || null,
            notes: form.notes || null,
        });
        modal.value = false;
        notice.value = form.id ? 'Supplier updated.' : 'Supplier added.';
        await load();
    } catch (e) {
        modalError.value = e;
    } finally {
        saving.value = false;
    }
}

async function toggleArchive(row) {
    error.value = null;
    try {
        await pharmacyService.archiveSupplier(row.id);
        notice.value = row.status === 'archived' ? 'Supplier restored.' : 'Supplier archived.';
        await load();
    } catch (e) {
        error.value = e;
    }
}

watch(scope, () => {
    ++generation;
    rows.value = null;
    if (context.allowed('pharmacy')) load(1);
}, { immediate: true });

onUnmounted(() => { ++generation; });
</script>

<template>
    <div>
        <p v-if="notice" class="clinic-trial mb-4" role="status">
            {{ notice }}
            <button type="button" class="ml-auto" aria-label="Dismiss notification" @click="notice = ''">×</button>
        </p>

        <div class="flex flex-wrap justify-between gap-3 mb-4">
            <form class="clinic-panel patient-filters flex-1" @submit.prevent="load(1)">
                <input v-model="search" class="filter-input" type="search" placeholder="Search supplier name, code, contact or phone..." />
                <select v-model="status" class="compact-select" @change="load(1)">
                    <option value="">All statuses</option>
                    <option value="active">Active</option>
                    <option value="archived">Archived</option>
                </select>
                <button class="btn-secondary" type="submit">Filter</button>
            </form>
            <button v-if="context.can('pharmacy.suppliers.manage')" class="btn self-center" type="button" @click="open()">+ Add Supplier</button>
        </div>

        <FormErrors :error="error" />

        <section class="clinic-panel overflow-x-auto">
            <p v-if="busy" class="p-6" role="status">Loading suppliers…</p>
            <table v-else-if="rows" class="w-full text-left text-sm">
                <thead>
                    <tr><th class="p-4">Supplier</th><th class="p-4">Code</th><th class="p-4">Contact</th><th class="p-4">Status</th><th class="p-4">Actions</th></tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows.data" :key="row.id" class="border-t border-slate-200">
                        <td class="p-4 font-semibold">{{ row.name }}<div class="text-xs font-normal text-slate-500">{{ row.address }}</div></td>
                        <td class="p-4">{{ row.code || '—' }}</td>
                        <td class="p-4">{{ row.contact_name || '—' }}<div class="text-xs text-slate-500">{{ [row.phone, row.email].filter(Boolean).join(' · ') }}</div></td>
                        <td class="p-4 capitalize">{{ row.status }}</td>
                        <td class="p-4">
                            <div class="flex gap-2">
                                <button v-if="context.can('pharmacy.suppliers.manage')" class="btn-secondary" type="button" @click="open(row)">Edit</button>
                                <button v-if="context.can('pharmacy.suppliers.manage')" class="btn-secondary" type="button" @click="toggleArchive(row)">{{ row.status === 'archived' ? 'Restore' : 'Archive' }}</button>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="!rows.data.length"><td colspan="5" class="p-6 text-slate-500">No suppliers added yet.</td></tr>
                </tbody>
            </table>
        </section>

        <div v-if="modal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <section class="clinic-panel w-full max-w-xl p-6" role="dialog" aria-modal="true">
                <h2 class="text-lg font-bold mb-4">{{ form.id ? 'Edit Supplier' : 'New Supplier' }}</h2>
                <FormErrors :error="modalError" />
                <form class="form-grid" @submit.prevent="save">
                    <label class="field">Supplier name *<input v-model.trim="form.name" required maxlength="150" /></label>
                    <label class="field">Code<input v-model.trim="form.code" maxlength="40" pattern="[A-Za-z0-9._-]+" /></label>
                    <label class="field">Contact person<input v-model.trim="form.contact_name" maxlength="150" /></label>
                    <label class="field">Phone<input v-model.trim="form.phone" maxlength="40" /></label>
                    <label class="field">Email<input v-model.trim="form.email" type="email" maxlength="150" /></label>
                    <label class="field">Tax number<input v-model.trim="form.tax_number" maxlength="80" /></label>
                    <label class="field col-span-full">Address<textarea v-model.trim="form.address" maxlength="2000"></textarea></label>
                    <label class="field col-span-full">Notes<textarea v-model.trim="form.notes" maxlength="2000"></textarea></label>
                    <div class="col-span-full flex justify-end gap-2 pt-3">
                        <button class="btn-secondary" type="button" :disabled="saving" @click="modal = false">Cancel</button>
                        <button class="btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save Supplier' }}</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
</template>
