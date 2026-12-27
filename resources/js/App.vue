<script setup lang="ts">
import { ref, onMounted } from 'vue';
import SidebarNav, { type NavKey } from './components/SidebarNav.vue';
import JournalGridView from './views/JournalGridView.vue';
import GeneralLedgerView from './views/GeneralLedgerView.vue';
import CoreAccountingControlsView from './views/CoreAccountingControlsView.vue';
import ReceivablesView from './views/ReceivablesView.vue';
import PayablesView from './views/PayablesView.vue';
import BankingView from './views/BankingView.vue';
import OperationsHubView from './views/OperationsHubView.vue';
import FirmAndAdminView from './views/FirmAndAdminView.vue';
import AiAssistantView from './views/AiAssistantView.vue';
import ExecutiveCharts from './components/ExecutiveCharts.vue';
import SoniaChatWidget from './components/SoniaChatWidget.vue';
import TeamAndAuditView from './views/TeamAndAuditView.vue';
import TaxBudgetConsolidationView from './views/TaxBudgetConsolidationView.vue';
import { hamsApi } from './services/api';

const el = document.getElementById('app');
const meta = ref(
  el?.dataset.meta
    ? JSON.parse(el.dataset.meta)
    : { appName: 'HAMS', deploymentMode: 'standalone', phpVersion: '8.3', laravelVersion: '13.x', defaultCurrency: 'NGN', monetaryScale: 4, domains: [] }
);

const isOnline = ref(navigator.onLine);
const token = ref<string>(localStorage.getItem('hams_token') || '');
const user = ref<any>(null);
const activeNav = ref<NavKey>('dashboard');
const authMode = ref<'login' | 'register' | 'forgot' | 'reset'>('login');
const form = ref({ name: '', email: '', password: '', password_confirmation: '', reset_token: '', orgName: '' });
const statusMsg = ref('');
const errorMsg = ref('');
const orgs = ref<any[]>([]);
const selectedOrgId = ref<number | null>(null);
const accounts = ref<any[]>([]);
const trialBalance = ref<any>(null);
const balanceSheet = ref<any>(null);
const incomeStatement = ref<any>(null);
const branding = ref({
  app_name: 'HAMS Enterprise',
  tagline: 'Hybrid Accounting Management System',
  logo_url: '',
  primary_color: '#059669',
  invoice_footer: 'Thank you for your business.',
});
const showOnboarding = ref(true);
const mobileMenuOpen = ref(false);
const hasActiveSubscription = ref(true);
const subscriptionPlanCode = ref<string | null>(null);
const showSubscribeModal = ref(false);
const showPwaInstallModal = ref(false);
const deferredPwaPrompt = ref<any>(null);
const billingPlans = ref<any[]>([]);
const theme = ref<'light' | 'dark'>((localStorage.getItem('hams_theme') as 'light' | 'dark') || 'light');

function applyTheme(t: 'light' | 'dark') {
  theme.value = t;
  localStorage.setItem('hams_theme', t);
  document.documentElement.classList.toggle('dark', t === 'dark');
}

function toggleTheme() {
  applyTheme(theme.value === 'dark' ? 'light' : 'dark');
}

onMounted(() => {
  applyTheme(theme.value);
  window.addEventListener('online', () => (isOnline.value = true));
  window.addEventListener('offline', () => (isOnline.value = false));
  window.addEventListener('beforeinstallprompt', (e: Event) => {
    e.preventDefault();
    deferredPwaPrompt.value = e;
  });
  hamsApi('/branding').then((r) => { if (r?.data) branding.value = r.data; }).catch(() => {});

  // Handle Google OAuth callback hash (#hams_oauth_token=... or #hams_oauth_error=...)
  if (window.location.hash.includes('hams_oauth_token=')) {
    const params = new URLSearchParams(window.location.hash.slice(1));
    const oauthToken = params.get('hams_oauth_token');
    if (oauthToken) {
      token.value = oauthToken;
      localStorage.setItem('hams_token', oauthToken);
      window.history.replaceState(null, '', window.location.pathname);
    }
  } else if (window.location.hash.includes('hams_oauth_error=')) {
    const params = new URLSearchParams(window.location.hash.slice(1));
    errorMsg.value = params.get('hams_oauth_error') || 'Google sign-in failed.';
    window.history.replaceState(null, '', window.location.pathname);
  } else if (window.location.hash.includes('hams_reset_token=')) {
    const params = new URLSearchParams(window.location.hash.slice(1));
    form.value.reset_token = params.get('hams_reset_token') || '';
    form.value.email = params.get('email') || '';
    authMode.value = 'reset';
    window.history.replaceState(null, '', window.location.pathname);
  }

  if (token.value) bootstrapSession();
});

async function bootstrapSession() {
  try {
    const me = await hamsApi('/auth/me');
    user.value = me.user;
    hasActiveSubscription.value = me.has_active_subscription !== false;
    subscriptionPlanCode.value = me.subscription_plan_code || null;
    loadBillingPlans();
    await loadOrganisations();
  } catch {
    logout();
  }
}

async function loadBillingPlans() {
  try {
    const res = await hamsApi('/billing/plans');
    billingPlans.value = res.data || [];
  } catch {}
}

async function startCheckout(planCode: string, gateway: 'paystack' | 'stripe') {
  errorMsg.value = '';
  try {
    const res = await hamsApi('/billing/checkout', 'POST', { plan_code: planCode, gateway });
    const authUrl = res?.data?.data?.authorization_url;
    if (authUrl) {
      window.location.href = authUrl;
    } else {
      statusMsg.value = `Checkout initialized (${gateway.toUpperCase()} — ${planCode}).`;
    }
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

async function handleAuth() {
  errorMsg.value = '';
  statusMsg.value = '';
  try {
    if (authMode.value === 'forgot') {
      const res = await hamsApi('/auth/forgot-password', 'POST', { email: form.value.email });
      statusMsg.value = res.message || 'Password reset link sent to your email.';
      return;
    }
    if (authMode.value === 'reset') {
      const res = await hamsApi('/auth/reset-password', 'POST', {
        email: form.value.email,
        token: form.value.reset_token,
        password: form.value.password,
        password_confirmation: form.value.password_confirmation,
      });
      statusMsg.value = res.message || 'Password reset successful. Please sign in.';
      form.value.password = '';
      form.value.password_confirmation = '';
      form.value.reset_token = '';
      authMode.value = 'login';
      return;
    }
    const endpoint = authMode.value === 'register' ? '/auth/register' : '/auth/login';
    const data = await hamsApi(endpoint, 'POST', {
      name: form.value.name,
      email: form.value.email,
      password: form.value.password,
    });
    token.value = data.token;
    user.value = data.user;
    hasActiveSubscription.value = data.has_active_subscription !== false;
    subscriptionPlanCode.value = data.subscription_plan_code || null;
    if (!hasActiveSubscription.value) loadBillingPlans();
    localStorage.setItem('hams_token', data.token);
    statusMsg.value = `Signed in as ${data.user.email}`;
    if (authMode.value === 'register') {
      showPwaInstallModal.value = true;
    }
    await loadOrganisations();
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

async function triggerPwaInstall() {
  if (deferredPwaPrompt.value) {
    deferredPwaPrompt.value.prompt();
    await deferredPwaPrompt.value.userChoice;
    deferredPwaPrompt.value = null;
    showPwaInstallModal.value = false;
  }
}

async function loadOrganisations() {
  const res = await hamsApi('/organisations');
  orgs.value = res.data || [];
  if (orgs.value.length > 0 && !selectedOrgId.value) {
    selectedOrgId.value = orgs.value[0].id;
    await refreshOrgData();
  }
}

async function createOrg() {
  if (!form.value.orgName) return;
  try {
    const res = await hamsApi('/organisations', 'POST', { legal_name: form.value.orgName });
    selectedOrgId.value = res.data.id;
    form.value.orgName = '';
    await loadOrganisations();
    await seedCoa();
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

async function seedCoa() {
  if (!selectedOrgId.value) return;
  try {
    const res = await hamsApi(`/organisations/${selectedOrgId.value}/accounting/coa/seed-nigeria-ifrs`, 'POST');
    statusMsg.value = `Seeded ${res.seeded_accounts} Nigeria/IFRS accounts.`;
    await refreshOrgData();
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

async function refreshOrgData() {
  if (!selectedOrgId.value) return;
  const [accRes, tbRes, bsRes, isRes] = await Promise.all([
    hamsApi(`/organisations/${selectedOrgId.value}/accounting/accounts`),
    hamsApi(`/organisations/${selectedOrgId.value}/accounting/reports/trial-balance`),
    hamsApi(`/organisations/${selectedOrgId.value}/accounting/reports/balance-sheet`),
    hamsApi(`/organisations/${selectedOrgId.value}/accounting/reports/income-statement`),
  ]);
  accounts.value = accRes.data || [];
  trialBalance.value = tbRes.data;
  balanceSheet.value = bsRes.data;
  incomeStatement.value = isRes.data;
}

function logout() {
  token.value = '';
  user.value = null;
  localStorage.removeItem('hams_token');
  orgs.value = [];
  accounts.value = [];
  selectedOrgId.value = null;
}

async function downloadReport(report: 'trial-balance' | 'income-statement' | 'balance-sheet', format: 'csv' | 'pdf') {
  if (!selectedOrgId.value) return;
  errorMsg.value = '';
  try {
    const res = await fetch(`/api/v1/organisations/${selectedOrgId.value}/accounting/reports/${report}/export?format=${format}`, {
      headers: { Authorization: `Bearer ${token.value}` },
    });
    if (!res.ok) throw new Error(`Export failed (${res.status})`);
    const text = await res.text();
    if (format === 'pdf') {
      const win = window.open('', '_blank');
      if (win) {
        win.document.open();
        win.document.write(text);
        win.document.close();
      }
    } else {
      const blob = new Blob([text], { type: 'text/csv;charset=utf-8;' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `hams-${report}-org${selectedOrgId.value}.csv`;
      a.click();
      URL.revokeObjectURL(url);
    }
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}
</script>

<template>
  <!-- Unauthenticated Login / Register Shell -->
  <div v-if="!token" class="min-h-screen bg-slate-950 flex items-center justify-center p-6">
    <div class="w-full max-w-md bg-white rounded-2xl shadow-xl p-8 space-y-6">
      <div class="flex items-center gap-3">
        <img :src="branding.logo_url || '/hams-logo.svg'" alt="HAMS Logo" class="w-11 h-11 rounded-xl object-contain" />
        <div>
          <h1 class="text-lg font-bold text-slate-900">{{ branding.app_name }}</h1>
          <p class="text-xs text-slate-500">{{ branding.tagline }}</p>
        </div>
      </div>

      <div v-if="errorMsg" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ errorMsg }}</div>
      <div v-if="statusMsg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ statusMsg }}</div>

      <div class="flex gap-4 border-b border-slate-200 pb-2 text-sm">
        <button @click="authMode = 'login'" :class="authMode === 'login' ? 'text-emerald-700 font-semibold border-b-2 border-emerald-600 pb-2 -mb-2.5' : 'text-slate-500'" class="cursor-pointer">Sign In</button>
        <button @click="authMode = 'register'" :class="authMode === 'register' ? 'text-emerald-700 font-semibold border-b-2 border-emerald-600 pb-2 -mb-2.5' : 'text-slate-500'" class="cursor-pointer">Create Account</button>
        <button v-if="authMode === 'forgot' || authMode === 'reset'" @click="authMode = 'reset'" :class="authMode === 'forgot' || authMode === 'reset' ? 'text-emerald-700 font-semibold border-b-2 border-emerald-600 pb-2 -mb-2.5' : 'text-slate-500'" class="cursor-pointer">Reset Password</button>
      </div>

      <form @submit.prevent="handleAuth" class="space-y-3.5">
        <input v-if="authMode === 'register'" v-model="form.name" placeholder="Full Name" required class="w-full px-3.5 py-2.5 border border-slate-300 rounded-lg text-sm" />
        <input v-model="form.email" type="email" placeholder="Work Email" required class="w-full px-3.5 py-2.5 border border-slate-300 rounded-lg text-sm" />
        <input v-if="authMode === 'reset'" v-model="form.reset_token" placeholder="Paste Reset Token from Email" required class="w-full px-3.5 py-2.5 border border-slate-300 rounded-lg text-sm font-mono" />
        <input v-if="authMode !== 'forgot'" v-model="form.password" type="password" :placeholder="authMode === 'reset' ? 'New Password (min 12 chars)' : 'Password'" required class="w-full px-3.5 py-2.5 border border-slate-300 rounded-lg text-sm" />
        <input v-if="authMode === 'reset'" v-model="form.password_confirmation" type="password" placeholder="Confirm New Password" required class="w-full px-3.5 py-2.5 border border-slate-300 rounded-lg text-sm" />
        <div v-if="authMode === 'login'" class="flex justify-end">
          <button type="button" @click="authMode = 'forgot'; errorMsg = ''; statusMsg = ''" class="text-xs text-emerald-700 hover:underline cursor-pointer">
            Forgot password?
          </button>
        </div>
        <button type="submit" class="w-full py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-lg text-sm cursor-pointer">
          {{ authMode === 'login' ? 'Sign In to Workspace' : authMode === 'register' ? 'Create Account' : authMode === 'forgot' ? 'Send Password Reset Link' : 'Set New Password' }}
        </button>
      </form>

      <div class="relative flex items-center py-1">
        <div class="flex-grow border-t border-slate-200"></div>
        <span class="shrink mx-3 text-[11px] uppercase text-slate-400">or</span>
        <div class="flex-grow border-t border-slate-200"></div>
      </div>

      <a
        href="/api/v1/auth/google/redirect"
        class="w-full py-2.5 px-4 border border-slate-300 hover:bg-slate-50 rounded-lg text-sm font-medium text-slate-700 flex items-center justify-center gap-2.5 transition"
      >
        <svg class="w-4 h-4" viewBox="0 0 24 24">
          <path fill="#4285F4" d="M23.745 12.27c0-.7-.06-1.4-.19-2.07H12v4.51h6.6c-.29 1.52-1.14 2.82-2.4 3.68v3.05h3.88c2.27-2.09 3.665-5.17 3.665-9.17z"/>
          <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.88-3.05c-1.08.72-2.45 1.16-4.05 1.16-3.12 0-5.77-2.11-6.72-4.96H1.29v3.14C3.26 21.3 7.31 24 12 24z"/>
          <path fill="#FBBC05" d="M5.28 14.24c-.24-.72-.38-1.49-.38-2.24s.14-1.52.38-2.24V6.62H1.29C.47 8.24 0 10.06 0 12s.47 3.76 1.29 5.38l3.99-3.14z"/>
          <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.31 0 3.26 2.7 1.29 6.62l3.99 3.14c.95-2.85 3.6-4.96 6.72-4.96z"/>
        </svg>
        <span>{{ authMode === 'login' ? 'Sign in with Google' : 'Sign up with Google' }}</span>
      </a>
    </div>
  </div>

  <!-- Authenticated Enterprise App Shell (Mobile-Responsive Drawer + Desktop Sidebar) -->
  <div v-else class="min-h-screen flex bg-slate-50 text-slate-900 overflow-x-hidden">
    <SidebarNav
      :active="activeNav"
      :is-super-admin="Boolean(user?.is_super_admin)"
      :mobile-open="mobileMenuOpen"
      @select="(k) => (activeNav = k)"
      @close="mobileMenuOpen = false"
    />

    <div class="flex-1 flex flex-col min-w-0">
      <!-- Top Utility Bar -->
      <header class="bg-white border-b border-slate-200 px-4 sm:px-6 py-3 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2 sm:gap-3">
          <button
            @click="mobileMenuOpen = true"
            class="lg:hidden inline-flex items-center justify-center p-2 rounded-lg border border-slate-300 text-slate-700 hover:bg-slate-100 cursor-pointer"
            aria-label="Open navigation menu"
          >
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
            </svg>
          </button>
          <select v-model="selectedOrgId" @change="refreshOrgData" class="px-3 py-1.5 border border-slate-300 rounded-lg text-xs font-medium bg-slate-50 max-w-[190px] sm:max-w-none">
            <option v-for="o in orgs" :key="o.id" :value="o.id">{{ o.legal_name }} ({{ o.functional_currency }})</option>
          </select>
          <input v-model="form.orgName" placeholder="New Organisation..." class="px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs w-36 sm:w-44" />
          <button @click="createOrg" class="px-3 py-1.5 bg-slate-900 text-white rounded-lg text-xs font-medium cursor-pointer">+ Add</button>
        </div>

        <div class="flex flex-wrap items-center gap-2 sm:gap-3 text-xs">
          <button
            @click="toggleTheme"
            class="px-2.5 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-100 text-xs font-medium cursor-pointer"
            :title="theme === 'dark' ? 'Switch to Light Mode' : 'Switch to Dark Mode'"
          >
            {{ theme === 'dark' ? '☀️ Light' : '🌙 Dark' }}
          </button>
          <span :class="isOnline ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200'" class="px-2.5 py-1 rounded-full border font-medium">
            {{ isOnline ? 'Online' : 'Offline PWA' }}
          </span>
          <span class="text-slate-600 font-medium hidden sm:inline">{{ user?.email }}</span>
          <button @click="logout" class="px-3 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-100 cursor-pointer">Logout</button>
        </div>
      </header>

      <!-- Main Workspace -->
      <main class="p-4 sm:p-6 space-y-6 max-w-7xl w-full mx-auto">
        <!-- Read-Only Subscription Lock Banner for Unsubscribed SaaS Users (Visible on Every Page) -->
        <div v-if="!hasActiveSubscription && !user?.is_super_admin" class="p-4 rounded-xl bg-amber-50 border border-amber-300 text-amber-900 flex flex-wrap items-center justify-between gap-3">
          <div class="text-xs">
            <p class="font-bold text-sm">Subscribe to Enjoy Full Features</p>
            <p class="mt-0.5">You are viewing this page in Read-Only Preview Mode. Subscribe to a plan to create organisations, post journals, issue invoices, and unlock all accounting features.</p>
          </div>
          <button @click="activeNav = 'subscription'" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
            View Plans &amp; Subscribe
          </button>
        </div>

        <!-- Subscription Plans Selector -->
        <div v-if="showSubscribeModal && !hasActiveSubscription" class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
          <h3 class="text-sm font-semibold text-slate-900">Choose a Commercial Subscription Plan</h3>
          <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div v-for="p in billingPlans" :key="p.code" class="p-4 rounded-xl border border-slate-200 bg-slate-50 space-y-3">
              <div class="text-xs font-semibold uppercase text-emerald-700">{{ p.code }}</div>
              <div class="text-base font-bold text-slate-900">{{ p.name }}</div>
              <div class="text-lg font-bold text-slate-900 tabular-nums">{{ p.currency_code }} {{ Number(p.price).toLocaleString() }} / {{ p.billing_cycle }}</div>
              <div class="flex gap-2">
                <button @click="startCheckout(p.code, 'paystack')" class="flex-1 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">Paystack</button>
                <button @click="startCheckout(p.code, 'stripe')" class="flex-1 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">Stripe</button>
              </div>
            </div>
          </div>
        </div>

        <div v-if="errorMsg" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ errorMsg }}</div>
        <div v-if="statusMsg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ statusMsg }}</div>

        <!-- 1. Executive Dashboard -->
        <template v-if="activeNav === 'dashboard'">
          <!-- Guided Onboarding Checklist (Super Admin Only) -->
          <div v-if="showOnboarding && user?.is_super_admin" class="bg-white rounded-xl border border-emerald-200 p-5 space-y-3">
            <div class="flex items-center justify-between">
              <div>
                <h3 class="text-sm font-semibold text-slate-900">Quick-Start Onboarding Checklist</h3>
                <p class="text-xs text-slate-500">Complete these 4 steps to get your {{ branding.app_name }} workspace production-ready.</p>
              </div>
              <button @click="showOnboarding = false" class="text-xs text-slate-400 hover:text-slate-600 cursor-pointer">Dismiss</button>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-4 gap-3 text-xs">
              <div class="p-3 rounded-lg border" :class="orgs.length > 0 ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-slate-50 border-slate-200'">
                <div class="font-semibold">1. Organisation</div>
                <div class="text-[11px] mt-0.5">{{ orgs.length > 0 ? 'Completed' : 'Create your first entity above' }}</div>
              </div>
              <button @click="activeNav = 'coa'" class="p-3 rounded-lg border text-left cursor-pointer" :class="accounts.length > 0 ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-slate-50 border-slate-200 hover:bg-slate-100'">
                <div class="font-semibold">2. Chart of Accounts</div>
                <div class="text-[11px] mt-0.5">{{ accounts.length > 0 ? accounts.length + ' accounts active' : 'Seed Nigeria/IFRS COA →' }}</div>
              </button>
              <button @click="activeNav = 'journals'" class="p-3 rounded-lg border text-left cursor-pointer" :class="Number(balanceSheet?.total_assets || 0) !== 0 ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-slate-50 border-slate-200 hover:bg-slate-100'">
                <div class="font-semibold">3. First Posting</div>
                <div class="text-[11px] mt-0.5">{{ Number(balanceSheet?.total_assets || 0) !== 0 ? 'Ledger active' : 'Post journal or invoice →' }}</div>
              </button>
              <button @click="activeNav = user?.is_super_admin ? 'admin-gateways' : 'ai'" class="p-3 rounded-lg border text-left cursor-pointer bg-slate-50 border-slate-200 hover:bg-slate-100">
                <div class="font-semibold">4. Gateways &amp; AI</div>
                <div class="text-[11px] mt-0.5">Configure Paystack/Stripe/AI →</div>
              </button>
            </div>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div class="bg-white p-5 rounded-xl border border-slate-200">
              <p class="text-xs text-slate-500 uppercase">Total Assets</p>
              <p class="mt-2 text-2xl font-bold tabular-nums">{{ balanceSheet?.total_assets ?? '0.0000' }}</p>
              <p class="mt-1 text-xs text-emerald-600">{{ balanceSheet?.is_reconciled ? 'Balance Sheet Reconciled' : 'Pending' }}</p>
            </div>
            <div class="bg-white p-5 rounded-xl border border-slate-200">
              <p class="text-xs text-slate-500 uppercase">Liabilities + Equity</p>
              <p class="mt-2 text-2xl font-bold tabular-nums">{{ balanceSheet?.total_liabilities_and_equity ?? '0.0000' }}</p>
              <p class="mt-1 text-xs text-slate-500">0.0000 variance invariant</p>
            </div>
            <div class="bg-white p-5 rounded-xl border border-slate-200">
              <p class="text-xs text-slate-500 uppercase">Net Profit (YTD)</p>
              <p class="mt-2 text-2xl font-bold tabular-nums">{{ incomeStatement?.net_profit ?? '0.0000' }}</p>
              <p class="mt-1 text-xs text-teal-600">Rev: {{ incomeStatement?.total_revenue ?? '0.0000' }}</p>
            </div>
            <div class="bg-white p-5 rounded-xl border border-slate-200">
              <p class="text-xs text-slate-500 uppercase">Chart of Accounts</p>
              <p class="mt-2 text-2xl font-bold tabular-nums">{{ accounts.length }}</p>
              <p class="mt-1 text-xs text-slate-500">PHP {{ meta.phpVersion }} • Laravel {{ meta.laravelVersion }}</p>
            </div>
          </div>

          <!-- Executive Analytics Charts (Phase C) -->
          <ExecutiveCharts
            :currency="orgs.find((o) => o.id === selectedOrgId)?.functional_currency || meta.defaultCurrency"
            :income-statement="incomeStatement"
            :balance-sheet="balanceSheet"
          />
        </template>

        <!-- 2. Chart of Accounts -->
        <section v-else-if="activeNav === 'coa'" class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200 flex justify-between items-center">
            <h2 class="text-sm font-semibold">Chart of Accounts (Nigeria / IFRS)</h2>
            <button @click="seedCoa" class="px-3 py-1.5 bg-emerald-600 text-white rounded-lg text-xs font-medium cursor-pointer">Seed Nigeria/IFRS Template</button>
          </div>
          <div class="overflow-x-auto">
          <table class="w-full min-w-[600px] text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase">
              <tr><th class="px-4 py-2.5">Code</th><th class="px-4 py-2.5">Account Name</th><th class="px-4 py-2.5">Type</th><th class="px-4 py-2.5">IFRS</th><th class="px-4 py-2.5">Control</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="a in accounts" :key="a.id">
                <td class="px-4 py-2 font-mono">{{ a.code }}</td>
                <td class="px-4 py-2 font-medium">{{ a.name }}</td>
                <td class="px-4 py-2 capitalize">{{ a.account_type }}</td>
                <td class="px-4 py-2 text-slate-500">{{ a.ifrs_classification }}</td>
                <td class="px-4 py-2">{{ a.is_control_account ? 'Yes' : '—' }}</td>
              </tr>
            </tbody>
          </table>
          </div>
        </section>

        <!-- 3. Journal Entry Grid -->
        <JournalGridView v-else-if="activeNav === 'journals' && selectedOrgId" :org-id="selectedOrgId" :accounts="accounts" @posted="refreshOrgData" />

        <!-- 4. General Ledger -->
        <GeneralLedgerView v-else-if="activeNav === 'ledger' && selectedOrgId" :org-id="selectedOrgId" :accounts="accounts" />

        <!-- 4b. Periods, Reversals & Multi-Currency Controls (Expansion Phase 1) -->
        <CoreAccountingControlsView v-else-if="activeNav === 'periods' && selectedOrgId" :org-id="selectedOrgId" @updated="refreshOrgData" />

        <!-- 5. Financial Reports -->
        <section v-else-if="activeNav === 'reports'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
          <div class="flex flex-wrap justify-between items-center gap-3 border-b border-slate-200 pb-3">
            <div>
              <h2 class="text-base font-semibold">Trial Balance & IFRS Statements</h2>
              <span class="text-xs font-semibold text-emerald-700">
                Dr {{ trialBalance?.total_debit ?? '0.0000' }} == Cr {{ trialBalance?.total_credit ?? '0.0000' }}
              </span>
            </div>
            <div class="flex flex-wrap gap-2 text-xs">
              <button @click="downloadReport('trial-balance', 'csv')" class="px-2.5 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-lg font-medium cursor-pointer">TB CSV/Excel</button>
              <button @click="downloadReport('trial-balance', 'pdf')" class="px-2.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg font-medium cursor-pointer">TB Statutory PDF</button>
              <button @click="downloadReport('income-statement', 'csv')" class="px-2.5 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-lg font-medium cursor-pointer">P&amp;L CSV</button>
              <button @click="downloadReport('income-statement', 'pdf')" class="px-2.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white rounded-lg font-medium cursor-pointer">P&amp;L PDF</button>
              <button @click="downloadReport('balance-sheet', 'csv')" class="px-2.5 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-lg font-medium cursor-pointer">BS CSV</button>
              <button @click="downloadReport('balance-sheet', 'pdf')" class="px-2.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white rounded-lg font-medium cursor-pointer">BS PDF</button>
            </div>
          </div>
          <div class="overflow-x-auto">
          <table class="w-full min-w-[540px] text-left text-xs tabular-nums">
            <thead class="bg-slate-50 text-slate-500 uppercase">
              <tr><th class="px-3 py-2">Code</th><th class="px-3 py-2">Account</th><th class="px-3 py-2 text-right">Debit</th><th class="px-3 py-2 text-right">Credit</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="l in (trialBalance?.lines || [])" :key="l.account_id">
                <td class="px-3 py-2 font-mono">{{ l.code }}</td>
                <td class="px-3 py-2">{{ l.name }}</td>
                <td class="px-3 py-2 text-right">{{ l.debit }}</td>
                <td class="px-3 py-2 text-right">{{ l.credit }}</td>
              </tr>
            </tbody>
          </table>
          </div>
        </section>

        <!-- 5b. Tax, Budgets & Group Consolidation (Expansion Phase 5) -->
        <TaxBudgetConsolidationView v-else-if="activeNav === 'governance' && selectedOrgId" :org-id="selectedOrgId" />

        <!-- 6. Sales & Receivables (UI Phase 2) -->
        <ReceivablesView v-else-if="activeNav === 'invoices' && selectedOrgId" :org-id="selectedOrgId" :accounts="accounts" @posted="refreshOrgData" />

        <!-- 7. Purchases & Payables (UI Phase 2) -->
        <PayablesView v-else-if="activeNav === 'bills' && selectedOrgId" :org-id="selectedOrgId" :accounts="accounts" @posted="refreshOrgData" />

        <!-- 8. Banking & Split-Pane Reconciliation (UI Phase 3) -->
        <BankingView v-else-if="activeNav === 'banking' && selectedOrgId" :org-id="selectedOrgId" :accounts="accounts" />

        <!-- 9. Inventory, Fixed Assets & Payroll (Expansion Phase 2) -->
        <OperationsHubView v-else-if="(activeNav === 'inventory' || activeNav === 'assets' || activeNav === 'payroll') && selectedOrgId" :org-id="selectedOrgId" :mode="activeNav" />

        <!-- 10. AI Advisor & Receipt OCR (Blocked on Starter Plan) -->
        <section
          v-else-if="activeNav === 'ai' && !user?.is_super_admin && subscriptionPlanCode && subscriptionPlanCode.startsWith('starter')"
          class="bg-white rounded-xl border border-amber-200 p-8 text-center space-y-4"
        >
          <h2 class="text-base font-bold text-slate-900">AI Advisor &amp; Receipt OCR Requires Professional or Enterprise</h2>
          <p class="text-xs text-slate-600 max-w-md mx-auto">
            Your organisation is currently on the <strong>Starter</strong> plan. Upgrade to <strong>Professional</strong> or <strong>Enterprise</strong> to unlock the OpenAI, Google Gemini &amp; DeepSeek AI Financial Advisor and Receipt OCR.
          </p>
          <button @click="activeNav = 'subscription'" class="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
            Upgrade Subscription Plan
          </button>
        </section>
        <AiAssistantView v-else-if="activeNav === 'ai' && selectedOrgId" :org-id="selectedOrgId" />

        <!-- 11. User Subscription & Billing Screen -->
        <section v-else-if="activeNav === 'subscription'" class="space-y-6">
          <div class="bg-white rounded-xl border border-slate-200 p-6 flex flex-wrap items-center justify-between gap-4">
            <div>
              <h2 class="text-base font-semibold text-slate-900">Subscription &amp; Billing</h2>
              <p class="text-xs text-slate-500 mt-0.5">Choose a plan and pay securely via Paystack or Stripe to unlock full accounting &amp; operations access.</p>
            </div>
            <span
              :class="hasActiveSubscription || user?.is_super_admin ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-800 border-amber-200'"
              class="px-3 py-1 rounded-full border text-xs font-semibold"
            >
              {{ user?.is_super_admin ? 'Super Admin (Exempt)' : hasActiveSubscription ? 'Active Subscription' : 'Read-Only Preview (Unsubscribed)' }}
            </span>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
            <div v-for="p in billingPlans" :key="p.id" class="bg-white rounded-xl border border-slate-200 p-6 flex flex-col justify-between space-y-5">
              <div class="space-y-2">
                <div class="text-xs font-semibold uppercase tracking-wider text-emerald-700">{{ p.code }}</div>
                <h3 class="text-base font-bold text-slate-900">{{ p.name }}</h3>
                <div class="text-2xl font-bold text-slate-900 tabular-nums">
                  {{ p.currency_code }} {{ Number(p.price).toLocaleString() }}
                  <span class="text-xs font-normal text-slate-500">/ {{ p.billing_cycle }}</span>
                </div>
                <p class="text-xs text-slate-500">Includes {{ p.trial_days ?? 14 }}-day trial &amp; full double-entry accounting engine.</p>
              </div>
              <div class="flex gap-2">
                <button @click="startCheckout(p.code, 'paystack')" class="flex-1 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
                  Pay with Paystack
                </button>
                <button @click="startCheckout(p.code, 'stripe')" class="flex-1 py-2.5 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">
                  Pay with Stripe
                </button>
              </div>
            </div>
          </div>
        </section>

        <!-- 11b. Team, Branches & Audit Trail (Expansion Phase 3) -->
        <TeamAndAuditView v-else-if="activeNav === 'team' && selectedOrgId" :org-id="selectedOrgId" />

        <!-- 12. Accounting Firm Portal & Super Admin Console Sub-Sections -->
        <FirmAndAdminView
          v-else-if="activeNav === 'firm' || activeNav.startsWith('admin-')"
          :mode="activeNav === 'firm' ? 'firm' : 'superadmin'"
          :section="activeNav.startsWith('admin-') ? activeNav : 'admin-overview'"
          :user-email="user?.email || ''"
          :deployment-mode="meta.deploymentMode"
        />

        <!-- Fallback when an org-scoped module is opened before creating an organisation -->
        <section v-else class="bg-white rounded-xl border border-slate-200 p-8 text-center space-y-4">
          <template v-if="!hasActiveSubscription && !user?.is_super_admin">
            <h2 class="text-base font-bold text-slate-900">Subscribe to Enjoy This Feature</h2>
            <p class="text-xs text-slate-600 max-w-md mx-auto">
              Activate a subscription plan to create your organisation and start using Journals, General Ledger, Sales Invoices, Supplier Bills, Banking, and AI Advisory.
            </p>
            <button @click="activeNav = 'subscription'" class="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
              Subscribe Now
            </button>
          </template>
          <template v-else>
            <h2 class="text-base font-bold text-slate-900">Create Your First Organisation to Start</h2>
            <p class="text-xs text-slate-600 max-w-md mx-auto">
              Your subscription is active! Enter your business or organisation name below to initialize your workspace and Nigeria/IFRS Chart of Accounts.
            </p>
            <div class="flex flex-wrap items-center justify-center gap-2 max-w-md mx-auto">
              <input v-model="form.orgName" placeholder="e.g. Acme Trading Ltd" class="flex-1 min-w-[200px] px-3.5 py-2 border border-slate-300 rounded-lg text-xs" />
              <button @click="createOrg" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
                Create Organisation
              </button>
            </div>
          </template>
        </section>
      </main>
    </div>

    <!-- Post-Registration PWA Install Popup Modal -->
    <div v-if="showPwaInstallModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 backdrop-blur-xs p-4">
      <div class="w-full max-w-md bg-white rounded-2xl shadow-2xl border border-slate-200 p-6 space-y-4">
        <div class="flex items-center gap-3">
          <div :style="{ backgroundColor: branding.primary_color }" class="w-10 h-10 rounded-xl text-white flex items-center justify-center font-bold text-lg">
            {{ branding.app_name.slice(0, 1).toUpperCase() }}
          </div>
          <div>
            <h3 class="text-base font-bold text-slate-900">Install {{ branding.app_name }} App</h3>
            <p class="text-xs text-slate-500">Add to your phone or desktop for instant access</p>
          </div>
        </div>
        <p class="text-xs text-slate-600 leading-relaxed">
          Install our Progressive Web App (PWA) for a native full-screen accounting experience, faster loading, and offline shell access.
        </p>
        <p v-if="!deferredPwaPrompt" class="p-3 rounded-lg bg-slate-50 border border-slate-200 text-[11px] text-slate-600">
          On iPhone/iPad (Safari): tap <strong>Share</strong> → <strong>Add to Home Screen</strong>. On Chrome/Edge: click the <strong>Install</strong> icon in your browser address bar.
        </p>
        <div class="flex items-center justify-end gap-2 pt-2">
          <button @click="showPwaInstallModal = false" class="px-4 py-2 rounded-lg border border-slate-300 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">
            Maybe Later
          </button>
          <button
            v-if="deferredPwaPrompt"
            @click="triggerPwaInstall"
            class="px-4 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold cursor-pointer"
          >
            Download / Install App
          </button>
        </div>
      </div>
    </div>

    <!-- Sonia Floating In-App Navigation Chatbot (Bottom-Right Corner) -->
    <SoniaChatWidget />
  </div>
</template>
