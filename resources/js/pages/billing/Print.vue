<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '../../stores/auth';
import { useClinicContextStore } from '../../stores/clinicContext';
import { billingApi } from '../../services/billing';
import FormErrors from '../../components/ui/FormErrors.vue';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const context = useClinicContextStore();

const data = ref(null);
const identity = ref(null);
const docMeta = ref({});
const error = ref(null);
const loading = ref(false);
const historical = ref(true);
const thermal = ref(false);
const printedOnce = ref(false);

const receipt = computed(() => route.path.endsWith('/receipt'));
const snapshot = computed(() => (receipt.value ? data.value?.snapshot : null));
const money = value => Number(value ?? 0).toFixed(2);
const print = () => window.print();

let generation = 0;
let controller;
let previousTenant;

function clear() {
    generation++;
    controller?.abort();
    data.value = null;
    identity.value = null;
    docMeta.value = {};
    error.value = null;
    loading.value = false;
}

async function load() {
    clear();
    if (!context.data || context.data.clinic.id !== auth.user?.active_tenant_id || !context.allowed('billing')) return;
    const token = generation;
    controller = new AbortController();
    loading.value = true;
    try {
        const response = await (receipt.value
            ? billingApi.receipt(route.params.id, { headers: context.headers(), signal: controller.signal })
            : billingApi.invoicePrint(route.params.id, { headers: context.headers(), signal: controller.signal }));
        if (token !== generation) return;
        data.value = response.data.data;
        identity.value = receipt.value ? response.data.data.snapshot : response.data.document.identity;
        docMeta.value = receipt.value ? (response.data.data.document || {}) : (response.data.document || {});
        historical.value = receipt.value || response.data.document.historical_identity_available;
        if (!printedOnce.value && !navigator.webdriver) {
            printedOnce.value = true;
            setTimeout(print, 150);
        }
    } catch (e) {
        if (token === generation && e.code !== 'ERR_CANCELED') error.value = e;
    } finally {
        if (token === generation) loading.value = false;
    }
}

watch(() => [auth.user?.active_tenant_id, context.data?.clinic.id, context.data?.branch?.id, route.params.id, route.path], () => {
    const tenant = auth.user?.active_tenant_id;
    const changed = previousTenant && tenant !== previousTenant;
    previousTenant = tenant;
    if (changed) {
        clear();
        router.replace('/app/billing/invoices');
        return;
    }
    printedOnce.value = false;
    load();
}, { immediate: true, flush: 'sync' });

onUnmounted(clear);
</script>

<template>
    <div class="billing-print" :class="{ 'is-thermal': receipt && thermal }">
        <nav class="print-actions">
            <RouterLink :to="receipt && data ? `/app/billing/invoices/${data.invoice_id}` : `/app/billing/invoices/${route.params.id}`">
                ← Back to invoice
            </RouterLink>
            <div class="flex items-center gap-2">
                <button
                    v-if="receipt"
                    type="button"
                    class="btn-secondary"
                    @click="thermal = !thermal"
                >
                    Format: {{ thermal ? '80mm Thermal' : 'A4' }}
                </button>
                <button class="btn" :disabled="!data" @click="print">Print / Save PDF</button>
            </div>
        </nav>

        <FormErrors :error="error" />
        <p v-if="loading" role="status">Loading document…</p>

        <article v-if="data && identity" class="print-paper" :class="{ 'is-thermal-paper': receipt && thermal }">
            <header>
                <div class="flex items-center gap-4">
                    <img v-if="docMeta.logo" :src="docMeta.logo" alt="Business logo" class="print-logo" />
                    <div>
                        <h1>{{ identity.business_name }}</h1>
                        <p>{{ identity.branch_name }}</p>
                        <p v-if="docMeta.show_address !== false && identity.business_address">{{ identity.business_address }}</p>
                        <p v-if="(docMeta.show_phone !== false && identity.business_phone) || (docMeta.show_email !== false && identity.business_email)">
                            <span v-if="docMeta.show_phone !== false">{{ identity.business_phone }}</span>
                            <span v-if="docMeta.show_email !== false && identity.business_email"> · {{ identity.business_email }}</span>
                        </p>
                    </div>
                </div>
                <div class="print-heading">
                    <h2>{{ receipt ? (data.type === 'refund' ? 'Refund Receipt' : 'Payment Receipt') : (docMeta.header || 'Invoice') }}</h2>
                    <strong>{{ data.number }}</strong>
                </div>
            </header>

            <p v-if="!historical" class="print-note">Business details shown are current; historical business details were not captured when this invoice was issued.</p>

            <dl class="print-details">
                <div><dt>{{ identity.customer_label }}</dt><dd>{{ receipt ? snapshot.customer_name : data.customer.name }}</dd></div>
                <div><dt>Invoice</dt><dd>{{ receipt ? snapshot.invoice_number : data.number }}</dd></div>
                <div><dt>{{ receipt ? 'Paid at (UTC)' : 'Issued at (UTC)' }}</dt><dd>{{ receipt ? snapshot.payment_at : data.issued_at }}</dd></div>
                <div v-if="!receipt"><dt>Status</dt><dd class="capitalize">{{ data.status }}</dd></div>
                <div v-if="!receipt"><dt>Source</dt><dd>{{ data.source?.type?.replaceAll('_', ' ') }} #{{ data.source?.id }}</dd></div>
            </dl>

            <template v-if="receipt">
                <table>
                    <tbody>
                        <tr><th>Payment method</th><td>{{ snapshot.payment_method?.replaceAll('_', ' ') }}</td></tr>
                        <tr><th>Reference</th><td>{{ snapshot.payment_reference || '—' }}</td></tr>
                        <tr><th>Invoice total</th><td>{{ snapshot.currency }} {{ money(snapshot.invoice_total) }}</td></tr>
                        <tr><th>Previously paid</th><td>{{ snapshot.currency }} {{ money(snapshot.previously_paid) }}</td></tr>
                        <tr class="total"><th>{{ data.type === 'refund' ? 'Refund issued' : 'Payment received' }}</th><td>{{ snapshot.currency }} {{ money(snapshot.payment_amount) }}</td></tr>
                        <tr><th>Balance after payment</th><td>{{ snapshot.currency }} {{ money(snapshot.balance_after) }}</td></tr>
                    </tbody>
                </table>
                <p v-if="snapshot.recorded_by_name" class="print-note">Recorded by {{ snapshot.recorded_by_name }}</p>
            </template>

            <template v-else>
                <table>
                    <thead><tr><th>Description</th><th>Qty</th><th>Unit</th><th>Discount</th><th>Tax</th><th>Line total</th></tr></thead>
                    <tbody>
                        <tr v-for="item in data.items" :key="item.id">
                            <td>{{ item.description }}</td>
                            <td>{{ item.quantity }}</td>
                            <td>{{ money(item.unit_price) }}</td>
                            <td>{{ money(item.discount_amount) }}</td>
                            <td>{{ money(item.tax_amount) }}</td>
                            <td>{{ money(item.line_total ?? item.amount) }}</td>
                        </tr>
                    </tbody>
                </table>
                <dl class="print-totals">
                    <div><dt>Subtotal</dt><dd>{{ data.currency }} {{ money(data.subtotal) }}</dd></div>
                    <div><dt>Discount</dt><dd>{{ money(data.discount) }}</dd></div>
                    <div><dt>Tax</dt><dd>{{ money(data.tax) }}</dd></div>
                    <div class="total"><dt>Total</dt><dd>{{ data.currency }} {{ money(data.total) }}</dd></div>
                    <div><dt>Paid</dt><dd>{{ money(data.paid) }}</dd></div>
                    <div><dt>Balance</dt><dd>{{ money(data.balance) }}</dd></div>
                </dl>
            </template>

            <footer v-if="docMeta.footer || docMeta.stamp" class="print-footer">
                <p v-if="docMeta.footer" class="print-note">{{ docMeta.footer }}</p>
                <img v-if="docMeta.stamp" :src="docMeta.stamp" alt="Official stamp" class="print-stamp" />
            </footer>
        </article>
    </div>
</template>

<style scoped>
.billing-print { max-width: 900px; margin: auto; padding: 24px; }
.billing-print.is-thermal { max-width: 380px; }
.print-actions { display: flex; justify-content: space-between; align-items: center; margin-bottom: 18px; flex-wrap: wrap; gap: 10px; }
.print-paper { background: white; color: #102334; padding: 40px; box-shadow: 0 2px 12px #0002; }
.print-paper.is-thermal-paper { padding: 18px; font-size: 12px; }
.print-paper.is-thermal-paper header { flex-direction: column; gap: 10px; padding-bottom: 12px; margin-bottom: 12px; }
.print-paper.is-thermal-paper .print-heading { text-align: left; }
.print-paper.is-thermal-paper .print-details { grid-template-columns: 1fr; margin: 12px 0; }
.print-logo { max-height: 56px; max-width: 140px; object-fit: contain; }
.print-stamp { max-height: 70px; max-width: 140px; object-fit: contain; margin-left: auto; }
.print-paper header { display: flex; justify-content: space-between; border-bottom: 2px solid #00615d; padding-bottom: 20px; margin-bottom: 22px; }
.print-paper h1 { font-size: 24px; font-weight: 700; }
.print-heading { text-align: right; }
.print-heading h2 { font-size: 22px; font-weight: 700; }
.print-details { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin: 24px 0; }
.print-details dt, .print-totals dt { color: #56657a; }
.print-details dd { font-weight: 600; }
.print-paper table { width: 100%; border-collapse: collapse; margin: 24px 0; }
.print-paper th, .print-paper td { padding: 10px; border-bottom: 1px solid #d8e1e8; text-align: left; }
.print-paper td:last-child { text-align: right; }
.print-totals { margin-left: auto; max-width: 300px; }
.print-totals div { display: flex; justify-content: space-between; padding: 5px; }
.total { font-weight: 700; border-top: 2px solid #00615d; }
.print-note { font-size: 12px; color: #5f6b7a; margin-top: 16px; }
.print-footer { margin-top: 28px; padding-top: 14px; border-top: 1px solid #e2e8f0; display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; }
@media print {
    :global(.clinic-sidebar), :global(.clinic-topbar), :global(.clinic-trial), :global(.clinic-overlay) { display: none !important; }
    :global(.clinic-workspace) { margin: 0 !important; min-height: 0 !important; }
    :global(.clinic-content) { padding: 0 !important; max-width: none !important; }
    .billing-print { padding: 0; max-width: none; }
    .billing-print.is-thermal { max-width: 78mm; }
    .print-actions { display: none; }
    .print-paper { padding: 0; box-shadow: none; }
    @page { size: A4; margin: 18mm; }
}
</style>
