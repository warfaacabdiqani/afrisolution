<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useBillingLedger } from '../../composables/useBillingLedger';
import { billingApi } from '../../services/billing';
import AppIcon from '../../components/ui/AppIcon.vue';
import FormErrors from '../../components/ui/FormErrors.vue';
import BillingSources from '../../components/salon/BillingSources.vue';

const props = defineProps({ customer: { type: Object, default: null } });
const router = useRouter();

const {
    context,
    data,
    stats,
    settings,
    filters,
    error,
    busy,
    loading,
    amount,
    method,
    reference,
    methods,
    invoiceId,
    load,
    resetFilters,
    pay,
    voidInvoice,
    refundPayment,
} = useBillingLedger(() => props.customer);

const activeTab = ref('invoices');
const pendingItems = ref([]);
const pendingLoading = ref(false);
const pendingError = ref(null);
const issuingSource = ref('');

const voidModal = ref(false);
const voidReason = ref('');
const refundTarget = ref(null);
const refundReason = ref('');

const customerLabel = computed(() => context.label('customer', 'Customer'));
const money = value => Number(value ?? 0).toFixed(2);
const sourceLabel = source => ({
    dental_treatment: 'Dental Treatment',
    lab_order: 'Laboratory',
    pharmacy_sale: 'Pharmacy',
    clinic_appointment: 'Consultation',
    clinic_appointment_deposit: 'Appointment Deposit',
    salon_appointment: 'Appointment',
    salon_appointment_deposit: 'Salon Deposit',
    dental_plan_deposit: 'Dental Deposit',
    manual: 'Manual Invoice',
}[source?.type] || 'Charge');

const primaryStats = computed(() => {
    if (stats.value?.currencies?.length) {
        const first = stats.value.currencies[0];
        return {
            currency: first.currency,
            invoiced: first.total_invoiced,
            collected: first.total_collected,
            outstanding: first.outstanding,
            openCount: (stats.value.unpaid_count || 0) + (stats.value.partial_count || 0),
        };
    }
    const rows = data.value?.data || [];
    const cur = rows[0]?.currency || settings.value.currency || 'USD';
    let inv = 0;
    let col = 0;
    let out = 0;
    let open = 0;
    for (const r of rows) {
        if (r.status === 'void') continue;
        inv += Number(r.total || 0);
        col += Number(r.paid || 0);
        out += Number(r.balance || 0);
        if (['unpaid', 'partial'].includes(r.status)) open++;
    }
    return {
        currency: cur,
        invoiced: inv.toFixed(2),
        collected: col.toFixed(2),
        outstanding: out.toFixed(2),
        openCount: open,
    };
});

function formatDate(iso) {
    if (!iso) return '—';
    try {
        return new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    } catch {
        return iso.slice(0, 10);
    }
}

function formatDateTime(iso) {
    if (!iso) return '—';
    try {
        return new Date(iso).toLocaleString();
    } catch {
        return iso;
    }
}

async function openPendingTab() {
    activeTab.value = 'pending';
    pendingLoading.value = true;
    pendingError.value = null;
    try {
        const res = await billingApi.pending({ headers: context.headers() });
        pendingItems.value = res.data.data || [];
    } catch (e) {
        pendingError.value = e;
    } finally {
        pendingLoading.value = false;
    }
}

async function issuePending(item) {
    const key = `${item.source_type}:${item.source_id}`;
    if (issuingSource.value) return;
    issuingSource.value = key;
    pendingError.value = null;
    try {
        const res = await billingApi.createFromSource(item.source_type, item.source_id, { headers: context.headers() });
        await router.push(`/app/billing/invoices/${res.data.data.id}`);
    } catch (e) {
        pendingError.value = e;
    } finally {
        issuingSource.value = '';
    }
}

function fillFullBalance() {
    if (data.value?.balance) {
        amount.value = data.value.balance;
    }
}

async function submitVoid() {
    if (!voidReason.value.trim()) return;
    const ok = await voidInvoice(voidReason.value.trim());
    if (ok) {
        voidModal.value = false;
        voidReason.value = '';
    }
}

async function submitRefund() {
    if (!refundTarget.value || !refundReason.value.trim()) return;
    const ok = await refundPayment(refundTarget.value.id, refundReason.value.trim());
    if (ok) {
        refundTarget.value = null;
        refundReason.value = '';
    }
}
</script>

<template>
    <div class="billing-page space-y-5">
        <header class="patient-page-header">
            <div>
                <p v-if="invoiceId" class="patient-breadcrumb">
                    <RouterLink to="/app/billing/invoices">← Invoices</RouterLink>
                </p>
                <p v-else-if="!customer" class="patient-breadcrumb">
                    <RouterLink to="/app/dashboard">Dashboard</RouterLink>
                    <span>/</span>
                    Billing
                </p>
                <h1>{{ invoiceId ? (data?.number || 'Invoice') : 'Billing' }}</h1>
                <p>Invoices and recorded payments.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <RouterLink
                    v-if="!invoiceId && !customer && context.can('billing.create')"
                    class="btn inline-flex items-center gap-2"
                    to="/app/billing/invoices/create"
                >
                    <span>+ New Invoice</span>
                </RouterLink>
                <RouterLink class="btn-secondary" to="/app/billing/report">Billing Report</RouterLink>
                <RouterLink v-if="context.allowed('settings')" class="btn-secondary" to="/app/settings/billing">Billing Settings</RouterLink>
            </div>
        </header>

        <FormErrors :error="error" />

        <template v-if="!invoiceId && !customer">
            <div class="billing-kpis">
                <section class="clinic-panel billing-kpi">
                    <span class="billing-kpi-icon is-mint"><AppIcon name="revenue" :size="22" /></span>
                    <div>
                        <small>Total Invoiced</small>
                        <strong>{{ primaryStats.currency }} {{ primaryStats.invoiced }}</strong>
                    </div>
                </section>
                <section class="clinic-panel billing-kpi">
                    <span class="billing-kpi-icon is-blue"><AppIcon name="check" :size="22" /></span>
                    <div>
                        <small>Collected</small>
                        <strong>{{ primaryStats.currency }} {{ primaryStats.collected }}</strong>
                    </div>
                </section>
                <section class="clinic-panel billing-kpi">
                    <span class="billing-kpi-icon is-amber"><AppIcon name="trial" :size="22" /></span>
                    <div>
                        <small>Outstanding</small>
                        <strong>{{ primaryStats.currency }} {{ primaryStats.outstanding }}</strong>
                    </div>
                </section>
                <section class="clinic-panel billing-kpi">
                    <span class="billing-kpi-icon is-rose"><AppIcon name="payment" :size="22" /></span>
                    <div>
                        <small>Open Invoices</small>
                        <strong>{{ primaryStats.openCount }}</strong>
                    </div>
                </section>
            </div>

            <div v-if="context.can('billing.create')" class="flex gap-2 border-b border-slate-200 pb-2">
                <button
                    type="button"
                    class="rounded-lg px-4 py-2 text-sm font-semibold"
                    :class="activeTab === 'invoices' ? 'bg-teal-700 text-white' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'"
                    @click="activeTab = 'invoices'"
                >
                    Invoices
                </button>
                <button
                    type="button"
                    class="rounded-lg px-4 py-2 text-sm font-semibold"
                    :class="activeTab === 'pending' ? 'bg-teal-700 text-white' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50'"
                    @click="openPendingTab"
                >
                    Ready to Bill
                </button>
            </div>
        </template>

        <BillingSources v-if="activeTab === 'invoices' && !invoiceId && !customer && context.businessTypeSlug === 'beauty-salon' && context.can('billing.create')" />

        <section v-if="activeTab === 'pending' && !invoiceId && !customer" class="clinic-panel overflow-hidden" aria-label="Ready to bill">
            <div class="p-4 border-b border-slate-200 flex items-center justify-between gap-3 flex-wrap">
                <div>
                    <h2 class="text-base font-bold text-slate-900">Ready to Bill Queue</h2>
                    <p class="text-xs text-slate-500">Completed consultations, lab orders, pharmacy sales, and salon services awaiting an invoice.</p>
                </div>
                <button type="button" class="btn-secondary" :disabled="pendingLoading" @click="openPendingTab">Refresh</button>
            </div>
            <FormErrors :error="pendingError" class="m-4" />
            <p v-if="pendingLoading" class="p-6 text-sm text-slate-500" role="status">Loading unbilled items…</p>
            <p v-else-if="!pendingItems.length" class="p-6 text-sm text-slate-500">No completed unbilled charges found.</p>
            <div v-else class="overflow-x-auto">
                <table class="billing-table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Type</th>
                            <th>{{ customerLabel }}</th>
                            <th>Description</th>
                            <th>Branch</th>
                            <th>Date</th>
                            <th>Amount</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in pendingItems" :key="`${item.source_type}-${item.source_id}`">
                            <td class="font-semibold text-slate-900">{{ item.reference }}</td>
                            <td><span class="billing-source-pill">{{ item.label }}</span></td>
                            <td>{{ item.customer_name }}</td>
                            <td class="text-slate-600">{{ item.description }}</td>
                            <td>{{ item.branch_name || '—' }}</td>
                            <td>{{ item.date || '—' }}</td>
                            <td class="font-semibold">{{ item.currency }} {{ money(item.total) }}</td>
                            <td>
                                <button
                                    type="button"
                                    class="btn"
                                    :disabled="issuingSource === `${item.source_type}:${item.source_id}`"
                                    @click="issuePending(item)"
                                >
                                    {{ issuingSource === `${item.source_type}:${item.source_id}` ? 'Creating…' : 'Create Invoice' }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <template v-if="activeTab === 'invoices'">
            <form
                v-if="!invoiceId && !customer"
                class="clinic-panel p-4 flex flex-wrap items-end gap-3"
                @submit.prevent="load(1)"
            >
                <label class="field flex-1 min-w-[200px]">
                    <span>Search</span>
                    <input v-model="filters.search" type="search" placeholder="Invoice # or customer name..." />
                </label>
                <label class="field">
                    <span>Status</span>
                    <select v-model="filters.status" @change="load(1)">
                        <option value="">All</option>
                        <option value="unpaid">Unpaid</option>
                        <option value="partial">Partial</option>
                        <option value="paid">Paid</option>
                        <option value="void">Void</option>
                    </select>
                </label>
                <label class="field">
                    <span>Source</span>
                    <select v-model="filters.source_type" @change="load(1)">
                        <option value="">All Sources</option>
                        <option value="clinic_appointment">Consultation</option>
                        <option value="lab_order">Laboratory</option>
                        <option value="dental_treatment">Dental Treatment</option>
                        <option value="pharmacy_sale">Pharmacy</option>
                        <option value="salon_appointment">Salon Appointment</option>
                        <option value="manual">Manual Invoice</option>
                    </select>
                </label>
                <label v-if="(context.data?.branches?.length || 0) > 1" class="field">
                    <span>Branch</span>
                    <select v-model="filters.branch_id" @change="load(1)">
                        <option value="">All Branches</option>
                        <option v-for="b in context.data?.branches || []" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
                    </select>
                </label>
                <label class="field">
                    <span>From</span>
                    <input v-model="filters.from" type="date" @change="load(1)" />
                </label>
                <label class="field">
                    <span>To</span>
                    <input v-model="filters.to" type="date" :min="filters.from || undefined" @change="load(1)" />
                </label>
                <button class="btn-secondary" type="submit">Filter</button>
                <button class="btn-secondary" type="button" @click="resetFilters">Reset</button>
            </form>

            <template v-if="data">
                <section v-if="!invoiceId" class="clinic-panel overflow-hidden" aria-label="Invoices">
                    <div class="billing-desktop overflow-x-auto">
                        <table class="billing-table">
                            <thead>
                                <tr>
                                    <th>Invoice</th>
                                    <th>Date</th>
                                    <th>Source</th>
                                    <th>{{ customerLabel }}</th>
                                    <th>Branch</th>
                                    <th>Total</th>
                                    <th>Paid</th>
                                    <th>Balance</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in data.data" :key="row.id">
                                    <td>
                                        <RouterLink class="font-semibold text-emerald-700 hover:underline" :to="'/app/billing/invoices/' + row.id">
                                            {{ row.number }}
                                        </RouterLink>
                                    </td>
                                    <td>{{ formatDate(row.issued_at || row.created_at) }}</td>
                                    <td><span class="billing-source-pill">{{ sourceLabel(row.source) }}</span></td>
                                    <td class="font-medium text-slate-900">{{ row.customer.name }}</td>
                                    <td>{{ row.branch?.name || '—' }}</td>
                                    <td class="font-semibold">{{ row.currency }} {{ money(row.total) }}</td>
                                    <td>{{ money(row.paid) }}</td>
                                    <td class="font-semibold">{{ money(row.balance) }}</td>
                                    <td>
                                        <span class="billing-status-pill" :class="`is-${row.status}`">{{ row.status }}</span>
                                    </td>
                                </tr>
                                <tr v-if="!data.data.length">
                                    <td colspan="9" class="text-center text-slate-500 py-8">No invoices yet.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="billing-mobile">
                        <article v-for="row in data.data" :key="row.id" class="p-4 border-b border-slate-100 space-y-1.5">
                            <div class="flex items-center justify-between gap-2">
                                <RouterLink class="font-bold text-emerald-700" :to="'/app/billing/invoices/' + row.id">{{ row.number }}</RouterLink>
                                <span class="billing-status-pill" :class="`is-${row.status}`">{{ row.status }}</span>
                            </div>
                            <div class="font-semibold text-slate-900">{{ row.customer.name }}</div>
                            <div class="text-xs text-slate-500">{{ sourceLabel(row.source) }} · {{ formatDate(row.issued_at || row.created_at) }} · {{ row.branch?.name }}</div>
                            <div class="text-sm flex justify-between pt-1">
                                <span>Total: <strong>{{ row.currency }} {{ money(row.total) }}</strong></span>
                                <span>Balance: <strong>{{ money(row.balance) }}</strong></span>
                            </div>
                        </article>
                        <p v-if="!data.data.length" class="p-6 text-center text-slate-500">No invoices yet.</p>
                    </div>

                    <div class="p-4 flex items-center gap-3 border-t border-slate-100">
                        <button class="btn-secondary" :disabled="data.current_page <= 1" @click="load(data.current_page - 1)">Previous</button>
                        <span class="text-sm text-slate-600">{{ data.current_page }} / {{ data.last_page }}</span>
                        <button class="btn-secondary" :disabled="data.current_page >= data.last_page" @click="load(data.current_page + 1)">Next</button>
                    </div>
                </section>

                <template v-else>
                    <section class="clinic-panel p-6 space-y-5" aria-label="Invoice details">
                        <div class="flex flex-wrap items-start justify-between gap-4 border-b border-slate-200 pb-4">
                            <div>
                                <div class="flex items-center gap-3 flex-wrap">
                                    <h2 class="text-xl font-bold text-slate-900">{{ data.customer.name }}</h2>
                                    <span class="billing-status-pill" :class="`is-${data.status}`">{{ data.status }}</span>
                                    <span class="billing-source-pill">{{ sourceLabel(data.source) }}</span>
                                </div>
                                <p class="text-sm text-slate-500 mt-1">
                                    {{ customerLabel }} · Branch: {{ data.branch?.name }}
                                    <span v-if="data.issued_at"> · Issued: {{ formatDateTime(data.issued_at) }}</span>
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <RouterLink class="btn-secondary" :to="`/app/billing/invoices/${data.id}/print`" target="_blank">Print Invoice</RouterLink>
                                <button
                                    v-if="context.can('billing.create') && !data.voided_at && data.status !== 'void' && Number(data.paid) === 0"
                                    type="button"
                                    class="btn-secondary text-rose-700 border-rose-200 hover:bg-rose-50"
                                    @click="voidModal = true"
                                >
                                    Void Invoice
                                </button>
                            </div>
                        </div>

                        <div v-if="data.voided_at || data.status === 'void'" class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
                            <strong>Voided Invoice</strong>
                            <span v-if="data.void_reason"> — Reason: {{ data.void_reason }}</span>
                            <span v-if="data.voided_by_name"> (by {{ data.voided_by_name }})</span>
                        </div>

                        <div class="overflow-x-auto">
                            <table class="billing-table">
                                <thead>
                                    <tr>
                                        <th>Description</th>
                                        <th>Quantity</th>
                                        <th>Unit price</th>
                                        <th>Amount</th>
                                        <th v-if="data.snapshot_version >= 2">Discount</th>
                                        <th v-if="data.snapshot_version >= 2">Tax</th>
                                        <th v-if="data.snapshot_version >= 2">Line total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="item in data.items" :key="item.id">
                                        <td>{{ item.description }}</td>
                                        <td>{{ item.quantity }}</td>
                                        <td>{{ money(item.unit_price) }}</td>
                                        <td>{{ money(item.amount) }}</td>
                                        <td v-if="data.snapshot_version >= 2">{{ money(item.discount_amount) }}</td>
                                        <td v-if="data.snapshot_version >= 2">{{ money(item.tax_amount) }}</td>
                                        <td v-if="data.snapshot_version >= 2" class="font-semibold">{{ money(item.line_total) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="ml-auto max-w-xs space-y-1.5 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm">
                            <div class="flex justify-between">
                                <span class="text-slate-600">Subtotal</span>
                                <span>{{ data.currency }} {{ money(data.subtotal) }}</span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-slate-600">Discount · Tax</span>
                                <span>{{ money(data.discount) }} · {{ money(data.tax) }}</span>
                            </div>
                            <div class="flex justify-between border-t border-slate-200 pt-2 font-bold text-slate-900 text-base">
                                <span>Total</span>
                                <span>{{ data.currency }} {{ money(data.total) }}</span>
                            </div>
                            <p class="pt-1 text-right font-medium text-slate-700">Paid: {{ money(data.paid) }} · Balance: {{ money(data.balance) }}</p>
                        </div>
                    </section>

                    <form v-if="context.can('billing.payments') && ['unpaid', 'partial'].includes(data.status) && !data.voided_at" class="clinic-panel p-6 mt-4" @submit.prevent="pay">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h2 class="font-semibold text-lg text-slate-900">Record Payment</h2>
                                <p class="hint">Record a payment already received. This does not charge a card or contact a payment gateway.</p>
                            </div>
                            <button type="button" class="btn-secondary" :disabled="busy" @click="fillFullBalance">
                                Full Balance ({{ data.currency }} {{ money(data.balance) }})
                            </button>
                        </div>
                        <p class="mt-2 text-sm text-slate-700">Total: {{ data.currency }} {{ money(data.total) }} · Paid: {{ money(data.paid) }} · Balance: {{ money(data.balance) }}</p>
                        <div class="form-grid mt-4">
                            <label class="field">Amount<input v-model="amount" type="number" min="0.01" :max="data.balance" step="0.01" required :disabled="busy"></label>
                            <label class="field">Payment Method<select v-model="method" aria-label="Payment Method" :disabled="busy"><option v-for="m in methods" :key="m" :value="m">{{ m.replaceAll('_', ' ') }}</option></select></label>
                            <label class="field">Reference<input v-model="reference" maxlength="255" :disabled="busy" placeholder="Optional receipt / transaction ref"></label>
                        </div>
                        <button class="btn mt-4" :disabled="busy">{{ busy ? 'Recording…' : 'Record Payment' }}</button>
                    </form>

                    <section class="clinic-panel p-6 mt-4" aria-label="Payment history">
                        <h2 class="font-semibold text-lg text-slate-900 mb-3">Payments</h2>
                        <div v-if="data.payments?.length" class="divide-y divide-slate-100">
                            <div v-for="p in data.payments" :key="p.id" class="py-3 flex flex-wrap items-center justify-between gap-3 text-sm">
                                <div class="space-y-0.5">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <span class="billing-status-pill" :class="p.type === 'refund' ? 'is-void' : 'is-paid'">
                                            {{ p.type === 'refund' ? 'Refund' : 'Payment' }}
                                        </span>
                                        <strong class="text-slate-900">{{ data.currency }} {{ money(p.amount) }}</strong>
                                        <span class="capitalize text-slate-600">{{ p.method.replaceAll('_', ' ') }}</span>
                                        <span v-if="p.refunded" class="text-xs text-rose-700 font-semibold">(Refunded)</span>
                                    </div>
                                    <div class="text-xs text-slate-500">
                                        {{ formatDateTime(p.paid_at) }}
                                        <span v-if="p.reference"> · Ref: {{ p.reference }}</span>
                                        <span> · {{ p.recorded_by_name || 'Unknown recorder' }}</span>
                                    </div>
                                </div>
                                <div class="flex items-center gap-2 flex-wrap">
                                    <RouterLink v-if="p.receipt" class="btn-secondary" :to="`/app/billing/payments/${p.id}/receipt`" target="_blank">
                                        {{ p.receipt.number }} · View Receipt
                                    </RouterLink>
                                    <span v-else class="text-xs text-slate-400">Receipt unavailable (historical payment)</span>
                                    <button
                                        v-if="settings.refunds && context.can('billing.payments') && p.type !== 'refund' && !p.refunded && !data.voided_at"
                                        type="button"
                                        class="btn-secondary text-rose-700 border-rose-200 hover:bg-rose-50"
                                        :disabled="busy"
                                        @click="refundTarget = p; refundReason = ''"
                                    >
                                        Refund
                                    </button>
                                </div>
                            </div>
                        </div>
                        <p v-else class="text-sm text-slate-500">No payments recorded.</p>
                    </section>
                </template>
            </template>
            <p v-else-if="loading" role="status">Loading billing…</p>
        </template>

        <Teleport to="body">
            <div v-if="voidModal" class="fixed inset-0 z-50 grid place-items-center bg-slate-900/50 p-4" @keydown.esc="!busy && (voidModal = false)">
                <section class="clinic-panel w-full max-w-md p-6 space-y-4" role="dialog" aria-modal="true" aria-labelledby="void-invoice-title">
                    <h2 id="void-invoice-title" class="text-lg font-bold text-slate-900">Void {{ data?.number }}?</h2>
                    <p class="text-sm text-slate-600">Voiding marks this unpaid invoice as cancelled and keeps it for audit records.</p>
                    <form class="space-y-4" @submit.prevent="submitVoid">
                        <label class="field">
                            <span>Void Reason *</span>
                            <textarea v-model="voidReason" rows="3" required maxlength="1000" placeholder="Enter reason for voiding..."></textarea>
                        </label>
                        <div class="flex justify-end gap-2">
                            <button type="button" class="btn-secondary" :disabled="busy" @click="voidModal = false">Keep Invoice</button>
                            <button type="submit" class="btn-danger" :disabled="busy || !voidReason.trim()">{{ busy ? 'Voiding…' : 'Confirm Void' }}</button>
                        </div>
                    </form>
                </section>
            </div>

            <div v-if="refundTarget" class="fixed inset-0 z-50 grid place-items-center bg-slate-900/50 p-4" @keydown.esc="!busy && (refundTarget = null)">
                <section class="clinic-panel w-full max-w-md p-6 space-y-4" role="dialog" aria-modal="true" aria-labelledby="refund-payment-title">
                    <h2 id="refund-payment-title" class="text-lg font-bold text-slate-900">Refund Payment ({{ data?.currency }} {{ money(refundTarget.amount) }})?</h2>
                    <p class="text-sm text-slate-600">This records a reversal entry and issues a refund receipt, updating the invoice balance.</p>
                    <form class="space-y-4" @submit.prevent="submitRefund">
                        <label class="field">
                            <span>Refund Reason *</span>
                            <textarea v-model="refundReason" rows="3" required maxlength="1000" placeholder="Enter reason for refund..."></textarea>
                        </label>
                        <div class="flex justify-end gap-2">
                            <button type="button" class="btn-secondary" :disabled="busy" @click="refundTarget = null">Cancel</button>
                            <button type="submit" class="btn-danger" :disabled="busy || !refundReason.trim()">{{ busy ? 'Refunding…' : 'Confirm Refund' }}</button>
                        </div>
                    </form>
                </section>
            </div>
        </Teleport>
    </div>
</template>

<style scoped>
.billing-kpis {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
}
.billing-kpi {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 16px 18px;
}
.billing-kpi small {
    display: block;
    font-size: 12px;
    color: #64748b;
}
.billing-kpi strong {
    font-size: 20px;
    font-weight: 800;
    color: #0f172a;
}
.billing-kpi-icon {
    width: 42px;
    height: 42px;
    border-radius: 10px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
}
.billing-kpi-icon.is-mint { background: #ecfdf5; color: #047857; }
.billing-kpi-icon.is-blue { background: #eff6ff; color: #1d4ed8; }
.billing-kpi-icon.is-amber { background: #fffbeb; color: #b45309; }
.billing-kpi-icon.is-rose { background: #fff1f2; color: #be123c; }

.billing-table {
    width: 100%;
    border-collapse: collapse;
    text-align: left;
    font-size: 13.5px;
}
.billing-table th {
    background: #f8fafc;
    color: #334155;
    font-size: 12px;
    font-weight: 700;
    padding: 12px 14px;
    border-bottom: 1px solid #e2e8f0;
    white-space: nowrap;
}
.billing-table td {
    padding: 12px 14px;
    border-bottom: 1px solid #f1f5f9;
    overflow-wrap: anywhere;
}
.billing-source-pill {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    background: #f1f5f9;
    color: #334155;
    white-space: nowrap;
}
.billing-status-pill {
    display: inline-block;
    padding: 3px 9px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    text-transform: capitalize;
    white-space: nowrap;
}
.billing-status-pill.is-paid { background: #dcfce7; color: #15803d; }
.billing-status-pill.is-partial { background: #fef3c7; color: #b45309; }
.billing-status-pill.is-unpaid { background: #e0f2fe; color: #0369a1; }
.billing-status-pill.is-void { background: #fee2e2; color: #b91c1c; }

.billing-mobile { display: none; }

@media (max-width: 1100px) {
    .billing-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .billing-table th, .billing-table td { padding: 10px 8px; font-size: 12.5px; }
}
@media (max-width: 768px) {
    .billing-kpis { grid-template-columns: 1fr; }
    .billing-desktop { display: none; }
    .billing-mobile { display: block; }
}
</style>
