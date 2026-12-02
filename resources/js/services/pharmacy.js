import api from './api';
import { useClinicContextStore } from '../stores/clinicContext';

const root = '/v1/pharmacy';
const config = params => ({ headers: useClinicContextStore().headers(), params });

export const pharmacyService = {
    options: () => api.get(`${root}/options`, config()),
    stats: params => api.get(`${root}/stats`, config(params)),
    patients: params => api.get(`${root}/patients`, config(params)),
    queue: params => api.get(`${root}/queue`, config(params)),
    queueShow: id => api.get(`${root}/queue/${id}`, config()),
    dispense: (id, items) => api.post(`${root}/queue/${id}/dispense`, { items }, config()),

    medications: params => api.get(`${root}/medications`, config(params)),
    saveMedication: (id, data) => id ? api.put(`${root}/medications/${id}`, data, config()) : api.post(`${root}/medications`, data, config()),
    batches: params => api.get(`${root}/batches`, config(params)),
    storeBatch: data => api.post(`${root}/batches`, data, config()),
    adjustBatch: (id, data) => api.post(`${root}/batches/${id}/adjust`, data, config()),
    movements: params => api.get(`${root}/movements`, config(params)),
    alerts: params => api.get(`${root}/alerts`, config(params)),

    suppliers: params => api.get(`${root}/suppliers`, config(params)),
    saveSupplier: (id, data) => id ? api.put(`${root}/suppliers/${id}`, data, config()) : api.post(`${root}/suppliers`, data, config()),
    archiveSupplier: id => api.post(`${root}/suppliers/${id}/archive`, {}, config()),

    purchases: params => api.get(`${root}/purchases`, config(params)),
    purchase: id => api.get(`${root}/purchases/${id}`, config()),
    savePurchase: (id, data) => id ? api.put(`${root}/purchases/${id}`, data, config()) : api.post(`${root}/purchases`, data, config()),
    receivePurchase: (id, data) => api.post(`${root}/purchases/${id}/receive`, data, config()),
    cancelPurchase: id => api.post(`${root}/purchases/${id}/cancel`, {}, config()),

    sales: params => api.get(`${root}/sales`, config(params)),
    sale: id => api.get(`${root}/sales/${id}`, config()),
    createSale: data => api.post(`${root}/sales`, data, config()),
    completeSale: id => api.post(`${root}/sales/${id}/complete`, {}, config()),
    cancelSale: id => api.post(`${root}/sales/${id}/cancel`, {}, config()),
    invoiceSale: id => api.post(`${root}/sales/${id}/invoice`, {}, config()),

    posCatalog: params => api.get(`${root}/pos/catalog`, config(params)),
    posCheckout: data => api.post(`${root}/pos/checkout`, data, config()),
};
