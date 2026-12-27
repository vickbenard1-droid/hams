<script setup lang="ts">
import { ref, onMounted, watch } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
}>();

const activeTab = ref<'tax' | 'budgets' | 'consolidation'>('tax');
const taxRules = ref<any[]>([]);
const taxAccounts = ref<any[]>([]);
const budgets = ref<any[]>([]);
const groups = ref<any[]>([]);
const runs = ref<any[]>([]);
const msg = ref('');
const err = ref('');

const budgetForm = ref({ name: '', budget_type: 'annual' });
const groupForm = ref({ name: '', presentation_currency: 'NGN' });

async function loadAll() {
  if (!props.orgId) return;
  err.value = '';
  try {
    const [taxRes, budRes, conRes] = await Promise.all([
      hamsApi(`/organisations/${props.orgId}/governance/tax-summary`),
      hamsApi(`/organisations/${props.orgId}/governance/budgets`),
      hamsApi(`/organisations/${props.orgId}/governance/consolidation`),
    ]);
    taxRules.value = taxRes.data?.tax_rules || [];
    taxAccounts.value = taxRes.data?.tax_accounts || [];
    budgets.value = budRes.data || [];
    groups.value = conRes.data?.groups || [];
    runs.value = conRes.data?.runs || [];
  } catch (e: any) {
    err.value = e.message;
  }
}

onMounted(loadAll);
watch(() => props.orgId, loadAll);

async function createBudget() {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/governance/budgets`, 'POST', budgetForm.value);
    msg.value = res.message;
    budgetForm.value.name = '';
    await loadAll();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function createGroup() {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/governance/consolidation/groups`, 'POST', groupForm.value);
    msg.value = res.message;
    groupForm.value.name = '';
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
        <h2 class="text-base font-semibold text-slate-900">Tax Management, Budgeting &amp; Group Consolidation</h2>
        <p class="text-xs text-slate-500">Nigerian &amp; International Tax Engine (VAT/WHT/PAYE), Annual/Monthly Budgets, and IFRS 10/11/28 Consolidation.</p>
      </div>
      <div class="flex rounded-lg border border-slate-200 overflow-hidden text-xs">
        <button @click="activeTab = 'tax'" :class="activeTab === 'tax' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Tax Summary</button>
        <button @click="activeTab = 'budgets'" :class="activeTab === 'budgets' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Budgets</button>
        <button @click="activeTab = 'consolidation'" :class="activeTab === 'consolidation' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Consolidation</button>
      </div>
    </div>

    <div v-if="err" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ err }}</div>
    <div v-if="msg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ msg }}</div>

    <!-- Tab 1: Tax Management -->
    <div v-if="activeTab === 'tax'" class="space-y-5">
      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Statutory Tax Ledger Balances</div>
        <div v-if="taxAccounts.length === 0" class="p-5 text-xs text-slate-400">Seed your Nigeria/IFRS Chart of Accounts to view VAT, WHT &amp; PAYE balances.</div>
        <div v-else class="overflow-x-auto">
          <table class="w-full min-w-[540px] text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase"><tr><th class="px-4 py-2.5">Code</th><th class="px-4 py-2.5">Tax Account</th><th class="px-4 py-2.5 text-right">Debit</th><th class="px-4 py-2.5 text-right">Credit</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="a in taxAccounts" :key="a.code">
                <td class="px-4 py-2.5 font-mono font-semibold">{{ a.code }}</td>
                <td class="px-4 py-2.5">{{ a.name }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums">{{ Number(a.total_debit).toFixed(2) }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums">{{ Number(a.total_credit).toFixed(2) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Tab 2: Budgets -->
    <div v-else-if="activeTab === 'budgets'" class="space-y-5">
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">Create New Budget</h3>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <input v-model="budgetForm.name" placeholder="Budget Name (e.g. FY 2026 Operating Budget)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <select v-model="budgetForm.budget_type" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
            <option value="annual">Annual Budget</option>
            <option value="monthly">Monthly Budget</option>
            <option value="department">Department Budget</option>
            <option value="project">Project Budget</option>
          </select>
          <button @click="createBudget" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Create Budget</button>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Active Budgets ({{ budgets.length }})</div>
        <div v-if="budgets.length === 0" class="p-5 text-xs text-slate-400">No budgets created yet.</div>
        <div v-else class="divide-y divide-slate-100">
          <div v-for="b in budgets" :key="b.id" class="px-5 py-3 flex justify-between text-xs">
            <span class="font-medium">{{ b.name }}</span>
            <span class="uppercase text-emerald-700 font-semibold">{{ b.budget_type }} • {{ b.status }}</span>
          </div>
        </div>
      </div>
    </div>

    <!-- Tab 3: Group Consolidation -->
    <div v-else class="space-y-5">
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">Create IFRS 10/11/28 Consolidation Group</h3>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <input v-model="groupForm.name" placeholder="Group Name (e.g. Holdings Group PLC)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <select v-model="groupForm.presentation_currency" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
            <option value="NGN">NGN</option><option value="USD">USD</option><option value="GBP">GBP</option><option value="EUR">EUR</option>
          </select>
          <button @click="createGroup" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Create Group</button>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Consolidation Groups ({{ groups.length }})</div>
        <div v-if="groups.length === 0" class="p-5 text-xs text-slate-400">No consolidation groups configured yet.</div>
        <div v-else class="divide-y divide-slate-100">
          <div v-for="g in groups" :key="g.id" class="px-5 py-3 flex justify-between text-xs">
            <span class="font-medium">{{ g.name }}</span>
            <span class="font-mono text-slate-500">{{ g.presentation_currency }}</span>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
