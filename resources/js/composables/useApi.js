import axios from 'axios';

// Simple in-memory cache so dropdowns don't re-fetch the same company's lookup data
// each time the user toggles tabs or adds a row.
const cache = new Map();

function cacheKey(url) {
    return url;
}

export async function getCached(url) {
    const key = cacheKey(url);
    if (cache.has(key)) {
        return cache.get(key);
    }
    const promise = axios.get(url).then(r => r.data.data);
    cache.set(key, promise);
    try {
        return await promise;
    } catch (err) {
        cache.delete(key); // don't poison the cache on failure
        throw err;
    }
}

export function invalidateCache(prefix) {
    if (!prefix) {
        cache.clear();
        return;
    }
    for (const key of cache.keys()) {
        if (key.startsWith(prefix)) cache.delete(key);
    }
}

export function fetchCompanies() {
    return getCached('/companies');
}

export function fetchEmployees(companyId) {
    return getCached(`/companies/${companyId}/employees`);
}

export function fetchProjects(companyId) {
    return getCached(`/companies/${companyId}/projects`);
}

export function fetchTasks(companyId) {
    return getCached(`/companies/${companyId}/tasks`);
}

// Not cached: depends on the (company, employee) pair and we don't want stale data
// after a project assignment changes (which could happen outside this app).
export function fetchEmployeeProjects(companyId, employeeId) {
    return axios.get(`/companies/${companyId}/employees/${employeeId}/projects`).then(r => r.data.data);
}
