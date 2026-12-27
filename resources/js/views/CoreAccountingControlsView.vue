<script setup lang="ts">
import { ref, onMounted, watch } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
}>();

const emit = defineEmits<{ (e: 'updated'): void }>();

const activeTab = ref<'periods' | 'reversals' | 'coa_fx'>('periods');
const financialYears = ref<any[]>([]);
const journals = ref<any[]>([]);
const fxRates = ref<any[]>([]);
const msg = ref('');
const err = ref('');

const fyForm = ref({ name: 'FY 2026', start_date: '2026-01-01', end_date: '2026-12-31' });
const accForm = ref({ code: '', name: '', account_type: 'expense', ifrs_classification: 'Operating Expenses', is_control_account: false });
const fxForm = ref({ from_currency: 'USD', to_currency: 'NGN', rate: '1600.0000', effective_date: new Date().toISOString().slice(0, 10) });

async function loadAll() {
  if (!props.orgId) return;
  err.value = '';
  try {
    const [fyRes, jrnRes, fxRes] = await Promise.all([
      hamsApi(`/organisations/${props.orgId}/accounting/financial-years`),
      hamsApi(`/organisations/${props.orgId}/accounting/journals`),
      hamsApi(`/organisations/${props.orgId}/accounting/exchange-rates`),
    ]);
    financialYears.value = fyRes.data || [];
    journals.value = jrnRes.data || [];
    fxRates.value = fxRes.data || [];
  } catch (e: any) {
    err.value = e.message;
  }
}

onMounted(loadAll);
watch(() => props.orgId, loadAll);

async function createFy() {
  err.value = '';
  msg.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/accounting/financial-years`, 'POST', fyForm.value);
    msg.value = `Financial Year ${fyForm.value.name} created with 12 monthly periods + Period 13.`;
    await loadAll();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function setPeriodStatus(periodId: number, status: 'open' | 'soft_closed' | 'hard_locked') {
  err.value = '';
  msg.value = '';
  let reason: string | null = null;
  if (status === 'open') {
    reason = window.prompt('Enter audit reason for reopening this accounting period:');
    if (!reason) return;
  }
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/accounting/periods/${periodId}/status`, 'PATCH', { status, reason });
    msg.value = res.message;
    await loadAll();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function reverseJournal(journalId: number, journalNumber: string) {
  const reason = window.prompt(`Enter audit reason for reversing journal ${journalNumber}:`);
  if (!reason) return;
  err.value = '';
  msg.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/accounting/journals/${journalId}/reverse`, 'POST', {
      reversal_date: new Date().toISOString().slice(0, 10),
      reason,
    });
    msg.value = `Journal ${journalNumber} reversed atomically with an immutable mirror entry.`;
    await loadAll();
    emit('updated');
  } catch (e: any) {
    err.value = e.message;
  }
}

async function createAccount() {
  err.value = '';
  msg.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/accounting/accounts`, 'POST', accForm.value);
    msg.value = `GL Account ${accForm.value.code} — ${accForm.value.name} added to Chart of Accounts.`;
    accForm.value.code = '';
    accForm.value.name = '';
    emit('updated');
  } catch (e: any) {
    err.value = e.message;
  }
}

async function saveFxRate() {
  err.value = '';
  msg.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/accounting/exchange-rates`, 'POST', fxForm.value);
    msg.value = `Exchange rate ${fxForm.value.from_currency}/${fxForm.value.to_currency} = ${fxForm.value.rate} saved.`;
    await loadAll();
  } catch (e: any) {
    err.value = e.message;
  }
}
</script>

<template>
  <section class="space-y-6">
    <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-wrap items-center justify-between gap-4">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Periods, Reversals &amp; Multi-Currency Controls</h2>
        <p class="text-xs text-slate-500">Manage Financial Years, Soft/Hard Period Locks, Immutable Journal Reversals, Custom GL Accounts &amp; FX Rates.</p>
      </div>
      <div class="flex rounded-lg border border-slate-200 overflow-hidden text-xs">
        <button @click="activeTab = 'periods'" :class="activeTab === 'periods' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Accounting Periods</button>
        <button @click="activeTab = 'reversals'" :class="activeTab === 'reversals' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Posted Journals &amp; Reversals</button>
        <button @click="activeTab = 'coa_fx'" :class="activeTab === 'coa_fx' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Custom COA &amp; FX Rates</button>
      </div>
    </div>

    <div v-if="err" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ err }}</div>
    <div v-if="msg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ msg }}</div>

    <!-- Tab 1: Accounting Periods -->
    <div v-if="activeTab === 'periods'" class="space-y-5">
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">Create New Financial Year</h3>
        <div class="grid grid-cols-1 sm:grid-cols-4 gap-3">
          <input v-model="fyForm.name" placeholder="FY 2026" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <input v-model="fyForm.start_date" type="date" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <input v-model="fyForm.end_date" type="date" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <button @click="createFy" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Create Year &amp; Periods</button>
        </div>
      </div>

      <div v-for="fy in financialYears" :key="fy.id" class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 bg-slate-50 border-b border-slate-200 flex justify-between items-center text-xs">
          <span class="font-bold text-slate-900">{{ fy.name }} ({{ fy.start_date }} to {{ fy.end_date }})</span>
          <span class="uppercase font-semibold text-emerald-700">{{ fy.status }}</span>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[600px] text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase">
              <tr><th class="px-4 py-2">Period</th><th class="px-4 py-2">Dates</th><th class="px-4 py-2">Status</th><th class="px-4 py-2 text-right">Controls</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="p in fy.periods" :key="p.id">
                <td class="px-4 py-2 font-medium">{{ p.name }}</td>
                <td class="px-4 py-2 text-slate-500">{{ p.start_date }} → {{ p.end_date }}</td>
                <td class="px-4 py-2">
                  <span :class="p.status === 'open' ? 'bg-emerald-100 text-emerald-800' : p.status === 'soft_closed' ? 'bg-amber-100 text-amber-800' : 'bg-red-100 text-red-800'" class="px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase">{{ p.status.replace('_', ' ') }}</span>
                </td>
                <td class="px-4 py-2 text-right space-x-1.5">
                  <button v-if="p.status !== 'open'" @click="setPeriodStatus(p.id, 'open')" class="px-2 py-1 rounded bg-slate-100 hover:bg-slate-200 text-[11px] cursor-pointer">Reopen</button>
                  <button v-if="p.status === 'open'" @click="setPeriodStatus(p.id, 'soft_closed')" class="px-2 py-1 rounded bg-amber-50 text-amber-800 border border-amber-200 text-[11px] cursor-pointer">Soft Close</button>
                  <button v-if="p.status !== 'hard_locked'" @click="setPeriodStatus(p.id, 'hard_locked')" class="px-2 py-1 rounded bg-slate-900 text-white text-[11px] cursor-pointer">Hard Lock</button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Tab 2: Posted Journals & Reversals -->
    <div v-else-if="activeTab === 'reversals'" class="bg-white rounded-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-3 border-b border-slate-200 flex justify-between items-center">
        <h3 class="text-xs font-semibold uppercase text-slate-600">Posted Immutable Journals ({{ journals.length }})</h3>
      </div>
      <div v-if="journals.length === 0" class="p-5 text-xs text-slate-400">No posted journals yet.</div>
      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[640px] text-left text-xs">
          <thead class="bg-slate-50 text-slate-500 uppercase">
            <tr><th class="px-4 py-2.5">Journal #</th><th class="px-4 py-2.5">Date</th><th class="px-4 py-2.5">Description</th><th class="px-4 py-2.5 text-right">Amount</th><th class="px-4 py-2.5 text-right">Action</th></tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="j in journals" :key="j.id">
              <td class="px-4 py-2.5 font-mono font-semibold">{{ j.journal_number }}</td>
              <td class="px-4 py-2.5 text-slate-500">{{ j.posting_date }}</td>
              <td class="px-4 py-2.5">{{ j.description }}</td>
              <td class="px-4 py-2.5 text-right tabular-nums font-medium">{{ j.total_debit_functional }}</td>
              <td class="px-4 py-2.5 text-right">
                <button v-if="!j.is_reversal" @click="reverseJournal(j.id, j.journal_number)" class="px-2.5 py-1 rounded bg-red-50 text-red-700 border border-red-200 hover:bg-red-100 text-[11px] font-semibold cursor-pointer">Reverse</button>
                <span v-else class="text-[10px] uppercase text-slate-400 font-semibold">Reversal Entry</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Tab 3: Custom GL Accounts & FX Rates -->
    <div v-else class="grid grid-cols-1 lg:grid-cols-2 gap-6">
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">Add Custom Chart of Account</h3>
        <div class="grid grid-cols-2 gap-3">
          <input v-model="accForm.code" placeholder="Code (e.g. 5450)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
          <select v-model="accForm.account_type" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
            <option value="asset">Asset</option><option value="liability">Liability</option><option value="equity">Equity</option><option value="revenue">Revenue</option><option value="expense">Expense</option>
          </select>
        </div>
        <input v-model="accForm.name" placeholder="Account Name (e.g. Cloud Hosting Expense)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="accForm.ifrs_classification" placeholder="IFRS Classification" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <button @click="createAccount" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Add GL Account</button>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">Multi-Currency Exchange Rates</h3>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
          <input v-model="fxForm.from_currency" placeholder="USD" class="px-2.5 py-2 border border-slate-300 rounded-lg text-xs uppercase font-mono" />
          <input v-model="fxForm.to_currency" placeholder="NGN" class="px-2.5 py-2 border border-slate-300 rounded-lg text-xs uppercase font-mono" />
          <input v-model="fxForm.rate" type="number" step="0.0001" placeholder="1600" class="px-2.5 py-2 border border-slate-300 rounded-lg text-xs tabular-nums" />
          <input v-model="fxForm.effective_date" type="date" class="px-2.5 py-2 border border-slate-300 rounded-lg text-xs" />
        </div>
        <button @click="saveFxRate" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">Save Exchange Rate</button>
        <div v-if="fxRates.length > 0" class="pt-2 border-t border-slate-100 space-y-1 text-xs">
          <div v-for="r in fxRates.slice(0, 6)" :key="r.id" class="flex justify-between text-slate-600">
            <span class="font-mono font-medium">{{ r.from_currency }}/{{ r.to_currency }}</span>
            <span class="tabular-nums">{{ r.rate }} ({{ r.effective_date }})</span>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
