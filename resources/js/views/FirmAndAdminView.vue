<script setup lang="ts">
import { ref, onMounted } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  mode: 'firm' | 'superadmin';
  section?: string;
  userEmail: string;
  deploymentMode: string;
}>();

const plans = ref<any[]>([]);
const savingPlanId = ref<number | null>(null);

const gwForm = ref({
  paystack_public_key: '',
  paystack_secret_key: '',
  stripe_public_key: '',
  stripe_secret_key: '',
  stripe_webhook_secret: '',
});
const gwStatus = ref({
  paystack_secret_configured: false,
  stripe_secret_configured: false,
  stripe_webhook_configured: false,
});
const aiForm = ref({
  openai_model: 'gpt-4o-mini',
  openai_api_key: '',
  gemini_model: 'gemini-2.0-flash',
  gemini_api_key: '',
  deepseek_model: 'deepseek-chat',
  deepseek_api_key: '',
});
const aiStatus = ref({
  openai_key_configured: false,
  gemini_key_configured: false,
  deepseek_key_configured: false,
});
const msg = ref('');
const err = ref('');
const currentMode = ref(props.deploymentMode || 'standalone');
const switchingMode = ref(false);
const saving = ref(false);
const savingAi = ref(false);
const savingBrand = ref(false);
const savingSmtp = ref(false);
const savingOauth = ref(false);
const oauthForm = ref({ google_client_id: '', google_client_secret: '' });
const oauthSecretConfigured = ref(false);
const oauthCallbackUrl = ref('https://ham.solidschooldigitals.xyz/api/v1/auth/google/callback');
const smtpForm = ref({
  smtp_host: '',
  smtp_port: '587',
  smtp_username: '',
  smtp_password: '',
  smtp_encryption: 'tls',
  smtp_from_address: '',
  smtp_from_name: 'HAMS Enterprise',
});
const smtpPasswordConfigured = ref(false);
const brandForm = ref({
  app_name: 'HAMS Enterprise',
  tagline: 'Hybrid Accounting Management System',
  logo_url: '',
  primary_color: '#059669',
  invoice_footer: 'Thank you for your business.',
});
const platformStats = ref({
  total_individuals: 0,
  total_organisations: 0,
  subscribed_count: 0,
  unsubscribed_count: 0,
  recent_users: [] as any[],
  organisations: [] as any[],
});
const manualSub = ref({
  target_type: 'user' as 'user' | 'organisation',
  target_id: '' as number | '',
  plan_id: '' as number | '',
  payment_method: 'bank_transfer' as 'cash' | 'bank_transfer',
  reference: '',
});
const activatingSub = ref(false);

// Accounting Firm Portal state
const firmData = ref<any>({
  firms: [],
  staff: [],
  outgoing_delegations: [],
  incoming_delegations: [],
  my_organisations: [],
});
const firmRegForm = ref({ firm_name: '', license_number: '', country_code: 'NG' });
const staffForm = ref({ firm_id: '' as number | '', email: '', firm_role: 'associate' });
const delReqForm = ref({ firm_id: '' as number | '', client_organisation_uuid: '', scope_summary: 'Monthly bookkeeping, VAT filing & IFRS reporting', expires_days: 90 });

onMounted(() => {
  if (props.mode === 'firm') {
    loadFirmOverview();
  } else if (props.mode === 'superadmin') {
    loadPlatformStats();
    loadPlans();
    loadPaymentSettings();
    loadAiSettings();
    loadBranding();
    loadSmtpSettings();
    loadOauthSettings();
  }
});

async function loadFirmOverview() {
  try {
    const res = await hamsApi('/firm/overview');
    if (res.data) {
      firmData.value = res.data;
      if (res.data.firms?.length > 0 && !staffForm.value.firm_id) {
        staffForm.value.firm_id = res.data.firms[0].id;
        delReqForm.value.firm_id = res.data.firms[0].id;
      }
    }
  } catch (e: any) {
    err.value = e.message;
  }
}

async function registerFirm() {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi('/firm/register', 'POST', firmRegForm.value);
    msg.value = res.message;
    firmRegForm.value.firm_name = '';
    firmRegForm.value.license_number = '';
    await loadFirmOverview();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function inviteFirmStaff() {
  if (!staffForm.value.firm_id) return;
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/firm/${staffForm.value.firm_id}/staff`, 'POST', {
      email: staffForm.value.email,
      firm_role: staffForm.value.firm_role,
    });
    msg.value = res.message;
    staffForm.value.email = '';
    await loadFirmOverview();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function requestClientDelegation() {
  if (!delReqForm.value.firm_id) return;
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/firm/${delReqForm.value.firm_id}/delegations/request`, 'POST', {
      client_organisation_uuid: delReqForm.value.client_organisation_uuid,
      scope_summary: delReqForm.value.scope_summary,
      expires_days: Number(delReqForm.value.expires_days || 90),
    });
    msg.value = res.message;
    delReqForm.value.client_organisation_uuid = '';
    await loadFirmOverview();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function respondDelegation(id: number, action: 'approve' | 'revoke') {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/firm/delegations/${id}/respond`, 'POST', { action });
    msg.value = res.message;
    await loadFirmOverview();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function loadPlans() {
  try {
    const res = await hamsApi('/billing/plans');
    plans.value = (res.data || []).map((p: any) => ({
      ...p,
      price: Number(p.price).toFixed(2),
    }));
  } catch (e: any) {
    err.value = e.message;
  }
}

async function savePlan(p: any) {
  savingPlanId.value = p.id;
  err.value = '';
  msg.value = '';
  try {
    await hamsApi(`/admin/plans/${p.id}`, 'PATCH', {
      name: p.name,
      price: Number(p.price),
      currency_code: p.currency_code,
      billing_cycle: p.billing_cycle,
      trial_days: Number(p.trial_days ?? 14),
    });
    msg.value = `Updated "${p.name}" to ${p.currency_code} ${Number(p.price).toLocaleString()} / ${p.billing_cycle}.`;
    await loadPlans();
  } catch (e: any) {
    err.value = e.message;
  } finally {
    savingPlanId.value = null;
  }
}

async function activateManualSub() {
  if (!manualSub.value.target_id || !manualSub.value.plan_id) {
    err.value = 'Select a user/organisation and a subscription plan first.';
    return;
  }
  activatingSub.value = true;
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi('/admin/subscriptions/manual-activate', 'POST', {
      target_type: manualSub.value.target_type,
      target_id: Number(manualSub.value.target_id),
      plan_id: Number(manualSub.value.plan_id),
      payment_method: manualSub.value.payment_method,
      reference: manualSub.value.reference || null,
    });
    msg.value = res.message;
    manualSub.value.reference = '';
    await loadPlatformStats();
  } catch (e: any) {
    err.value = e.message;
  } finally {
    activatingSub.value = false;
  }
}

async function loadPlatformStats() {
  try {
    const res = await hamsApi('/admin/platform-stats');
    if (res.data) platformStats.value = res.data;
  } catch (e: any) {
    err.value = e.message;
  }
}

async function loadPaymentSettings() {
  try {
    const res = await hamsApi('/admin/payment-settings');
    gwForm.value.paystack_public_key = res.data.paystack_public_key || '';
    gwForm.value.stripe_public_key = res.data.stripe_public_key || '';
    gwStatus.value = {
      paystack_secret_configured: Boolean(res.data.paystack_secret_configured),
      stripe_secret_configured: Boolean(res.data.stripe_secret_configured),
      stripe_webhook_configured: Boolean(res.data.stripe_webhook_configured),
    };
  } catch (e: any) {
    err.value = e.message;
  }
}

async function savePaymentSettings() {
  saving.value = true;
  err.value = '';
  msg.value = '';
  try {
    await hamsApi('/admin/payment-settings', 'POST', gwForm.value);
    msg.value = 'Payment gateway credentials saved securely (AES-256 encrypted in database).';
    gwForm.value.paystack_secret_key = '';
    gwForm.value.stripe_secret_key = '';
    gwForm.value.stripe_webhook_secret = '';
    await loadPaymentSettings();
  } catch (e: any) {
    err.value = e.message;
  } finally {
    saving.value = false;
  }
}

async function loadAiSettings() {
  try {
    const res = await hamsApi('/admin/ai-settings');
    aiForm.value.openai_model = res.data.openai_model || 'gpt-4o-mini';
    aiForm.value.gemini_model = res.data.gemini_model || 'gemini-2.0-flash';
    aiForm.value.deepseek_model = res.data.deepseek_model || 'deepseek-chat';
    aiStatus.value = {
      openai_key_configured: Boolean(res.data.openai_key_configured),
      gemini_key_configured: Boolean(res.data.gemini_key_configured),
      deepseek_key_configured: Boolean(res.data.deepseek_key_configured),
    };
  } catch (e: any) {
    err.value = e.message;
  }
}

async function saveAiSettings() {
  savingAi.value = true;
  err.value = '';
  msg.value = '';
  try {
    await hamsApi('/admin/ai-settings', 'POST', aiForm.value);
    msg.value = 'Platform AI API keys saved securely (AES-256 encrypted in database).';
    aiForm.value.openai_api_key = '';
    aiForm.value.gemini_api_key = '';
    aiForm.value.deepseek_api_key = '';
    await loadAiSettings();
  } catch (e: any) {
    err.value = e.message;
  } finally {
    savingAi.value = false;
  }
}

async function loadBranding() {
  try {
    const res = await hamsApi('/branding');
    if (res.data) brandForm.value = { ...brandForm.value, ...res.data };
  } catch (e: any) {
    err.value = e.message;
  }
}

async function saveBranding() {
  savingBrand.value = true;
  err.value = '';
  msg.value = '';
  try {
    await hamsApi('/admin/branding', 'POST', brandForm.value);
    msg.value = 'Custom platform branding saved. Refresh to see updated brand identity everywhere.';
  } catch (e: any) {
    err.value = e.message;
  } finally {
    savingBrand.value = false;
  }
}

function handleLogoUpload(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;
  if (file.size > 350 * 1024) {
    err.value = 'Logo image must be under 350 KB (PNG, JPG, WEBP, or SVG).';
    return;
  }
  err.value = '';
  const reader = new FileReader();
  reader.onload = () => {
    brandForm.value.logo_url = String(reader.result || '');
  };
  reader.readAsDataURL(file);
}

async function loadSmtpSettings() {
  try {
    const res = await hamsApi('/admin/smtp-settings');
    if (res.data) {
      smtpForm.value.smtp_host = res.data.smtp_host || '';
      smtpForm.value.smtp_port = res.data.smtp_port || '587';
      smtpForm.value.smtp_username = res.data.smtp_username || '';
      smtpForm.value.smtp_encryption = res.data.smtp_encryption || 'tls';
      smtpForm.value.smtp_from_address = res.data.smtp_from_address || '';
      smtpForm.value.smtp_from_name = res.data.smtp_from_name || 'HAMS Enterprise';
      smtpPasswordConfigured.value = Boolean(res.data.smtp_password_configured);
    }
  } catch (e: any) {
    err.value = e.message;
  }
}

async function saveSmtpSettings() {
  savingSmtp.value = true;
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi('/admin/smtp-settings', 'POST', smtpForm.value);
    msg.value = res.message || 'SMTP settings saved securely.';
    smtpForm.value.smtp_password = '';
    await loadSmtpSettings();
  } catch (e: any) {
    err.value = e.message;
  } finally {
    savingSmtp.value = false;
  }
}

async function loadOauthSettings() {
  try {
    const res = await hamsApi('/admin/oauth-settings');
    if (res.data) {
      oauthForm.value.google_client_id = res.data.google_client_id || '';
      oauthSecretConfigured.value = Boolean(res.data.google_client_secret_configured);
      if (res.data.callback_url) oauthCallbackUrl.value = res.data.callback_url;
    }
  } catch (e: any) {
    err.value = e.message;
  }
}

async function saveOauthSettings() {
  savingOauth.value = true;
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi('/admin/oauth-settings', 'POST', oauthForm.value);
    msg.value = res.message || 'Google OAuth credentials saved.';
    oauthForm.value.google_client_secret = '';
    await loadOauthSettings();
  } catch (e: any) {
    err.value = e.message;
  } finally {
    savingOauth.value = false;
  }
}

async function toggleDeploymentMode() {
  const nextMode = currentMode.value === 'saas' ? 'standalone' : 'saas';
  switchingMode.value = true;
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi('/admin/deployment-mode', 'POST', { mode: nextMode });
    currentMode.value = nextMode;
    msg.value = res.message;
  } catch (e: any) {
    err.value = e.message;
  } finally {
    switchingMode.value = false;
  }
}
</script>

<template>
  <!-- Accounting Firm & Cross-Tenant Delegation Portal -->
  <section v-if="mode === 'firm'" class="space-y-6">
    <div class="bg-white rounded-xl border border-slate-200 p-6 flex flex-wrap items-center justify-between gap-4">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Accounting Firm &amp; Cross-Tenant Client Delegation Portal</h2>
        <p class="text-xs text-slate-500">Register your accounting firm, invite staff, request client access, or approve/revoke incoming firm requests.</p>
      </div>
      <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-xs font-medium">Zero Implicit Access</span>
    </div>

    <div v-if="err" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ err }}</div>
    <div v-if="msg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ msg }}</div>

    <!-- Your Organisation UUIDs (Share with your Accountant) -->
    <div v-if="firmData.my_organisations.length > 0" class="bg-white rounded-xl border border-slate-200 p-5 space-y-2">
      <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-600">Your Organisation Share IDs (UUID)</h3>
      <p class="text-xs text-slate-500">Give this UUID to your Chartered Accountant so they can send you a delegation request to approve:</p>
      <div class="space-y-1.5">
        <div v-for="o in firmData.my_organisations" :key="o.id" class="flex flex-wrap items-center justify-between gap-2 p-2.5 rounded-lg bg-slate-50 border border-slate-200 text-xs">
          <span class="font-semibold text-slate-800">{{ o.legal_name }}</span>
          <code class="px-2 py-0.5 rounded bg-white border border-slate-200 text-[11px] font-mono text-emerald-700">{{ o.uuid }}</code>
        </div>
      </div>
    </div>

    <!-- Incoming Client Delegation Requests (Approve / Revoke) -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-3 border-b border-slate-200 flex justify-between items-center">
        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-600">Incoming Accounting Firm Requests ({{ firmData.incoming_delegations.length }})</h3>
      </div>
      <div v-if="firmData.incoming_delegations.length === 0" class="p-5 text-xs text-slate-400">No accounting firms have requested access to your organisations.</div>
      <div v-else class="divide-y divide-slate-100">
        <div v-for="d in firmData.incoming_delegations" :key="d.id" class="p-4 flex flex-wrap items-center justify-between gap-3 text-xs">
          <div>
            <p class="font-semibold text-slate-900">{{ d.firm_name }} → {{ d.client_name }}</p>
            <p class="text-slate-500">{{ d.scope_summary }} • Status: <strong class="uppercase">{{ d.status }}</strong></p>
          </div>
          <div class="flex gap-2">
            <button v-if="d.status === 'pending'" @click="respondDelegation(d.id, 'approve')" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">Accept &amp; Grant Access</button>
            <button v-if="d.status === 'active' || d.status === 'pending'" @click="respondDelegation(d.id, 'revoke')" class="px-3 py-1.5 bg-red-50 text-red-700 border border-red-200 hover:bg-red-100 rounded-lg text-xs font-semibold cursor-pointer">Revoke</button>
          </div>
        </div>
      </div>
    </div>

    <!-- Register Firm + Invite Staff + Request Client Delegation -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <!-- 1. Register Firm -->
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">1. Register Accounting Firm</h3>
        <input v-model="firmRegForm.firm_name" placeholder="Firm Name (e.g. Apex Chartered Accountants)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="firmRegForm.license_number" placeholder="ICAN / Practice License # (optional)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <button @click="registerFirm" class="w-full py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">Register Firm</button>
        <div v-if="firmData.firms.length > 0" class="pt-2 border-t border-slate-100 space-y-1 text-xs">
          <p class="text-[11px] font-semibold text-slate-500 uppercase">Your Firms:</p>
          <div v-for="f in firmData.firms" :key="f.id" class="text-slate-700 font-medium">• {{ f.firm_name }} ({{ f.firm_role }})</div>
        </div>
      </div>

      <!-- 2. Invite Staff -->
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">2. Invite Firm Staff</h3>
        <select v-model="staffForm.firm_id" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs">
          <option value="">Select Firm...</option>
          <option v-for="f in firmData.firms" :key="f.id" :value="f.id">{{ f.firm_name }}</option>
        </select>
        <input v-model="staffForm.email" type="email" placeholder="Staff Registered Email" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <select v-model="staffForm.firm_role" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs">
          <option value="partner">Partner</option>
          <option value="manager">Manager</option>
          <option value="associate">Associate</option>
          <option value="auditor">Auditor (Read-Only)</option>
          <option value="admin">Firm Admin</option>
        </select>
        <button @click="inviteFirmStaff" class="w-full py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">Add Staff Member</button>
      </div>

      <!-- 3. Request Client Delegation -->
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">3. Request Client Access</h3>
        <select v-model="delReqForm.firm_id" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs">
          <option value="">Select Firm...</option>
          <option v-for="f in firmData.firms" :key="f.id" :value="f.id">{{ f.firm_name }}</option>
        </select>
        <input v-model="delReqForm.client_organisation_uuid" placeholder="Client Organisation UUID" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
        <input v-model="delReqForm.scope_summary" placeholder="Engagement Scope" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <button @click="requestClientDelegation" class="w-full py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">Send Delegation Request</button>
      </div>
    </div>
  </section>

  <!-- Super Administrator Console -->
  <section v-else class="space-y-6">
    <div class="bg-slate-900 text-white rounded-xl p-6 flex flex-wrap items-center justify-between gap-4">
      <div>
        <h2 class="text-base font-semibold">HAMS Super Administrator Console</h2>
        <p class="text-xs text-slate-400">Signed in as {{ userEmail }} • Operating Mode: <strong class="text-emerald-400">{{ currentMode.toUpperCase() }}</strong></p>
      </div>
      <div class="flex flex-wrap items-center gap-2.5">
        <button
          @click="toggleDeploymentMode"
          :disabled="switchingMode"
          class="px-3.5 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold cursor-pointer transition"
        >
          {{ switchingMode ? 'Switching...' : currentMode === 'saas' ? 'Switch to STANDALONE Mode' : 'Switch to SAAS Mode' }}
        </button>
        <span class="px-3 py-1 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 text-xs font-medium">
          DB Prefix Isolation: hams_
        </span>
      </div>
    </div>

    <div v-if="err" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ err }}</div>
    <div v-if="msg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ msg }}</div>

    <!-- Platform Registrations & Subscription Analytics -->
    <div v-if="!section || section === 'admin-overview'" class="space-y-4">
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-5">
          <p class="text-[11px] font-semibold uppercase text-slate-500">Registered Individuals</p>
          <p class="mt-2 text-2xl font-bold text-slate-900 tabular-nums">{{ platformStats.total_individuals }}</p>
          <p class="mt-1 text-[11px] text-slate-500">Customer user accounts</p>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-5">
          <p class="text-[11px] font-semibold uppercase text-slate-500">Registered Organisations</p>
          <p class="mt-2 text-2xl font-bold text-slate-900 tabular-nums">{{ platformStats.total_organisations }}</p>
          <p class="mt-1 text-[11px] text-slate-500">Active business entities</p>
        </div>
        <div class="bg-white rounded-xl border border-emerald-200 p-5">
          <p class="text-[11px] font-semibold uppercase text-emerald-700">Subscribed Accounts</p>
          <p class="mt-2 text-2xl font-bold text-emerald-700 tabular-nums">{{ platformStats.subscribed_count }}</p>
          <p class="mt-1 text-[11px] text-emerald-600">Active / Trialing plans</p>
        </div>
        <div class="bg-white rounded-xl border border-amber-200 p-5">
          <p class="text-[11px] font-semibold uppercase text-amber-700">Not Subscribed</p>
          <p class="mt-2 text-2xl font-bold text-amber-700 tabular-nums">{{ platformStats.unsubscribed_count }}</p>
          <p class="mt-1 text-[11px] text-amber-600">Read-only preview mode</p>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 flex items-center justify-between">
          <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-600">Recent Registrations &amp; Subscription Status</h3>
          <button @click="loadPlatformStats" class="px-2.5 py-1 rounded bg-slate-100 hover:bg-slate-200 text-xs font-medium text-slate-700 cursor-pointer">Refresh</button>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[600px] text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase">
              <tr>
                <th class="px-4 py-2.5">Name</th>
                <th class="px-4 py-2.5">Email</th>
                <th class="px-4 py-2.5">Tenant</th>
                <th class="px-4 py-2.5 text-center">Orgs</th>
                <th class="px-4 py-2.5 text-right">Status</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="u in platformStats.recent_users" :key="u.id">
                <td class="px-4 py-2.5 font-medium text-slate-900">{{ u.name }}</td>
                <td class="px-4 py-2.5 text-slate-600">{{ u.email }}</td>
                <td class="px-4 py-2.5 text-slate-600">{{ u.tenant_name }}</td>
                <td class="px-4 py-2.5 text-center tabular-nums">{{ u.organisations_count }}</td>
                <td class="px-4 py-2.5 text-right">
                  <span
                    :class="u.status === 'super_admin' ? 'bg-slate-900 text-white' : u.status === 'subscribed' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'"
                    class="px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase"
                  >
                    {{ u.status.replace('_', ' ') }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Payment Gateway Keys Configuration (Paystack & Stripe) -->
    <div v-if="!section || section === 'admin-gateways'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
      <div class="flex items-center justify-between border-b border-slate-200 pb-3">
        <div>
          <h3 class="text-sm font-semibold text-slate-900">Payment Gateway Credentials (Paystack & Stripe)</h3>
          <p class="text-xs text-slate-500">Secrets are AES-256 encrypted in database (`hams_system_settings`) and never returned in plaintext.</p>
        </div>
        <button @click="savePaymentSettings" :disabled="saving" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
          {{ saving ? 'Saving...' : 'Save Gateway Keys' }}
        </button>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <!-- Paystack -->
        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase text-slate-800">Paystack (Nigeria & Africa)</h4>
            <span :class="gwStatus.paystack_secret_configured ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'" class="px-2 py-0.5 rounded text-[10px] font-semibold">
              {{ gwStatus.paystack_secret_configured ? 'Secret Configured' : 'Not Configured' }}
            </span>
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Paystack Public Key</label>
            <input v-model="gwForm.paystack_public_key" placeholder="pk_live_... or pk_test_..." class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Paystack Secret Key (leave blank to keep existing)</label>
            <input v-model="gwForm.paystack_secret_key" type="password" placeholder="sk_live_... or sk_test_..." class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
          <p class="text-[11px] text-slate-500">Webhook URL: <code class="text-slate-700">https://ham.solidschooldigitals.xyz/api/v1/webhooks/paystack</code></p>
        </div>

        <!-- Stripe -->
        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase text-slate-800">Stripe (International)</h4>
            <span :class="gwStatus.stripe_secret_configured ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'" class="px-2 py-0.5 rounded text-[10px] font-semibold">
              {{ gwStatus.stripe_secret_configured ? 'Secret Configured' : 'Not Configured' }}
            </span>
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Stripe Publishable Key</label>
            <input v-model="gwForm.stripe_public_key" placeholder="pk_live_... or pk_test_..." class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Stripe Secret Key (leave blank to keep existing)</label>
            <input v-model="gwForm.stripe_secret_key" type="password" placeholder="sk_live_... or sk_test_..." class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Stripe Webhook Signing Secret</label>
            <input v-model="gwForm.stripe_webhook_secret" type="password" placeholder="whsec_..." class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
        </div>
      </div>
    </div>

    <!-- Platform AI Provider Credentials (OpenAI & Google Gemini) -->
    <div v-if="!section || section === 'admin-ai'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
      <div class="flex items-center justify-between border-b border-slate-200 pb-3">
        <div>
          <h3 class="text-sm font-semibold text-slate-900">AI Provider Credentials (OpenAI & Google Gemini)</h3>
          <p class="text-xs text-slate-500">Platform default AI keys (AES-256 encrypted in `hams_system_settings`). Used automatically when an organisation has not set its own BYOK key.</p>
        </div>
        <button @click="saveAiSettings" :disabled="savingAi" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">
          {{ savingAi ? 'Saving...' : 'Save AI Keys' }}
        </button>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <!-- OpenAI -->
        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase text-slate-800">OpenAI (GPT-4o / Vision OCR)</h4>
            <span :class="aiStatus.openai_key_configured ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'" class="px-2 py-0.5 rounded text-[10px] font-semibold">
              {{ aiStatus.openai_key_configured ? 'API Key Configured' : 'Not Configured' }}
            </span>
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Default OpenAI Model</label>
            <input v-model="aiForm.openai_model" placeholder="gpt-4o-mini" class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">OpenAI API Key (leave blank to keep existing)</label>
            <input v-model="aiForm.openai_api_key" type="password" placeholder="sk-..." class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
        </div>

        <!-- Google Gemini -->
        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase text-slate-800">Google Gemini (Multimodal)</h4>
            <span :class="aiStatus.gemini_key_configured ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'" class="px-2 py-0.5 rounded text-[10px] font-semibold">
              {{ aiStatus.gemini_key_configured ? 'API Key Configured' : 'Not Configured' }}
            </span>
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Default Gemini Model</label>
            <input v-model="aiForm.gemini_model" placeholder="gemini-2.0-flash" class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Google Gemini API Key (leave blank to keep existing)</label>
            <input v-model="aiForm.gemini_api_key" type="password" placeholder="AIza..." class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
        </div>

        <!-- DeepSeek -->
        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <div class="flex items-center justify-between">
            <h4 class="text-xs font-bold uppercase text-slate-800">DeepSeek (V3 / Reasoner)</h4>
            <span :class="aiStatus.deepseek_key_configured ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'" class="px-2 py-0.5 rounded text-[10px] font-semibold">
              {{ aiStatus.deepseek_key_configured ? 'API Key Configured' : 'Not Configured' }}
            </span>
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Default DeepSeek Model</label>
            <input v-model="aiForm.deepseek_model" placeholder="deepseek-chat" class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">DeepSeek API Key (leave blank to keep existing)</label>
            <input v-model="aiForm.deepseek_api_key" type="password" placeholder="sk-..." class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
        </div>
      </div>
    </div>

    <!-- Email / SMTP Mailer Settings -->
    <div v-if="!section || section === 'admin-smtp'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
        <div>
          <h3 class="text-sm font-semibold text-slate-900">Email / SMTP Mailer Settings</h3>
          <p class="text-xs text-slate-500">Configure your SMTP server so invoice emails and notifications start working immediately (password AES-256 encrypted).</p>
        </div>
        <div class="flex items-center gap-3">
          <span :class="smtpPasswordConfigured ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'" class="px-2 py-0.5 rounded text-[10px] font-semibold">
            {{ smtpPasswordConfigured ? 'SMTP Password Saved' : 'Password Not Set' }}
          </span>
          <button @click="saveSmtpSettings" :disabled="savingSmtp" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
            {{ savingSmtp ? 'Saving...' : 'Save SMTP Settings' }}
          </button>
        </div>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">SMTP Host</label>
          <input v-model="smtpForm.smtp_host" placeholder="smtp.gmail.com or mail.yourdomain.com" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
        </div>
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">SMTP Port</label>
          <input v-model="smtpForm.smtp_port" placeholder="587" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
        </div>
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">Encryption</label>
          <select v-model="smtpForm.smtp_encryption" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs">
            <option value="tls">TLS (Port 587)</option>
            <option value="ssl">SSL (Port 465)</option>
            <option value="none">None</option>
          </select>
        </div>
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">SMTP Username</label>
          <input v-model="smtpForm.smtp_username" placeholder="noreply@yourdomain.com" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
        </div>
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">SMTP Password (leave blank to keep existing)</label>
          <input v-model="smtpForm.smtp_password" type="password" placeholder="App Password / SMTP Secret" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
        </div>
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">From Email Address</label>
          <input v-model="smtpForm.smtp_from_address" type="email" placeholder="billing@yourdomain.com" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        </div>
        <div class="md:col-span-3">
          <label class="block text-[11px] text-slate-600 mb-1">From Display Name</label>
          <input v-model="smtpForm.smtp_from_name" placeholder="HAMS Enterprise Billing" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        </div>
      </div>
    </div>

    <!-- Platform White-Label Branding -->
    <div v-if="!section || section === 'admin-branding'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <div class="flex items-center justify-between border-b border-slate-200 pb-3">
        <div>
          <h3 class="text-sm font-semibold text-slate-900">Custom Platform Branding &amp; White-Label</h3>
          <p class="text-xs text-slate-500">Customize the application name, logo, accent color, and statutory invoice footer.</p>
        </div>
        <button @click="saveBranding" :disabled="savingBrand" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
          {{ savingBrand ? 'Saving...' : 'Save Branding' }}
        </button>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">Brand / Platform Name</label>
          <input v-model="brandForm.app_name" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        </div>
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">Tagline</label>
          <input v-model="brandForm.tagline" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        </div>
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">Upload Logo from Computer (PNG/JPG/SVG, max 350 KB)</label>
          <div class="flex items-center gap-2">
            <input type="file" accept="image/*" @change="handleLogoUpload" class="w-full text-xs text-slate-600" />
            <button v-if="brandForm.logo_url" type="button" @click="brandForm.logo_url = ''" class="px-2 py-1 text-[10px] rounded border border-slate-300 text-slate-600 hover:bg-slate-100 cursor-pointer">Clear</button>
          </div>
          <div v-if="brandForm.logo_url" class="mt-2 flex items-center gap-2">
            <img :src="brandForm.logo_url" alt="Logo Preview" class="w-10 h-10 rounded-lg object-contain border border-slate-200 bg-white p-1" />
            <span class="text-[11px] text-emerald-700 font-medium">Logo ready — click Save Branding</span>
          </div>
        </div>
        <div>
          <label class="block text-[11px] text-slate-600 mb-1">Primary Accent Color</label>
          <input v-model="brandForm.primary_color" type="color" class="w-16 h-9 p-1 border border-slate-300 rounded-lg cursor-pointer" />
        </div>
        <div class="md:col-span-2">
          <label class="block text-[11px] text-slate-600 mb-1">Invoice &amp; Report Footer Note</label>
          <input v-model="brandForm.invoice_footer" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        </div>
      </div>

      <!-- Google OAuth 2.0 Sign-In Credentials -->
      <div class="mt-4 pt-5 border-t border-slate-200 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h4 class="text-sm font-semibold text-slate-900">Google Sign-In / Sign-Up (OAuth 2.0)</h4>
            <p class="text-xs text-slate-500">Add your Google Cloud OAuth Client ID &amp; Secret so users can register/sign in with Google.</p>
          </div>
          <div class="flex items-center gap-2">
            <span :class="oauthSecretConfigured ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'" class="px-2 py-0.5 rounded text-[10px] font-semibold">
              {{ oauthSecretConfigured ? 'Secret Saved' : 'Not Configured' }}
            </span>
            <button @click="saveOauthSettings" :disabled="savingOauth" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">
              {{ savingOauth ? 'Saving...' : 'Save Google OAuth' }}
            </button>
          </div>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Google OAuth Client ID</label>
            <input v-model="oauthForm.google_client_id" placeholder="xxxx.apps.googleusercontent.com" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Google OAuth Client Secret (leave blank to keep existing)</label>
            <input v-model="oauthForm.google_client_secret" type="password" placeholder="GOCSPX-..." class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
          </div>
        </div>
        <p class="text-[11px] text-slate-500">Authorized Redirect URI for Google Cloud Console: <code class="text-slate-700">{{ oauthCallbackUrl }}</code></p>
      </div>
    </div>

    <!-- Commercial SaaS Plans (Editable) -->
    <div v-if="!section || section === 'admin-plans'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <div class="flex items-center justify-between border-b border-slate-200 pb-3">
        <div>
          <h3 class="text-sm font-semibold text-slate-900">Commercial SaaS Subscription Tiers (Live Editable)</h3>
          <p class="text-xs text-slate-500">Adjust plan names, currencies, billing cycles, and prices — changes apply immediately to Paystack &amp; Stripe checkouts.</p>
        </div>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div v-for="p in plans" :key="p.id" class="p-4 rounded-xl border border-slate-200 bg-slate-50 space-y-3">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold uppercase text-emerald-700">{{ p.code }}</span>
            <span class="text-[10px] text-slate-500">ID #{{ p.id }}</span>
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Plan Name</label>
            <input v-model="p.name" class="w-full px-2.5 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-medium" />
          </div>
          <div class="grid grid-cols-2 gap-2">
            <div>
              <label class="block text-[11px] text-slate-600 mb-1">Currency</label>
              <select v-model="p.currency_code" class="w-full px-2 py-1.5 bg-white border border-slate-300 rounded-lg text-xs">
                <option value="NGN">NGN</option><option value="USD">USD</option><option value="GBP">GBP</option><option value="EUR">EUR</option>
              </select>
            </div>
            <div>
              <label class="block text-[11px] text-slate-600 mb-1">Cycle</label>
              <select v-model="p.billing_cycle" class="w-full px-2 py-1.5 bg-white border border-slate-300 rounded-lg text-xs">
                <option value="monthly">Monthly</option><option value="annual">Annual</option>
              </select>
            </div>
          </div>
          <div>
            <label class="block text-[11px] text-slate-600 mb-1">Price ({{ p.currency_code }})</label>
            <input v-model="p.price" type="number" step="0.01" min="0" class="w-full px-2.5 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-bold tabular-nums" />
          </div>
          <button
            @click="savePlan(p)"
            :disabled="savingPlanId === p.id"
            class="w-full py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer"
          >
            {{ savingPlanId === p.id ? 'Saving...' : 'Save Plan Price' }}
          </button>
        </div>
      </div>

      <!-- Manual Offline Subscription Activation (Cash / Bank Transfer) -->
      <div class="mt-4 pt-5 border-t border-slate-200 space-y-4">
        <div>
          <h4 class="text-sm font-semibold text-slate-900">Manual Subscription Activation (Cash / Bank Transfer)</h4>
          <p class="text-xs text-slate-500">Mark an individual user or organisation as paid via Cash or Bank Transfer to grant immediate full workspace access.</p>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
          <select v-model="manualSub.target_type" @change="manualSub.target_id = ''" class="px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs">
            <option value="user">Individual User</option>
            <option value="organisation">Organisation</option>
          </select>

          <select v-model="manualSub.target_id" class="px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs">
            <option value="">Select {{ manualSub.target_type === 'user' ? 'User' : 'Organisation' }}...</option>
            <template v-if="manualSub.target_type === 'user'">
              <option v-for="u in platformStats.recent_users" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
            </template>
            <template v-else>
              <option v-for="o in platformStats.organisations" :key="o.id" :value="o.id">{{ o.legal_name }}</option>
            </template>
          </select>

          <select v-model="manualSub.plan_id" class="px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs">
            <option value="">Select Plan...</option>
            <option v-for="p in plans" :key="p.id" :value="p.id">{{ p.name }} ({{ p.currency_code }} {{ p.price }})</option>
          </select>

          <select v-model="manualSub.payment_method" class="px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs">
            <option value="bank_transfer">Bank Transfer</option>
            <option value="cash">Cash Payment</option>
          </select>

          <input v-model="manualSub.reference" placeholder="Receipt / Transfer Ref (optional)" class="px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs" />
        </div>
        <div class="flex justify-end">
          <button
            @click="activateManualSub"
            :disabled="activatingSub"
            class="px-5 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer"
          >
            {{ activatingSub ? 'Activating...' : 'Mark Paid & Grant Access' }}
          </button>
        </div>
      </div>
    </div>
  </section>
</template>
