<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import FormErrors from '../../components/ui/FormErrors.vue';
import AppIcon from '../../components/ui/AppIcon.vue';
import { useClinicContextStore } from '../../stores/clinicContext';
import { useStaffStore } from '../../stores/staff';
import { staffService } from '../../services/staff';

const context = useClinicContextStore();
const store = useStaffStore();
const route = useRoute();
const router = useRouter();

const defaults = {
    search: '',
    role: '',
    status: '',
    branch_id: String(context.data?.branch?.id || ''),
    page: '1',
    per_page: '25',
};

const filters = reactive({ ...defaults, ...route.query });
const success = ref('');
const error = ref(null);
const saving = ref(false);
const editingId = ref(null);
const currentTab = ref('list');
const formSection = ref('all');
const showAdvancedPermissions = ref(false);
const staffFormEl = ref(null);

const staffForm = reactive({
    first_name: '',
    middle_name: '',
    last_name: '',
    email: '',
    phone: '',
    job_title: '',
    role: 'staff',
    status: 'active',
    all_branches: true,
    branch_ids: [],
    permissions: [],
    password: '',
    doctor_id: '',
});

const roleDefaults = computed(() => (
    store.options?.role_permissions?.find(item => item.role === staffForm.role)?.permissions || []
));

const effectivePermissions = computed(() => (
    staffForm.permissions.length ? staffForm.permissions : roleDefaults.value
));

const hasWildcard = computed(() => effectivePermissions.value.includes('*'));

const permissionGroups = computed(() => {
    const o = store.options || {};
    return [
        { key: 'patient', title: 'Patient Permissions', icon: 'patient', items: o.patient_permissions || [] },
        { key: 'appointment', title: 'Appointment Permissions', icon: 'calendar', items: o.appointment_permissions || [] },
        { key: 'doctor', title: 'Doctor Permissions', icon: 'doctor', items: o.doctor_permissions || [] },
        { key: 'consultation', title: 'Consultation Permissions', icon: 'activity', items: o.consultation_permissions || [] },
        { key: 'prescription', title: 'Prescription Permissions', icon: 'audit', items: o.prescription_permissions || [] },
        { key: 'dental', title: 'Dental Permissions', icon: 'dental', items: o.dental_permissions || [] },
        { key: 'laboratory', title: 'Laboratory Permissions', icon: 'flask', items: o.laboratory_permissions || [] },
        { key: 'pharmacy', title: 'Pharmacy Permissions', icon: 'pill', items: o.pharmacy_permissions || [] },
        { key: 'salon', title: 'Salon Permissions', icon: 'salon', items: o.salon_permissions || [] },
        { key: 'billing', title: 'Billing Permissions', icon: 'payment', items: o.billing_permissions || [] },
        { key: 'report', title: 'Reports Permissions', icon: 'reports', items: o.report_permissions || [] },
        { key: 'whatsapp', title: 'WhatsApp Permissions', icon: 'support', items: o.whatsapp_permissions || [] },
    ].filter(group => group.items.length > 0);
});

const advancedPermissionGroups = computed(() => {
    const o = store.options || {};
    return [
        { key: 'staff', title: 'Users / Staff Management', icon: 'members', items: o.staff_permissions || [] },
        { key: 'settings', title: 'Clinic Settings', icon: 'settings', items: o.settings_permissions || [] },
        { key: 'support', title: 'Help & Support Tickets', icon: 'support', items: o.support_permissions || [] },
    ].filter(group => group.items.length > 0);
});

function isPermissionChecked(permission) {
    return hasWildcard.value || effectivePermissions.value.includes(permission);
}

function groupCheckedCount(items) {
    return items.filter(permission => isPermissionChecked(permission)).length;
}

function togglePermissionGroup(items, selectAll) {
    if (hasWildcard.value) return;
    const current = staffForm.permissions.length ? [...staffForm.permissions] : [...roleDefaults.value];
    staffForm.permissions = selectAll
        ? [...new Set([...current, ...items])]
        : current.filter(value => !items.includes(value));
}

function resetPermissionsToRoleDefault() {
    staffForm.permissions = [];
}

function togglePermission(permission, checked) {
    const current = staffForm.permissions.length ? staffForm.permissions : roleDefaults.value;
    staffForm.permissions = checked
        ? [...new Set([...current, permission])]
        : current.filter(value => value !== permission);
}

function formatPermissionLabel(permission) {
    if (permission.startsWith('clinic_settings.')) {
        return permission
            .replace('clinic_settings.', '')
            .replaceAll('.', ' ')
            .replaceAll('_', ' ')
            .replace(/\b\w/g, char => char.toUpperCase());
    }
    const parts = permission.split('.');
    const tail = parts.length > 1 ? parts.slice(1).join(' ') : permission;
    return tail
        .replaceAll('_', ' ')
        .replace(/\b\w/g, char => char.toUpperCase());
}

function resetForm() {
    editingId.value = null;
    Object.assign(staffForm, {
        first_name: '',
        middle_name: '',
        last_name: '',
        email: '',
        phone: '',
        job_title: '',
        role: 'staff',
        status: 'active',
        all_branches: true,
        branch_ids: store.options?.branches?.map(branch => branch.id) || [],
        permissions: [],
        password: '',
        doctor_id: '',
    });
}

function openCreateForm() {
    resetForm();
    error.value = null;
    formSection.value = 'all';
    showAdvancedPermissions.value = false;
    currentTab.value = 'form';
}

function closeForm() {
    resetForm();
    error.value = null;
    formSection.value = 'all';
    showAdvancedPermissions.value = false;
    currentTab.value = 'list';
}

function splitName(fullName = '') {
    const parts = String(fullName || '').trim().split(/\s+/).filter(Boolean);
    return {
        first_name: parts[0] || '',
        middle_name: parts.length > 2 ? parts.slice(1, -1).join(' ') : '',
        last_name: parts.length > 1 ? parts[parts.length - 1] : '',
    };
}

function samePermissions(a = [], b = []) {
    const left = [...new Set(a)].sort();
    const right = [...new Set(b)].sort();
    return left.length === right.length && left.every((val, idx) => val === right[idx]);
}

function populateForm(member) {
    const fallback = splitName(member.name);
    const hasCustomPermissions = Array.isArray(member.permissions)
        && (!Array.isArray(member.default_permissions) || !samePermissions(member.permissions, member.default_permissions));

    editingId.value = member.id;
    Object.assign(staffForm, {
        first_name: member.first_name || fallback.first_name,
        middle_name: member.middle_name || fallback.middle_name,
        last_name: member.last_name || fallback.last_name,
        email: member.email || '',
        phone: member.phone || '',
        job_title: member.job_title || '',
        role: member.role || 'staff',
        status: member.status || 'active',
        all_branches: Boolean(member.all_branches),
        branch_ids: Array.isArray(member.branch_ids) ? [...member.branch_ids] : [],
        permissions: hasCustomPermissions ? [...member.permissions] : [],
        password: '',
        doctor_id: '',
    });
    error.value = null;
    formSection.value = 'all';
    showAdvancedPermissions.value = !staffForm.permissions.includes('*')
        && staffForm.permissions.some(p => p.startsWith('staff.') || p.startsWith('clinic_settings.'));
    currentTab.value = 'form';
}

function paramsFromFilters() {
    return Object.fromEntries(
        Object.entries(filters).filter(([, value]) => value !== '' && value !== null && value !== undefined),
    );
}

function queryFromFilters() {
    const params = paramsFromFilters();
    if (filters.branch_id === '') {
        params.branch_id = 'all';
    }
    return params;
}

async function load() {
    await store.list(paramsFromFilters());
}

function apply(page = 1) {
    filters.page = String(page);
    router.replace({ query: queryFromFilters() });
}

function search() {
    filters.page = '1';
    apply();
}

function resetFilters() {
    Object.assign(filters, defaults);
    apply();
}

async function initialize() {
    error.value = null;
    success.value = '';
    await store.loadOptions();
    if (store.options?.branches?.length && !staffForm.branch_ids.length) {
        staffForm.branch_ids = store.options.branches.map(branch => branch.id);
    }
    await load();
}

async function submit() {
    if (staffFormEl.value && !staffFormEl.value.checkValidity()) {
        formSection.value = 'all';
        staffFormEl.value.reportValidity();
        return;
    }

    saving.value = true;
    error.value = null;
    success.value = '';

    try {
        const payload = { ...staffForm, branch_ids: staffForm.all_branches ? [] : staffForm.branch_ids };
        await staffService.save(editingId.value, payload);
        success.value = editingId.value ? 'Staff member updated successfully.' : 'Staff member added successfully.';
        closeForm();
        await load();
    } catch (e) {
        error.value = e;
    } finally {
        saving.value = false;
    }
}

async function toggleStatus(id, action) {
    error.value = null;
    success.value = '';
    try {
        await staffService.toggleStatus(id, action);
        success.value = action === 'activate' ? 'Staff member activated.' : 'Staff member deactivated.';
        await load();
    } catch (e) {
        error.value = e;
    }
}

async function resetPassword(id) {
    error.value = null;
    success.value = '';
    try {
        await staffService.resetPassword(id);
        success.value = 'Password reset request sent.';
    } catch (e) {
        error.value = e;
    }
}

function initials(name = '') {
    return String(name)
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map(part => part[0]?.toUpperCase() || '')
        .join('') || 'ST';
}

function roleBadgeClass(role = '') {
    return {
        owner: 'role-badge role-owner',
        admin: 'role-badge role-admin',
        doctor: 'role-badge role-doctor',
        nurse: 'role-badge role-nurse',
        receptionist: 'role-badge role-receptionist',
        pharmacist: 'role-badge role-pharmacist',
        cashier: 'role-badge role-cashier',
        management: 'role-badge role-management',
        staff: 'role-badge role-staff',
    }[role] || 'role-badge role-staff';
}

function rowNumber(index) {
    return ((store.meta?.from || 1) + index);
}

watch(
    () => route.query,
    (query) => {
        Object.assign(filters, defaults, query);
        if (query.branch_id === 'all') {
            filters.branch_id = '';
        }
        load();
    },
    { immediate: true },
);

onMounted(initialize);
</script>

<template>
    <div class="staff-page space-y-6">
        <header class="patient-page-header">
            <div>
                <p class="patient-breadcrumb">
                    <RouterLink to="/app/dashboard">Dashboard</RouterLink>
                    <span>/</span>
                    Users / Staff
                </p>
                <h1>Users / Staff</h1>
                <p>Manage your clinic’s user accounts, role access, and branch assignments.</p>
            </div>
            <button
                class="btn inline-flex items-center gap-2"
                type="button"
                @click="currentTab === 'form' && !editingId ? closeForm() : openCreateForm()"
            >
                <AppIcon :name="currentTab === 'form' && !editingId ? 'chevronLeft' : 'patient'" :size="17" />
                <span>{{ currentTab === 'form' && !editingId ? 'Back to List' : '+ Add Staff Member' }}</span>
            </button>
        </header>

        <div v-if="store.stats" class="staff-kpis">
            <section class="staff-kpi staff-kpi-mint">
                <div class="staff-kpi-icon"><AppIcon name="members" :size="24" /></div>
                <div class="staff-kpi-copy">
                    <span class="staff-kpi-label">Total Staff</span>
                    <strong>{{ store.stats.total }}</strong>
                    <small>Clinic members</small>
                </div>
                <span class="staff-kpi-watermark" aria-hidden="true"><AppIcon name="members" :size="54" /></span>
            </section>

            <section class="staff-kpi staff-kpi-blue">
                <div class="staff-kpi-icon"><AppIcon name="check" :size="24" /></div>
                <div class="staff-kpi-copy">
                    <span class="staff-kpi-label">Active</span>
                    <strong>{{ store.stats.active }}</strong>
                    <small>Currently enabled</small>
                </div>
                <span class="staff-kpi-watermark" aria-hidden="true"><AppIcon name="check" :size="54" /></span>
            </section>

            <section class="staff-kpi staff-kpi-amber">
                <div class="staff-kpi-icon"><AppIcon name="trial" :size="24" /></div>
                <div class="staff-kpi-copy">
                    <span class="staff-kpi-label">Inactive</span>
                    <strong>{{ store.stats.inactive }}</strong>
                    <small>Awaiting access</small>
                </div>
                <span class="staff-kpi-watermark" aria-hidden="true"><AppIcon name="trial" :size="54" /></span>
            </section>

            <section class="staff-kpi staff-kpi-rose">
                <div class="staff-kpi-icon"><AppIcon name="roles" :size="24" /></div>
                <div class="staff-kpi-copy">
                    <span class="staff-kpi-label">Seats</span>
                    <strong>{{ store.stats.available_seats }}</strong>
                    <small>Available in plan</small>
                </div>
                <span class="staff-kpi-watermark" aria-hidden="true"><AppIcon name="roles" :size="54" /></span>
            </section>
        </div>

        <div v-if="success" class="staff-alert-success" role="status">
            <AppIcon name="check" :size="18" />
            <span>{{ success }}</span>
            <button type="button" class="ml-auto font-bold opacity-70 hover:opacity-100" aria-label="Dismiss notification" @click="success = ''">×</button>
        </div>
        <FormErrors :error="error || store.error" />

        <section v-if="currentTab === 'form'" class="staff-form-card">
            <div class="staff-form-banner">
                <div class="staff-form-banner-title">
                    <span class="staff-form-banner-icon"><AppIcon name="patient" :size="22" /></span>
                    <div>
                        <h2>{{ editingId ? 'Edit Staff Member' : 'Add New Staff Member' }}</h2>
                        <p>Create or update a clinic staff account and assign branch access.</p>
                    </div>
                </div>
                <button class="staff-cancel-pill" type="button" @click="closeForm">
                    <span aria-hidden="true">×</span>
                    <span>Cancel</span>
                </button>
            </div>

            <nav class="staff-form-tabs" aria-label="Staff form sections">
                <button
                    v-for="tab in [
                        ['all', 'All Details', 'layers'],
                        ['personal', 'Personal Details', 'user'],
                        ['branches', 'Branch Access', 'branch'],
                        ['permissions', 'Role & Permissions', 'roles'],
                    ]"
                    :key="tab[0]"
                    type="button"
                    class="staff-form-tab"
                    :class="{ 'is-active': formSection === tab[0] }"
                    @click="formSection = tab[0]"
                >
                    <AppIcon :name="tab[2]" :size="16" />
                    <span>{{ tab[1] }}</span>
                </button>
            </nav>

            <form ref="staffFormEl" class="staff-form-body" @submit.prevent="submit">
                <div v-show="formSection === 'all' || formSection === 'personal'" class="staff-form-section">
                    <div class="staff-grid-3">
                        <label class="staff-field">
                            <span>First Name <em>*</em></span>
                            <div class="staff-input-wrap">
                                <AppIcon name="user" :size="16" class="staff-input-icon" />
                                <input v-model="staffForm.first_name" type="text" placeholder="Enter first name" required />
                            </div>
                        </label>
                        <label class="staff-field">
                            <span>Middle Name</span>
                            <div class="staff-input-wrap">
                                <AppIcon name="user" :size="16" class="staff-input-icon" />
                                <input v-model="staffForm.middle_name" type="text" placeholder="Enter middle name" />
                            </div>
                        </label>
                        <label class="staff-field">
                            <span>Last Name <em>*</em></span>
                            <div class="staff-input-wrap">
                                <AppIcon name="user" :size="16" class="staff-input-icon" />
                                <input v-model="staffForm.last_name" type="text" placeholder="Enter last name" required />
                            </div>
                        </label>

                        <label class="staff-field">
                            <span>Job Title</span>
                            <div class="staff-input-wrap">
                                <AppIcon name="idCard" :size="16" class="staff-input-icon" />
                                <input v-model="staffForm.job_title" type="text" placeholder="Enter job title" />
                            </div>
                        </label>
                        <label class="staff-field">
                            <span>Email <em>*</em></span>
                            <div class="staff-input-wrap">
                                <AppIcon name="audit" :size="16" class="staff-input-icon" />
                                <input v-model="staffForm.email" type="email" placeholder="Enter email address" required />
                            </div>
                        </label>
                        <label class="staff-field">
                            <span>Phone</span>
                            <div class="staff-input-wrap">
                                <AppIcon name="support" :size="16" class="staff-input-icon" />
                                <input v-model="staffForm.phone" type="tel" placeholder="Enter phone number" />
                            </div>
                        </label>

                        <label class="staff-field">
                            <span>Role <em>*</em></span>
                            <div class="staff-input-wrap">
                                <AppIcon name="roles" :size="16" class="staff-input-icon" />
                                <select v-model="staffForm.role">
                                    <option v-for="role in store.options?.roles || []" :key="role.value" :value="role.value">
                                        {{ role.label }}
                                    </option>
                                </select>
                            </div>
                        </label>
                        <label class="staff-field">
                            <span>Status <em>*</em></span>
                            <div class="staff-input-wrap">
                                <span class="staff-status-dot" :class="`dot-${staffForm.status}`"></span>
                                <select v-model="staffForm.status">
                                    <option value="active">Active</option>
                                    <option value="inactive">Inactive</option>
                                    <option value="suspended">Suspended</option>
                                </select>
                            </div>
                        </label>
                        <label class="staff-field">
                            <span>Password</span>
                            <div class="staff-input-wrap">
                                <AppIcon name="settings" :size="16" class="staff-input-icon" />
                                <input
                                    v-model="staffForm.password"
                                    type="text"
                                    :placeholder="editingId ? 'Leave blank to keep existing' : 'Optional (auto if blank)'"
                                />
                            </div>
                        </label>
                    </div>
                </div>

                <div v-show="formSection === 'all' || formSection === 'branches'" class="staff-form-section staff-divider-top">
                    <div class="staff-section-head">
                        <AppIcon name="branch" :size="18" class="text-emerald-700" />
                        <h3>Branch Access</h3>
                    </div>

                    <div class="staff-toggle-row">
                        <div>
                            <strong>Allow access to all branches</strong>
                            <p>Staff member can switch into and work across every branch in this clinic.</p>
                        </div>
                        <label class="staff-switch">
                            <input v-model="staffForm.all_branches" type="checkbox" />
                            <span class="staff-switch-slider"></span>
                        </label>
                    </div>

                    <div v-if="!staffForm.all_branches" class="mt-4">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 mb-2">Assigned branches</p>
                        <div class="staff-branch-grid">
                            <label
                                v-for="branch in store.options?.branches || []"
                                :key="branch.id"
                                class="staff-branch-chip"
                                :class="{ 'is-selected': staffForm.branch_ids.includes(branch.id) }"
                            >
                                <input v-model="staffForm.branch_ids" type="checkbox" :value="branch.id" />
                                <AppIcon name="branch" :size="15" />
                                <span>{{ branch.name }}</span>
                            </label>
                        </div>
                    </div>
                </div>

                <div
                    v-if="permissionGroups.length || advancedPermissionGroups.length"
                    v-show="formSection === 'all' || formSection === 'permissions'"
                    class="staff-form-section staff-divider-top"
                >
                    <div class="staff-section-head">
                        <AppIcon name="roles" :size="18" class="text-emerald-700" />
                        <h3>Role &amp; Operational Permissions</h3>
                        <div class="ml-auto flex items-center gap-2 flex-wrap">
                            <span v-if="hasWildcard" class="staff-wildcard-pill">Full Access (*) via {{ staffForm.role }}</span>
                            <button
                                v-else-if="staffForm.permissions.length"
                                type="button"
                                class="staff-mini-btn"
                                @click="resetPermissionsToRoleDefault"
                            >
                                Reset to {{ staffForm.role }} defaults
                            </button>
                        </div>
                    </div>

                    <div class="staff-permissions-grid">
                        <fieldset v-for="group in permissionGroups" :key="group.key" class="staff-perm-card">
                            <legend class="staff-perm-legend">
                                <AppIcon :name="group.icon" :size="16" class="text-emerald-700" />
                                <span>{{ group.title }}</span>
                            </legend>
                            <div class="staff-perm-meta">
                                <span class="staff-perm-count">{{ groupCheckedCount(group.items) }} / {{ group.items.length }}</span>
                                <button
                                    v-if="!hasWildcard"
                                    type="button"
                                    class="staff-mini-link"
                                    @click="togglePermissionGroup(group.items, groupCheckedCount(group.items) < group.items.length)"
                                >
                                    {{ groupCheckedCount(group.items) < group.items.length ? 'Select all' : 'Clear' }}
                                </button>
                            </div>
                            <div class="staff-perm-items">
                                <label
                                    v-for="permission in group.items"
                                    :key="permission"
                                    class="staff-perm-check"
                                    :class="{ 'is-checked': isPermissionChecked(permission), 'is-disabled': hasWildcard }"
                                >
                                    <input
                                        type="checkbox"
                                        :disabled="hasWildcard"
                                        :checked="isPermissionChecked(permission)"
                                        @change="togglePermission(permission, $event.target.checked)"
                                    />
                                    <span>{{ formatPermissionLabel(permission) }}</span>
                                </label>
                            </div>
                        </fieldset>
                    </div>

                    <div v-if="advancedPermissionGroups.length" class="staff-advanced-box mt-5">
                        <div class="staff-advanced-header">
                            <div>
                                <strong>Advanced / Admin Permissions (Staff, Settings &amp; Clinic Support)</strong>
                                <p>Sensitive permissions for managing clinic users, system settings, and clinic-wide support tickets.</p>
                            </div>
                            <button
                                type="button"
                                class="staff-mini-btn"
                                @click="showAdvancedPermissions = !showAdvancedPermissions"
                            >
                                {{ showAdvancedPermissions ? 'Hide Advanced Permissions' : 'Show Advanced Permissions' }}
                            </button>
                        </div>

                        <div v-if="showAdvancedPermissions" class="staff-permissions-grid mt-4">
                            <fieldset v-for="group in advancedPermissionGroups" :key="group.key" class="staff-perm-card is-advanced">
                                <legend class="staff-perm-legend">
                                    <AppIcon :name="group.icon" :size="16" class="text-amber-700" />
                                    <span>{{ group.title }}</span>
                                </legend>
                                <div class="staff-perm-meta">
                                    <span class="staff-perm-count">{{ groupCheckedCount(group.items) }} / {{ group.items.length }}</span>
                                    <button
                                        v-if="!hasWildcard"
                                        type="button"
                                        class="staff-mini-link"
                                        @click="togglePermissionGroup(group.items, groupCheckedCount(group.items) < group.items.length)"
                                    >
                                        {{ groupCheckedCount(group.items) < group.items.length ? 'Select all' : 'Clear' }}
                                    </button>
                                </div>
                                <div class="staff-perm-items">
                                    <label
                                        v-for="permission in group.items"
                                        :key="permission"
                                        class="staff-perm-check"
                                        :class="{ 'is-checked': isPermissionChecked(permission), 'is-disabled': hasWildcard }"
                                    >
                                        <input
                                            type="checkbox"
                                            :disabled="hasWildcard"
                                            :checked="isPermissionChecked(permission)"
                                            @change="togglePermission(permission, $event.target.checked)"
                                        />
                                        <span>{{ formatPermissionLabel(permission) }}</span>
                                    </label>
                                </div>
                            </fieldset>
                        </div>
                    </div>

                    <p class="text-xs text-slate-500 mt-3">
                        Selecting a Role automatically applies its default permissions. Custom selections override role defaults.
                    </p>
                </div>

                <div class="staff-form-footer">
                    <button class="btn-secondary inline-flex items-center gap-2" type="button" @click="closeForm">
                        <span>Cancel</span>
                    </button>
                    <button class="btn-secondary inline-flex items-center gap-2" type="button" @click="resetForm">
                        <span>Reset</span>
                    </button>
                    <button class="btn inline-flex items-center gap-2" type="submit" :disabled="saving">
                        <AppIcon name="check" :size="16" />
                        <span>{{ saving ? 'Saving...' : editingId ? 'Update Staff Member' : 'Create Staff Member' }}</span>
                    </button>
                </div>
            </form>
        </section>

        <section class="staff-list-card">
            <div class="staff-list-toolbar">
                <div class="staff-list-heading">
                    <span class="staff-list-heading-icon"><AppIcon name="members" :size="20" /></span>
                    <div>
                        <h2>Staff Members</h2>
                        <p>A list of all staff members in your clinic.</p>
                    </div>
                </div>

                <form class="staff-filter-bar" @submit.prevent="search">
                    <div class="staff-search-wrap">
                        <AppIcon name="search" :size="15" class="staff-input-icon" />
                        <input
                            v-model="filters.search"
                            type="search"
                            placeholder="Search by name, email, or role..."
                            aria-label="Search staff"
                        />
                    </div>
                    <select v-model="filters.role" aria-label="Filter by role" @change="search">
                        <option value="">All roles</option>
                        <option v-for="role in store.options?.roles || []" :key="role.value" :value="role.value">
                            {{ role.label }}
                        </option>
                    </select>
                    <select v-model="filters.status" aria-label="Filter by status" @change="search">
                        <option value="">All statuses</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                        <option value="suspended">Suspended</option>
                    </select>
                    <select v-model="filters.branch_id" aria-label="Filter by branch" @change="search">
                        <option value="">All branches</option>
                        <option v-for="branch in store.options?.branches || []" :key="branch.id" :value="String(branch.id)">
                            {{ branch.name }}
                        </option>
                    </select>
                    <button class="btn-secondary" type="button" @click="resetFilters">Reset</button>
                </form>
            </div>

            <div v-if="store.busy" class="p-8 text-sm text-slate-500">Loading staff members...</div>
            <div v-else-if="!store.rows.length" class="clinic-empty">
                <AppIcon name="members" :size="36" />
                <strong>No staff members match these filters.</strong>
                <button class="btn" type="button" @click="openCreateForm">Add Staff Member</button>
            </div>
            <div v-else class="staff-table-wrap">
                <table class="staff-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Name</th>
                            <th>Role</th>
                            <th>Branches</th>
                            <th>Status</th>
                            <th>Last Login</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(member, index) in store.rows" :key="member.id">
                            <td class="text-slate-400 font-medium">{{ rowNumber(index) }}</td>
                            <td>
                                <div class="staff-member-cell">
                                    <span class="staff-avatar">{{ initials(member.name) }}</span>
                                    <div>
                                        <div class="font-semibold text-slate-900">{{ member.name }}</div>
                                        <div class="text-xs text-slate-500">{{ member.email }}</div>
                                        <div v-if="member.staff_number" class="text-[11px] text-slate-400">{{ member.staff_number }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <span :class="roleBadgeClass(member.role)">{{ member.role }}</span>
                            </td>
                            <td>
                                <span v-if="member.all_branches" class="staff-branch-pill is-all">All branches</span>
                                <span v-else-if="member.branches?.length" class="text-sm text-slate-600">{{ member.branches.join(', ') }}</span>
                                <span v-else class="text-xs text-slate-400">No branches assigned</span>
                            </td>
                            <td>
                                <span
                                    class="staff-status-pill"
                                    :class="{
                                        'is-active': member.status === 'active',
                                        'is-inactive': member.status === 'inactive',
                                        'is-suspended': member.status === 'suspended',
                                    }"
                                >
                                    {{ member.status }}
                                </span>
                            </td>
                            <td class="text-slate-600 text-sm">
                                {{ member.last_login_at ? new Date(member.last_login_at).toLocaleString() : 'Never' }}
                            </td>
                            <td>
                                <div class="staff-row-actions">
                                    <button class="staff-action-btn" type="button" @click="populateForm(member)">Edit</button>
                                    <button
                                        v-if="member.status !== 'active'"
                                        class="staff-action-btn is-activate"
                                        type="button"
                                        @click="toggleStatus(member.id, 'activate')"
                                    >
                                        Activate
                                    </button>
                                    <button
                                        v-else
                                        class="staff-action-btn is-deactivate"
                                        type="button"
                                        @click="toggleStatus(member.id, 'deactivate')"
                                    >
                                        Deactivate
                                    </button>
                                    <button class="staff-action-btn" type="button" @click="resetPassword(member.id)">
                                        Reset password
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="store.meta && !store.busy" class="staff-pagination">
                <span class="text-sm text-slate-500">
                    Showing {{ store.meta.from || 0 }} to {{ store.meta.to || 0 }} of {{ store.meta.total }} staff
                </span>
                <div class="flex items-center gap-2 flex-wrap">
                    <label class="flex items-center gap-2 text-sm text-slate-600">
                        <span>Per page:</span>
                        <select v-model="filters.per_page" class="staff-compact-select" @change="apply()">
                            <option>25</option>
                            <option>50</option>
                            <option>100</option>
                        </select>
                    </label>
                    <button class="btn-secondary" :disabled="store.meta.current_page <= 1" @click="apply(store.meta.current_page - 1)">
                        Previous
                    </button>
                    <span class="staff-page-pill">{{ store.meta.current_page }} / {{ store.meta.last_page }}</span>
                    <button class="btn-secondary" :disabled="store.meta.current_page >= store.meta.last_page" @click="apply(store.meta.current_page + 1)">
                        Next
                    </button>
                </div>
            </div>
        </section>
    </div>
</template>

<style scoped>
.staff-kpis {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
}
.staff-kpi {
    position: relative;
    overflow: hidden;
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 18px 20px;
    border-radius: 14px;
    border: 1px solid #e2e8f0;
    background: #fff;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
}
.staff-kpi-mint { background: linear-gradient(135deg, #f0fdf9, #ffffff); border-color: #bbf7d0; }
.staff-kpi-blue { background: linear-gradient(135deg, #eff6ff, #ffffff); border-color: #bfdbfe; }
.staff-kpi-amber { background: linear-gradient(135deg, #fffbeb, #ffffff); border-color: #fde68a; }
.staff-kpi-rose { background: linear-gradient(135deg, #fff1f2, #ffffff); border-color: #fecdd3; }

.staff-kpi-icon {
    width: 48px;
    height: 48px;
    border-radius: 12px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
}
.staff-kpi-mint .staff-kpi-icon { background: #dcfce7; color: #047857; }
.staff-kpi-blue .staff-kpi-icon { background: #dbeafe; color: #1d4ed8; }
.staff-kpi-amber .staff-kpi-icon { background: #fef3c7; color: #b45309; }
.staff-kpi-rose .staff-kpi-icon { background: #ffe4e6; color: #be123c; }

.staff-kpi-copy {
    display: flex;
    flex-direction: column;
    min-width: 0;
    z-index: 1;
}
.staff-kpi-label {
    font-size: 13px;
    font-weight: 600;
    color: #334155;
}
.staff-kpi-copy strong {
    font-size: 28px;
    line-height: 1.15;
    font-weight: 800;
    color: #0f172a;
    margin: 2px 0;
}
.staff-kpi-copy small {
    font-size: 12px;
    color: #64748b;
}
.staff-kpi-watermark {
    position: absolute;
    right: 12px;
    bottom: -4px;
    opacity: 0.08;
    pointer-events: none;
}

.staff-alert-success {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 16px;
    border-radius: 10px;
    border: 1px solid #a7f3d0;
    background: #ecfdf5;
    color: #065f46;
    font-size: 14px;
    font-weight: 500;
}

.staff-form-card {
    background: #fff;
    border: 1px solid #dbe4ec;
    border-radius: 14px;
    overflow: hidden;
    box-shadow: 0 6px 24px rgba(15, 23, 42, 0.06);
}
.staff-form-banner {
    background: linear-gradient(135deg, #067a56, #005f56);
    color: #fff;
    padding: 18px 24px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}
.staff-form-banner-title {
    display: flex;
    align-items: center;
    gap: 14px;
}
.staff-form-banner-icon {
    width: 42px;
    height: 42px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.16);
    display: grid;
    place-items: center;
}
.staff-form-banner h2 {
    font-size: 18px;
    font-weight: 700;
    margin: 0;
}
.staff-form-banner p {
    font-size: 13px;
    color: rgba(255, 255, 255, 0.85);
    margin: 2px 0 0;
}
.staff-cancel-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: #fff;
    color: #0f172a;
    border: 0;
    padding: 8px 14px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
}
.staff-cancel-pill:hover {
    background: #f1f5f9;
}

.staff-form-tabs {
    display: flex;
    gap: 8px;
    padding: 0 24px;
    border-bottom: 1px solid #e2e8f0;
    background: #f8fafc;
    overflow-x: auto;
}
.staff-form-tab {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 13px 14px;
    font-size: 13.5px;
    font-weight: 600;
    color: #64748b;
    border-bottom: 2px solid transparent;
    white-space: nowrap;
    cursor: pointer;
}
.staff-form-tab:hover {
    color: #0f172a;
}
.staff-form-tab.is-active {
    color: #067a56;
    border-bottom-color: #067a56;
}

.staff-form-body {
    padding: 24px;
    display: flex;
    flex-direction: column;
    gap: 22px;
}
.staff-divider-top {
    border-top: 1px solid #e2e8f0;
    padding-top: 20px;
}
.staff-section-head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
}
.staff-section-head h3 {
    font-size: 15px;
    font-weight: 700;
    color: #0f172a;
    margin: 0;
}
.staff-wildcard-pill {
    margin-left: auto;
    font-size: 12px;
    font-weight: 600;
    padding: 3px 10px;
    border-radius: 999px;
    background: #ecfdf5;
    color: #047857;
    border: 1px solid #a7f3d0;
}

.staff-grid-3 {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
}
.staff-field {
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.staff-field > span {
    font-size: 13px;
    font-weight: 600;
    color: #334155;
}
.staff-field em {
    color: #e11d48;
    font-style: normal;
}
.staff-input-wrap {
    display: flex;
    align-items: center;
    gap: 9px;
    border: 1px solid #cbd5e1;
    border-radius: 9px;
    background: #fff;
    padding: 0 12px;
    transition: border-color 0.15s, box-shadow 0.15s;
}
.staff-input-wrap:focus-within {
    border-color: #067a56;
    box-shadow: 0 0 0 3px rgba(6, 122, 86, 0.12);
}
.staff-input-icon {
    color: #94a3b8;
    flex-shrink: 0;
}
.staff-input-wrap input,
.staff-input-wrap select {
    width: 100%;
    border: 0;
    background: transparent;
    padding: 10px 0;
    font-size: 14px;
    color: #0f172a;
    outline: none;
}
.staff-status-dot {
    width: 9px;
    height: 9px;
    border-radius: 999px;
    flex-shrink: 0;
}
.dot-active { background: #10b981; }
.dot-inactive { background: #94a3b8; }
.dot-suspended { background: #f59e0b; }

.staff-toggle-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 14px 16px;
    border-radius: 10px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
}
.staff-toggle-row strong {
    display: block;
    font-size: 14px;
    color: #0f172a;
}
.staff-toggle-row p {
    font-size: 12.5px;
    color: #64748b;
    margin: 2px 0 0;
}
.staff-switch {
    position: relative;
    display: inline-block;
    width: 46px;
    height: 26px;
    flex-shrink: 0;
}
.staff-switch input {
    opacity: 0;
    width: 0;
    height: 0;
}
.staff-switch-slider {
    position: absolute;
    inset: 0;
    cursor: pointer;
    background: #cbd5e1;
    border-radius: 999px;
    transition: 0.2s;
}
.staff-switch-slider::before {
    content: "";
    position: absolute;
    height: 20px;
    width: 20px;
    left: 3px;
    bottom: 3px;
    background: #fff;
    border-radius: 50%;
    transition: 0.2s;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.2);
}
.staff-switch input:checked + .staff-switch-slider {
    background: #067a56;
}
.staff-switch input:checked + .staff-switch-slider::before {
    transform: translateX(20px);
}

.staff-branch-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}
.staff-branch-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 13px;
    border-radius: 9px;
    border: 1px solid #cbd5e1;
    background: #fff;
    font-size: 13.5px;
    font-weight: 500;
    color: #334155;
    cursor: pointer;
}
.staff-branch-chip.is-selected {
    border-color: #067a56;
    background: #ecfdf5;
    color: #065f46;
}

.staff-permissions-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
}
.staff-perm-card {
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 12px 16px 14px;
    background: #fcfdfd;
}
.staff-perm-card.is-advanced {
    border-color: #fde68a;
    background: #fffdf7;
}
.staff-perm-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 2px 0 8px;
}
.staff-perm-count {
    font-size: 11.5px;
    font-weight: 700;
    color: #64748b;
}
.staff-mini-link {
    background: transparent;
    border: 0;
    padding: 0;
    font-size: 12px;
    font-weight: 600;
    color: #067a56;
    cursor: pointer;
}
.staff-mini-link:hover {
    text-decoration: underline;
}
.staff-mini-btn {
    border: 1px solid #cbd5e1;
    background: #fff;
    color: #334155;
    padding: 5px 11px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
}
.staff-mini-btn:hover {
    background: #f1f5f9;
}
.staff-advanced-box {
    border: 1px solid #fde68a;
    background: #fffbeb;
    border-radius: 12px;
    padding: 14px 16px;
}
.staff-advanced-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.staff-advanced-header strong {
    display: block;
    font-size: 13.5px;
    color: #92400e;
}
.staff-advanced-header p {
    font-size: 12px;
    color: #b45309;
    margin: 2px 0 0;
}
.staff-perm-legend {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    font-size: 13.5px;
    font-weight: 700;
    color: #0f172a;
    padding: 0 6px;
}
.staff-perm-items {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 8px;
}
.staff-perm-check {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 10px;
    border-radius: 7px;
    border: 1px solid #e2e8f0;
    background: #fff;
    font-size: 12.5px;
    color: #334155;
    cursor: pointer;
}
.staff-perm-check.is-checked {
    border-color: #a7f3d0;
    background: #f0fdf9;
    color: #065f46;
}
.staff-perm-check.is-disabled {
    opacity: 0.7;
    cursor: default;
}
.staff-perm-check input {
    accent-color: #067a56;
}

.staff-form-footer {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    padding-top: 16px;
    border-top: 1px solid #e2e8f0;
    flex-wrap: wrap;
}

.staff-list-card {
    background: #fff;
    border: 1px solid #dbe4ec;
    border-radius: 14px;
    overflow: hidden;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
}
.staff-list-toolbar {
    padding: 18px 20px;
    border-bottom: 1px solid #e2e8f0;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}
.staff-list-heading {
    display: flex;
    align-items: center;
    gap: 12px;
}
.staff-list-heading-icon {
    width: 38px;
    height: 38px;
    border-radius: 10px;
    background: #ecfdf5;
    color: #067a56;
    display: grid;
    place-items: center;
}
.staff-list-heading h2 {
    font-size: 16px;
    font-weight: 700;
    margin: 0;
    color: #0f172a;
}
.staff-list-heading p {
    font-size: 12.5px;
    color: #64748b;
    margin: 2px 0 0;
}

.staff-filter-bar {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.staff-search-wrap {
    display: flex;
    align-items: center;
    gap: 8px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    padding: 0 10px;
    background: #fff;
    min-width: 240px;
}
.staff-search-wrap input {
    border: 0;
    outline: none;
    padding: 8px 0;
    font-size: 13px;
    width: 100%;
}
.staff-filter-bar select,
.staff-compact-select {
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    padding: 8px 10px;
    font-size: 13px;
    background: #fff;
    color: #0f172a;
}

.staff-table-wrap {
    overflow-x: auto;
}
.staff-table {
    width: 100%;
    border-collapse: collapse;
    text-align: left;
    font-size: 13.5px;
}
.staff-table th {
    background: #f0fdf9;
    color: #065f46;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.03em;
    padding: 13px 16px;
    border-bottom: 1px solid #d1fae5;
    white-space: nowrap;
}
.staff-table td {
    padding: 14px 16px;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
}
.staff-table tbody tr:hover {
    background: #f8fafc;
}
.staff-member-cell {
    display: flex;
    align-items: center;
    gap: 12px;
}
.staff-avatar {
    width: 38px;
    height: 38px;
    border-radius: 999px;
    background: #067a56;
    color: #fff;
    font-weight: 700;
    font-size: 13px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
}

.role-badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    text-transform: capitalize;
}
.role-owner, .role-admin { background: #ecfdf5; color: #047857; }
.role-doctor { background: #eff6ff; color: #1d4ed8; }
.role-nurse { background: #f3e8ff; color: #7e22ce; }
.role-receptionist { background: #ecfeff; color: #0e7490; }
.role-pharmacist { background: #fffbeb; color: #b45309; }
.role-cashier { background: #fff1f2; color: #be123c; }
.role-management { background: #f1f5f9; color: #334155; }
.role-staff { background: #f1f5f9; color: #475569; }

.staff-branch-pill {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
}
.staff-branch-pill.is-all {
    background: #f0fdf4;
    color: #166534;
    border: 1px solid #bbf7d0;
}

.staff-status-pill {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    text-transform: capitalize;
}
.staff-status-pill.is-active { background: #dcfce7; color: #15803d; }
.staff-status-pill.is-inactive { background: #f1f5f9; color: #475569; }
.staff-status-pill.is-suspended { background: #fef3c7; color: #b45309; }

.staff-row-actions {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}
.staff-action-btn {
    border: 1px solid #cbd5e1;
    background: #fff;
    color: #334155;
    padding: 5px 11px;
    border-radius: 7px;
    font-size: 12.5px;
    font-weight: 600;
    cursor: pointer;
    white-space: nowrap;
}
.staff-action-btn:hover {
    background: #f1f5f9;
}
.staff-action-btn.is-deactivate {
    border-color: #fed7aa;
    background: #fff7ed;
    color: #c2410c;
}
.staff-action-btn.is-deactivate:hover {
    background: #ffedd5;
}
.staff-action-btn.is-activate {
    border-color: #a7f3d0;
    background: #ecfdf5;
    color: #047857;
}

.staff-pagination {
    padding: 14px 20px;
    border-top: 1px solid #e2e8f0;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.staff-page-pill {
    padding: 6px 12px;
    border-radius: 8px;
    background: #067a56;
    color: #fff;
    font-size: 13px;
    font-weight: 600;
}

@media (max-width: 1366px) {
    .staff-table { font-size: 12.5px; }
    .staff-table th { white-space: normal; padding: 11px 8px; font-size: 11px; }
    .staff-table td { padding: 11px 8px; overflow-wrap: anywhere; }
    .staff-avatar { width: 32px; height: 32px; font-size: 11.5px; }
    .staff-member-cell { gap: 8px; }
    .staff-action-btn { padding: 4px 8px; font-size: 11.5px; }
}
@media (max-width: 1100px) {
    .staff-avatar { display: none; }
    .staff-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .staff-grid-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .staff-permissions-grid { grid-template-columns: 1fr; }
}
@media (max-width: 640px) {
    .staff-kpis { grid-template-columns: 1fr; }
    .staff-grid-3 { grid-template-columns: 1fr; }
    .staff-search-wrap { width: 100%; min-width: 0; }
}
</style>
