import api from './api';

export const billingApi = {
    list: (pageOrParams, config = {}, customer = {}) => {
        const params = typeof pageOrParams === 'object' && pageOrParams !== null
            ? { ...pageOrParams, ...customer }
            : { page: pageOrParams, ...customer };
        return api.get('/v1/billing/invoices', { ...config, params });
    },
    show: (id, config) => api.get(`/v1/billing/invoices/${id}`, config),
    create: (data, config) => api.post('/v1/billing/invoices', data, config),
    customers: (params, config) => api.get('/v1/billing/customers', { ...config, params }),
    pending: (config) => api.get('/v1/billing/pending', config),
    createFromSource: (sourceType, sourceId, config) => api.post(`/v1/billing/sources/${sourceType}/${sourceId}/invoice`, {}, config),
    createFromLabOrder: (orderId, config) => api.post(`/v1/clinic/laboratory/orders/${orderId}/invoice`, {}, config),
    invoicePrint: (id, config) => api.get(`/v1/billing/invoices/${id}/print`, config),
    receipt: (id, config) => api.get(`/v1/billing/payments/${id}/receipt`, config),
    report: (params, config) => api.get('/v1/billing/reports/summary', { ...config, params }),
    reportExport: (params, config) => api.get('/v1/billing/reports/export', { ...config, params, responseType: 'blob' }),
    payment: (id, data, config) => api.post(`/v1/billing/invoices/${id}/payments`, data, config),
    voidInvoice: (id, data, config) => api.post(`/v1/billing/invoices/${id}/void`, data, config),
    refundPayment: (paymentId, data, config) => api.post(`/v1/billing/payments/${paymentId}/refund`, data, config),
};
