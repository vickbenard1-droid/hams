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

// Bulk Excel / CSV Import state
const importYear = ref('2026');
const importStart = ref('2026-01-01');
const importEnd = ref('2026-12-31');
const creatingFy = ref(false);
const importing = ref(false);

async function createAccountingYear() {
  creatingFy.value = true;
  error.value = '';
  message.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/accounting/financial-years`, 'POST', {
      name: `FY ${importYear.value}`,
      start_date: importStart.value,
      end_date: importEnd.value,
    });
    message.value = `Accounting Year FY ${importYear.value} (${importStart.value} to ${importEnd.value}) and its 12 monthly periods + Period 13 created successfully.`;
  } catch (e: any) {
    error.value = e.message;
  } finally {
    creatingFy.value = false;
  }
}
const parsedRows = ref<any[]>([]);
const importFileName = ref('');

function updateImportYear(yr: string) {
  importYear.value = yr;
  if (/^\d{4}$/.test(yr)) {
    importStart.value = `${yr}-01-01`;
    importEnd.value = `${yr}-12-31`;
  }
}

function downloadSampleCsv() {
  const csv = [
    'group_ref,transaction_date,description,account_code,debit,credit,currency_code,exchange_rate',
    `JRN-001,${importStart.value},Opening Capital Injection,1010,500000.00,0,NGN,1`,
    `JRN-001,${importStart.value},Opening Capital Injection,3000,0,500000.00,NGN,1`,
    `JRN-002,${importStart.value},Office Rent Expense,5100,120000.00,0,NGN,1`,
    `JRN-002,${importStart.value},Office Rent Expense,1010,0,120000.00,NGN,1`,
  ].join('\n');
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `hams-journal-import-template-FY${importYear.value}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

function handleCsvUpload(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;
  importFileName.value = file.name;
  error.value = '';
  const reader = new FileReader();
  reader.onload = () => {
    const text = String(reader.result || '').replace(/^\uFEFF/, '');
    const rawLines = text.split(/\r?\n/).filter((l) => l.trim() !== '');
    if (rawLines.length < 3) {
      error.value = 'CSV must contain a header row and at least 2 journal line rows.';
      return;
    }
    const headers = rawLines[0].split(',').map((h) => h.trim().toLowerCase());
    const rows: any[] = [];
    for (let i = 1; i < rawLines.length; i++) {
      const cols = rawLines[i].split(',').map((c) => c.trim().replace(/^"|"$/g, ''));
      const obj: any = {};
      headers.forEach((h, idx) => (obj[h] = cols[idx] ?? ''));
      rows.push({
        group_ref: obj.group_ref || `ROW-${i}`,
        transaction_date: obj.transaction_date || importStart.value,
        description: obj.description || 'Excel Bulk Import',
        account_code: obj.account_code || '',
        debit: parseFloat(obj.debit || '0') || 0,
        credit: parseFloat(obj.credit || '0') || 0,
        currency_code: (obj.currency_code || 'NGN').toUpperCase(),
        exchange_rate: parseFloat(obj.exchange_rate || '1') || 1,
      });
    }
    parsedRows.value = rows;
  };
  reader.readAsText(file);
}

async function runBulkImport() {
  if (parsedRows.value.length < 2) {
    error.value = 'Upload a valid CSV file with at least 2 balanced rows first.';
    return;
  }
  importing.value = true;
  error.value = '';
  message.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/accounting/journals/bulk-import`, 'POST', {
      financial_year_name: `FY ${importYear.value}`,
      financial_year_start: importStart.value,
      financial_year_end: importEnd.value,
      rows: parsedRows.value,
    });
    message.value = res.message;
    parsedRows.value = [];
    importFileName.value = '';
    emit('posted');
  } catch (e: any) {
    error.value = e.message;
  } finally {
    importing.value = false;
  }
}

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
  <div class="space-y-6">
    <!-- Bulk Import from Excel / CSV Card -->
    <section class="bg-white rounded-xl border border-slate-200 shadow-xs p-6 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
        <div>
          <h2 class="text-base font-semibold text-slate-900">Bulk Import Double-Entry Journals (Excel / CSV)</h2>
          <p class="text-xs text-slate-500">Migrating from Excel? Choose the Accounting Year, download the CSV template, and upload your balanced entries.</p>
        </div>
        <div class="flex flex-wrap gap-2">
          <button @click="createAccountingYear" :disabled="creatingFy" type="button" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
            {{ creatingFy ? 'Creating...' : `+ Create FY ${importYear} Periods` }}
          </button>
          <button @click="downloadSampleCsv" type="button" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-lg text-xs font-medium cursor-pointer">
            Download Excel/CSV Template
          </button>
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
        <div>
          <label class="block text-[11px] font-medium text-slate-600 mb-1">Accounting Year</label>
          <select :value="importYear" @change="updateImportYear(($event.target as HTMLSelectElement).value)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs">
            <option value="2023">FY 2023</option>
            <option value="2024">FY 2024</option>
            <option value="2025">FY 2025</option>
            <option value="2026">FY 2026</option>
            <option value="2027">FY 2027</option>
          </select>
        </div>
        <div>
          <label class="block text-[11px] font-medium text-slate-600 mb-1">Year Start Date</label>
          <input v-model="importStart" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        </div>
        <div>
          <label class="block text-[11px] font-medium text-slate-600 mb-1">Year End Date</label>
          <input v-model="importEnd" type="date" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        </div>
        <div>
          <label class="block text-[11px] font-medium text-slate-600 mb-1">Upload CSV File (Save Excel as .CSV)</label>
          <input type="file" accept=".csv,text/csv" @change="handleCsvUpload" class="w-full text-xs text-slate-600" />
        </div>
      </div>

      <div v-if="parsedRows.length > 0" class="flex flex-wrap items-center justify-between gap-3 p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-xs">
        <span class="text-emerald-800 font-medium">Ready to import <strong>{{ parsedRows.length }}</strong> journal lines from <code>{{ importFileName }}</code> into <strong>FY {{ importYear }}</strong>.</span>
        <button @click="runBulkImport" :disabled="importing" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
          {{ importing ? 'Importing & Posting...' : 'Import & Post Journals' }}
        </button>
      </div>
    </section>

    <div class="bg-white rounded-xl border border-slate-200 shadow-xs p-6 space-y-5">
    <div class="flex items-center justify-between border-b border-slate-200 pb-4">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Double-Entry Journal Entry Grid</h2>
        <p class="text-xs text-slate-500">All posted entries are atomic, idempotent, and DB-immutable.</p>
      </div>
      <div
        :class="
          totalDebit === 0 && totalCredit === 0
            ? 'bg-slate-100 text-slate-600 border-slate-200'
            : isBalanced
              ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
              : 'bg-amber-50 text-amber-700 border-amber-200'
        "
        class="px-3 py-1.5 rounded-lg border text-xs font-semibold tabular-nums"
      >
        Dr {{ totalDebit.toFixed(2) }} / Cr {{ totalCredit.toFixed(2) }} — {{ totalDebit === 0 && totalCredit === 0 ? 'ENTER AMOUNTS' : isBalanced ? 'BALANCED' : 'UNBALANCED' }}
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
  </div>
</template>
