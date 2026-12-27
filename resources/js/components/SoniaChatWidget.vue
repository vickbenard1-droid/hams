<script setup lang="ts">
import { ref, nextTick } from 'vue';
import { hamsApi } from '../services/api';

const isOpen = ref(false);
const input = ref('');
const loading = ref(false);
const scrollEl = ref<HTMLElement | null>(null);

const messages = ref<{ role: 'sonia' | 'user'; text: string }[]>([
  {
    role: 'sonia',
    text: "Hi! I'm Sonia, your HAMS navigation guide. Ask me how to find any screen, create an organisation, post journals, send invoices, export PDFs, or subscribe!",
  },
]);

const quickPrompts = [
  'How does the Accounting Firm Portal work?',
  'How do I create an invoice?',
  'How do I subscribe?',
  'Where do I export PDF reports?',
];

async function scrollToBottom() {
  await nextTick();
  if (scrollEl.value) {
    scrollEl.value.scrollTop = scrollEl.value.scrollHeight;
  }
}

async function askSonia(question?: string) {
  const q = (question ?? input.value).trim();
  if (!q || loading.value) return;
  input.value = '';
  messages.value.push({ role: 'user', text: q });
  await scrollToBottom();
  loading.value = true;
  try {
    const res = await hamsApi('/assistant/sonia', 'POST', { question: q });
    messages.value.push({
      role: 'sonia',
      text: res?.data?.answer || 'I can help you navigate HAMS. Try asking about Invoices, Journals, Reports, or Subscription.',
    });
  } catch {
    messages.value.push({
      role: 'sonia',
      text: 'I could not reach the server right now. Check your connection and try again!',
    });
  } finally {
    loading.value = false;
    await scrollToBottom();
  }
}
</script>

<template>
  <div class="fixed bottom-5 right-5 z-50 flex flex-col items-end">
    <!-- Chat Window -->
    <div
      v-if="isOpen"
      class="mb-3 w-80 sm:w-96 bg-white rounded-2xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col"
    >
      <!-- Header -->
      <div class="bg-slate-900 text-white px-4 py-3 flex items-center justify-between">
        <div class="flex items-center gap-2.5">
          <div class="w-8 h-8 rounded-full bg-emerald-600 flex items-center justify-center font-bold text-sm">S</div>
          <div>
            <div class="text-sm font-semibold leading-tight flex items-center gap-1.5">
              <span>Sonia</span>
              <span class="w-2 h-2 rounded-full bg-emerald-400 inline-block"></span>
            </div>
            <div class="text-[11px] text-slate-400">HAMS Navigation Assistant</div>
          </div>
        </div>
        <button @click="isOpen = false" class="text-slate-400 hover:text-white text-lg leading-none px-1 cursor-pointer" aria-label="Close Sonia">&times;</button>
      </div>

      <!-- Messages -->
      <div ref="scrollEl" class="h-72 overflow-y-auto p-3.5 space-y-2.5 bg-slate-50">
        <div v-for="(m, idx) in messages" :key="idx" :class="m.role === 'user' ? 'flex justify-end' : 'flex justify-start'">
          <div
            :class="
              m.role === 'user'
                ? 'bg-emerald-600 text-white rounded-2xl rounded-br-sm'
                : 'bg-white border border-slate-200 text-slate-800 rounded-2xl rounded-bl-sm'
            "
            class="px-3 py-2 text-xs max-w-[85%] whitespace-pre-line leading-relaxed"
          >
            {{ m.text }}
          </div>
        </div>
        <div v-if="loading" class="text-[11px] text-slate-400 italic">Sonia is typing...</div>
      </div>

      <!-- Quick Suggestions -->
      <div class="px-3 py-2 bg-white border-t border-slate-100 flex flex-wrap gap-1.5">
        <button
          v-for="qp in quickPrompts"
          :key="qp"
          @click="askSonia(qp)"
          class="px-2 py-1 rounded-full bg-slate-100 hover:bg-emerald-50 hover:text-emerald-700 text-[10px] text-slate-600 cursor-pointer transition"
        >
          {{ qp }}
        </button>
      </div>

      <!-- Input -->
      <form @submit.prevent="askSonia()" class="p-2.5 bg-white border-t border-slate-200 flex gap-2">
        <input
          v-model="input"
          :disabled="loading"
          placeholder="Ask Sonia how to use the app..."
          class="flex-1 px-3 py-2 border border-slate-300 rounded-lg text-xs"
        />
        <button
          type="submit"
          :disabled="loading || !input.trim()"
          class="px-3.5 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white rounded-lg text-xs font-semibold cursor-pointer"
        >
          Send
        </button>
      </form>
    </div>

    <!-- Floating Launcher Button -->
    <button
      @click="isOpen = !isOpen"
      class="flex items-center gap-2 px-4 py-3 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white shadow-lg shadow-emerald-900/20 text-xs font-semibold cursor-pointer transition"
      aria-label="Open Sonia navigation assistant"
    >
      <span class="w-6 h-6 rounded-full bg-white/20 flex items-center justify-center font-bold">S</span>
      <span>{{ isOpen ? 'Close Sonia' : 'Ask Sonia' }}</span>
    </button>
  </div>
</template>
