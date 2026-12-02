import { test, expect as baseExpect } from '@playwright/test';

const expect = baseExpect.configure({ timeout: 15000 });

test('dental and clinic pharmacy queue, inventory, procurement and billing flow', async ({ page }) => {
    test.setTimeout(180000);
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', msg => {
        if (msg.type() === 'warning' && msg.text().includes('[Vue warn]')) errors.push(msg.text());
    });
    await page.setViewportSize({ width: 1536, height: 1024 });

    async function login(email, password) {
        await page.goto('/app/login');
        await page.getByLabel('Email address', { exact: true }).fill(email);
        await page.getByLabel('Password', { exact: true }).fill(password);
        await page.getByRole('button', { name: 'Sign in' }).click();
        await expect(page).not.toHaveURL(/\/login$/);
    }

    async function request(path, data, method = 'post') {
        const cookies = await page.context().cookies();
        const headers = {
            Accept: 'application/json',
            Origin: 'http://127.0.0.1:8011',
            'X-XSRF-TOKEN': decodeURIComponent(cookies.find(c => c.name === 'XSRF-TOKEN').value),
        };
        const response = await page.request[method](path, { headers, data });
        expect(response.ok(), await response.text()).toBeTruthy();
        return response.status() === 204 ? null : response.json();
    }

    await login('browser-admin@example.test', 'BrowserTestPass123');
    const types = (await request('/api/v1/platform/business-types', undefined, 'get')).data;
    const dentalType = types.find(t => t.slug === 'dental') || (await request('/api/v1/platform/business-types', {
        name: 'Dental Clinic',
        slug: 'dental',
        category: 'healthcare',
        description: 'Dental practice workflows.',
        icon: 'dental',
        status: 'active',
        sort_order: 2,
    })).data;
    const plan = await request('/api/v1/platform/plans', {
        name: 'Pharmacy Full Browser Plan',
        slug: 'pharmacy-full-browser',
        status: 'active',
        price: 0,
        currency: 'USD',
        billing_period: 'monthly',
        trial_days: 14,
        branch_limit: 3,
        member_limit: 10,
        doctor_limit: 5,
        appointment_limit: 100,
        features: {
            patient_management: true,
            appointments: true,
            clinicians: true,
            emr: true,
            prescriptions: true,
            pharmacy: true,
            medicine_inventory: true,
            stock_alerts: true,
            suppliers: true,
            purchases: true,
            billing: true,
            invoices: true,
            payments: true,
            receipts: true,
            multi_branch: true,
        },
    });

    await request('/api/v1/platform/tenants', {
        name: 'Dental Pharmacy Browser',
        slug: 'dental-pharm-browser',
        business_type_id: dentalType.id,
        timezone: 'Africa/Nairobi',
        plan_id: plan.data.id,
        owner_name: 'Dental Owner',
        owner_email: 'dental-pharm@example.test',
        owner_password: 'PharmacyPass123',
        owner_password_confirmation: 'PharmacyPass123',
    });

    await request('/logout', {});
    await login('dental-pharm@example.test', 'PharmacyPass123');
    await expect(page).toHaveURL(/app\/dashboard/);

    const context = (await request('/api/v1/clinic/context', undefined, 'get')).data;
    const branch = context.branch.id;
    const specialty = await request('/api/v1/clinic/specialties', { name: 'General Dentistry' });
    const doctor = await request('/api/v1/clinic/doctors', {
        first_name: 'Hassan',
        last_name: 'Ali',
        primary_branch_id: branch,
        specialty_ids: [specialty.data.id],
        availability_status: 'available',
    });
    const patient = await request('/api/v1/clinic/patients', {
        first_name: 'Halima',
        last_name: 'Warsame',
        gender: 'female',
        phone: '+252 612 888 999',
    });

    // Verify Pharmacy is in Dental sidebar navigation
    const nav = page.getByRole('navigation', { name: 'Business navigation' });
    await expect(nav.getByRole('link', { name: 'Pharmacy', exact: true })).toBeVisible();
    await nav.getByRole('link', { name: 'Pharmacy', exact: true }).click();
    await expect(page).toHaveURL(/app\/pharmacy\/queue$/);

    // 1. Add medicine via Inventory UI
    await page.getByRole('link', { name: 'Inventory & Batches' }).click();
    await expect(page).toHaveURL(/app\/pharmacy\/inventory$/);
    await page.getByRole('button', { name: '+ Add Medicine' }).click();
    const medDialog = page.getByRole('dialog');
    await medDialog.getByLabel('Name *', { exact: true }).fill('Azithromycin 500mg');
    await medDialog.getByLabel('SKU', { exact: true }).fill('AZI-500');
    await medDialog.getByLabel('Reorder level', { exact: true }).fill('10');
    await medDialog.getByLabel('Default cost price', { exact: true }).fill('1.00');
    await medDialog.getByLabel('Default selling price', { exact: true }).fill('2.50');
    await medDialog.getByRole('button', { name: 'Save Medicine' }).click();
    await expect(page.getByText('Azithromycin 500mg')).toBeVisible();

    // 2. Add Supplier & Receive Purchase Order
    await page.getByRole('link', { name: 'Suppliers' }).click();
    await page.getByRole('button', { name: '+ Add Supplier' }).click();
    const supDialog = page.getByRole('dialog');
    await supDialog.getByLabel('Supplier name *', { exact: true }).fill('Somali Pharma Co');
    await supDialog.getByLabel('Code', { exact: true }).fill('SPC-1');
    await supDialog.getByRole('button', { name: 'Save Supplier' }).click();
    await expect(page.getByText('Somali Pharma Co')).toBeVisible();

    await page.getByRole('link', { name: 'Purchases' }).click();
    await page.getByRole('button', { name: '+ New Purchase Order' }).click();
    const poDialog = page.getByRole('dialog');
    await poDialog.getByRole('combobox', { name: 'Supplier *' }).selectOption({ label: 'Somali Pharma Co' });
    await poDialog.getByRole('combobox', { name: 'Medication *' }).selectOption({ label: 'Azithromycin 500mg' });
    await poDialog.getByLabel('Qty *', { exact: true }).fill('8');
    await poDialog.getByRole('button', { name: 'Create Purchase Order' }).click();
    await expect(page.getByText('PO-000001')).toBeVisible();

    await page.getByRole('button', { name: 'Receive Stock' }).click();
    const recDialog = page.getByRole('dialog');
    await recDialog.getByLabel('Batch #', { exact: true }).fill('AZI-B1');
    const exp = new Date();
    exp.setUTCDate(exp.getUTCDate() + 20);
    await recDialog.getByLabel('Expiry date', { exact: true }).fill(exp.toISOString().slice(0, 10));
    await recDialog.getByRole('button', { name: 'Confirm Stock Receipt' }).click();
    await expect(page.getByText('Stock received into branch batches.')).toBeVisible();

    // 3. Create Dental prescription & send to Pharmacy via API, then dispense in UI
    const medsList = (await request('/api/v1/pharmacy/medications', undefined, 'get')).data.data;
    const azi = medsList.find(m => m.sku === 'AZI-500');
    const rx = (await request('/api/v1/clinic/prescriptions', {
        branch_id: branch,
        patient_id: patient.data.id,
        doctor_id: doctor.data.id,
        prescription_date: context.today,
        status: 'active',
        items: [{
            medication_id: azi.id,
            medication_name: azi.name,
            dose: '1 tablet',
            route: 'oral',
            frequency: 'daily',
            duration: '3 days',
            quantity: 3,
        }],
    })).data;
    await request(`/api/v1/clinic/prescriptions/${rx.id}/send-to-pharmacy`, {});

    await page.getByRole('link', { name: 'Dispensing Queue' }).click();
    await expect(page.getByText(rx.prescription_number)).toBeVisible();
    await page.getByRole('button', { name: 'Dispense', exact: true }).click();
    await page.getByRole('button', { name: 'Confirm Dispense' }).click();
    await expect(page.getByText(`Dispensing updated for ${rx.prescription_number}.`)).toBeVisible();

    // 4. Stock Alerts reflect low stock (5 <= 10) & near expiry (20 days <= 30)
    await page.getByRole('link', { name: 'Stock Alerts' }).click();
    await expect(page.getByText('Azithromycin 500mg').first()).toBeVisible();

    // 5. Bill dispensed prescription & verify invoice in Billing Ledger
    await page.getByRole('link', { name: 'Dispensing Queue' }).click();
    await page.getByRole('button', { name: 'Bill Items' }).click();
    await expect(page).toHaveURL(/app\/pharmacy\/sales/);
    await page.getByRole('button', { name: 'Save Sale' }).click();
    await expect(page.getByText('PHM-000001')).toBeVisible();
    await page.getByRole('button', { name: 'Create Invoice' }).click();
    await expect(page.getByRole('link', { name: /INV-/ })).toBeVisible();

    // 6. Walk-in POS one-step checkout -> paid invoice & receipt
    await page.getByRole('link', { name: 'Walk-in POS' }).click();
    await expect(page).toHaveURL(/app\/pharmacy\/pos$/);
    await page.getByRole('button', { name: '+ Add' }).first().click();
    await page.getByLabel('Customer name (optional)', { exact: true }).fill('Counter Walk-in');
    await page.getByRole('button', { name: /Complete & Pay/ }).click();
    await expect(page.getByText(/Sale PHM-000002 completed/)).toBeVisible();
    await expect(page.getByRole('link', { name: 'Print Receipt' })).toBeVisible();

    // Mobile overflow check
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
    expect(errors).toEqual([]);
});
