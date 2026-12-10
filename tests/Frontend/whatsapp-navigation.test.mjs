import test from 'node:test';
import assert from 'node:assert/strict';
import { accessDenial } from '../../resources/js/config/businessAccess.js';
import { WHATSAPP_SAMPLE_VARIABLES, parseTemplateVariables, whatsappParameterLabel } from '../../resources/js/config/whatsappVariables.js';

const context = permissions => ({
    operational: true,
    modules: [{ key: 'settings', business_allowed: true, business_modules: ['settings'], feature: null, permission: 'clinic_settings.view' }],
    business_modules: { settings: true },
    features: { whatsapp_notifications: true },
    permissions,
});
const whatsapp = { clinicModule: 'settings', whatsapp: true, feature: 'whatsapp_notifications', permission: 'whatsapp.view', businessModule: ['settings'] };

test('WhatsApp operations use their own permission without granting access to settings', () => {
    assert.equal(accessDenial(context(['whatsapp.view']), whatsapp), null);
    assert.equal(accessDenial(context(['whatsapp.view']), { clinicModule: 'settings', businessModule: ['settings'] }), 'PERMISSION_DENIED');
    assert.equal(accessDenial(context(['clinic_settings.view']), whatsapp), 'PERMISSION_DENIED');
});

test('WhatsApp operations still require the plan feature and business capability', () => {
    const noFeature = context(['whatsapp.view']);
    noFeature.features.whatsapp_notifications = false;
    assert.equal(accessDenial(noFeature, whatsapp), 'PLAN_FEATURE_UNAVAILABLE');
    const noCapability = context(['whatsapp.view']);
    noCapability.business_modules.settings = false;
    assert.equal(accessDenial(noCapability, whatsapp), 'BUSINESS_MODULE_UNAVAILABLE');
});

test('WhatsApp variable helpers format named and positional labels and provide valid sample tokens', () => {
    assert.equal(whatsappParameterLabel({ format: 'named', body_names: ['customer_name', 'order_id'] }, 'body', 0), 'Body: {{customer_name}}');
    assert.equal(whatsappParameterLabel({ format: 'named', header_names: ['clinic_name'] }, 'header', 0), 'Header: {{clinic_name}}');
    assert.equal(whatsappParameterLabel({ format: 'positional', body_names: [] }, 'body', 1), 'Body parameter 2');
    assert.ok(WHATSAPP_SAMPLE_VARIABLES.length >= 5);
    for (const entry of WHATSAPP_SAMPLE_VARIABLES) {
        assert.match(entry.token, /^\{\{[a-z0-9_]+\}\}$/);
    }
    assert.deepEqual(parseTemplateVariables('From {{business_name}}', 'Hi {{customer_name}}, see {{staff_name}}.'), {
        header: ['business_name'],
        body: ['customer_name', 'staff_name'],
        format: 'named',
        error: null,
    });
    assert.deepEqual(parseTemplateVariables('', 'Code {{1}} expires in {{2}} min.'), {
        header: [],
        body: ['1', '2'],
        format: 'positional',
        error: null,
    });
    assert.ok(parseTemplateVariables('From {{business_name}}', 'Hi {{1}}').error);
});
