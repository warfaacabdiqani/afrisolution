const FREQUENCY_PER_DAY = {
    daily: 1,
    bid: 2,
    tid: 3,
    qid: 4,
    q4h: 6,
    q6h: 4,
    q8h: 3,
    q12h: 2,
    bedtime: 1,
};

const MASS_OR_CONCENTRATION_UNIT = /^(?:mg|mcg|ug|g|kg|iu|meq|mmol|%)\b/i;

export function parseDoseAmount(dose) {
    const text = String(dose || '').trim();
    if (!text) return null;

    const fractionMatch = text.match(/^(\d+)\s*\/\s*(\d+)(?:\s+(.*))?$/);
    if (fractionMatch) {
        const numerator = Number(fractionMatch[1]);
        const denominator = Number(fractionMatch[2]);
        const unit = (fractionMatch[3] || '').trim();
        if (!denominator || MASS_OR_CONCENTRATION_UNIT.test(unit)) return null;
        return Number((numerator / denominator).toFixed(2));
    }

    const numberMatch = text.match(/^(\d+(?:\.\d+)?)(?:\s*(.*))?$/);
    if (!numberMatch) return null;

    const value = Number(numberMatch[1]);
    const unit = (numberMatch[2] || '').trim();
    if (!Number.isFinite(value) || value <= 0 || MASS_OR_CONCENTRATION_UNIT.test(unit)) return null;

    return value;
}

export function parseFrequencyPerDay(frequency, customFrequency = '') {
    if (!frequency) return null;
    if (Object.hasOwn(FREQUENCY_PER_DAY, frequency)) {
        return FREQUENCY_PER_DAY[frequency];
    }
    if (frequency !== 'custom') return null;

    const text = String(customFrequency || '').trim().toLowerCase();
    if (!text) return null;

    const everyHours = text.match(/every\s+(\d+(?:\.\d+)?)\s*(?:h|hr|hrs|hour|hours)\b/);
    if (everyHours) {
        const hours = Number(everyHours[1]);
        return hours > 0 && hours <= 24 ? Number((24 / hours).toFixed(2)) : null;
    }

    const timesDaily = text.match(/(\d+(?:\.\d+)?)\s*(?:x|times?)\s*(?:a\s*day|daily|per\s*day|\/\s*day)/);
    if (timesDaily) {
        const times = Number(timesDaily[1]);
        return times > 0 ? times : null;
    }

    return null;
}

export function parseDurationDays(duration) {
    const text = String(duration || '').trim().toLowerCase();
    if (!text) return null;

    const match = text.match(/^(\d+(?:\.\d+)?)\s*(d|day|days|w|wk|wks|week|weeks|m|mo|mos|month|months)?$/);
    if (!match) return null;

    const value = Number(match[1]);
    if (!Number.isFinite(value) || value <= 0) return null;

    const unit = match[2] || 'days';
    if (unit.startsWith('w')) return Number((value * 7).toFixed(2));
    if (unit.startsWith('m')) return Number((value * 30).toFixed(2));
    return value;
}

export function suggestPrescriptionQuantity({ dose, frequency, custom_frequency, duration }) {
    const doseAmount = parseDoseAmount(dose);
    const perDay = parseFrequencyPerDay(frequency, custom_frequency);
    const days = parseDurationDays(duration);

    if (!doseAmount || !perDay || !days) return null;

    const quantity = Number((doseAmount * perDay * days).toFixed(2));
    return {
        quantity,
        doseAmount,
        perDay,
        days,
        formula: `${doseAmount} × ${perDay}/day × ${days}d`,
    };
}
