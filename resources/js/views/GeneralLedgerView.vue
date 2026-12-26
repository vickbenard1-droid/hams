<script setup lang="ts">
import { ref, watch } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
  accounts: { id: number; code: string; name: string }[];
}>();

const selectedAccountId = ref<number | ''>('');
const entries = ref<any[]>([]);
const loading = ref(false);

async function loadLedger() {
  if (!selectedAccountId.value) return;
  loading.value = true;
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/accounting/ledger/${selectedAccountId.value}`);
    entries.value = res.data || [];
  } finally {
    loading.value = false;
  }
}

watch(selectedAccountId, loadLedger);
</script>

<template>
  <div class="bg-white rounded-xl border border-slate-200 shadow-xs p-6 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-200 pb-4">
      <div>
        <h2 class="text-base font-semibold text-slate-900">General Ledger</h2>
        <p class="text-xs text-slate-500">Chronological posted ledger with exact Decimal running balances.</p>
      </div>
      <select v-model="selectedAccountId" class="px-3 py-2 border border-slate-300 rounded-lg text-xs min-w-64">
        <option value="">Select GL Account to inspect...</option>
        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.code }} — {{ a.name }}</option>
      </select>
    </div>

    <div v-if="loading" class="text-xs text-slate-500 py-8 text-center">Loading ledger lines...</div>
    <div v-else-if="entries.length === 0" class="text-xs text-slate-400 py-8 text-center">
      Select an account with posted journals to view its General Ledger history.
    </div>
    <div v-else class="overflow-x-auto">
      <table class="w-full text-left text-xs">
        <thead class="bg-slate-50 text-slate-500 uppercase">
          <tr>
            <th class="px-3 py-2">Date</th>
            <th class="px-3 py-2">Journal #</th>
            <th class="px-3 py-2">Description</th>
            <th class="px-3 py-2 text-right">Debit</th>
            <th class="px-3 py-2 text-right">Credit</th>
            <th class="px-3 py-2 text-right">Running Balance</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 tabular-nums">
          <tr v-for="(e, i) in entries" :key="i">
            <td class="px-3 py-2">{{ e.posting_date }}</td>
            <td class="px-3 py-2 font-mono text-slate-700">{{ e.journal_number }}</td>
            <td class="px-3 py-2">{{ e.description }}</td>
            <td class="px-3 py-2 text-right">{{ e.debit_functional }}</td>
            <td class="px-3 py-2 text-right">{{ e.credit_functional }}</td>
            <td class="px-3 py-2 text-right font-semibold">{{ e.signed_running_balance }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>
