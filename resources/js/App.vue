<script setup lang="ts">
import { ref, onMounted } from 'vue';

interface SystemMeta {
  appName: string;
  deploymentMode: string;
  phpVersion: string;
  laravelVersion: string;
  defaultCurrency: string;
  monetaryScale: number;
  domains: string[];
}

const el = document.getElementById('app');
const meta = ref<SystemMeta>(
  el?.dataset.meta
    ? JSON.parse(el.dataset.meta)
    : { appName: 'HAMS', deploymentMode: 'standalone', phpVersion: '8.3', laravelVersion: '13.x', defaultCurrency: 'NGN', monetaryScale: 4, domains: [] }
);

const isOnline = ref(navigator.onLine);
const token = ref<string>(localStorage.getItem('hams_token') || '');
const activeTab = ref<'overview' | 'coa' | 'reports'>('overview');
const authMode = ref<'login' | 'register'>('register');
const form = ref({ name: '', email: '', password: '', orgName: '' });
const statusMsg = ref('');
const errorMsg = ref('');
const orgs = ref<any[]>([]);
const selectedOrgId = ref<number | null>(null);
const accounts = ref<any[]>([]);
const balanceSheet = ref<any>(null);
const incomeStatement = ref<any>(null);

onMounted(() => {
  window.addEventListener('online', () => (isOnline.value = true));
  window.addEventListener('offline', () => (isOnline.value = false));
  if (token.value) loadOrganisations();
});

async function api(path: string, method = 'GET', body?: any) {
  errorMsg.value = '';
  const res = await fetch(`/api/v1${path}`, {
    method,
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...(token.value ? { Authorization: `Bearer ${token.value}` } : {}),
    },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data?.error?.message || data?.message || 'Request failed');
  return data;
}

async function handleAuth() {
  try {
    const endpoint = authMode.value === 'register' ? '/auth/register' : '/auth/login';
    const data = await api(endpoint, 'POST', {
      name: form.value.name,
      email: form.value.email,
      password: form.value.password,
    });
    token.value = data.token;
    localStorage.setItem('hams_token', data.token);
    statusMsg.value = `Signed in as ${data.user.email}`;
    await loadOrganisations();
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

async function loadOrganisations() {
  try {
    const res = await api('/organisations');
    orgs.value = res.data || [];
    if (orgs.value.length > 0 && !selectedOrgId.value) {
      selectedOrgId.value = orgs.value[0].id;
      await refreshOrgData();
    }
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

async function createOrg() {
  if (!form.value.orgName) return;
  try {
    const res = await api('/organisations', 'POST', { legal_name: form.value.orgName });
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
    const res = await api(`/organisations/${selectedOrgId.value}/accounting/coa/seed-nigeria-ifrs`, 'POST');
    statusMsg.value = `Seeded ${res.seeded_accounts} Nigeria/IFRS Chart of Accounts.`;
    await refreshOrgData();
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

async function refreshOrgData() {
  if (!selectedOrgId.value) return;
  const [accRes, bsRes, isRes] = await Promise.all([
    api(`/organisations/${selectedOrgId.value}/accounting/accounts`),
    api(`/organisations/${selectedOrgId.value}/accounting/reports/balance-sheet`),
    api(`/organisations/${selectedOrgId.value}/accounting/reports/income-statement`),
  ]);
  accounts.value = accRes.data || [];
  balanceSheet.value = bsRes.data;
  incomeStatement.value = isRes.data;
}

function logout() {
  token.value = '';
  localStorage.removeItem('hams_token');
  orgs.value = [];
  accounts.value = [];
  selectedOrgId.value = null;
}
</script>

<template>
  <div class="min-h-screen bg-slate-50 text-slate-900 font-sans">
    <header class="bg-slate-900 text-white border-b border-slate-800">
      <div class="max-w-7xl mx-auto px-6 py-4 flex items-center justify-between">
        <div class="flex items-center gap-3">
          <div class="w-9 h-9 rounded-lg bg-emerald-600 flex items-center justify-center font-bold text-lg">H</div>
          <div>
            <h1 class="text-base font-semibold tracking-tight">HAMS — Hybrid Accounting Management System</h1>
            <p class="text-xs text-slate-400">Enterprise Double-Entry Platform • Blueprint V3.2 (Phases 1–25)</p>
          </div>
        </div>
        <div class="flex items-center gap-3 text-xs">
          <span :class="isOnline ? 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' : 'bg-amber-500/15 text-amber-300 border-amber-500/30'" class="px-2.5 py-1 rounded-full border font-medium">
            {{ isOnline ? 'Online' : 'Offline PWA' }}
          </span>
          <span class="px-2.5 py-1 rounded-full bg-slate-800 text-slate-300 border border-slate-700 uppercase">
            {{ meta.deploymentMode }}
          </span>
          <button v-if="token" @click="logout" class="px-3 py-1 rounded-md bg-slate-800 hover:bg-slate-700 text-slate-200 cursor-pointer">
            Logout
          </button>
        </div>
      </div>
    </header>

    <main class="max-w-7xl mx-auto px-6 py-8 space-y-6">
      <div v-if="errorMsg" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm">{{ errorMsg }}</div>
      <div v-if="statusMsg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm">{{ statusMsg }}</div>

      <!-- Auth Card -->
      <section v-if="!token" class="max-w-md mx-auto bg-white rounded-xl border border-slate-200 shadow-xs p-6 space-y-4">
        <div class="flex gap-2 border-b border-slate-200 pb-3">
          <button @click="authMode = 'register'" :class="authMode === 'register' ? 'text-emerald-700 font-semibold' : 'text-slate-500'" class="text-sm cursor-pointer">Create Account</button>
          <span class="text-slate-300">|</span>
          <button @click="authMode = 'login'" :class="authMode === 'login' ? 'text-emerald-700 font-semibold' : 'text-slate-500'" class="text-sm cursor-pointer">Sign In</button>
        </div>
        <form @submit.prevent="handleAuth" class="space-y-3">
          <input v-if="authMode === 'register'" v-model="form.name" placeholder="Full Name" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
          <input v-model="form.email" type="email" placeholder="Work Email" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
          <input v-model="form.password" type="password" placeholder="Password (min 12 chars)" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
          <button type="submit" class="w-full py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-medium rounded-lg text-sm cursor-pointer">
            {{ authMode === 'register' ? 'Register & Launch Workspace' : 'Sign In' }}
          </button>
        </form>
      </section>

      <!-- Authenticated Enterprise Workspace -->
      <template v-else>
        <section class="flex flex-wrap items-center justify-between gap-4 bg-white p-4 rounded-xl border border-slate-200">
          <div class="flex items-center gap-3">
            <select v-model="selectedOrgId" @change="refreshOrgData" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
              <option v-for="o in orgs" :key="o.id" :value="o.id">{{ o.legal_name }} ({{ o.functional_currency }})</option>
            </select>
            <input v-model="form.orgName" placeholder="New Organisation Name" class="px-3 py-2 border border-slate-300 rounded-lg text-sm" />
            <button @click="createOrg" class="px-3 py-2 bg-slate-900 text-white rounded-lg text-xs font-medium cursor-pointer">+ Add Org</button>
          </div>
          <div class="flex gap-2 text-xs">
            <button @click="activeTab = 'overview'" :class="activeTab === 'overview' ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-slate-700'" class="px-3 py-1.5 rounded-lg font-medium cursor-pointer">Overview</button>
            <button @click="activeTab = 'coa'" :class="activeTab === 'coa' ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-slate-700'" class="px-3 py-1.5 rounded-lg font-medium cursor-pointer">Chart of Accounts ({{ accounts.length }})</button>
            <button @click="activeTab = 'reports'" :class="activeTab === 'reports' ? 'bg-emerald-600 text-white' : 'bg-slate-100 text-slate-700'" class="px-3 py-1.5 rounded-lg font-medium cursor-pointer">Financial Reports</button>
          </div>
        </section>

        <!-- Reports Tab -->
        <section v-if="activeTab === 'reports' && balanceSheet" class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div class="bg-white p-5 rounded-xl border border-slate-200">
            <p class="text-xs text-slate-500 uppercase">Total Assets</p>
            <p class="mt-2 text-2xl font-semibold tabular-nums">{{ balanceSheet.total_assets }}</p>
            <p class="mt-1 text-xs text-emerald-600">{{ balanceSheet.is_reconciled ? 'Reconciled (0.0000 variance)' : 'Unreconciled' }}</p>
          </div>
          <div class="bg-white p-5 rounded-xl border border-slate-200">
            <p class="text-xs text-slate-500 uppercase">Liabilities + Equity</p>
            <p class="mt-2 text-2xl font-semibold tabular-nums">{{ balanceSheet.total_liabilities_and_equity }}</p>
          </div>
          <div class="bg-white p-5 rounded-xl border border-slate-200" v-if="incomeStatement">
            <p class="text-xs text-slate-500 uppercase">Net Profit (YTD)</p>
            <p class="mt-2 text-2xl font-semibold tabular-nums">{{ incomeStatement.net_profit }}</p>
          </div>
        </section>

        <!-- COA Tab -->
        <section v-if="activeTab === 'coa'" class="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <div class="p-4 border-b border-slate-200 flex justify-between items-center">
            <h2 class="text-sm font-semibold">Chart of Accounts (Nigeria / IFRS)</h2>
            <button @click="seedCoa" class="px-3 py-1.5 bg-emerald-600 text-white rounded-lg text-xs cursor-pointer">Seed Nigeria/IFRS Template</button>
          </div>
          <table class="w-full text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase">
              <tr><th class="px-4 py-2.5">Code</th><th class="px-4 py-2.5">Account Name</th><th class="px-4 py-2.5">Type</th><th class="px-4 py-2.5">IFRS</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="a in accounts" :key="a.id">
                <td class="px-4 py-2 font-mono">{{ a.code }}</td>
                <td class="px-4 py-2 font-medium">{{ a.name }}</td>
                <td class="px-4 py-2 capitalize">{{ a.account_type }}</td>
                <td class="px-4 py-2 text-slate-500">{{ a.ifrs_classification }}</td>
              </tr>
            </tbody>
          </table>
        </section>
      </template>

      <!-- System KPI Strip -->
      <section class="grid grid-cols-1 md:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-xs">
          <p class="text-xs font-medium text-slate-500 uppercase">Runtime Engine</p>
          <p class="mt-2 text-xl font-semibold tabular-nums">PHP {{ meta.phpVersion }}</p>
          <p class="mt-1 text-xs text-emerald-600">Laravel {{ meta.laravelVersion }}</p>
        </div>
        <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-xs">
          <p class="text-xs font-medium text-slate-500 uppercase">Decimal Precision</p>
          <p class="mt-2 text-xl font-semibold tabular-nums">DECIMAL(20,{{ meta.monetaryScale }})</p>
          <p class="mt-1 text-xs text-teal-600">Brick\Math + bcmath</p>
        </div>
        <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-xs">
          <p class="text-xs font-medium text-slate-500 uppercase">Functional Currency</p>
          <p class="mt-2 text-xl font-semibold tabular-nums">{{ meta.defaultCurrency }}</p>
          <p class="mt-1 text-xs text-slate-500">ISO 4217 Multi-Currency</p>
        </div>
        <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-xs">
          <p class="text-xs font-medium text-slate-500 uppercase">Modular Domains</p>
          <p class="mt-2 text-xl font-semibold tabular-nums">{{ meta.domains.length }} Active</p>
          <p class="mt-1 text-xs text-emerald-600">Phases 1–25 Complete</p>
        </div>
      </section>
    </main>
  </div>
</template>
