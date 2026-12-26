<script setup lang="ts">
import { ref, computed } from 'vue';

defineProps<{
  mode: 'inventory' | 'assets' | 'payroll';
}>();

// Interactive Payroll Estimator (NTA 2025 6-band + 8%/10% CPS — Configurable)
const monthlyGross = ref(1000000);
const annualRent = ref(1500000);

const empPension = computed(() => monthlyGross.value * 0.08);
const emprPension = computed(() => monthlyGross.value * 0.10);
const annualChargeable = computed(() => {
  const annualGross = monthlyGross.value * 12;
  const annualPen = empPension.value * 12;
  const rentRelief = Math.min(annualRent.value * 0.2, 500000);
  return Math.max(0, annualGross - annualPen - rentRelief);
});
const monthlyPaye = computed(() => {
  let rem = annualChargeable.value;
  const bands: [number, number][] = [
    [800000, 0],
    [2200000, 0.15],
    [9000000, 0.18],
    [13000000, 0.21],
    [25000000, 0.23],
    [Infinity, 0.25],
  ];
  let annualTax = 0;
  for (const [cap, rate] of bands) {
    const slice = Math.min(rem, cap);
    annualTax += slice * rate;
    rem -= slice;
    if (rem <= 0) break;
  }
  return annualTax / 12;
});
const netPay = computed(() => monthlyGross.value - empPension.value - monthlyPaye.value);

// Interactive Straight-Line Depreciation Schedule Preview
const assetCost = ref(2000000);
const residualVal = ref(0);
const lifeMonths = ref(60);
const monthlyDep = computed(() => Math.max(0, assetCost.value - residualVal.value) / Math.max(1, lifeMonths.value));
</script>

<template>
  <!-- Inventory FIFO -->
  <section v-if="mode === 'inventory'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
    <div class="flex items-center justify-between border-b border-slate-200 pb-3">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Inventory Management (Perpetual FIFO & Weighted Average)</h2>
        <p class="text-xs text-slate-500">Every GRN creates an immutable FIFO cost layer; sales deplete oldest layers & post exact COGS to GL 5000.</p>
      </div>
      <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-xs font-medium">GL 1200 Parity Active</span>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200">
        <p class="text-slate-500 uppercase">Valuation Method</p>
        <p class="mt-1 text-base font-semibold text-slate-900">FIFO Cost Layers</p>
        <p class="mt-1 text-emerald-600">Table: hams_inventory_cost_layers</p>
      </div>
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200">
        <p class="text-slate-500 uppercase">GRNI Clearing</p>
        <p class="mt-1 text-base font-semibold text-slate-900">GL 2050</p>
        <p class="mt-1 text-slate-500">Auto-clears on Supplier Bill match</p>
      </div>
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200">
        <p class="text-slate-500 uppercase">COGS Recognition</p>
        <p class="mt-1 text-base font-semibold text-slate-900">GL 5000</p>
        <p class="mt-1 text-slate-500">Multi-leg via journal_source_links</p>
      </div>
    </div>
  </section>

  <!-- Fixed Assets -->
  <section v-else-if="mode === 'assets'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
    <div class="flex items-center justify-between border-b border-slate-200 pb-3">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Fixed Assets (IAS 16 Accounting vs Tax Capital Allowances)</h2>
        <p class="text-xs text-slate-500">Accounting depreciation posts to GL 6300 / 1590; tax capital allowances remain isolated in hams_tax_capital_allowance_schedules.</p>
      </div>
      <span class="px-2.5 py-1 rounded-full bg-teal-50 text-teal-700 border border-teal-200 text-xs font-medium">IAS 16 Compliant</span>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
      <div>
        <label class="block text-xs text-slate-600 mb-1">Acquisition Cost (₦)</label>
        <input v-model.number="assetCost" type="number" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs tabular-nums" />
      </div>
      <div>
        <label class="block text-xs text-slate-600 mb-1">Residual Value (₦)</label>
        <input v-model.number="residualVal" type="number" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs tabular-nums" />
      </div>
      <div>
        <label class="block text-xs text-slate-600 mb-1">Useful Life (Months)</label>
        <input v-model.number="lifeMonths" type="number" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs tabular-nums" />
      </div>
      <div class="p-3 rounded-lg bg-emerald-50 border border-emerald-200">
        <p class="text-[11px] text-emerald-700 uppercase font-medium">Monthly Depreciation</p>
        <p class="mt-1 text-lg font-bold text-emerald-900 tabular-nums">₦{{ monthlyDep.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</p>
      </div>
    </div>
  </section>

  <!-- Payroll & Tax -->
  <section v-else class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
    <div class="flex items-center justify-between border-b border-slate-200 pb-3">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Payroll & Statutory Tax Engine (Nigeria NTA 2025 + CPS)</h2>
        <p class="text-xs text-slate-500">Configurable 6-band PAYE (first ₦800k @ 0%), Rent Relief (20% up to ₦500k), 8% Employee / 10% Employer Pension.</p>
      </div>
      <span class="px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200 text-xs font-medium">Pending CITN Sign-Off</span>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
      <div>
        <label class="block text-xs text-slate-600 mb-1">Monthly Gross Emolument (₦)</label>
        <input v-model.number="monthlyGross" type="number" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm tabular-nums" />
      </div>
      <div>
        <label class="block text-xs text-slate-600 mb-1">Declared Annual Rent for Relief (₦)</label>
        <input v-model.number="annualRent" type="number" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm tabular-nums" />
      </div>
    </div>
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 text-xs tabular-nums">
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200">
        <p class="text-slate-500">Employee Pension (8%)</p>
        <p class="mt-1 text-base font-bold">₦{{ empPension.toLocaleString(undefined, { maximumFractionDigits: 2 }) }}</p>
      </div>
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200">
        <p class="text-slate-500">Employer Pension (10%)</p>
        <p class="mt-1 text-base font-bold">₦{{ emprPension.toLocaleString(undefined, { maximumFractionDigits: 2 }) }}</p>
      </div>
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200">
        <p class="text-slate-500">Monthly PAYE Tax</p>
        <p class="mt-1 text-base font-bold text-amber-700">₦{{ monthlyPaye.toLocaleString(undefined, { maximumFractionDigits: 2 }) }}</p>
      </div>
      <div class="p-4 rounded-lg bg-emerald-50 border border-emerald-200">
        <p class="text-emerald-700">Net Employee Pay</p>
        <p class="mt-1 text-base font-bold text-emerald-900">₦{{ netPay.toLocaleString(undefined, { maximumFractionDigits: 2 }) }}</p>
      </div>
    </div>
  </section>
</template>
