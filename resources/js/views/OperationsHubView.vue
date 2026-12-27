<script setup lang="ts">
import { ref, onMounted, watch } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
  mode: 'inventory' | 'assets' | 'payroll';
}>();

const products = ref<any[]>([]);
const assets = ref<any[]>([]);
const employees = ref<any[]>([]);
const msg = ref('');
const err = ref('');

const prodForm = ref({ sku: '', name: '', product_type: 'inventory', weighted_avg_cost: '' });
const assetForm = ref({ asset_code: '', name: '', acquisition_date: new Date().toISOString().slice(0, 10), acquisition_cost: '', useful_life_months: 60, depreciation_method: 'straight_line' });
const empForm = ref({ employee_code: '', first_name: '', last_name: '', email: '', monthly_gross: '' });

async function loadData() {
  if (!props.orgId) return;
  err.value = '';
  try {
    if (props.mode === 'inventory') {
      const res = await hamsApi(`/organisations/${props.orgId}/operations/inventory`);
      products.value = res.data?.products || [];
    } else if (props.mode === 'assets') {
      const res = await hamsApi(`/organisations/${props.orgId}/operations/assets`);
      assets.value = res.data?.assets || [];
    } else {
      const res = await hamsApi(`/organisations/${props.orgId}/operations/payroll`);
      employees.value = res.data?.employees || [];
    }
  } catch (e: any) {
    err.value = e.message;
  }
}

onMounted(loadData);
watch(() => [props.orgId, props.mode], loadData);

async function addProduct() {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/operations/inventory/products`, 'POST', prodForm.value);
    msg.value = res.message;
    prodForm.value.sku = '';
    prodForm.value.name = '';
    prodForm.value.weighted_avg_cost = '';
    await loadData();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function addAsset() {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/operations/assets`, 'POST', assetForm.value);
    msg.value = res.message;
    assetForm.value.asset_code = '';
    assetForm.value.name = '';
    assetForm.value.acquisition_cost = '';
    await loadData();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function addEmployee() {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/operations/payroll/employees`, 'POST', empForm.value);
    msg.value = res.message;
    empForm.value.employee_code = '';
    empForm.value.first_name = '';
    empForm.value.last_name = '';
    empForm.value.email = '';
    empForm.value.monthly_gross = '';
    await loadData();
  } catch (e: any) {
    err.value = e.message;
  }
}
</script>

<template>
  <section class="space-y-6">
    <div v-if="err" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ err }}</div>
    <div v-if="msg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ msg }}</div>

    <!-- 1. Inventory (FIFO) -->
    <template v-if="mode === 'inventory'">
      <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
        <h2 class="text-base font-semibold text-slate-900">Inventory Register (FIFO &amp; Weighted Average)</h2>
        <div class="grid grid-cols-1 sm:grid-cols-5 gap-3">
          <input v-model="prodForm.sku" placeholder="SKU (e.g. SKU-001)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
          <input v-model="prodForm.name" placeholder="Product Name" class="px-3 py-2 border border-slate-300 rounded-lg text-xs sm:col-span-2" />
          <input v-model="prodForm.weighted_avg_cost" type="number" step="0.01" placeholder="Unit Cost" class="px-3 py-2 border border-slate-300 rounded-lg text-xs tabular-nums" />
          <button @click="addProduct" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Add Product</button>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Products ({{ products.length }})</div>
        <div v-if="products.length === 0" class="p-5 text-xs text-slate-400">No inventory products added yet.</div>
        <div v-else class="overflow-x-auto">
          <table class="w-full min-w-[540px] text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase"><tr><th class="px-4 py-2.5">SKU</th><th class="px-4 py-2.5">Product</th><th class="px-4 py-2.5">Type</th><th class="px-4 py-2.5 text-right">Avg Cost</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="p in products" :key="p.id">
                <td class="px-4 py-2.5 font-mono font-semibold">{{ p.sku }}</td>
                <td class="px-4 py-2.5">{{ p.name }}</td>
                <td class="px-4 py-2.5 capitalize">{{ p.product_type }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums">{{ p.weighted_avg_cost }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <!-- 2. Fixed Assets (IAS 16) -->
    <template v-else-if="mode === 'assets'">
      <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
        <h2 class="text-base font-semibold text-slate-900">Fixed Assets Register (IAS 16)</h2>
        <div class="grid grid-cols-1 sm:grid-cols-6 gap-3">
          <input v-model="assetForm.asset_code" placeholder="Code (FA-001)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
          <input v-model="assetForm.name" placeholder="Asset Name (e.g. Delivery Van)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs sm:col-span-2" />
          <input v-model="assetForm.acquisition_date" type="date" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <input v-model="assetForm.acquisition_cost" type="number" step="0.01" placeholder="Cost" class="px-3 py-2 border border-slate-300 rounded-lg text-xs tabular-nums" />
          <button @click="addAsset" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Add Asset</button>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Registered Fixed Assets ({{ assets.length }})</div>
        <div v-if="assets.length === 0" class="p-5 text-xs text-slate-400">No fixed assets registered yet.</div>
        <div v-else class="overflow-x-auto">
          <table class="w-full min-w-[600px] text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase"><tr><th class="px-4 py-2.5">Code</th><th class="px-4 py-2.5">Asset</th><th class="px-4 py-2.5">Acquired</th><th class="px-4 py-2.5 text-right">Cost</th><th class="px-4 py-2.5 text-right">Accum Dep</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="a in assets" :key="a.id">
                <td class="px-4 py-2.5 font-mono font-semibold">{{ a.asset_code }}</td>
                <td class="px-4 py-2.5">{{ a.name }}</td>
                <td class="px-4 py-2.5 text-slate-500">{{ a.acquisition_date }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums">{{ a.acquisition_cost }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums">{{ a.accumulated_depreciation }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <!-- 3. Payroll & Statutory Deductions -->
    <template v-else>
      <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
        <h2 class="text-base font-semibold text-slate-900">Payroll &amp; Employee Directory (PAYE / Pension)</h2>
        <div class="grid grid-cols-1 sm:grid-cols-6 gap-3">
          <input v-model="empForm.employee_code" placeholder="EMP-001" class="px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
          <input v-model="empForm.first_name" placeholder="First Name" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <input v-model="empForm.last_name" placeholder="Last Name" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <input v-model="empForm.email" type="email" placeholder="Work Email" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <input v-model="empForm.monthly_gross" type="number" step="0.01" placeholder="Monthly Gross" class="px-3 py-2 border border-slate-300 rounded-lg text-xs tabular-nums" />
          <button @click="addEmployee" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Add Employee</button>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Active Employees ({{ employees.length }})</div>
        <div v-if="employees.length === 0" class="p-5 text-xs text-slate-400">No employees added yet.</div>
        <div v-else class="overflow-x-auto">
          <table class="w-full min-w-[600px] text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase"><tr><th class="px-4 py-2.5">Code</th><th class="px-4 py-2.5">Name</th><th class="px-4 py-2.5">Email</th><th class="px-4 py-2.5 text-right">Monthly Gross</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="e in employees" :key="e.id">
                <td class="px-4 py-2.5 font-mono font-semibold">{{ e.employee_code }}</td>
                <td class="px-4 py-2.5">{{ e.first_name }} {{ e.last_name }}</td>
                <td class="px-4 py-2.5 text-slate-500">{{ e.email }}</td>
                <td class="px-4 py-2.5 text-right tabular-nums font-medium">{{ e.monthly_gross }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>
  </section>
</template>
