<script setup>
import { ref, provide, onMounted } from 'vue';
import { fetchCompanies } from './composables/useApi.js';
import NewEntries from './components/NewEntries.vue';
import History from './components/History.vue';

const companies = ref([]);
const activeTab = ref('new');
const refreshTrigger = ref(0); // bumped to tell History to reload after a save

provide('companies', companies);
provide('refreshTrigger', refreshTrigger);

onMounted(async () => {
    companies.value = await fetchCompanies();
});

function onSaved() {
    refreshTrigger.value++;
}
</script>

<template>
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <header class="mb-6">
            <h1 class="text-2xl font-bold tracking-tight">Time Entries</h1>
            <p class="text-sm text-slate-500 mt-1">Log time across companies, projects, and tasks.</p>
        </header>

        <nav class="flex border-b border-slate-200 mb-4" role="tablist" aria-label="Time entry sections">
            <button
                role="tab"
                :aria-selected="activeTab === 'new'"
                :class="['tab-button', activeTab === 'new' ? 'tab-button-active' : 'tab-button-inactive']"
                @click="activeTab = 'new'"
            >New entries</button>
            <button
                role="tab"
                :aria-selected="activeTab === 'history'"
                :class="['tab-button', activeTab === 'history' ? 'tab-button-active' : 'tab-button-inactive']"
                @click="activeTab = 'history'"
            >History</button>
        </nav>

        <main>
            <NewEntries v-show="activeTab === 'new'" @saved="onSaved" />
            <History v-show="activeTab === 'history'" />
        </main>
    </div>
</template>
