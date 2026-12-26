<script setup lang="ts">
import { ref, computed } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
  accounts: { id: number; code: string; name: string }[];
}>();

const emit = defineEmits<{ (e: 'posted'): void }>();

interface JournalLine {
  account_id: number | '';
  transaction_currency: string;
  exchange_rate: string;
  debit_transaction: string;
  credit_transaction: string;
  description: string;
}

const postingDate = ref(new Date().toISOString().slice(0, 10));
const description = ref('');
const reference = ref('');
const lines = ref<JournalLine[]>([
  { account_id: '', transaction_currency: 'NGN', exchange_rate: '1', debit_transaction: '', credit_transaction: '', description: '' },
  { account_id: '', transaction_currency: 'NGN', exchange_rate: '1', debit_transaction: '', credit_transaction: '', description: '' },
]);

const submitting = ref(false);
const message = ref('');
const error = ref('');

const totalDebit = computed(() =>
  lines.value.reduce((sum, l) => sum + (parseFloat(l.debit_transaction || '0') * parseFloat(l.exchange_rate || '1')), 0)
);
const totalCredit = computed(() =>
  lines.value.reduce((sum, l) => sum + (parseFloat(l.credit_transaction || '0') * parseFloat(l.exchange_rate || '1')), 0)
);
const isBalanced = computed(() => totalDebit.value > 0 && Math.abs(totalDebit.value - totalCredit.value) < 0.0001);

function addLine() {
  lines.value.push({ account_id: '', transaction_currency: 'NGN', exchange_rate: '1', debit_transaction: '', credit_transaction: '', description: '' });
}

function removeLine(idx: number) {
  if (lines.value.length > 2) lines.value.splice(idx, 1);
}

async function submitJournal() {
  error.value = '';
  message.value = '';
  if (!isBalanced.value) {
    error.value = 'Journal must balance in functional currency (Total Debits = Total Credits > 0).';
    return;
  }
  submitting.value = true;
  try {
    const idempotencyKey = `ui-jrn-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const res = await hamsApi(
      `/organisations/${props.orgId}/accounting/journals`,
      'POST',
      {
        journal_id: 1,
        posting_date: postingDate.value,
        description: description.value || 'Manual Journal Entry',
        reference: reference.value || null,
        lines: lines.value.map((l) => ({
          account_id: Number(l.account_id),
          transaction_currency: l.transaction_currency,
          exchange_rate: l.exchange_rate || '1',
          debit_transaction: l.debit_transaction || '0',
          credit_transaction: l.credit_transaction || '0',
          description: l.description || null,
        })),
      },
      { 'Idempotency-Key': idempotencyKey }
    );
    message.value = `Posted Journal ${res.data?.journal_number || ''} successfully (Immutable).`;
    description.value = '';
    reference.value = '';
    emit('posted');
  } catch (e: any) {
    error.value = e.message;
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <div class="bg-white rounded-xl border border-slate-200 shadow-xs p-6 space-y-5">
    <div class="flex items-center justify-between border-b border-slate-200 pb-4">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Double-Entry Journal Entry Grid</h2>
        <p class="text-xs text-slate-500">All posted entries are atomic, idempotent, and DB-immutable.</p>
      </div>
      <div
        :class="isBalanced ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200'"
        class="px-3 py-1.5 rounded-lg border text-xs font-semibold tabular-nums"
      >
        Dr {{ totalDebit.toFixed(2) }} / Cr {{ totalCredit.toFixed(2) }} — {{ isBalanced ? 'BALANCED' : 'UNBALANCED' }}
      </div>
    </div>

    <div v-if="error" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ error }}</div>
    <div v-if="message" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ message }}</div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Posting Date</label>
        <input v-model="postingDate" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Reference</label>
        <input v-model="reference" placeholder="e.g. JV-2026-001" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Narration / Description</label>
        <input v-model="description" placeholder="Journal description" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" />
      </div>
    </div>

    <div class="overflow-x-auto border border-slate-200 rounded-lg">
      <table class="w-full text-left text-xs">
        <thead class="bg-slate-50 text-slate-500 uppercase">
          <tr>
            <th class="px-3 py-2.5">Account</th>
            <th class="px-3 py-2.5 w-20">Curr</th>
            <th class="px-3 py-2.5 w-24">FX Rate</th>
            <th class="px-3 py-2.5 w-36 text-right">Debit</th>
            <th class="px-3 py-2.5 w-36 text-right">Credit</th>
            <th class="px-3 py-2.5 w-12"></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="(line, idx) in lines" :key="idx">
            <td class="px-3 py-2">
              <select v-model="line.account_id" class="w-full px-2 py-1.5 border border-slate-300 rounded text-xs">
                <option value="">Select Account...</option>
                <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.code }} — {{ a.name }}</option>
              </select>
            </td>
            <td class="px-3 py-2">
              <select v-model="line.transaction_currency" class="w-full px-1.5 py-1.5 border border-slate-300 rounded text-xs">
                <option value="NGN">NGN</option>
                <option value="USD">USD</option>
                <option value="GBP">GBP</option>
                <option value="EUR">EUR</option>
              </select>
            </td>
            <td class="px-3 py-2">
              <input v-model="line.exchange_rate" type="number" step="0.0001" class="w-full px-2 py-1.5 border border-slate-300 rounded text-xs tabular-nums" />
            </td>
            <td class="px-3 py-2">
              <input v-model="line.debit_transaction" type="number" step="0.01" placeholder="0.00" class="w-full px-2 py-1.5 border border-slate-300 rounded text-xs text-right tabular-nums" />
            </td>
            <td class="px-3 py-2">
              <input v-model="line.credit_transaction" type="number" step="0.01" placeholder="0.00" class="w-full px-2 py-1.5 border border-slate-300 rounded text-xs text-right tabular-nums" />
            </td>
            <td class="px-3 py-2 text-center">
              <button @click="removeLine(idx)" class="text-slate-400 hover:text-red-600 cursor-pointer" title="Remove">✕</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="flex items-center justify-between">
      <button @click="addLine" class="px-3 py-2 rounded-lg border border-slate-300 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer">
        + Add Line
      </button>
      <button
        @click="submitJournal"
        :disabled="!isBalanced || submitting"
        class="px-5 py-2.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white text-xs font-semibold cursor-pointer"
      >
        {{ submitting ? 'Posting...' : 'Post Immutable Journal' }}
      </button>
    </div>
  </div>
</template>
