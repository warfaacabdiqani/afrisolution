<script setup>
import { computed, ref, watch, onMounted, onUnmounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useClinicContextStore } from '../stores/clinicContext';
import { useClinicSettingsStore } from '../stores/clinicSettings';
import { useAuthStore } from '../stores/auth';
import AppIcon from '../components/ui/AppIcon.vue';
import FormErrors from '../components/ui/FormErrors.vue';
const clinic = useClinicContextStore();
const auth = useAuthStore();
const router = useRouter();
const route = useRoute();
const drawer = ref(false);
const branchSwitcher = ref(null);
function closeBranchSwitcher(event) {
    if (branchSwitcher.value?.open && !branchSwitcher.value.contains(event.target)) branchSwitcher.value.open = false;
}
const sidebarCollapsed = ref(localStorage.getItem('clinic-sidebar-collapsed') === 'true');
const sidebarTooltip = ref({ visible: false, label: '', top: 0, left: 0 });
function toggleSidebar() { sidebarCollapsed.value = !sidebarCollapsed.value; localStorage.setItem('clinic-sidebar-collapsed', String(sidebarCollapsed.value)); sidebarTooltip.value.visible = false; }
function showSidebarTooltip(event, label) {
    if (!sidebarCollapsed.value || !window.matchMedia('(min-width: 1024px)').matches) return;
    const bounds = event.currentTarget.getBoundingClientRect();
    sidebarTooltip.value = { visible: true, label, top: bounds.top + bounds.height / 2, left: bounds.right + 12 };
}
function hideSidebarTooltip() { sidebarTooltip.value.visible = false; }
let idleTimer, heartbeatTimer, lastInteraction = Date.now(), lastHeartbeat = Date.now();
const idleDuration = () => (clinic.data?.idle_timeout_minutes || 120) * 60000;
const navigationSections = computed(() => {
    const lookup = new Map((clinic.data?.modules || []).filter(module => module.allowed).map(module => [module.key, module]));
    const profile = clinic.navigationProfileKey ? clinic.businessProfile?.navigation_profile : [];
    if (Array.isArray(profile) && profile.length) {
        const sections = profile.map((section) => ({
            label: section.label,
            items: (section.items || []).map((key) => lookup.get(key)).filter(Boolean).map((module) => ({
                key: module.key,
                label: module.label,
                to: `/app/${module.key}`,
                icon: module.icon,
            })),
        })).filter(section => section.items.length);
        if (clinic.data?.features?.whatsapp_notifications && clinic.hasBusinessModule('settings') && clinic.can('whatsapp.view')) {
            const administration = sections.findIndex(section => section.label.toLowerCase() === 'administration');
            sections.splice(administration < 0 ? sections.length : administration, 0, {
                label: 'Communications', items: [{ key: 'whatsapp', label: 'WhatsApp', icon: 'support', children: [
                    { key: 'messages', label: 'Messages', to: '/app/whatsapp/messages' },
                    { key: 'templates', label: 'Templates', to: '/app/whatsapp/templates' },
                ] }],
            });
        }
        return sections;
    }
    return [{
        label: '',
        items: (clinic.data?.modules || []).filter(module => module.allowed).map((module) => ({
            key: module.key,
            label: module.label,
            to: `/app/${module.key}`,
            icon: module.icon,
        })),
    }];
});
async function expireSession() {
    try { await auth.logout(); } catch { auth.reset(); } finally { clinic.$reset(); await router.replace('/app/login'); }
}
function interaction() {
    lastInteraction = Date.now(); clearTimeout(idleTimer);
    if (clinic.data?.operational) idleTimer = setTimeout(expireSession, idleDuration());
}
watch(() => clinic.data?.idle_timeout_minutes, interaction);
onMounted(() => {
    for (const event of ['pointerdown','keydown','touchstart']) window.addEventListener(event, interaction, { passive: true });
    document.addEventListener('pointerdown', closeBranchSwitcher);
    interaction();
    heartbeatTimer = setInterval(async () => {
        if (clinic.data?.operational && lastInteraction > lastHeartbeat && Date.now() - lastInteraction < idleDuration()) {
            lastHeartbeat = Date.now();
            try { await clinic.heartbeat(); } catch (e) { if (e.response?.status !== 401) error.value = e; }
        }
    }, 60000);
});
onUnmounted(() => { clearTimeout(idleTimer); clearInterval(heartbeatTimer); for(const event of ['pointerdown','keydown','touchstart']) window.removeEventListener(event, interaction); document.removeEventListener('pointerdown', closeBranchSwitcher); });
watch(() => route.fullPath, () => { drawer.value = false; });
const error = ref(null);
const trialDays = computed(() => Math.max(0, Math.ceil((new Date(clinic.data?.subscription?.trial_ends_at) - new Date()) / 86400000)));
async function switchBranch(event) {
    if (!(await (useClinicSettingsStore().beforeExit?.() ?? true))) { event.target.value = clinic.data.branch.id; return; }
    try { await clinic.switchBranch(Number(event.target.value)); await router.replace('/app/dashboard'); }
    catch (e) { error.value = e; }
}
async function logout() {
    if (!(await (useClinicSettingsStore().beforeExit?.() ?? true))) return;
    try { await auth.logout(); clinic.$reset(); await router.replace('/app/login'); }
    catch (e) { error.value = e; }
}
</script>
<template>
    <div class="clinic-shell" @keydown.esc="drawer = false">
        <button v-if="drawer" class="clinic-overlay" aria-label="Close navigation" @click="drawer = false"></button>
        <aside class="clinic-sidebar" :class="{ 'is-open': drawer, 'is-collapsed': sidebarCollapsed }">
            <RouterLink class="clinic-brand" to="/app/dashboard">
                <span class="clinic-logo"><AppIcon name="heartPulse" :size="22" /></span>
                <span class="clinic-brand-copy">
                    <span class="clinic-brand-name">{{ clinic.data?.clinic.name || 'Clinic workspace' }}</span>
                    <small>{{ clinic.businessProfile?.subtitle || 'Business workspace' }}</small>
                </span>
            </RouterLink>
            <div class="clinic-sidebar-scroll">
                <nav class="clinic-navigation" aria-label="Business navigation">
                    <template v-for="(section, sectionIndex) in navigationSections" :key="section.label || sectionIndex">
                        <p
                            v-if="section.label && !(section.label.toLowerCase() === 'dashboard' && section.items.length === 1 && section.items[0].key === 'dashboard')"
                            class="clinic-nav-label clinic-section-heading"
                        >{{ section.label }}</p>
                        <template v-for="item in section.items" :key="item.key">
                            <div v-if="item.children" class="clinic-nav-label clinic-child-heading">
                                <AppIcon :name="item.icon" :size="16" />
                                <span>{{ item.label }}</span>
                            </div>
                            <template v-if="item.children">
                                <RouterLink
                                    v-for="child in item.children"
                                    :key="child.key"
                                    :to="child.to"
                                    class="clinic-child-link"
                                    :class="{ selected: route.path === child.to }"
                                    :aria-current="route.path === child.to ? 'page' : undefined"
                                    :aria-label="sidebarCollapsed ? child.label : undefined"
                                    @click="drawer = false"
                                    @mouseenter="showSidebarTooltip($event, child.label)"
                                    @mouseleave="hideSidebarTooltip"
                                    @focus="showSidebarTooltip($event, child.label)"
                                    @blur="hideSidebarTooltip"
                                >
                                    <AppIcon :name="item.icon" :size="17" />
                                    <span>{{ child.label }}</span>
                                </RouterLink>
                            </template>
                            <RouterLink
                                v-else
                                :to="item.to"
                                :class="{ selected: route.path.split('/')[2] === item.key }"
                                :aria-current="route.path.split('/')[2] === item.key ? 'page' : undefined"
                                :aria-label="sidebarCollapsed ? item.label : undefined"
                                @click="drawer = false"
                                @mouseenter="showSidebarTooltip($event, item.label)"
                                @mouseleave="hideSidebarTooltip"
                                @focus="showSidebarTooltip($event, item.label)"
                                @blur="hideSidebarTooltip"
                            >
                                <AppIcon :name="item.icon" :size="18" />
                                <span>{{ item.label }}</span>
                            </RouterLink>
                        </template>
                    </template>
                </nav>
                <div class="clinic-sidebar-bottom">
                    <small class="clinic-sidebar-bottom-label">MY BUSINESS</small>
                    <div
                        class="clinic-current"
                        @mouseenter="showSidebarTooltip($event, clinic.data?.clinic.name || 'Select clinic')"
                        @mouseleave="hideSidebarTooltip"
                    >
                        <span class="clinic-current-icon"><AppIcon name="clinics" :size="17" /></span>
                        <span class="clinic-current-copy">
                            <strong>{{ clinic.data?.clinic.name || 'Select clinic' }}</strong>
                            <small>{{ clinic.data?.branch?.name || 'No branch selected' }}</small>
                        </span>
                    </div>
                    <RouterLink
                        to="/app/clinics?switch=1"
                        :aria-label="sidebarCollapsed ? 'Switch Business' : undefined"
                        @mouseenter="showSidebarTooltip($event, 'Switch Business')"
                        @mouseleave="hideSidebarTooltip"
                        @focus="showSidebarTooltip($event, 'Switch Business')"
                        @blur="hideSidebarTooltip"
                    >
                        <AppIcon name="switchBusiness" :size="17" />
                        <span>Switch Business</span>
                    </RouterLink>
                    <RouterLink
                        v-if="clinic.allowed('support')"
                        to="/app/support"
                        :class="{ selected: route.path.split('/')[2] === 'support' }"
                        :aria-label="sidebarCollapsed ? 'Help & Support' : undefined"
                        @mouseenter="showSidebarTooltip($event, 'Help & Support')"
                        @mouseleave="hideSidebarTooltip"
                        @focus="showSidebarTooltip($event, 'Help & Support')"
                        @blur="hideSidebarTooltip"
                    >
                        <AppIcon name="support" :size="17" />
                        <span>Help &amp; Support</span>
                    </RouterLink>
                    <button
                        class="clinic-signout-btn"
                        aria-label="Sign out"
                        @click="logout"
                        @mouseenter="showSidebarTooltip($event, 'Sign out')"
                        @mouseleave="hideSidebarTooltip"
                        @focus="showSidebarTooltip($event, 'Sign out')"
                        @blur="hideSidebarTooltip"
                    >
                        <AppIcon name="logout" :size="17" />
                        <span>Sign out</span>
                    </button>
                </div>
            </div>
        </aside>
        <div class="clinic-workspace">
            <header class="clinic-topbar">
                <div class="clinic-topbar-left">
                    <button class="clinic-menu" aria-label="Open navigation" :aria-expanded="drawer" @click="drawer = !drawer">
                        <AppIcon name="menu" :size="19" />
                    </button>
                    <button class="clinic-sidebar-toggle" :aria-label="sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'" @click="toggleSidebar">
                        <AppIcon :name="sidebarCollapsed ? 'chevronRight' : 'chevronLeft'" :size="18" />
                    </button>
                    <details ref="branchSwitcher" class="clinic-switcher">
                        <summary>
                            <span class="clinic-switcher-icon"><AppIcon name="clinics" :size="18" /></span>
                            <span class="clinic-switcher-copy">
                                <strong>{{ clinic.data?.clinic.name || 'Clinic workspace' }}</strong>
                                <small>{{ clinic.data?.branch?.name || 'Select a branch' }}</small>
                            </span>
                            <span class="clinic-switcher-caret"><AppIcon name="chevronDown" :size="16" /></span>
                        </summary>
                        <div class="clinic-switcher-panel">
                            <div class="clinic-switcher-head">
                                <small>CURRENT BUSINESS</small>
                                <strong>{{ clinic.data?.clinic.name }}</strong>
                            </div>
                            <label class="field">
                                Branch
                                <select :value="clinic.data?.branch?.id" :disabled="clinic.busy || !clinic.data?.operational" @change="switchBranch">
                                    <option v-for="branch in clinic.data?.branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
                                </select>
                            </label>
                            <RouterLink class="clinic-switcher-link" to="/app/clinics?switch=1">
                                <span>Switch Business</span>
                                <AppIcon name="arrowRight" :size="15" />
                            </RouterLink>
                        </div>
                    </details>
                </div>
                <div class="clinic-topbar-right">
                    <div v-if="clinic.data?.operational" class="clinic-status-pill" aria-label="Workspace status">
                        <span class="clinic-status-dot"></span>
                        <span>{{ clinic.businessProfile?.subtitle || 'Healthcare' }}</span>
                    </div>
                    <div class="clinic-user">
                        <span class="clinic-avatar">{{ auth.user?.name?.slice(0, 1)?.toUpperCase() || 'U' }}</span>
                        <span class="clinic-user-copy">
                            <strong>{{ auth.user?.name }}</strong>
                            <small>{{ clinic.data?.role?.replaceAll('_', ' ') || 'Clinic member' }}</small>
                        </span>
                    </div>
                </div>
            </header>
            <div class="clinic-content">
                <FormErrors :error="error || clinic.error" />
                <RouterView v-if="route.meta.clinicSelection" />
                <div v-else-if="clinic.error" class="clinic-panel"><p>Unable to load your clinic.</p><button class="btn mt-4" @click="clinic.load()">Try again</button><RouterLink class="ml-4" to="/app/clinics?switch=1">Switch clinic</RouterLink></div>
                <div v-else-if="!clinic.data" class="clinic-panel" role="status">Loading clinic…</div>
                <div v-else-if="!clinic.data.operational && route.name !== 'clinic.access'" class="clinic-panel"><AppIcon name="roles" :size="36" /><h1 class="mt-4 text-2xl font-bold">Clinic access restricted</h1><p class="mt-3 text-slate-500">{{ clinic.data.restriction }}</p><p class="mt-3">Subscription: {{ clinic.data.subscription?.status || 'Unavailable' }}</p><RouterLink class="mt-5 inline-block btn" to="/app/clinics?switch=1">Switch clinic</RouterLink></div>
                <template v-else>
                    <div v-if="clinic.data.subscription?.status === 'trial'" class="clinic-trial"><AppIcon name="trial" />Your trial ends in {{ trialDays }} {{ trialDays === 1 ? 'day' : 'days' }}.<span>{{ clinic.data.plan?.name }} plan</span></div>
                    <RouterView :key="`${clinic.data.clinic.id}:${clinic.data.branch?.id}:${route.path}`" />
                </template>
            </div>
        </div>
        <Teleport to="body"><Transition name="admin-tooltip"><div v-if="sidebarTooltip.visible" class="admin-fixed-tooltip" role="tooltip" :style="{ top: `${sidebarTooltip.top}px`, left: `${sidebarTooltip.left}px` }">{{ sidebarTooltip.label }}</div></Transition></Teleport>
    </div>
</template>
