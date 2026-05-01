<script setup>
import { ref, onMounted } from 'vue';
import axios from 'axios';

const emit = defineEmits(['parsed']);

const enabled = ref(false);
const checkedStatus = ref(false);
const text = ref('');
const loading = ref(false);
const error = ref(null);
const ambiguities = ref([]);
const lastCount = ref(0);
const open = ref(false);

onMounted(async () => {
    try {
        const { data } = await axios.get('/ai/status');
        enabled.value = !!data.enabled;
    } catch {
        enabled.value = false;
    } finally {
        checkedStatus.value = true;
    }
});

async function submit() {
    if (!text.value.trim() || loading.value) return;
    loading.value = true;
    error.value = null;
    ambiguities.value = [];
    lastCount.value = 0;
    try {
        const { data } = await axios.post('/ai/parse-entries', { text: text.value });
        const entries = data.data.entries ?? [];
        ambiguities.value = data.data.ambiguities ?? [];
        if (entries.length > 0) {
            emit('parsed', entries);
            lastCount.value = entries.length;
            text.value = '';
        } else if (ambiguities.value.length === 0) {
            error.value = 'No entries were parsed from the input.';
        }
    } catch (err) {
        if (err.response?.status === 503) {
            error.value = err.response.data?.message ?? 'AI parsing is not configured.';
            enabled.value = false;
        } else {
            error.value = err.response?.data?.message ?? 'Could not parse the input.';
        }
    } finally {
        loading.value = false;
    }
}

function onKeydown(e) {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        e.preventDefault();
        submit();
    }
}
</script>

<template>
    <section v-if="checkedStatus && enabled" class="mb-4 rounded-lg border border-indigo-200 bg-indigo-50/40 shadow-sm">
        <button
            type="button"
            class="w-full flex items-center justify-between px-4 py-2 text-left"
            @click="open = !open"
        >
            <span class="text-sm font-medium text-indigo-900">
                <span aria-hidden="true">✨</span>
                Plain-English entry
                <span class="text-xs text-indigo-700/70 ml-1">(AI-assisted)</span>
            </span>
            <span class="text-xs text-indigo-700">{{ open ? 'Hide' : 'Show' }}</span>
        </button>

        <div v-show="open" class="px-4 pb-4 space-y-2">
            <p class="text-xs text-slate-600">
                Describe entries in plain English and they'll be added to the table below.
                Example: <em>"Alice spent 4 hours on Internal Tools doing bug fixing yesterday."</em>
            </p>
            <textarea
                v-model="text"
                rows="2"
                placeholder="Describe one or more time entries…"
                class="input resize-y font-normal"
                :disabled="loading"
                @keydown="onKeydown"
            ></textarea>

            <div v-if="error" class="text-sm text-rose-700">{{ error }}</div>
            <div v-if="lastCount > 0" class="text-sm text-emerald-700">
                Added {{ lastCount }} {{ lastCount === 1 ? 'row' : 'rows' }} to the table below.
            </div>
            <div v-if="ambiguities.length > 0" class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                <p class="font-medium mb-1">Couldn't fully resolve:</p>
                <ul class="list-disc list-inside space-y-0.5">
                    <li v-for="(item, i) in ambiguities" :key="i">{{ item }}</li>
                </ul>
            </div>

            <div class="flex items-center justify-between">
                <span class="text-xs text-slate-500">
                    <kbd class="px-1 py-0.5 bg-white border border-slate-300 rounded">Ctrl+Enter</kbd> to parse.
                </span>
                <button
                    type="button"
                    class="btn-primary"
                    :disabled="loading || !text.trim()"
                    @click="submit"
                >{{ loading ? 'Parsing…' : 'Parse with AI' }}</button>
            </div>
        </div>
    </section>
</template>
