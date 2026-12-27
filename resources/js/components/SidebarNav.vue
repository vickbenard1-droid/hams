<script setup lang="ts">
export type NavKey =
  | 'dashboard'
  | 'coa'
  | 'journals'
  | 'ledger'
  | 'periods'
  | 'reports'
  | 'governance'
  | 'invoices'
  | 'bills'
  | 'banking'
  | 'inventory'
  | 'assets'
  | 'payroll'
  | 'ai'
  | 'subscription'
  | 'team'
  | 'firm'
  | 'admin-overview'
  | 'admin-gateways'
  | 'admin-ai'
  | 'admin-smtp'
  | 'admin-branding'
  | 'admin-plans';

defineProps<{
  active: NavKey;
  isSuperAdmin: boolean;
  mobileOpen?: boolean;
}>();

const emit = defineEmits<{
  (e: 'select', key: NavKey): void;
  (e: 'close'): void;
}>();

const groups: { title: string; superAdminOnly?: boolean; items: { key: NavKey; label: string; phase?: string }[] }[] = [
  {
    title: 'Core Accounting',
    items: [
      { key: 'dashboard', label: 'Executive Dashboard' },
      { key: 'coa', label: 'Chart of Accounts' },
      { key: 'journals', label: 'Journal Entry Grid' },
      { key: 'ledger', label: 'General Ledger' },
      { key: 'periods', label: 'Periods, Reversals & FX' },
      { key: 'reports', label: 'Financial Reports' },
      { key: 'governance', label: 'Tax, Budgets & Consolidation' },
    ],
  },
  {
    title: 'Operations',
    items: [
      { key: 'invoices', label: 'Sales & Receivables', phase: 'P2' },
      { key: 'bills', label: 'Purchases & Payables', phase: 'P2' },
      { key: 'banking', label: 'Banking & Reconciliation', phase: 'P3' },
      { key: 'inventory', label: 'Inventory (FIFO)', phase: 'P4' },
      { key: 'assets', label: 'Fixed Assets', phase: 'P4' },
      { key: 'payroll', label: 'Payroll & Tax', phase: 'P4' },
    ],
  },
  {
    title: 'Practice & Platform',
    items: [
      { key: 'ai', label: 'AI Advisor & OCR', phase: 'BYOK' },
      { key: 'subscription', label: 'Subscription & Billing' },
      { key: 'team', label: 'Team, Branches & Audit' },
      { key: 'firm', label: 'Accounting Firm Portal', phase: 'P6' },
    ],
  },
  {
    title: 'Super Admin Console',
    superAdminOnly: true,
    items: [
      { key: 'admin-overview', label: 'Platform Overview & Users' },
      { key: 'admin-gateways', label: 'Payment Gateways' },
      { key: 'admin-ai', label: 'AI Provider Keys' },
      { key: 'admin-smtp', label: 'Email / SMTP Mailer' },
      { key: 'admin-branding', label: 'White-Label Branding' },
      { key: 'admin-plans', label: 'SaaS Plans & Activation' },
    ],
  },
];
</script>

<template>
  <!-- Mobile Backdrop -->
  <div
    v-if="mobileOpen"
    @click="emit('close')"
    class="fixed inset-0 z-40 bg-slate-950/60 backdrop-blur-xs lg:hidden"
  ></div>

  <aside
    :class="mobileOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'"
    class="fixed inset-y-0 left-0 z-50 w-64 shrink-0 bg-slate-900 text-slate-300 flex flex-col min-h-screen border-r border-slate-800 transition-transform duration-200 ease-out lg:static lg:z-auto"
  >
    <div class="px-5 py-4 border-b border-slate-800 flex items-center justify-between gap-3">
      <div class="flex items-center gap-3">
        <img src="/hams-logo.svg" alt="HAMS" class="w-8 h-8 rounded-lg object-contain shrink-0" />
        <div>
          <div class="text-sm font-semibold text-white tracking-tight">HAMS Enterprise</div>
          <div class="text-[11px] text-slate-400">Double-Entry Platform</div>
        </div>
      </div>
      <button @click="emit('close')" class="lg:hidden text-slate-400 hover:text-white text-lg leading-none px-1 cursor-pointer" aria-label="Close menu">&times;</button>
    </div>

    <nav class="flex-1 overflow-y-auto px-3 py-4 space-y-6">
      <div v-for="g in groups" :key="g.title" v-show="!g.superAdminOnly || isSuperAdmin">
        <div class="px-3 mb-2 text-[10px] font-semibold uppercase tracking-wider text-slate-500">
          {{ g.title }}
        </div>
        <div class="space-y-1">
          <button
            v-for="item in g.items"
            :key="item.key"
            @click="emit('select', item.key); emit('close')"
            :class="
              active === item.key
                ? 'bg-emerald-600/20 text-emerald-300 border-emerald-500/40'
                : 'text-slate-300 hover:bg-slate-800 border-transparent'
            "
            class="w-full flex items-center justify-between px-3 py-2 rounded-lg text-xs font-medium border transition cursor-pointer"
          >
            <span>{{ item.label }}</span>
            <span v-if="item.phase" class="text-[10px] px-1.5 py-0.5 rounded bg-slate-800 text-slate-400">
              {{ item.phase }}
            </span>
          </button>
        </div>
      </div>
    </nav>
  </aside>
</template>
