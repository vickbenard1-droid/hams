<script setup lang="ts">
import { ref } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
  accounts: { id: number; code: string; name: string; account_type: string }[];
}>();

const emit = defineEmits<{ (e: 'posted'): void }>();

const supForm = ref({ code: '', name: '' });
const billForm = ref({
  supplier_id: '' as number | '',
  supplier_invoice_ref: '',
  bill_date: new Date().toISOString().slice(0, 10),
  subtotal: '',
  tax_total: '0',
  wht_total: '0',
});
const lastSupplierId = ref<number | null>(null);
const msg = ref('');
const err = ref('');

async function createSupplier() {
  err.value = '';
  msg.value = '';
  try {
    const apAcc = props.accounts.find((a) => a.code === '2000');
    const res = await hamsApi(`/organisations/${props.orgId}/payables/suppliers`, 'POST', {
      code: supForm.value.code,
      name: supForm.value.name,
      payable_account_id: apAcc?.id,
    });
    lastSupplierId.value = res.data.id;
    billForm.value.supplier_id = res.data.id;
    msg.value = `Supplier ${res.data.name} (ID #${res.data.id}) created.`;
    supForm.value.code = '';
    supForm.value.name = '';
  } catch (e: any) {
    err.value = e.message;
  }
}

async function postBill() {
  err.value = '';
  msg.value = '';
  try {
    const expAcc = props.accounts.find((a) => a.code === '6100');
    const res = await hamsApi(`/organisations/${props.orgId}/payables/bills`, 'POST', {
      supplier_id: Number(billForm.value.supplier_id),
      supplier_invoice_ref: billForm.value.supplier_invoice_ref || 'SUP-INV-001',
      bill_date: billForm.value.bill_date,
      expense_account_id: expAcc?.id,
      subtotal: billForm.value.subtotal,
      tax_total: billForm.value.tax_total,
      wht_total: billForm.value.wht_total,
    });
    msg.value = `Supplier Bill ${res.data?.bill_number} posted (Net Payable: ${res.data?.net_payable}).`;
    billForm.value.subtotal = '';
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

    <section class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <h2 class="text-base font-semibold text-slate-900">Suppliers</h2>
      <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
        <input v-model="supForm.code" placeholder="Code (e.g. SUP-01)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="supForm.name" placeholder="Supplier Name" class="px-3 py-2 border border-slate-300 rounded-lg text-xs md:col-span-2" />
        <button @click="createSupplier" class="px-4 py-2 bg-slate-900 text-white rounded-lg text-xs font-medium cursor-pointer">+ Add Supplier</button>
      </div>
    </section>

    <section class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <div class="border-b border-slate-200 pb-3">
        <h2 class="text-base font-semibold text-slate-900">Post Supplier Bill (Input VAT + WHT)</h2>
        <p class="text-xs text-slate-500">Posts Dr Expense + Dr Input VAT / Cr WHT Payable + Cr Accounts Payable atomically.</p>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
        <input v-model="billForm.supplier_id" type="number" placeholder="Supplier ID" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="billForm.supplier_invoice_ref" placeholder="Supplier Invoice Ref" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="billForm.bill_date" type="date" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
      </div>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
        <input v-model="billForm.subtotal" type="number" step="0.01" placeholder="Subtotal (Excl. VAT)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs text-right tabular-nums" />
        <input v-model="billForm.tax_total" type="number" step="0.01" placeholder="Input VAT" class="px-3 py-2 border border-slate-300 rounded-lg text-xs text-right tabular-nums" />
        <input v-model="billForm.wht_total" type="number" step="0.01" placeholder="Withholding Tax (WHT)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs text-right tabular-nums" />
      </div>
      <div class="flex justify-end">
        <button @click="postBill" class="px-5 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
          Post Supplier Bill to GL
        </button>
      </div>
    </section>
  </div>
</template>
