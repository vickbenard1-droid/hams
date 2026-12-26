<script setup lang="ts">
import { ref } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
  accounts: { id: number; code: string; name: string }[];
}>();

const bankForm = ref({ code: '', account_name: '', bank_name: '', account_number: '' });
const recForm = ref({
  bank_account_id: '' as number | '',
  statement_date: new Date().toISOString().slice(0, 10),
  statement_ending_balance: '0.00',
  finalise: false,
});
const lastRec = ref<any>(null);
const msg = ref('');
const err = ref('');

async function createBankAccount() {
  err.value = '';
  msg.value = '';
  try {
    const cashAcc = props.accounts.find((a) => a.code === '1000');
    const res = await hamsApi(`/organisations/${props.orgId}/banking/accounts`, 'POST', {
      ...bankForm.value,
      gl_account_id: cashAcc?.id,
    });
    recForm.value.bank_account_id = res.data.id;
    msg.value = `Bank Account ${res.data.account_name} (ID #${res.data.id}) created with AES-256 encrypted account number.`;
    bankForm.value = { code: '', account_name: '', bank_name: '', account_number: '' };
  } catch (e: any) {
    err.value = e.message;
  }
}

async function runReconciliation(finalise: boolean) {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/banking/reconciliations`, 'POST', {
      bank_account_id: Number(recForm.value.bank_account_id),
      statement_date: recForm.value.statement_date,
      statement_ending_balance: recForm.value.statement_ending_balance,
      finalise,
    });
    lastRec.value = res.data;
    msg.value = finalise
      ? 'Bank Reconciliation FINALISED (Difference = 0.0000).'
      : `Draft Reconciliation saved (Difference: ${res.data.difference}).`;
  } catch (e: any) {
    err.value = e.message;
  }
}
</script>

<template>
  <div class="space-y-6">
    <div v-if="err" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ err }}</div>
    <div v-if="msg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ msg }}</div>

    <!-- Bank Account Setup -->
    <section class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <h2 class="text-base font-semibold text-slate-900">Bank & Cash Accounts</h2>
      <div class="grid grid-cols-1 md:grid-cols-5 gap-3">
        <input v-model="bankForm.code" placeholder="Code (e.g. GTB-01)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="bankForm.account_name" placeholder="Account Name" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="bankForm.bank_name" placeholder="Bank Name" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="bankForm.account_number" placeholder="Account Number (Encrypted)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <button @click="createBankAccount" class="px-4 py-2 bg-slate-900 text-white rounded-lg text-xs font-medium cursor-pointer">+ Add Bank</button>
      </div>
    </section>

    <!-- Split-Pane Bank Reconciliation -->
    <section class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
      <div class="flex items-center justify-between border-b border-slate-200 pb-3">
        <div>
          <h2 class="text-base font-semibold text-slate-900">Split-Pane Bank Reconciliation</h2>
          <p class="text-xs text-slate-500">Enforces V3.2 AT-19 invariant: Finalisation is blocked unless Difference == 0.0000.</p>
        </div>
        <span v-if="lastRec" :class="Number(lastRec.difference) === 0 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200'" class="px-3 py-1 rounded-lg border text-xs font-semibold tabular-nums">
          Diff: {{ lastRec.difference }} ({{ lastRec.status }})
        </span>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
        <!-- Left Pane: Bank Statement -->
        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <h3 class="text-xs font-semibold uppercase text-slate-600">Bank Statement Side</h3>
          <input v-model="recForm.bank_account_id" type="number" placeholder="Bank Account ID" class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs" />
          <input v-model="recForm.statement_date" type="date" class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs" />
          <input v-model="recForm.statement_ending_balance" type="number" step="0.01" placeholder="Statement Ending Balance" class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs text-right tabular-nums" />
        </div>

        <!-- Right Pane: GL Cashbook Comparison -->
        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 flex flex-col justify-between space-y-4">
          <div>
            <h3 class="text-xs font-semibold uppercase text-slate-600">General Ledger Cashbook Side</h3>
            <p class="mt-2 text-xs text-slate-500">Book Ending Balance is computed live from posted GL entries on account 1000.</p>
            <div v-if="lastRec" class="mt-4 space-y-1 text-xs tabular-nums">
              <div class="flex justify-between"><span>Statement Ending:</span><span class="font-semibold">{{ lastRec.statement_ending_balance }}</span></div>
              <div class="flex justify-between"><span>GL Book Ending:</span><span class="font-semibold">{{ lastRec.book_ending_balance }}</span></div>
              <div class="flex justify-between border-t border-slate-200 pt-1"><span>Variance:</span><span class="font-bold">{{ lastRec.difference }}</span></div>
            </div>
          </div>
          <div class="flex gap-2 justify-end">
            <button @click="runReconciliation(false)" class="px-4 py-2 border border-slate-300 bg-white hover:bg-slate-100 rounded-lg text-xs font-medium cursor-pointer">
              Save Draft
            </button>
            <button @click="runReconciliation(true)" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
              Finalise (Requires 0.0000)
            </button>
          </div>
        </div>
      </div>
    </section>
  </div>
</template>
