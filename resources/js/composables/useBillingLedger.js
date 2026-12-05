import { computed, onUnmounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '../stores/auth';
import { useClinicContextStore } from '../stores/clinicContext';
import { billingApi } from '../services/billing';

export function useBillingLedger(customer = () => null) {
    const route = useRoute();
    const router = useRouter();
    const auth = useAuthStore();
    const context = useClinicContextStore();

    const data = ref(null);
    const stats = ref(null);
    const settings = ref({ currency: 'USD', tax_rate: 0, discount_policy: 'approval_required', partial_payments: true, refunds: false });
    const error = ref(null);
    const busy = ref(false);
    const loading = ref(false);
    const amount = ref('');
    const method = ref('cash');
    const reference = ref('');
    const methods = ref([]);

    const filters = reactive({
        search: '',
        status: '',
        source_type: '',
        branch_id: '',
        from: '',
        to: '',
    });

    let generation = 0;
    let controller;
    let paymentKey = crypto.randomUUID();
    let refundKey = crypto.randomUUID();
    let previousTenant;
    let detachedCustomer = false;

    const invoiceId = computed(() => (customer() ? null : route.params.id));
    const ready = () => context.data?.clinic.id === auth.user?.active_tenant_id && context.allowed('billing');

    function reset() {
        generation++;
        controller?.abort();
        controller = new AbortController();
        data.value = null;
        stats.value = null;
        error.value = null;
        busy.value = false;
        loading.value = false;
        amount.value = '';
        reference.value = '';
        method.value = 'cash';
        methods.value = [];
        paymentKey = crypto.randomUUID();
        refundKey = crypto.randomUUID();
    }

    function cleanParams(page = 1) {
        const params = { page };
        Object.entries(filters).forEach(([key, value]) => {
            if (value !== '' && value !== null && value !== undefined) {
                params[key] = value;
            }
        });
        return params;
    }

    async function load(page = 1) {
        if (!ready() || detachedCustomer) return;
        const current = ++generation;
        controller?.abort();
        controller = new AbortController();
        const config = { headers: context.headers(), signal: controller.signal };
        data.value = null;
        error.value = null;
        loading.value = true;
        try {
            const response = await (invoiceId.value
                ? billingApi.show(invoiceId.value, config)
                : billingApi.list(cleanParams(page), config, customer() || {}));
            if (current !== generation) return;
            data.value = response.data.data;
            methods.value = response.data.methods || ['cash'];
            method.value = methods.value[0] || 'cash';
            if (response.data.stats) stats.value = response.data.stats;
            if (response.data.settings) settings.value = response.data.settings;
            if (invoiceId.value) amount.value = data.value.balance;
        } catch (e) {
            if (current === generation && e.code !== 'ERR_CANCELED') error.value = e;
        } finally {
            if (current === generation) loading.value = false;
        }
    }

    function resetFilters() {
        Object.assign(filters, { search: '', status: '', source_type: '', branch_id: '', from: '', to: '' });
        load(1);
    }

    async function pay() {
        if (!ready() || !data.value || busy.value) return;
        const current = generation;
        busy.value = true;
        error.value = null;
        try {
            await billingApi.payment(
                invoiceId.value,
                { amount: amount.value, method: method.value, reference: reference.value, idempotency_key: paymentKey },
                { headers: context.headers(), signal: controller.signal },
            );
            if (current !== generation) return;
            paymentKey = crypto.randomUUID();
            reference.value = '';
            busy.value = false;
            await load();
        } catch (e) {
            if (current === generation && e.code !== 'ERR_CANCELED') error.value = e;
        } finally {
            if (current === generation) busy.value = false;
        }
    }

    async function voidInvoice(reason) {
        if (!ready() || !data.value || busy.value) return false;
        const current = generation;
        busy.value = true;
        error.value = null;
        try {
            await billingApi.voidInvoice(invoiceId.value, { reason }, { headers: context.headers(), signal: controller.signal });
            if (current !== generation) return false;
            busy.value = false;
            await load();
            return true;
        } catch (e) {
            if (current === generation && e.code !== 'ERR_CANCELED') error.value = e;
            return false;
        } finally {
            if (current === generation) busy.value = false;
        }
    }

    async function refundPayment(paymentId, reason) {
        if (!ready() || !data.value || busy.value) return false;
        const current = generation;
        busy.value = true;
        error.value = null;
        try {
            await billingApi.refundPayment(
                paymentId,
                { reason, idempotency_key: refundKey },
                { headers: context.headers(), signal: controller.signal },
            );
            if (current !== generation) return false;
            refundKey = crypto.randomUUID();
            busy.value = false;
            await load();
            return true;
        } catch (e) {
            if (current === generation && e.code !== 'ERR_CANCELED') error.value = e;
            return false;
        } finally {
            if (current === generation) busy.value = false;
        }
    }

    watch(() => [auth.user?.active_tenant_id, context.data?.clinic.id, context.data?.branch?.id, invoiceId.value, customer()?.customer_type, customer()?.customer_id], () => {
        reset();
        const tenant = auth.user?.active_tenant_id;
        const changedTenant = previousTenant && tenant !== previousTenant;
        previousTenant = tenant;
        if (changedTenant && customer()) detachedCustomer = true;
        if (changedTenant && (invoiceId.value || customer())) {
            router.replace('/app/billing/invoices');
            return;
        }
        if (ready()) load();
    }, { immediate: true, flush: 'sync' });

    onUnmounted(reset);

    return {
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
    };
}
