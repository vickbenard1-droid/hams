<script setup lang="ts">
import { ref, onMounted, watch } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
}>();

const activeTab = ref<'team' | 'branches' | 'audit'>('team');
const members = ref<any[]>([]);
const roles = ref<any[]>([]);
const branches = ref<any[]>([]);
const auditLogs = ref<any[]>([]);
const msg = ref('');
const err = ref('');

const memberForm = ref({ email: '', role_id: '' as number | '' });
const branchForm = ref({ code: '', name: '', is_head_office: false });

async function loadAll() {
  if (!props.orgId) return;
  err.value = '';
  try {
    const [teamRes, brRes, audRes] = await Promise.all([
      hamsApi(`/organisations/${props.orgId}/team`),
      hamsApi(`/organisations/${props.orgId}/branches`),
      hamsApi(`/organisations/${props.orgId}/audit-logs`),
    ]);
    members.value = teamRes.data?.members || [];
    roles.value = teamRes.data?.roles || [];
    if (roles.value.length > 0 && !memberForm.value.role_id) memberForm.value.role_id = roles.value[0].id;
    branches.value = brRes.data || [];
    auditLogs.value = audRes.data || [];
  } catch (e: any) {
    err.value = e.message;
  }
}

onMounted(loadAll);
watch(() => props.orgId, loadAll);

async function addMember() {
  err.value = '';
  msg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/team`, 'POST', {
      email: memberForm.value.email,
      role_id: Number(memberForm.value.role_id),
    });
    msg.value = res.message;
    memberForm.value.email = '';
    await loadAll();
  } catch (e: any) {
    err.value = e.message;
  }
}

async function addBranch() {
  err.value = '';
  msg.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/branches`, 'POST', branchForm.value);
    msg.value = `Branch ${branchForm.value.name} created.`;
    branchForm.value.code = '';
    branchForm.value.name = '';
    await loadAll();
  } catch (e: any) {
    err.value = e.message;
  }
}
</script>

<template>
  <section class="space-y-6">
    <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-wrap items-center justify-between gap-4">
      <div>
        <h2 class="text-base font-semibold text-slate-900">Team, Branches &amp; Immutable Audit Trail</h2>
        <p class="text-xs text-slate-500">Manage organisation staff (19 RBAC roles), multi-branch offices, and hash-chained audit logs.</p>
      </div>
      <div class="flex rounded-lg border border-slate-200 overflow-hidden text-xs">
        <button @click="activeTab = 'team'" :class="activeTab === 'team' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Team &amp; Roles</button>
        <button @click="activeTab = 'branches'" :class="activeTab === 'branches' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Branches</button>
        <button @click="activeTab = 'audit'" :class="activeTab === 'audit' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Audit Trail</button>
      </div>
    </div>

    <div v-if="err" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ err }}</div>
    <div v-if="msg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ msg }}</div>

    <!-- Tab 1: Team & Roles -->
    <div v-if="activeTab === 'team'" class="space-y-5">
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">Assign Staff Member to Organisation</h3>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <input v-model="memberForm.email" type="email" placeholder="Staff Registered Email" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <select v-model="memberForm.role_id" class="px-3 py-2 border border-slate-300 rounded-lg text-xs">
            <option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option>
          </select>
          <button @click="addMember" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Add to Team</button>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Organisation Members ({{ members.length }})</div>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[540px] text-left text-xs">
            <thead class="bg-slate-50 text-slate-500 uppercase"><tr><th class="px-4 py-2.5">Name</th><th class="px-4 py-2.5">Email</th><th class="px-4 py-2.5">RBAC Role</th><th class="px-4 py-2.5 text-right">Status</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="m in members" :key="m.id">
                <td class="px-4 py-2.5 font-medium">{{ m.name }}</td>
                <td class="px-4 py-2.5 text-slate-500">{{ m.email }}</td>
                <td class="px-4 py-2.5 font-mono">{{ m.role_name }}</td>
                <td class="px-4 py-2.5 text-right uppercase text-emerald-700 font-semibold">{{ m.status }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Tab 2: Branches -->
    <div v-else-if="activeTab === 'branches'" class="space-y-5">
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">Create Company Branch</h3>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <input v-model="branchForm.code" placeholder="Code (e.g. HQ-LAG)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono" />
          <input v-model="branchForm.name" placeholder="Branch Name (e.g. Lagos Head Office)" class="px-3 py-2 border border-slate-300 rounded-lg text-xs" />
          <button @click="addBranch" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">+ Add Branch</button>
        </div>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Branches ({{ branches.length }})</div>
        <div v-if="branches.length === 0" class="p-5 text-xs text-slate-400">No branches created yet.</div>
        <div v-else class="divide-y divide-slate-100">
          <div v-for="b in branches" :key="b.id" class="px-5 py-3 flex justify-between text-xs">
            <span class="font-medium">{{ b.name }}</span>
            <span class="font-mono text-slate-500">{{ b.code }}</span>
          </div>
        </div>
      </div>
    </div>

    <!-- Tab 3: Immutable Audit Trail -->
    <div v-else class="bg-white rounded-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-3 border-b border-slate-200 text-xs font-semibold uppercase text-slate-600">Hash-Chained Audit Trail ({{ auditLogs.length }})</div>
      <div v-if="auditLogs.length === 0" class="p-5 text-xs text-slate-400">No audit events recorded yet.</div>
      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[640px] text-left text-xs">
          <thead class="bg-slate-50 text-slate-500 uppercase"><tr><th class="px-4 py-2.5">Event</th><th class="px-4 py-2.5">Entity</th><th class="px-4 py-2.5">Hash (SHA-256)</th><th class="px-4 py-2.5 text-right">Timestamp</th></tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="l in auditLogs" :key="l.id">
              <td class="px-4 py-2.5 font-mono font-semibold">{{ l.event_type }}</td>
              <td class="px-4 py-2.5 text-slate-600">{{ l.entity_type }} #{{ l.entity_id }}</td>
              <td class="px-4 py-2.5 font-mono text-[10px] text-slate-400">{{ String(l.event_hash || '').slice(0, 16) }}…</td>
              <td class="px-4 py-2.5 text-right text-slate-500">{{ l.created_at }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</template>
