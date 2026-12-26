<script setup lang="ts">
import { ref, onMounted, onBeforeUnmount, watch } from 'vue';
import ApexCharts from 'apexcharts';

const props = defineProps<{
  currency: string;
  incomeStatement: any;
  balanceSheet: any;
}>();

const perfEl = ref<HTMLElement | null>(null);
const posEl = ref<HTMLElement | null>(null);
let perfChart: ApexCharts | null = null;
let posChart: ApexCharts | null = null;

function toNum(v: any): number {
  const n = parseFloat(String(v ?? '0'));
  return Number.isFinite(n) ? n : 0;
}

function renderCharts() {
  const rev = toNum(props.incomeStatement?.total_revenue);
  const exp = toNum(props.incomeStatement?.total_expenses);
  const net = toNum(props.incomeStatement?.net_profit);

  const assets = Math.abs(toNum(props.balanceSheet?.total_assets));
  const liab = Math.abs(toNum(props.balanceSheet?.total_liabilities));
  const eq = Math.abs(toNum(props.balanceSheet?.total_equity));

  if (perfEl.value) {
    const perfOptions: ApexCharts.ApexOptions = {
      chart: { type: 'bar', height: 260, toolbar: { show: false }, fontFamily: 'inherit' },
      series: [{ name: `Amount (${props.currency})`, data: [rev, exp, net] }],
      xaxis: { categories: ['Revenue', 'Expenses', 'Net Profit'] },
      colors: ['#059669', '#f59e0b', '#0f172a'],
      plotOptions: { bar: { distributed: true, borderRadius: 6, columnWidth: '48%' } },
      legend: { show: false },
      dataLabels: { enabled: false },
      grid: { borderColor: '#e2e8f0', strokeDashArray: 4 },
      yaxis: {
        labels: {
          formatter: (val: number) => `${props.currency} ${val.toLocaleString(undefined, { maximumFractionDigits: 0 })}`,
        },
      },
    };
    if (perfChart) {
      perfChart.updateOptions(perfOptions);
    } else {
      perfChart = new ApexCharts(perfEl.value, perfOptions);
      perfChart.render();
    }
  }

  if (posEl.value) {
    const hasData = assets + liab + eq > 0;
    const posOptions: ApexCharts.ApexOptions = {
      chart: { type: 'donut', height: 260, fontFamily: 'inherit' },
      labels: ['Total Assets', 'Total Liabilities', 'Total Equity'],
      series: hasData ? [assets, liab, eq] : [1, 0, 0],
      colors: ['#059669', '#e11d48', '#0284c7'],
      legend: { position: 'bottom', fontSize: '12px' },
      dataLabels: { enabled: hasData },
      plotOptions: {
        pie: {
          donut: {
            size: '65%',
            labels: {
              show: true,
              total: {
                show: true,
                label: hasData ? 'Assets' : 'No Postings',
                formatter: () => (hasData ? `${props.currency} ${assets.toLocaleString()}` : '0.00'),
              },
            },
          },
        },
      },
    };
    if (posChart) {
      posChart.updateOptions(posOptions);
    } else {
      posChart = new ApexCharts(posEl.value, posOptions);
      posChart.render();
    }
  }
}

onMounted(renderCharts);
watch(() => [props.incomeStatement, props.balanceSheet, props.currency], renderCharts, { deep: true });
onBeforeUnmount(() => {
  perfChart?.destroy();
  posChart?.destroy();
});
</script>

<template>
  <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <div class="bg-white rounded-xl border border-slate-200 p-5">
      <div class="flex items-center justify-between mb-3">
        <div>
          <h3 class="text-sm font-semibold text-slate-900">Revenue, Expenses &amp; Net Profit</h3>
          <p class="text-[11px] text-slate-500">Live YTD Income Statement ({{ currency }})</p>
        </div>
        <span class="px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 text-[10px] font-semibold">ApexCharts</span>
      </div>
      <div ref="perfEl"></div>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 p-5">
      <div class="flex items-center justify-between mb-3">
        <div>
          <h3 class="text-sm font-semibold text-slate-900">Balance Sheet Composition</h3>
          <p class="text-[11px] text-slate-500">Assets vs Liabilities vs Equity ({{ currency }})</p>
        </div>
        <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-600 text-[10px] font-semibold">Live Ledger</span>
      </div>
      <div ref="posEl"></div>
    </div>
  </div>
</template>
