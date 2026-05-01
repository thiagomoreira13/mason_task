<script setup>
import { ref, inject, computed, onMounted, onUnmounted, nextTick } from 'vue';
import axios from 'axios';
import {
    ensureCompanyLookups,
    ensureEmployeeProjects,
    getEmployees,
    getTasks,
    getProjects,
} from '../composables/useLookups.js';
import AIEntry from './AIEntry.vue';

const emit = defineEmits(['saved']);

const companies = inject('companies');

let nextRowKey = 1;
function makeRow(prefill = {}) {
    return {
        _key: nextRowKey++,
        company_id: prefill.company_id ?? '',
        date: prefill.date ?? new Date().toISOString().slice(0, 10),
        employee_id: prefill.employee_id ?? '',
        project_id: prefill.project_id ?? '',
        task_id: prefill.task_id ?? '',
        hours: prefill.hours ?? '',
        notes: prefill.notes ?? '',
    };
}

const rows = ref([makeRow()]);
const errors = ref({}); // { '<rowIndex>.<field>': ['msg'] }
const submitting = ref(false);
const generalError = ref(null);
const successMessage = ref(null);

function addRow(prefill) {
    rows.value.push(makeRow(prefill || {}));
    nextTick(() => focusFirstFieldOfRow(rows.value.length - 1));
}

// Append rows produced by the AI panel. If the table is just one empty row
// (the default state), replace it; otherwise append so the user keeps any
// rows they were already filling in.
function onAIParsed(parsedEntries) {
    const rowsAreEmpty = rows.value.length === 1 && !rows.value[0].company_id && !rows.value[0].employee_id;
    if (rowsAreEmpty) {
        rows.value = [];
    }
    for (const entry of parsedEntries) {
        rows.value.push(makeRow({
            company_id: entry.company_id ?? '',
            date: entry.date ?? new Date().toISOString().slice(0, 10),
            employee_id: entry.employee_id ?? '',
            project_id: entry.project_id ?? '',
            task_id: entry.task_id ?? '',
            hours: entry.hours ?? '',
            notes: entry.notes ?? '',
        }));
        // Warm the lookup caches so the dropdowns render the chosen values immediately.
        if (entry.company_id) ensureCompanyLookups(entry.company_id);
        if (entry.company_id && entry.employee_id) {
            ensureEmployeeProjects(entry.company_id, entry.employee_id);
        }
    }
}

function duplicateRow(index) {
    const src = rows.value[index];
    rows.value.splice(index + 1, 0, makeRow({
        company_id: src.company_id,
        date: src.date,
        employee_id: src.employee_id,
        project_id: src.project_id,
        task_id: src.task_id,
        hours: src.hours,
        notes: src.notes,
    }));
    nextTick(() => focusFirstFieldOfRow(index + 1));
}

function removeRow(index) {
    rows.value.splice(index, 1);
    if (rows.value.length === 0) addRow();
}

function focusFirstFieldOfRow(index) {
    const el = document.querySelector(`[data-row="${index}"][data-field="company_id"]`);
    el?.focus();
}

// When company changes on a row, clear the dependent fields and warm caches.
function onCompanyChange(row) {
    row.employee_id = '';
    row.project_id = '';
    row.task_id = '';
    if (row.company_id) ensureCompanyLookups(row.company_id);
}

function onEmployeeChange(row) {
    row.project_id = '';
    if (row.company_id && row.employee_id) {
        ensureEmployeeProjects(row.company_id, row.employee_id);
    }
}

function rowEmployees(row) {
    return getEmployees(row.company_id);
}
function rowTasks(row) {
    return getTasks(row.company_id);
}
function rowProjects(row) {
    return getProjects(row.company_id, row.employee_id);
}

function fieldError(rowIndex, field) {
    return errors.value[`${rowIndex}.${field}`] ?? null;
}

function isRowValid(row) {
    return row.company_id && row.date && row.employee_id && row.project_id && row.task_id && row.hours;
}

const totalHours = computed(() =>
    rows.value.reduce((sum, r) => sum + (parseFloat(r.hours) || 0), 0)
);

async function submit() {
    errors.value = {};
    generalError.value = null;
    successMessage.value = null;
    submitting.value = true;
    try {
        const payload = {
            entries: rows.value.map((r) => ({
                company_id: Number(r.company_id),
                date: r.date,
                employee_id: Number(r.employee_id),
                project_id: Number(r.project_id),
                task_id: Number(r.task_id),
                hours: Number(r.hours),
                notes: r.notes || null,
            })),
        };
        const { data } = await axios.post('/time-entries', payload);
        successMessage.value = `Saved ${data.data.length} ${data.data.length === 1 ? 'entry' : 'entries'}.`;
        rows.value = [makeRow()];
        emit('saved');
    } catch (err) {
        if (err.response?.status === 422) {
            const apiErrors = err.response.data.errors || {};
            const mapped = {};
            for (const key of Object.keys(apiErrors)) {
                // Laravel returns "entries.0.field" — strip the prefix to "0.field".
                const stripped = key.replace(/^entries\./, '');
                mapped[stripped] = apiErrors[key];
            }
            errors.value = mapped;
            generalError.value = 'Some rows have problems. Please review the highlighted fields.';
        } else {
            generalError.value = 'Could not save entries. Please try again.';
        }
    } finally {
        submitting.value = false;
    }
}

// Keyboard shortcuts: Ctrl/Cmd+Enter to submit, Alt+N for new row.
function onKeydown(e) {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
        e.preventDefault();
        if (!submitting.value && rows.value.every(isRowValid)) submit();
    } else if (e.altKey && (e.key === 'n' || e.key === 'N')) {
        e.preventDefault();
        addRow();
    }
}

onMounted(() => {
    window.addEventListener('keydown', onKeydown);
});
onUnmounted(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <section>
        <AIEntry @parsed="onAIParsed" />

        <div v-if="generalError" class="mb-3 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-sm text-rose-800" role="alert">
            {{ generalError }}
        </div>
        <div v-if="successMessage" class="mb-3 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">
            {{ successMessage }}
        </div>

        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white shadow-sm">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50">
                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <th class="px-3 py-2 w-48">Company</th>
                        <th class="px-3 py-2 w-36">Date</th>
                        <th class="px-3 py-2 w-48">Employee</th>
                        <th class="px-3 py-2 w-48">Project</th>
                        <th class="px-3 py-2 w-44">Task</th>
                        <th class="px-3 py-2 w-24">Hours</th>
                        <th class="px-3 py-2">Notes</th>
                        <th class="px-3 py-2 w-24"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="(row, index) in rows" :key="row._key" class="align-top">
                        <td class="px-3 py-2">
                            <select
                                v-model.number="row.company_id"
                                :class="['select', fieldError(index, 'company_id') ? 'has-error' : '']"
                                :data-row="index"
                                data-field="company_id"
                                @change="onCompanyChange(row)"
                            >
                                <option value="">Select…</option>
                                <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                            <p v-if="fieldError(index, 'company_id')" class="field-error">{{ fieldError(index, 'company_id')[0] }}</p>
                        </td>
                        <td class="px-3 py-2">
                            <input
                                v-model="row.date"
                                type="date"
                                :class="['input', fieldError(index, 'date') ? 'has-error' : '']"
                                :data-row="index"
                                data-field="date"
                            />
                            <p v-if="fieldError(index, 'date')" class="field-error">{{ fieldError(index, 'date')[0] }}</p>
                        </td>
                        <td class="px-3 py-2">
                            <select
                                v-model.number="row.employee_id"
                                :class="['select', fieldError(index, 'employee_id') ? 'has-error' : '']"
                                :data-row="index"
                                data-field="employee_id"
                                :disabled="!row.company_id"
                                @change="onEmployeeChange(row)"
                            >
                                <option value="">Select…</option>
                                <option v-for="e in rowEmployees(row)" :key="e.id" :value="e.id">{{ e.name }}</option>
                            </select>
                            <p v-if="fieldError(index, 'employee_id')" class="field-error">{{ fieldError(index, 'employee_id')[0] }}</p>
                        </td>
                        <td class="px-3 py-2">
                            <select
                                v-model.number="row.project_id"
                                :class="['select', fieldError(index, 'project_id') ? 'has-error' : '']"
                                :data-row="index"
                                data-field="project_id"
                                :disabled="!row.employee_id"
                            >
                                <option value="">Select…</option>
                                <option v-for="p in rowProjects(row)" :key="p.id" :value="p.id">{{ p.name }}</option>
                            </select>
                            <p v-if="fieldError(index, 'project_id')" class="field-error">{{ fieldError(index, 'project_id')[0] }}</p>
                        </td>
                        <td class="px-3 py-2">
                            <select
                                v-model.number="row.task_id"
                                :class="['select', fieldError(index, 'task_id') ? 'has-error' : '']"
                                :data-row="index"
                                data-field="task_id"
                                :disabled="!row.company_id"
                            >
                                <option value="">Select…</option>
                                <option v-for="t in rowTasks(row)" :key="t.id" :value="t.id">{{ t.name }}</option>
                            </select>
                            <p v-if="fieldError(index, 'task_id')" class="field-error">{{ fieldError(index, 'task_id')[0] }}</p>
                        </td>
                        <td class="px-3 py-2">
                            <input
                                v-model.number="row.hours"
                                type="number"
                                step="0.25"
                                min="0.25"
                                max="24"
                                :class="['input text-right', fieldError(index, 'hours') ? 'has-error' : '']"
                                :data-row="index"
                                data-field="hours"
                            />
                            <p v-if="fieldError(index, 'hours')" class="field-error">{{ fieldError(index, 'hours')[0] }}</p>
                        </td>
                        <td class="px-3 py-2">
                            <input
                                v-model="row.notes"
                                type="text"
                                :class="['input', fieldError(index, 'notes') ? 'has-error' : '']"
                                :data-row="index"
                                data-field="notes"
                                placeholder="Optional"
                            />
                            <p v-if="fieldError(index, 'notes')" class="field-error">{{ fieldError(index, 'notes')[0] }}</p>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <button
                                type="button"
                                class="btn-ghost"
                                title="Duplicate row"
                                @click="duplicateRow(index)"
                            >Dup</button>
                            <button
                                type="button"
                                class="btn-ghost text-rose-500 hover:text-rose-700"
                                title="Remove row"
                                @click="removeRow(index)"
                            >&times;</button>
                        </td>
                    </tr>
                </tbody>
                <tfoot class="bg-slate-50">
                    <tr>
                        <td colspan="5" class="px-3 py-2 text-right text-sm font-medium text-slate-600">Total</td>
                        <td class="px-3 py-2 text-right text-sm font-semibold">{{ totalHours.toFixed(2) }}</td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <button type="button" class="btn-secondary" @click="addRow()">+ Add row</button>
                <span class="text-xs text-slate-500">
                    Tip: <kbd class="px-1 py-0.5 bg-slate-100 border border-slate-300 rounded">Alt+N</kbd> to add a row,
                    <kbd class="px-1 py-0.5 bg-slate-100 border border-slate-300 rounded">Ctrl+Enter</kbd> to submit.
                </span>
            </div>
            <button
                type="button"
                class="btn-primary"
                :disabled="submitting || rows.length === 0"
                @click="submit"
            >{{ submitting ? 'Saving…' : 'Save entries' }}</button>
        </div>
    </section>
</template>
