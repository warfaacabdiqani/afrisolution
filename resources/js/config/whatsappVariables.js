export const WHATSAPP_SAMPLE_VARIABLES = [
    { token: '{{customer_name}}', label: 'Customer name' },
    { token: '{{business_name}}', label: 'Business name' },
    { token: '{{appointment_date}}', label: 'Appointment date' },
    { token: '{{appointment_time}}', label: 'Appointment time' },
    { token: '{{staff_name}}', label: 'Staff member name' },
    { token: '{{invoice_number}}', label: 'Invoice or receipt number' },
    { token: '{{order_id}}', label: 'Order or reference ID' },
];

export function whatsappParameterLabel(schema, kind, index) {
    const prefix = kind === 'header' ? 'Header' : 'Body';
    const name = schema?.[`${kind}_names`]?.[index];
    return name ? `${prefix}: {{${name}}}` : `${prefix} parameter ${index + 1}`;
}
