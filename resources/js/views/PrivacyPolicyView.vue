<script setup>
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { usePlatformSettingsStore } from '../stores/platformSettings';

const settings = usePlatformSettingsStore();
const brand = computed(() => settings.values['branding.display_name'] || settings.values['general.platform_name'] || 'Afriso Clinic');
const organization = computed(() => settings.values['general.organization_name'] || 'Afriso');
const supportEmail = computed(() => settings.values['general.support_email'] || '');
const lastUpdated = 'December 8, 2026';

const sections = [
    {
        id: 'overview',
        title: '1. Overview',
        paragraphs: [
            'This Privacy Policy explains how our multi-tenant business and clinic management platform collects, uses, stores, and protects personal and operational information when you visit our website, sign up for a workspace, or receive notifications through integrated messaging channels such as WhatsApp.',
            'Our primary platform website is available at https://afriso.so/.',
        ],
    },
    {
        id: 'data-collected',
        title: '2. Information We Collect',
        items: [
            'Account and authentication details: name, email address, hashed password, email verification status, and assigned roles or permissions for business owners, staff members, and platform administrators.',
            'Business and workspace configuration: clinic or business profile details, business type, branch information, schedules, subscription plan records, and operational preferences.',
            'Customer, patient, and operational records: contact details, appointments and bookings, consultation notes, prescriptions, laboratory orders, pharmacy inventory and sales records, and billing invoices or payment receipts entered by authorized workspace members.',
            'Messaging and WhatsApp Cloud API data: when WhatsApp notifications are enabled by the platform or a business workspace, we store WhatsApp Business Account and Phone Number IDs, encrypted API access tokens, recipient phone numbers, template names and parameters during queuing, and delivery status timestamps (queued, sent, delivered, read, or failed) received from Meta webhooks.',
            'Technical, security, and audit logs: session identifiers, authentication attempt records, support tickets, and read-only audit trails created to maintain security and operational accountability.',
        ],
    },
    {
        id: 'how-we-use',
        title: '3. How We Use Information',
        items: [
            'To provision and operate isolated clinic, dental, salon, and facility management workspaces.',
            'To manage appointments, customer or patient care workflows, billing, reporting, and customer support.',
            'To send transactional emails and approved WhatsApp template notifications requested by the platform or an authorized business workspace.',
            'To protect accounts, enforce role-based access controls, verify webhook signatures, and prevent unauthorized access or abuse.',
        ],
    },
    {
        id: 'whatsapp-meta',
        title: '4. WhatsApp Business & Third-Party Services',
        paragraphs: [
            'When WhatsApp messaging is enabled, outbound template messages and delivery status updates are transmitted through Meta Platforms, Inc. (WhatsApp Business Cloud API). We process only the phone numbers, approved template identifiers, and delivery statuses necessary to deliver requested notifications and display message history.',
            'API access tokens, webhook verification tokens, and application secrets are encrypted at rest and are never exposed back to client browsers. We do not sell personal, patient, or customer information to third parties.',
        ],
    },
    {
        id: 'security-isolation',
        title: '5. Data Isolation, Security & Retention',
        paragraphs: [
            'Each clinic or business workspace operates within an isolated tenant scope. Access to workspace data requires authenticated sessions and permission checks, and sensitive integration credentials are encrypted.',
            'We retain account, operational, and audit records for as long as a workspace remains active or as required for legal, clinical, financial, and security compliance.',
        ],
    },
    {
        id: 'data-deletion',
        title: '6. User Data Deletion & Your Rights',
        paragraphs: [
            'You may request access to, correction of, or deletion of your personal data or WhatsApp messaging records at any time.',
            'If your data was recorded by a specific clinic or business using our platform, please contact that business directly so its authorized administrator can review and process your request. For platform accounts, WhatsApp platform communications, or general privacy requests, contact us using the support details below.',
        ],
    },
];
</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-900">
        <header class="sticky top-0 z-20 border-b border-slate-200 bg-white/95 backdrop-blur">
            <div class="mx-auto flex max-w-5xl items-center justify-between gap-4 px-6 py-4">
                <RouterLink :to="{ name: 'home' }" class="flex items-center gap-3 text-slate-900">
                    <img v-if="settings.logo" :src="settings.logo" alt="" class="h-10 w-10 object-contain">
                    <span v-else class="inline-flex text-2xl font-bold tracking-tight text-teal-700" aria-hidden="true">
                        <span class="text-amber-500">A</span>S
                    </span>
                    <span class="leading-tight">
                        <strong class="block text-base font-bold">{{ brand }}</strong>
                        <small class="block text-xs text-slate-500">Privacy &amp; Data Protection</small>
                    </span>
                </RouterLink>
                <nav aria-label="Privacy navigation" class="flex flex-wrap items-center gap-3 text-sm">
                    <a
                        href="https://afriso.so/"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="font-medium text-teal-700 hover:underline"
                    >
                        afriso.so
                    </a>
                    <RouterLink :to="{ name: 'home' }" class="btn-secondary">Home</RouterLink>
                    <RouterLink to="/app/login" class="btn">Sign In</RouterLink>
                </nav>
            </div>
        </header>

        <main id="main" class="mx-auto max-w-4xl px-6 py-10">
            <article class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-10">
                <header class="border-b border-slate-200 pb-6">
                    <p class="text-xs font-bold uppercase tracking-widest text-teal-700">Legal &amp; Compliance</p>
                    <h1 class="mt-2 text-3xl font-bold tracking-tight text-slate-900">Privacy Policy</h1>
                    <p class="mt-2 text-sm text-slate-500">
                        Effective / Last updated: {{ lastUpdated }} · {{ organization }}
                    </p>
                    <p class="mt-3 text-sm text-slate-600">
                        Official website:
                        <a
                            href="https://afriso.so/"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="font-semibold text-teal-700 underline hover:text-teal-800"
                        >
                            https://afriso.so/
                        </a>
                    </p>
                </header>

                <div class="mt-8 space-y-8">
                    <section v-for="section in sections" :id="section.id" :key="section.id" class="space-y-3">
                        <h2 class="text-xl font-semibold text-slate-900">{{ section.title }}</h2>
                        <p
                            v-for="(paragraph, index) in section.paragraphs || []"
                            :key="index"
                            class="text-sm leading-7 text-slate-700"
                        >
                            {{ paragraph }}
                        </p>
                        <ul v-if="section.items?.length" class="list-disc space-y-2 pl-5 text-sm leading-7 text-slate-700">
                            <li v-for="(item, index) in section.items" :key="index">{{ item }}</li>
                        </ul>
                    </section>

                    <section id="contact" class="rounded-xl border border-teal-100 bg-teal-50/60 p-5">
                        <h2 class="text-lg font-semibold text-slate-900">7. Contact &amp; Privacy Requests</h2>
                        <p class="mt-2 text-sm leading-6 text-slate-700">
                            For questions about this Privacy Policy, WhatsApp messaging notifications, or user data deletion requests, visit
                            <a
                                href="https://afriso.so/"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-semibold text-teal-700 underline"
                            >
                                https://afriso.so/
                            </a><template v-if="supportEmail">
                                or email
                                <a :href="`mailto:${supportEmail}`" class="font-semibold text-teal-700 underline">{{ supportEmail }}</a>
                            </template>.
                        </p>
                    </section>
                </div>
            </article>
        </main>

        <footer class="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-4 px-6 pb-10 text-xs text-slate-500">
            <p>© {{ new Date().getFullYear() }} {{ organization }}. All rights reserved.</p>
            <div class="flex items-center gap-4">
                <a href="https://afriso.so/" target="_blank" rel="noopener noreferrer" class="hover:text-teal-700 hover:underline">https://afriso.so/</a>
                <RouterLink :to="{ name: 'home' }" class="hover:text-teal-700 hover:underline">Back to Home</RouterLink>
            </div>
        </footer>
    </div>
</template>
