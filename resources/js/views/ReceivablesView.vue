<script setup lang="ts">
import { ref, onMounted } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
  accounts: { id: number; code: string; name: string; account_type: string }[];
}>();

const emit = defineEmits<{ (e: 'posted'): void }>();

const customers = ref<any[]>([]);
const custForm = ref({ code: '', name: '', currency_code: 'NGN', receivable_account_id: '' as number | '' });
const invForm = ref({
  customer_id: '' as number | '',
  invoice_date: new Date().toISOString().slice(0, 10),
  currency_code: 'NGN',
  exchange_rate: '1',
  revenue_account_id: '' as number | '',
  description: '',
  quantity: '1',
  unit_price: '',
  tax_amount: '0',
});
const msg = ref('');
const err = ref('');

onMounted(loadCustomers);

async function loadCustomers() {
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/receivables/customers`);
    customers.value = res.data || [];
    const ar = props.accounts.find((a) => a.code === '1100');
    const rev = props.accounts.find((a) => a.code === '4000');
    if (ar && !custForm.value.receivable_account_id) custForm.value.receivable_account_id = ar.id;
    if (rev && !invForm.value.revenue_account_id) invForm.value.revenue_account_id = rev.id;
  } catch (e: any) {
    err.value = e.message;
  }
}

async function createCustomer() {
  err.value = '';
  msg.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/receivables/customers`, 'POST', custForm.value);
    msg.value = `Customer ${custForm.value.name} created.`;
    custForm.value.code = '';
    custForm.value.name = '';
    await loadCustomers();
  } catch (e: any) {
    err.value = e.message;
  }
}

function calcNigeriaVat() {
  const net = parseFloat(invForm.value.quantity || '1') * parseFloat(invForm.value.unit_price || '0');
  invForm.value.tax_amount = (net * 0.075).toFixed(2);
}

async function postInvoice() {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/receivables/invoices`, 'POST', {
      customer_id: Number(invForm.value.customer_id),
      invoice_date: invForm.value.invoice_date,
      currency_code: invForm.value.currency_code,
      exchange_rate: invForm.value.exchange_rate,
      items: [
        {
          revenue_account_id: Number(invForm.value.revenue_account_id),
          description: invForm.value.description || 'Sales Invoice',
          quantity: invForm.value.quantity,
          unit_price: invForm.value.unit_price,
          tax_amount: invForm.value.tax_amount,
        },
      ],
    });
    msg.value = `Sales Invoice ${res.data?.invoice_number} posted to General Ledger.`;
    invForm.value.description = '';
    invForm.value.unit_price = '';
    invForm.value.tax_amount = '0';
    emit('posted');
  } catch (e: any) {
    err.value = e.message;
  }
}
</script>

<template>
  <div class="space-y-6">
    <div v-if="err" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ err }}</div>
    <div v-if="msg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ msg }}</div>

    <!-- Customers Card -->
    <section class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <h2 class="text-base font-semibold text-slate-900">Customers ({{ customers.length }})</h2>
      <div class="grid grid-cols-1 md:grid-cols-5 gap-3">
        <input v-model="custForm.code" placeholder="Code (e.g. CUST-01)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="custForm.name" placeholder="Customer Legal Name" class="px-3 py-2 border border-slate-300 rounded-lg text-xs md:col-span-2" />
        <select v-model="custForm.currency_code" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
          <option value="NGN">NGN</option><option value="USD">USD</option><option value="GBP">GBP</option><option value="EUR">EUR</option>
        </select>
        <button @click="createCustomer" class="px-4 py-2 bg-slate-900 text-white rounded-lg text-xs font-medium cursor-pointer">+ Add Customer</button>
      </div>
    </section>

    <!-- Post Sales Invoice Card -->
    <section class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <div class="flex items-center justify-between border-b border-slate-200 pb-3">
        <div>
          <h2 class="text-base font-semibold text-slate-900">Create & Post Sales Invoice</h2>
          <p class="text-xs text-slate-500">Posts Dr Accounts Receivable / Cr Sales Revenue + Cr Output VAT atomically.</p>
        </div>
        <button @click="calcNigeriaVat" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-xs font-medium text-slate-700 cursor-pointer">
          Auto-Calc 7.5% VAT
        </button>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
        <select v-model="invForm.customer_id" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
          <option value="">Select Customer...</option>
          <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.code }} — {{ c.name }}</option>
        </select>
        <input v-model="invForm.invoice_date" type="date" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <select v-model="invForm.currency_code" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
          <option value="NGN">NGN</option><option value="USD">USD</option><option value="GBP">GBP</option><option value="EUR">EUR</option>
        </select>
        <input v-model="invForm.exchange_rate" type="number" step="0.0001" placeholder="FX Rate" class="px-3 py-2 border border-slate-300 rounded-lg text-xs tabular-nums" />
      </div>

      <div class="grid grid-cols-1 md:grid-cols-5 gap-3">
        <input v-model="invForm.description" placeholder="Line Description" class="px-3 py-2 border border-slate-300 rounded-lg text-xs md:col-span-2" />
        <input v-model="invForm.quantity" type="number" step="0.01" placeholder="Qty" class="px-3 py-2 border border-slate-300 rounded-lg text-xs text-right tabular-nums" />
        <input v-model="invForm.unit_price" type="number" step="0.01" placeholder="Unit Price" class="px-3 py-2 border border-slate-300 rounded-lg text-xs text-right tabular-nums" />
        <input v-model="invForm.tax_amount" type="number" step="0.01" placeholder="VAT Amount" class="px-3 py-2 border border-slate-300 rounded-lg text-xs text-right tabular-nums" />
      </div>

      <div class="flex justify-end">
        <button @click="postInvoice" class="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
          Post Sales Invoice to GL
        </button>
      </div>
    </section>
  </div>
</template>
