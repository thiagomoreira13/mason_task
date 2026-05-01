<script setup>
import { ref, reactive, inject, computed, watch, onMounted, onUnmounted } from 'vue';
import axios from 'axios';
import {
    ensureCompanyLookups,
    ensureEmployeeProjects,
    getEmployees,
    getTasks,
    getProjects,
} from '../composables/useLookups.js';

const companies = inject('companies');
const refreshTrigger = inject('refreshTrigger');

// Company filter is local to this tab — it scopes which entries the user
// is reviewing. New Entries doesn't need it.
const companyFilter = ref('all');

const entries = ref([]);
const totals = ref({ grand_total: 0, by_employee: [], by_project: [] });
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
const dateFrom = ref('');
const dateTo = ref('');
const search = ref('');
const perPage = ref(50);
const PER_PAGE_OPTIONS = [25, 50, 100, 200];

// Sorting — handled server-side so it spans the full result set, not just
// the visible page.
const sortBy = ref('date');
const sortDir = ref('desc');
const SORTABLE = ['date', 'company', 'employee', 'project', 'task', 'hours'];

// Text columns feel natural ascending first (A-Z); numeric/date columns
// descending first (newest / largest first).
const DEFAULT_DIR = { date: 'desc', hours: 'desc', company: 'asc', employee: 'asc', project: 'asc', task: 'asc' };

function toggleSort(key) {
    if (!SORTABLE.includes(key)) return;
    if (sortBy.value === key) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortBy.value = key;
        sortDir.value = DEFAULT_DIR[key] ?? 'asc';
    }
}

function sortIndicator(key) {
    if (sortBy.value !== key) return '';
    return sortDir.value === 'asc' ? '\u2191' : '\u2193';
}
const loading = ref(false);
const error = ref(null);

// Inline edit state.
const editingId = ref(null);
const draft = reactive({
    company_id: '',
    date: '',
    employee_id: '',
    project_id: '',
    task_id: '',
    hours: '',
    notes: '',
});
const editErrors = ref({});
const editSaving = ref(false);

function buildParams(extra = {}) {
    const params = { ...extra };
    if (companyFilter.value !== 'all') params.company_id = companyFilter.value;
    if (dateFrom.value) params.date_from = dateFrom.value;
    if (dateTo.value) params.date_to = dateTo.value;
    return params;
}

async function load(page = 1) {
    loading.value = true;
    error.value = null;
    try {
        const [entriesRes, totalsRes] = await Promise.all([
            axios.get('/time-entries', { params: buildParams({
                page,
                per_page: perPage.value,
                sort_by: sortBy.value,
                sort_dir: sortDir.value,
            }) }),
            axios.get('/time-entries/totals', { params: buildParams() }),
        ]);
        entries.value = entriesRes.data.data;
        meta.value = entriesRes.data.meta ?? meta.value;
        totals.value = totalsRes.data.data;
    } catch (e) {
        error.value = 'Could not load history.';
    } finally {
        loading.value = false;
    }
}

watch([companyFilter, dateFrom, dateTo, perPage, sortBy, sortDir], () => { cancelEdit(); load(1); });
watch(refreshTrigger, () => load(meta.value.current_page || 1));

onMounted(() => {
    load();
    window.addEventListener('keydown', onKeydown);
});
onUnmounted(() => window.removeEventListener('keydown', onKeydown));

const filteredEntries = computed(() => {
    if (!search.value.trim()) return entries.value;
    const term = search.value.trim().toLowerCase();
    return entries.value.filter((e) => {
        return (
            e.company?.name?.toLowerCase().includes(term) ||
            e.employee?.name?.toLowerCase().includes(term) ||
            e.project?.name?.toLowerCase().includes(term) ||
            e.task?.name?.toLowerCase().includes(term) ||
            (e.notes ?? '').toLowerCase().includes(term)
        );
    });
});

function startEdit(entry) {
    editingId.value = entry.id;
    draft.company_id = entry.company_id;
    draft.date = entry.date;
    draft.employee_id = entry.employee_id;
    draft.project_id = entry.project_id;
    draft.task_id = entry.task_id;
    draft.hours = entry.hours;
    draft.notes = entry.notes ?? '';
    editErrors.value = {};
    ensureCompanyLookups(draft.company_id);
    ensureEmployeeProjects(draft.company_id, draft.employee_id);
}

function cancelEdit() {
    editingId.value = null;
    editErrors.value = {};
}

function onDraftCompanyChange() {
    draft.employee_id = '';
    draft.project_id = '';
    draft.task_id = '';
    if (draft.company_id) ensureCompanyLookups(draft.company_id);
}

function onDraftEmployeeChange() {
    draft.project_id = '';
    if (draft.company_id && draft.employee_id) {
        ensureEmployeeProjects(draft.company_id, draft.employee_id);
    }
}

function fieldError(field) {
    return editErrors.value[field] ?? null;
}

async function saveEdit() {
    if (editSaving.value) return;
    editSaving.value = true;
    editErrors.value = {};
    try {
        const payload = {
            company_id: Number(draft.company_id),
            date: draft.date,
            employee_id: Number(draft.employee_id),
            project_id: Number(draft.project_id),
            task_id: Number(draft.task_id),
            hours: Number(draft.hours),
            notes: draft.notes || null,
        };
        const { data } = await axios.patch(`/time-entries/${editingId.value}`, payload);
        // Replace the row in-place so the user sees it update without a re-fetch.
        const updated = data.data;
        const idx = entries.value.findIndex((e) => e.id === updated.id);
        if (idx !== -1) entries.value.splice(idx, 1, updated);
        editingId.value = null;
        // Totals depend on this row, so refresh those (cheap aggregate query).
        refreshTotals();
    } catch (err) {
        if (err.response?.status === 422) {
            editErrors.value = err.response.data.errors || {};
        } else {
            editErrors.value = { _general: ['Could not save changes.'] };
        }
    } finally {
        editSaving.value = false;
    }
}

async function refreshTotals() {
    try {
        const { data } = await axios.get('/time-entries/totals', { params: buildParams() });
        totals.value = data.data;
    } catch {
        // non-critical
    }
}

function onKeydown(e) {
    if (editingId.value === null) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        cancelEdit();
    } else if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        e.preventDefault();
        saveEdit();
    }
}

function companyName(id) {
    return companies.value.find((c) => c.id === id)?.name ?? '';
}
</script>

<template>
    <section>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-4">
            <div class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-xs uppercase tracking-wide text-slate-500">Total hours</p>
                <p class="mt-1 text-2xl font-semibold">{{ totals.grand_total.toFixed(2) }}</p>
            </div>
            <div class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-xs uppercase tracking-wide text-slate-500 mb-2">By employee</p>
                <ul class="space-y-1 text-sm">
                    <li v-for="row in totals.by_employee" :key="row.employee_id" class="flex justify-between">
                        <span class="truncate">{{ row.employee_name }}</span>
                        <span class="font-medium">{{ row.total_hours.toFixed(2) }}</span>
                    </li>
                    <li v-if="totals.by_employee.length === 0" class="text-slate-400">No data</li>
                </ul>
            </div>
            <div class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm">
                <p class="text-xs uppercase tracking-wide text-slate-500 mb-2">By project</p>
                <ul class="space-y-1 text-sm">
                    <li v-for="row in totals.by_project" :key="row.project_id" class="flex justify-between">
                        <span class="truncate">{{ row.project_name }}</span>
                        <span class="font-medium">{{ row.total_hours.toFixed(2) }}</span>
                    </li>
                    <li v-if="totals.by_project.length === 0" class="text-slate-400">No data</li>
                </ul>
            </div>
        </div>

        <div class="flex flex-wrap items-end gap-3 mb-3">
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1">Company</label>
                <select v-model="companyFilter" class="select w-56">
                    <option value="all">All companies</option>
                    <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1">From</label>
                <input v-model="dateFrom" type="date" class="input w-44" />
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1">To</label>
                <input v-model="dateTo" type="date" class="input w-44" />
            </div>
            <div class="flex-1 min-w-[12rem]">
                <label class="block text-xs font-medium text-slate-600 mb-1">Search</label>
                <input v-model="search" type="search" placeholder="Filter visible rows…" class="input" />
            </div>
            <button type="button" class="btn-secondary" @click="companyFilter='all'; dateFrom=''; dateTo=''; search=''">Clear</button>
        </div>

        <div v-if="error" class="mb-3 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-sm text-rose-800">{{ error }}</div>
        <div v-if="editErrors._general" class="mb-3 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-sm text-rose-800">
            {{ editErrors._general[0] }}
        </div>

        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white shadow-sm">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50">
                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <th class="px-3 py-2">
                            <button type="button" class="inline-flex items-center gap-1 hover:text-slate-800" @click="toggleSort('date')">Date <span class="text-slate-400">{{ sortIndicator('date') }}</span></button>
                        </th>
                        <th class="px-3 py-2">
                            <button type="button" class="inline-flex items-center gap-1 hover:text-slate-800" @click="toggleSort('company')">Company <span class="text-slate-400">{{ sortIndicator('company') }}</span></button>
                        </th>
                        <th class="px-3 py-2">
                            <button type="button" class="inline-flex items-center gap-1 hover:text-slate-800" @click="toggleSort('employee')">Employee <span class="text-slate-400">{{ sortIndicator('employee') }}</span></button>
                        </th>
                        <th class="px-3 py-2">
                            <button type="button" class="inline-flex items-center gap-1 hover:text-slate-800" @click="toggleSort('project')">Project <span class="text-slate-400">{{ sortIndicator('project') }}</span></button>
                        </th>
                        <th class="px-3 py-2">
                            <button type="button" class="inline-flex items-center gap-1 hover:text-slate-800" @click="toggleSort('task')">Task <span class="text-slate-400">{{ sortIndicator('task') }}</span></button>
                        </th>
                        <th class="px-3 py-2 text-right">
                            <button type="button" class="inline-flex items-center gap-1 hover:text-slate-800" @click="toggleSort('hours')">Hours <span class="text-slate-400">{{ sortIndicator('hours') }}</span></button>
                        </th>
                        <th class="px-3 py-2">Notes</th>
                        <th class="px-3 py-2 w-32"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <template v-for="entry in filteredEntries" :key="entry.id">
                        <tr v-if="editingId !== entry.id" class="hover:bg-slate-50">
                            <td class="px-3 py-2 whitespace-nowrap">{{ entry.date }}</td>
                            <td class="px-3 py-2">{{ entry.company?.name }}</td>
                            <td class="px-3 py-2">{{ entry.employee?.name }}</td>
                            <td class="px-3 py-2">{{ entry.project?.name }}</td>
                            <td class="px-3 py-2">{{ entry.task?.name }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ entry.hours.toFixed(2) }}</td>
                            <td class="px-3 py-2 text-slate-500">{{ entry.notes }}</td>
                            <td class="px-3 py-2 text-right">
                                <button
                                    type="button"
                                    class="btn-ghost"
                                    :disabled="editingId !== null"
                                    @click="startEdit(entry)"
                                >Edit</button>
                            </td>
                        </tr>
                        <tr v-else class="bg-indigo-50/40 align-top">
                            <td class="px-3 py-2">
                                <input
                                    v-model="draft.date"
                                    type="date"
                                    :class="['input', fieldError('date') ? 'has-error' : '']"
                                />
                                <p v-if="fieldError('date')" class="field-error">{{ fieldError('date')[0] }}</p>
                            </td>
                            <td class="px-3 py-2">
                                <select
                                    v-model.number="draft.company_id"
                                    :class="['select', fieldError('company_id') ? 'has-error' : '']"
                                    @change="onDraftCompanyChange"
                                >
                                    <option value="">Select…</option>
                                    <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
                                </select>
                                <p v-if="fieldError('company_id')" class="field-error">{{ fieldError('company_id')[0] }}</p>
                            </td>
                            <td class="px-3 py-2">
                                <select
                                    v-model.number="draft.employee_id"
                                    :class="['select', fieldError('employee_id') ? 'has-error' : '']"
                                    :disabled="!draft.company_id"
                                    @change="onDraftEmployeeChange"
                                >
                                    <option value="">Select…</option>
                                    <option v-for="e in getEmployees(draft.company_id)" :key="e.id" :value="e.id">{{ e.name }}</option>
                                </select>
                                <p v-if="fieldError('employee_id')" class="field-error">{{ fieldError('employee_id')[0] }}</p>
                            </td>
                            <td class="px-3 py-2">
                                <select
                                    v-model.number="draft.project_id"
                                    :class="['select', fieldError('project_id') ? 'has-error' : '']"
                                    :disabled="!draft.employee_id"
                                >
                                    <option value="">Select…</option>
                                    <option v-for="p in getProjects(draft.company_id, draft.employee_id)" :key="p.id" :value="p.id">{{ p.name }}</option>
                                </select>
                                <p v-if="fieldError('project_id')" class="field-error">{{ fieldError('project_id')[0] }}</p>
                            </td>
                            <td class="px-3 py-2">
                                <select
                                    v-model.number="draft.task_id"
                                    :class="['select', fieldError('task_id') ? 'has-error' : '']"
                                    :disabled="!draft.company_id"
                                >
                                    <option value="">Select…</option>
                                    <option v-for="t in getTasks(draft.company_id)" :key="t.id" :value="t.id">{{ t.name }}</option>
                                </select>
                                <p v-if="fieldError('task_id')" class="field-error">{{ fieldError('task_id')[0] }}</p>
                            </td>
                            <td class="px-3 py-2">
                                <input
                                    v-model.number="draft.hours"
                                    type="number"
                                    step="0.25"
                                    min="0.25"
                                    max="24"
                                    :class="['input text-right', fieldError('hours') ? 'has-error' : '']"
                                />
                                <p v-if="fieldError('hours')" class="field-error">{{ fieldError('hours')[0] }}</p>
                            </td>
                            <td class="px-3 py-2">
                                <input
                                    v-model="draft.notes"
                                    type="text"
                                    :class="['input', fieldError('notes') ? 'has-error' : '']"
                                    placeholder="Optional"
                                />
                                <p v-if="fieldError('notes')" class="field-error">{{ fieldError('notes')[0] }}</p>
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap text-right">
                                <button
                                    type="button"
                                    class="btn-primary"
                                    :disabled="editSaving"
                                    @click="saveEdit"
                                >{{ editSaving ? 'Saving…' : 'Save' }}</button>
                                <button
                                    type="button"
                                    class="btn-ghost"
                                    :disabled="editSaving"
                                    @click="cancelEdit"
                                >Cancel</button>
                            </td>
                        </tr>
                    </template>
                    <tr v-if="!loading && filteredEntries.length === 0">
                        <td colspan="8" class="px-3 py-8 text-center text-sm text-slate-400">
                            No entries match the current filters.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p v-if="editingId !== null" class="mt-2 text-xs text-slate-500">
            Editing… <kbd class="px-1 py-0.5 bg-slate-100 border border-slate-300 rounded">Ctrl+Enter</kbd> to save,
            <kbd class="px-1 py-0.5 bg-slate-100 border border-slate-300 rounded">Esc</kbd> to cancel.
        </p>

        <div class="mt-3 flex flex-wrap items-center justify-between gap-3 text-sm">
            <div class="flex items-center gap-3">
                <label class="flex items-center gap-2 text-slate-600">
                    Show
                    <select v-model.number="perPage" class="select w-20" :disabled="editingId !== null">
                        <option v-for="n in PER_PAGE_OPTIONS" :key="n" :value="n">{{ n }}</option>
                    </select>
                    per page
                </label>
                <p class="text-slate-500">
                    Page {{ meta.current_page }} of {{ meta.last_page }} ({{ meta.total }} total)
                </p>
            </div>
            <div v-if="meta.last_page > 1" class="flex gap-2">
                <button
                    type="button"
                    class="btn-secondary"
                    :disabled="meta.current_page <= 1 || loading || editingId !== null"
                    @click="load(meta.current_page - 1)"
                >Previous</button>
                <button
                    type="button"
                    class="btn-secondary"
                    :disabled="meta.current_page >= meta.last_page || loading || editingId !== null"
                    @click="load(meta.current_page + 1)"
                >Next</button>
            </div>
        </div>
    </section>
</template>
