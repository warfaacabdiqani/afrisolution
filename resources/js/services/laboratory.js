import api from './api';
import { useClinicContextStore } from '../stores/clinicContext';

const root = '/v1/clinic/laboratory';
const config = params => ({ headers: useClinicContextStore().headers(), params });

export const laboratoryService = {
    list: params => api.get(`${root}/orders`, config(params)),
    stats: params => api.get(`${root}/orders/stats`, config(params)),
    options: branch_id => api.get(`${root}/orders/options`, config({ branch_id })),
    patients: params => api.get(`${root}/orders/patients`, config(params)),
    appointments: params => api.get(`${root}/orders/appointments`, config(params)),
    tests: search => api.get(`${root}/tests`, config({ search })),
    createTest: data => api.post(`${root}/tests`, data, config()),
    get: id => api.get(`${root}/orders/${id}`, config()),
    save: (id, data) => id ? api.put(`${root}/orders/${id}`, data, config()) : api.post(`${root}/orders`, data, config()),
    cancel: (id, reason) => api.post(`${root}/orders/${id}/cancel`, { reason }, config()),
    activity: (id, page = 1) => api.get(`${root}/orders/${id}/activity`, config({ page })),
    print: id => api.get(`${root}/orders/${id}/print`, { ...config(), responseType: 'text' }),
};
