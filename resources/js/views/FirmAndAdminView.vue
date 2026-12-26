<script setup lang="ts">
defineProps<{
  mode: 'firm' | 'superadmin';
  userEmail: string;
  deploymentMode: string;
}>();

const plans = [
  { code: 'starter', name: 'Starter Business', price: '₦25,000 / mo', limits: '1 Org • 3 Users • Core Accounting & AR/AP' },
  { code: 'professional', name: 'Professional & Accounting Firms', price: '₦75,000 / mo', limits: '10 Orgs • Multi-Client Delegation • Inventory & Payroll' },
  { code: 'enterprise', name: 'Enterprise Multi-Company', price: '₦250,000 / mo', limits: 'Unlimited Orgs • IFRS 10/11/28 Consolidation • Dedicated DB Tier' },
];
</script>

<template>
  <!-- Accounting Firm & Cross-Tenant Delegation Portal -->
  <section v-if="mode === 'firm'" class="bg-white rounded-xl border border-slate-200 p-6 space-y-5">
    <div class="flex items-center justify-between border-b border-slate-200 pb-3">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Accounting Firm & Cross-Tenant Client Delegation Portal</h2>
        <p class="text-xs text-slate-500">Client-consented, time-bound, instantly revocable access across independent tenants (`hams_client_delegations`).</p>
      </div>
      <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-xs font-medium">Zero Implicit Access</span>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200 space-y-1">
        <p class="font-semibold text-slate-900">1. Engagement & Consent</p>
        <p class="text-slate-500">Client owner explicitly approves module scope, expiry date, and posting/payment approval limits.</p>
      </div>
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200 space-y-1">
        <p class="font-semibold text-slate-900">2. Staff Assignments</p>
        <p class="text-slate-500">Assign Partners, Managers, Associates, and Read-Only Auditors per client organisation.</p>
      </div>
      <div class="p-4 rounded-lg bg-slate-50 border border-slate-200 space-y-1">
        <p class="font-semibold text-slate-900">3. Instant Revocation & Audit</p>
        <p class="text-slate-500">Every workspace switch logs to `hams_client_access_logs`; revocation returns HTTP 403 immediately.</p>
      </div>
    </div>
  </section>

  <!-- Super Administrator Console -->
  <section v-else class="space-y-6">
    <div class="bg-slate-900 text-white rounded-xl p-6 flex flex-wrap items-center justify-between gap-4">
      <div>
        <h2 class="text-base font-semibold">HAMS Super Administrator Console</h2>
        <p class="text-xs text-slate-400">Signed in as {{ userEmail }} • Operating Mode: {{ deploymentMode.toUpperCase() }}</p>
      </div>
      <span class="px-3 py-1 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 text-xs font-medium">
        DB Prefix Isolation: hams_
      </span>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 p-6 space-y-4">
      <h3 class="text-sm font-semibold text-slate-900">Commercial SaaS Subscription Tiers (Pre-Seeded)</h3>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div v-for="p in plans" :key="p.code" class="p-4 rounded-xl border border-slate-200 bg-slate-50 space-y-2">
          <div class="text-xs font-semibold uppercase text-emerald-700">{{ p.code }}</div>
          <div class="text-base font-bold text-slate-900">{{ p.name }}</div>
          <div class="text-lg font-bold text-slate-900 tabular-nums">{{ p.price }}</div>
          <div class="text-xs text-slate-500">{{ p.limits }}</div>
        </div>
      </div>
    </div>
  </section>
</template>
