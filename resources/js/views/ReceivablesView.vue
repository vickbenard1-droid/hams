<script setup lang="ts">
import { ref, onMounted } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
  accounts: { id: number; code: string; name: string; account_type: string }[];
}>();

const emit = defineEmits<{ (e: 'posted'): void }>();

const customers = ref<any[]>([]);
const invoices = ref<any[]>([]);
const ageing = ref<any>({ current: '0.00', days_1_30: '0.00', days_31_60: '0.00', days_61_90: '0.00', days_90_plus: '0.00', total: '0.00' });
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
    const [custRes, invRes, ageRes] = await Promise.all([
      hamsApi(`/organisations/${props.orgId}/receivables/customers`),
      hamsApi(`/organisations/${props.orgId}/receivables/invoices`),
      hamsApi(`/organisations/${props.orgId}/receivables/ageing`),
    ]);
    customers.value = custRes.data || [];
    invoices.value = invRes.data || [];
    if (ageRes.data) ageing.value = ageRes.data;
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
    await loadCustomers();
    emit('posted');
  } catch (e: any) {
    err.value = e.message;
  }
}

async function recordReceipt(inv: any) {
  const amt = window.prompt(`Enter receipt amount for ${inv.invoice_number} (Balance Due: ${inv.currency_code} ${inv.balance_due}):`, String(inv.balance_due));
  if (!amt) return;
  const bankAcc = props.accounts.find((a) => a.code === '1010') || props.accounts[0];
  err.value = '';
  msg.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/receivables/receipts`, 'POST', {
      customer_id: inv.customer_id,
      bank_gl_account_id: bankAcc?.id,
      receipt_date: new Date().toISOString().slice(0, 10),
      currency_code: inv.currency_code,
      exchange_rate: inv.exchange_rate || '1',
      amount_received: amt,
      allocations: [{ sales_invoice_id: inv.id, allocated_amount: amt }],
    });
    msg.value = `Receipt of ${inv.currency_code} ${amt} recorded against ${inv.invoice_number} (Dr Bank / Cr Receivables).`;
    await loadCustomers();
    emit('posted');
  } catch (e: any) {
    err.value = e.message;
  }
}

async function deliverInvoice(invoiceId: number, channel: 'email' | 'whatsapp') {
  const promptLabel = channel === 'email'
    ? 'Enter recipient email address:'
    : 'Enter recipient WhatsApp number with country code (e.g. 2348012345678):';
  const recipient = window.prompt(promptLabel);
  if (!recipient) return;
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/receivables/invoices/${invoiceId}/deliver`, 'POST', {
      channel,
      recipient,
    });
    if (res.data?.whatsapp_url) {
      window.open(res.data.whatsapp_url, '_blank');
      msg.value = `WhatsApp invoice link opened for ${res.data.recipient}.`;
    } else {
      msg.value = `Invoice ${res.data.invoice_number} sent via ${channel.toUpperCase()} to ${res.data.recipient}.`;
    }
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

    <!-- Receivables Ageing Summary -->
    <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 text-xs">
      <div class="bg-white rounded-xl border border-slate-200 p-3.5"><p class="text-[10px] uppercase text-slate-500">Current</p><p class="mt-1 text-base font-bold tabular-nums">{{ ageing.current }}</p></div>
      <div class="bg-white rounded-xl border border-slate-200 p-3.5"><p class="text-[10px] uppercase text-slate-500">1–30 Days</p><p class="mt-1 text-base font-bold tabular-nums">{{ ageing.days_1_30 }}</p></div>
      <div class="bg-white rounded-xl border border-slate-200 p-3.5"><p class="text-[10px] uppercase text-slate-500">31–60 Days</p><p class="mt-1 text-base font-bold tabular-nums">{{ ageing.days_31_60 }}</p></div>
      <div class="bg-white rounded-xl border border-slate-200 p-3.5"><p class="text-[10px] uppercase text-slate-500">61–90+ Days</p><p class="mt-1 text-base font-bold tabular-nums text-amber-700">{{ (Number(ageing.days_61_90) + Number(ageing.days_90_plus)).toFixed(2) }}</p></div>
      <div class="bg-white rounded-xl border border-emerald-200 p-3.5"><p class="text-[10px] uppercase text-emerald-700">Total Receivable</p><p class="mt-1 text-base font-bold tabular-nums text-emerald-700">{{ ageing.total }}</p></div>
    </div>

    <!-- Posted Invoices & Email/WhatsApp Delivery -->
    <section class="bg-white rounded-xl border border-slate-200 overflow-hidden">
      <div class="p-4 border-b border-slate-200 flex justify-between items-center">
        <h2 class="text-sm font-semibold text-slate-900">Posted Sales Invoices ({{ invoices.length }})</h2>
        <span class="text-[11px] text-slate-500">Deliver directly via Email or WhatsApp</span>
      </div>
      <div v-if="invoices.length === 0" class="p-5 text-xs text-slate-400">No posted invoices yet.</div>
      <div v-else class="overflow-x-auto">
      <table class="w-full min-w-[600px] text-left text-xs">
        <thead class="bg-slate-50 text-slate-500 uppercase">
          <tr>
            <th class="px-4 py-2.5">Invoice #</th>
            <th class="px-4 py-2.5">Customer</th>
            <th class="px-4 py-2.5">Date</th>
            <th class="px-4 py-2.5 text-right">Total</th>
            <th class="px-4 py-2.5 text-right">Deliver</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="inv in invoices" :key="inv.id">
            <td class="px-4 py-2.5 font-mono font-medium">{{ inv.invoice_number }}</td>
            <td class="px-4 py-2.5">{{ inv.customer_name || 'Customer #' + inv.customer_id }}</td>
            <td class="px-4 py-2.5 text-slate-500">{{ inv.invoice_date }}</td>
            <td class="px-4 py-2.5 text-right tabular-nums font-medium">{{ inv.currency_code }} {{ inv.grand_total }}</td>
            <td class="px-4 py-2.5 text-right space-x-1.5">
              <button v-if="Number(inv.balance_due) > 0" @click="recordReceipt(inv)" class="px-2.5 py-1 bg-amber-50 text-amber-800 border border-amber-200 rounded text-[11px] font-semibold cursor-pointer">Receive</button>
              <button @click="deliverInvoice(inv.id, 'email')" class="px-2.5 py-1 bg-slate-900 text-white rounded text-[11px] cursor-pointer">Email</button>
              <button @click="deliverInvoice(inv.id, 'whatsapp')" class="px-2.5 py-1 bg-emerald-600 text-white rounded text-[11px] cursor-pointer">WhatsApp</button>
            </td>
          </tr>
        </tbody>
      </table>
      </div>
    </section>
  </div>
</template>
