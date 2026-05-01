import { reactive } from 'vue';
import { fetchEmployees, fetchTasks, fetchEmployeeProjects } from './useApi.js';

// Shared reactive caches across components — touching the same data twice
// (e.g. picking a company on a New Entries row and editing a History row in
// the same company) costs zero extra requests.
const lookups = reactive({});               // { [companyId]: { employees, tasks } }
const employeeProjects = reactive({});      // { [`${companyId}:${employeeId}`]: projects }

export function ensureCompanyLookups(companyId) {
    if (!companyId) return null;
    if (!lookups[companyId]) {
        lookups[companyId] = reactive({ employees: [], tasks: [] });
        Promise.all([fetchEmployees(companyId), fetchTasks(companyId)]).then(([emps, tasks]) => {
            lookups[companyId].employees = emps;
            lookups[companyId].tasks = tasks;
        });
    }
    return lookups[companyId];
}

export function ensureEmployeeProjects(companyId, employeeId) {
    if (!companyId || !employeeId) return [];
    const key = `${companyId}:${employeeId}`;
    if (!employeeProjects[key]) {
        employeeProjects[key] = [];
        fetchEmployeeProjects(companyId, employeeId).then((projects) => {
            employeeProjects[key] = projects;
        });
    }
    return employeeProjects[key];
}

export function getEmployees(companyId) {
    return companyId ? (lookups[companyId]?.employees ?? []) : [];
}

export function getTasks(companyId) {
    return companyId ? (lookups[companyId]?.tasks ?? []) : [];
}

export function getProjects(companyId, employeeId) {
    if (!companyId || !employeeId) return [];
    return employeeProjects[`${companyId}:${employeeId}`] ?? [];
}
