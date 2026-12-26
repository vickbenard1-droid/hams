<script setup lang="ts">
import { ref, onMounted, watch } from 'vue';
import { hamsApi } from '../services/api';

const props = defineProps<{
  orgId: number;
}>();

const activeTab = ref<'chat' | 'ocr' | 'keys'>('chat');
const provider = ref<'openai' | 'gemini' | 'deepseek'>('openai');
const configs = ref<any>({
  openai: { model_name: 'gpt-4o-mini', is_active: false, key_configured: false },
  gemini: { model_name: 'gemini-2.0-flash', is_active: false, key_configured: false },
  deepseek: { model_name: 'deepseek-chat', is_active: false, key_configured: false },
});

const keyForms = ref({
  openai: { model_name: 'gpt-4o-mini', api_key: '', is_active: true },
  gemini: { model_name: 'gemini-2.0-flash', api_key: '', is_active: true },
  deepseek: { model_name: 'deepseek-chat', api_key: '', is_active: true },
});

const prompt = ref('');
const chatLoading = ref(false);
const chatHistory = ref<{ role: 'user' | 'assistant'; text: string; meta?: string }[]>([]);

const ocrText = ref('');
const ocrImageBase64 = ref('');
const ocrMimeType = ref('');
const ocrFileName = ref('');
const ocrLoading = ref(false);
const ocrResult = ref<any>(null);

const suggestions = ref<any[]>([]);
const statusMsg = ref('');
const errorMsg = ref('');

async function loadAiState() {
  if (!props.orgId) return;
  errorMsg.value = '';
  try {
    const [cfgRes, sugRes] = await Promise.all([
      hamsApi(`/organisations/${props.orgId}/ai/config`),
      hamsApi(`/organisations/${props.orgId}/ai/suggestions`),
    ]);
    configs.value = cfgRes.data;
    keyForms.value.openai.model_name = cfgRes.data.openai.model_name || 'gpt-4o-mini';
    keyForms.value.openai.is_active = cfgRes.data.openai.is_active;
    keyForms.value.gemini.model_name = cfgRes.data.gemini.model_name || 'gemini-2.0-flash';
    keyForms.value.gemini.is_active = cfgRes.data.gemini.is_active;
    if (cfgRes.data.deepseek) {
      keyForms.value.deepseek.model_name = cfgRes.data.deepseek.model_name || 'deepseek-chat';
      keyForms.value.deepseek.is_active = cfgRes.data.deepseek.is_active;
    }
    suggestions.value = sugRes.data || [];
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

onMounted(loadAiState);
watch(() => props.orgId, loadAiState);

async function saveKey(p: 'openai' | 'gemini' | 'deepseek') {
  errorMsg.value = '';
  statusMsg.value = '';
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/ai/config`, 'POST', {
      provider: p,
      model_name: keyForms.value[p].model_name,
      api_key: keyForms.value[p].api_key || null,
      is_active: keyForms.value[p].is_active,
    });
    configs.value = res.data;
    keyForms.value[p].api_key = '';
    statusMsg.value = res.message;
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}

async function sendChat() {
  if (!prompt.value.trim()) return;
  errorMsg.value = '';
  const q = prompt.value.trim();
  chatHistory.value.push({ role: 'user', text: q });
  prompt.value = '';
  chatLoading.value = true;
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/ai/chat`, 'POST', {
      prompt: q,
      provider: provider.value,
    });
    chatHistory.value.push({
      role: 'assistant',
      text: res.data.answer,
      meta: `${res.data.provider.toUpperCase()} • ${res.data.model} • Advisory Only`,
    });
    await loadAiState();
  } catch (e: any) {
    errorMsg.value = e.message;
  } finally {
    chatLoading.value = false;
  }
}

function handleFileSelect(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;
  ocrFileName.value = file.name;
  ocrMimeType.value = file.type || 'image/jpeg';
  const reader = new FileReader();
  reader.onload = () => {
    const str = String(reader.result || '');
    ocrImageBase64.value = str.includes(',') ? str.split(',')[1] : str;
  };
  reader.readAsDataURL(file);
}

async function runOcr() {
  if (!ocrText.value.trim() && !ocrImageBase64.value) {
    errorMsg.value = 'Upload a receipt/invoice image or paste invoice text first.';
    return;
  }
  errorMsg.value = '';
  ocrLoading.value = true;
  try {
    const res = await hamsApi(`/organisations/${props.orgId}/ai/ocr`, 'POST', {
      raw_text: ocrText.value.trim() || null,
      image_base64: ocrImageBase64.value || null,
      mime_type: ocrMimeType.value || null,
      provider: provider.value,
    });
    ocrResult.value = res.data;
    statusMsg.value = 'Receipt/Invoice extracted into reviewable draft suggestion.';
    await loadAiState();
  } catch (e: any) {
    errorMsg.value = e.message;
  } finally {
    ocrLoading.value = false;
  }
}

async function updateSuggestion(id: number, status: 'accepted_as_draft' | 'dismissed') {
  errorMsg.value = '';
  try {
    await hamsApi(`/organisations/${props.orgId}/ai/suggestions/${id}`, 'PATCH', { status });
    statusMsg.value = `Suggestion #${id} marked as ${status.replaceAll('_', ' ')}.`;
    await loadAiState();
  } catch (e: any) {
    errorMsg.value = e.message;
  }
}
</script>

<template>
  <section class="space-y-6">
    <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-wrap items-center justify-between gap-4">
      <div>
        <h2 class="text-base font-semibold text-slate-900">AI Financial Advisor & Receipt OCR (BYOK)</h2>
        <p class="text-xs text-slate-500 mt-0.5">
          Bring Your Own Key (OpenAI & Google Gemini) • Strictly Advisory — AI never posts journals or approves payments.
        </p>
      </div>
      <div class="flex items-center gap-2">
        <select v-model="provider" class="px-3 py-1.5 border border-slate-300 rounded-lg text-xs font-medium bg-slate-50">
          <option value="openai">OpenAI ({{ configs.openai.key_configured ? 'Ready' : 'Default/No Key' }})</option>
          <option value="gemini">Google Gemini ({{ configs.gemini.key_configured ? 'Ready' : 'Default/No Key' }})</option>
          <option value="deepseek">DeepSeek ({{ configs.deepseek?.key_configured ? 'Ready' : 'Default/No Key' }})</option>
        </select>
        <div class="flex rounded-lg border border-slate-200 overflow-hidden text-xs">
          <button @click="activeTab = 'chat'" :class="activeTab === 'chat' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Advisor Chat</button>
          <button @click="activeTab = 'ocr'" :class="activeTab === 'ocr' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">Receipt / Invoice OCR</button>
          <button @click="activeTab = 'keys'" :class="activeTab === 'keys' ? 'bg-slate-900 text-white' : 'bg-white text-slate-600'" class="px-3 py-1.5 font-medium cursor-pointer">BYOK API Keys</button>
        </div>
      </div>
    </div>

    <div v-if="errorMsg" class="p-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs">{{ errorMsg }}</div>
    <div v-if="statusMsg" class="p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs">{{ statusMsg }}</div>

    <!-- Tab 1: Advisory Chat -->
    <div v-if="activeTab === 'chat'" class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
      <div class="h-72 overflow-y-auto border border-slate-100 rounded-lg p-4 bg-slate-50 space-y-3">
        <div v-if="chatHistory.length === 0" class="text-xs text-slate-400 text-center py-12">
          Ask about your live Trial Balance, Income Statement, Nigerian VAT/WHT treatment, or IFRS classification.
        </div>
        <div v-for="(m, idx) in chatHistory" :key="idx" :class="m.role === 'user' ? 'text-right' : 'text-left'">
          <div :class="m.role === 'user' ? 'bg-emerald-600 text-white inline-block' : 'bg-white border border-slate-200 text-slate-800 inline-block'" class="px-3.5 py-2.5 rounded-xl text-xs max-w-2xl whitespace-pre-wrap text-left">
            {{ m.text }}
            <div v-if="m.meta" class="mt-1.5 text-[10px] text-slate-400 font-medium">{{ m.meta }}</div>
          </div>
        </div>
      </div>
      <form @submit.prevent="sendChat" class="flex gap-2">
        <input v-model="prompt" :disabled="chatLoading" placeholder="e.g. Summarize my current Balance Sheet and highlight any VAT considerations..." class="flex-1 px-3.5 py-2 border border-slate-300 rounded-lg text-xs" />
        <button type="submit" :disabled="chatLoading" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-semibold cursor-pointer">
          {{ chatLoading ? 'Analyzing...' : 'Ask Advisor' }}
        </button>
      </form>
    </div>

    <!-- Tab 2: Receipt / Invoice OCR -->
    <div v-else-if="activeTab === 'ocr'" class="grid grid-cols-1 md:grid-cols-2 gap-6">
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
        <h3 class="text-sm font-semibold text-slate-900">Upload Receipt / Invoice or Paste Text</h3>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Receipt / Invoice Image (PNG, JPG, WEBP)</label>
          <input type="file" accept="image/*" @change="handleFileSelect" class="text-xs text-slate-600" />
          <p v-if="ocrFileName" class="text-[11px] text-emerald-700 mt-1">Loaded: {{ ocrFileName }}</p>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Or Paste Raw Invoice / Receipt Text</label>
          <textarea v-model="ocrText" rows="5" placeholder="Vendor: ABC Logistics Ltd&#10;Invoice #: INV-2026-042&#10;Subtotal: 100,000.00 NGN&#10;VAT (7.5%): 7,500.00 NGN&#10;Total: 107,500.00 NGN" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs font-mono"></textarea>
        </div>
        <button @click="runOcr" :disabled="ocrLoading" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white rounded-lg text-xs font-semibold cursor-pointer">
          {{ ocrLoading ? 'Extracting Structured Data...' : 'Extract Invoice / Receipt Data' }}
        </button>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <h3 class="text-sm font-semibold text-slate-900">Extracted Draft Output</h3>
        <pre v-if="ocrResult" class="p-3 bg-slate-950 text-emerald-300 rounded-lg text-[11px] overflow-x-auto">{{ JSON.stringify(ocrResult.extracted, null, 2) }}</pre>
        <p v-else class="text-xs text-slate-400">Extracted fields (vendor, invoice #, date, VAT, total, suggested GL code) will appear here for accountant review.</p>
      </div>
    </div>

    <!-- Tab 3: BYOK Keys -->
    <div v-else-if="activeTab === 'keys'" class="grid grid-cols-1 md:grid-cols-3 gap-6">
      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <div class="flex justify-between items-center">
          <h3 class="text-sm font-semibold text-slate-900">OpenAI (BYOK)</h3>
          <span :class="configs.openai.key_configured ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-500 border-slate-200'" class="px-2 py-0.5 rounded-full text-[11px] border">
            {{ configs.openai.key_configured ? 'Encrypted Key Saved' : 'Not Configured' }}
          </span>
        </div>
        <input v-model="keyForms.openai.model_name" placeholder="Model (e.g. gpt-4o-mini)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="keyForms.openai.api_key" type="password" placeholder="sk-... (leave blank to keep existing key)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <button @click="saveKey('openai')" class="px-4 py-2 bg-emerald-600 text-white rounded-lg text-xs font-semibold cursor-pointer">Save OpenAI Key</button>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <div class="flex justify-between items-center">
          <h3 class="text-sm font-semibold text-slate-900">Google Gemini (BYOK)</h3>
          <span :class="configs.gemini.key_configured ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-500 border-slate-200'" class="px-2 py-0.5 rounded-full text-[11px] border">
            {{ configs.gemini.key_configured ? 'Encrypted Key Saved' : 'Not Configured' }}
          </span>
        </div>
        <input v-model="keyForms.gemini.model_name" placeholder="Model (e.g. gemini-2.0-flash)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="keyForms.gemini.api_key" type="password" placeholder="AIza... (leave blank to keep existing key)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <button @click="saveKey('gemini')" class="px-4 py-2 bg-emerald-600 text-white rounded-lg text-xs font-semibold cursor-pointer">Save Gemini Key</button>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 p-5 space-y-3">
        <div class="flex justify-between items-center">
          <h3 class="text-sm font-semibold text-slate-900">DeepSeek (BYOK)</h3>
          <span :class="configs.deepseek?.key_configured ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-slate-100 text-slate-500 border-slate-200'" class="px-2 py-0.5 rounded-full text-[11px] border">
            {{ configs.deepseek?.key_configured ? 'Encrypted Key Saved' : 'Not Configured' }}
          </span>
        </div>
        <input v-model="keyForms.deepseek.model_name" placeholder="Model (e.g. deepseek-chat)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <input v-model="keyForms.deepseek.api_key" type="password" placeholder="sk-... (leave blank to keep existing key)" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-xs" />
        <button @click="saveKey('deepseek')" class="px-4 py-2 bg-emerald-600 text-white rounded-lg text-xs font-semibold cursor-pointer">Save DeepSeek Key</button>
      </div>
    </div>

    <!-- Suggestion Audit Log -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
      <div class="px-5 py-3 border-b border-slate-200 flex justify-between items-center">
        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-600">Recent AI Suggestions & OCR Drafts</h3>
        <span class="text-[11px] text-slate-400">{{ suggestions.length }} records</span>
      </div>
      <div v-if="suggestions.length === 0" class="p-5 text-xs text-slate-400">No AI suggestions generated yet.</div>
      <div v-else class="divide-y divide-slate-100">
        <div v-for="s in suggestions" :key="s.id" class="p-4 flex flex-wrap items-center justify-between gap-3 text-xs">
          <div>
            <span class="px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-mono text-[10px] mr-2">{{ s.suggestion_type }}</span>
            <span class="font-medium text-slate-800">
              {{ s.payload?.question || s.payload?.extracted?.vendor_name || 'AI Suggestion #' + s.id }}
            </span>
            <span class="ml-2 text-[11px] text-slate-400">({{ s.status }})</span>
          </div>
          <div v-if="s.status === 'pending'" class="flex gap-2">
            <button @click="updateSuggestion(s.id, 'accepted_as_draft')" class="px-2.5 py-1 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded text-[11px] cursor-pointer">Accept as Draft</button>
            <button @click="updateSuggestion(s.id, 'dismissed')" class="px-2.5 py-1 bg-slate-50 text-slate-600 border border-slate-200 rounded text-[11px] cursor-pointer">Dismiss</button>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
