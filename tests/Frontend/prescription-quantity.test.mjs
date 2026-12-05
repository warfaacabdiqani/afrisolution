import test from 'node:test';
import assert from 'node:assert/strict';
import { suggestPrescriptionQuantity } from '../../resources/js/utils/prescriptionQuantity.js';

test('calculates quantity for standard dose, frequency, and duration', () => {
    const result = suggestPrescriptionQuantity({
        dose: '1 tablet',
        frequency: 'daily',
        duration: '8 days',
    });
    assert.equal(result.quantity, 8);
    assert.equal(result.formula, '1 × 1/day × 8d');
});

test('calculates fractional, weekly, and hourly frequencies', () => {
    assert.equal(suggestPrescriptionQuantity({
        dose: '1/2 tablet',
        frequency: 'bid',
        duration: '2 weeks',
    }).quantity, 14);

    assert.equal(suggestPrescriptionQuantity({
        dose: '2 capsules',
        frequency: 'q6h',
        duration: '5',
    }).quantity, 40);
});

test('supports custom frequency patterns and skips ambiguous mass doses or prn', () => {
    assert.equal(suggestPrescriptionQuantity({
        dose: '1 tablet',
        frequency: 'custom',
        custom_frequency: '3 times daily',
        duration: '7 days',
    }).quantity, 21);

    assert.equal(suggestPrescriptionQuantity({
        dose: '500 mg',
        frequency: 'tid',
        duration: '7 days',
    }), null);

    assert.equal(suggestPrescriptionQuantity({
        dose: '1 tablet',
        frequency: 'prn',
        duration: '7 days',
    }), null);
});
