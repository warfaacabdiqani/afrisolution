<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useClinicContextStore } from '../../stores/clinicContext';
import { billingApi } from '../../services/billing';
import AppIcon from '../../components/ui/AppIcon.vue';
import FormErrors from '../../components/ui/FormErrors.vue';

const router = useRouter();
const context = useClinicContextStore();

const isSalon = computed(() => context.businessTypeSlug === 'beauty-salon');
const hasClinical = computed(() => context.hasBusinessModule('clinical'));

const form = reactive({
    branch_id: context.data?.branch?.id || context.data?.branches?.[0]?.id || '',
    customer_type: hasClinical.value ? 'patient' : (isSalon.value ? 'salon_client' : 'walk_in'),
    customer_id: '',
    customer_name: '',
    discount: '0.00',
    items: [{ description: '', quantity: 1, unit_price: '' }],
});

const billingSettings = ref({ currency: 'USD', tax_rate: 0, discount_policy: 'approval_required' });
const search = ref('');
const customers = ref([]);
const selectedCustomer = ref(null);
const searching = ref(false);
const saving = ref(false);
const error = ref(null);
let searchTimer;

const subtotal = computed(() => form.items.reduce((sum, item) => {
    const qty = Number(item.quantity) || 0;
    const price = Number(item.unit_price) || 0;
    return sum + (qty * price);
}, 0));

const discountAmount = computed(() => {
    if (billingSettings.value.discount_policy === 'disabled') return 0;
    return Math.min(subtotal.value, Math.max(0, Number(form.discount) || 0));
});

const taxAmount = computed(() => {
    const taxable = Math.max(0, subtotal.value - discountAmount.value);
    const rate = Number(billingSettings.value.tax_rate) || 0;
    return (taxable * rate) / 100;
});

const totalAmount = computed(() => Math.max(0, subtotal.value - discountAmount.value + taxAmount.value));
const money = val => Number(val || 0).toFixed(2);

function addItem() {
    if (form.items.length < 50) {
        form.items.push({ description: '', quantity: 1, unit_price: '' });
    }
}

function removeItem(index) {
    if (form.items.length > 1) {
        form.items.splice(index, 1);
    }
}

function chooseCustomer(c) {
    selectedCustomer.value = c;
    form.customer_id = c.id;
    customers.value = [];
    search.value = '';
}

function clearCustomer() {
    selectedCustomer.value = null;
    form.customer_id = '';
}

function onSearchInput() {
    clearTimeout(searchTimer);
    if (form.customer_type === 'walk_in') return;
    searchTimer = setTimeout(loadCustomers, 250);
}

async function loadCustomers() {
    if (form.customer_type === 'walk_in') {
        customers.value = [];
        return;
    }
    searching.value = true;
    try {
        const { data } = await billingApi.customers({
            type: form.customer_type,
            search: search.value,
            branch_id: form.branch_id,
        }, { headers: context.headers() });
        customers.value = data.data || [];
    } catch (e) {
        error.value = e;
    } finally {
        searching.value = false;
    }
}

watch(() => [form.customer_type, form.branch_id], () => {
    clearCustomer();
    customers.value = [];
    if (form.customer_type !== 'walk_in') {
        loadCustomers();
    }
});

onMounted(async () => {
    try {
        const { data } = await billingApi.list({ page: 1 }, { headers: context.headers() });
        if (data.settings) billingSettings.value = data.settings;
    } catch {
        // Use defaults if settings probe fails
    }
    if (form.customer_type !== 'walk_in') {
        loadCustomers();
    }
});

async function submit() {
    if (saving.value) return;
    saving.value = true;
    error.value = null;
    try {
        const payload = {
            branch_id: Number(form.branch_id),
            customer_type: form.customer_type,
            customer_id: form.customer_type === 'walk_in' ? null : Number(form.customer_id),
            customer_name: form.customer_type === 'walk_in' ? form.customer_name : null,
            discount: billingSettings.value.discount_policy === 'disabled' ? '0.00' : (form.discount || '0.00'),
            items: form.items.map(item => ({
                description: item.description,
                quantity: Number(item.quantity),
                unit_price: Number(item.unit_price).toFixed(2),
            })),
        };
        const { data } = await billingApi.create(payload, { headers: context.headers() });
        await router.push(`/app/billing/invoices/${data.data.id}`);
    } catch (e) {
        error.value = e;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="space-y-5">
        <header class="patient-page-header">
            <div>
                <p class="patient-breadcrumb">
                    <RouterLink to="/app/billing/invoices">← Billing</RouterLink>
                </p>
                <h1>New Invoice</h1>
                <p>Create a manual invoice for clinic, lab, salon, or walk-in charges.</p>
            </div>
        </header>

        <FormErrors :error="error" />

        <form class="clinic-panel p-6 space-y-6" @submit.prevent="submit">
            <div class="grid gap-4 md:grid-cols-2">
                <label class="field">
                    <span>Branch *</span>
                    <select v-model="form.branch_id" required>
                        <option v-for="b in context.data?.branches || []" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                </label>

                <label class="field">
                    <span>Customer Type *</span>
                    <select v-model="form.customer_type">
                        <option v-if="hasClinical" value="patient">Patient</option>
                        <option v-if="isSalon" value="salon_client">Client</option>
                        <option value="walk_in">Walk-in Customer</option>
                    </select>
                </label>

                <div v-if="form.customer_type === 'walk_in'" class="md:col-span-2">
                    <label class="field">
                        <span>Customer Name *</span>
                        <input v-model="form.customer_name" type="text" required maxlength="150" placeholder="Enter walk-in customer name" />
                    </label>
                </div>

                <div v-else class="md:col-span-2">
                    <span class="block text-sm font-semibold text-slate-700 mb-1.5">
                        {{ form.customer_type === 'salon_client' ? 'Select Client *' : 'Select Patient *' }}
                    </span>
                    <div v-if="selectedCustomer" class="flex items-center justify-between rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5">
                        <div>
                            <strong class="text-slate-900">{{ selectedCustomer.name }}</strong>
                            <span class="ml-2 text-xs text-slate-600">{{ selectedCustomer.code }} {{ selectedCustomer.phone ? `· ${selectedCustomer.phone}` : '' }}</span>
                        </div>
                        <button type="button" class="btn-secondary" @click="clearCustomer">Change</button>
                    </div>
                    <template v-else>
                        <input
                            v-model="search"
                            type="search"
                            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            placeholder="Search by name, ID, or phone..."
                            @input="onSearchInput"
                        />
                        <div v-if="searching" class="mt-2 text-xs text-slate-500">Searching…</div>
                        <div v-else-if="customers.length" class="mt-2 max-h-48 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
                            <button
                                v-for="c in customers"
                                :key="c.id"
                                type="button"
                                class="flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-emerald-50"
                                @click="chooseCustomer(c)"
                            >
                                <span class="font-medium text-slate-900">{{ c.name }}</span>
                                <span class="text-xs text-slate-500">{{ c.code }} {{ c.phone ? `· ${c.phone}` : '' }}</span>
                            </button>
                        </div>
                    </template>
                </div>
            </div>

            <div class="border-t border-slate-200 pt-5">
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-base font-bold text-slate-900">Line Items</h2>
                    <button type="button" class="btn-secondary" @click="addItem">+ Add Item</button>
                </div>

                <div class="space-y-3">
                    <div
                        v-for="(item, idx) in form.items"
                        :key="idx"
                        class="grid gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3 md:grid-cols-12 items-end"
                    >
                        <label class="field md:col-span-6">
                            <span>Description *</span>
                            <input v-model="item.description" type="text" required maxlength="255" placeholder="e.g. Dressing / Procedure / Certificate" />
                        </label>
                        <label class="field md:col-span-2">
                            <span>Quantity *</span>
                            <input v-model.number="item.quantity" type="number" min="1" max="1000000" required />
                        </label>
                        <label class="field md:col-span-3">
                            <span>Unit Price ({{ billingSettings.currency }}) *</span>
                            <input v-model="item.unit_price" type="number" min="0" step="0.01" max="9999999.99" required />
                        </label>
                        <div class="md:col-span-1 flex justify-end">
                            <button type="button" class="btn-secondary" :disabled="form.items.length <= 1" @click="removeItem(idx)">×</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid gap-4 border-t border-slate-200 pt-5 md:grid-cols-2 items-start">
                <div>
                    <label v-if="billingSettings.discount_policy !== 'disabled'" class="field max-w-xs">
                        <span>Discount ({{ billingSettings.currency }})</span>
                        <input v-model="form.discount" type="number" min="0" step="0.01" :max="subtotal.toFixed(2)" />
                    </label>
                    <p v-else class="text-xs text-slate-500">Discounts are disabled in billing settings.</p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-slate-50 p-4 space-y-1.5 text-sm">
                    <div class="flex justify-between">
                        <span class="text-slate-600">Subtotal</span>
                        <strong>{{ billingSettings.currency }} {{ money(subtotal) }}</strong>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-600">Discount</span>
                        <span>{{ billingSettings.currency }} {{ money(discountAmount) }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-600">Tax ({{ billingSettings.tax_rate }}%)</span>
                        <span>{{ billingSettings.currency }} {{ money(taxAmount) }}</span>
                    </div>
                    <div class="flex justify-between border-t border-slate-200 pt-2 text-base font-bold text-slate-900">
                        <span>Total</span>
                        <span>{{ billingSettings.currency }} {{ money(totalAmount) }}</span>
                    </div>
                </div>
            </div>

            <div class="flex justify-end gap-3 border-t border-slate-200 pt-4">
                <RouterLink class="btn-secondary" to="/app/billing/invoices">Cancel</RouterLink>
                <button
                    class="btn inline-flex items-center gap-2"
                    type="submit"
                    :disabled="saving || (form.customer_type !== 'walk_in' && !form.customer_id)"
                >
                    <AppIcon name="check" :size="16" />
                    <span>{{ saving ? 'Creating…' : 'Create Invoice' }}</span>
                </button>
            </div>
        </form>
    </div>
</template>
