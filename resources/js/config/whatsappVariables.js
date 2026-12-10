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

export function parseTemplateVariables(headerText = '', bodyText = '') {
    let format = null;
    const result = { header: [], body: [], format: 'positional', error: null };

    for (const [kind, text] of [['header', headerText], ['body', bodyText]]) {
        const matches = [...String(text || '').matchAll(/\{\{(.*?)\}\}/g)];
        const positional = [];
        const named = [];

        for (const match of matches) {
            const token = match[1].trim();
            if (/^[1-9][0-9]*$/.test(token)) {
                positional.push(Number(token));
            } else if (/^(?![0-9]+$)[a-z0-9_]{1,64}$/.test(token)) {
                named.push(token);
            } else {
                return { ...result, format: null, error: `Invalid variable "{{${match[1]}}}" in ${kind}. Use {{1}} or lowercase {{variable_name}}.` };
            }
        }

        if (positional.length && named.length) {
            return { ...result, format: null, error: `Do not mix numbered ({{1}}) and named ({{customer_name}}) variables.` };
        }

        if (positional.length) {
            if (format === 'named') {
                return { ...result, format: null, error: 'Do not mix numbered and named variables across header and body.' };
            }
            format = 'positional';
            const unique = [...new Set(positional)].sort((a, b) => a - b);
            const expected = unique.map((_, index) => index + 1);
            if (unique.some((value, index) => value !== expected[index])) {
                return { ...result, format: null, error: `Numbered variables in ${kind} must be sequential starting at {{1}}.` };
            }
            result[kind] = unique.map(String);
        } else if (named.length) {
            if (format === 'positional') {
                return { ...result, format: null, error: 'Do not mix numbered and named variables across header and body.' };
            }
            format = 'named';
            result[kind] = [...new Set(named)];
        }
    }

    result.format = format || 'positional';
    return result;
}
