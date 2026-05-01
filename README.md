# Time Entry Interface — Laravel + Vue

A small Laravel 11 + Vue 3 (Composition API) application for logging employee
time entries across companies, projects, and tasks. Built as a take-home
exercise.

## Stack

- **Backend:** Laravel 11, PHP 8.3, SQLite
- **Frontend:** Vue 3 (Composition API), Vite, Tailwind CSS, Axios
- **Auth:** none (per the brief)

## Requirements

- PHP **8.2+** with `pdo_sqlite`, `mbstring`, `openssl`, `curl`, `zip`, `fileinfo`
- Composer 2.x
- Node 18+
- npm

## Getting started

```bash
# 1. Install backend dependencies
composer install

# 2. Configure the environment
cp .env.example .env       # if .env is missing
php artisan key:generate

# 3. Install frontend dependencies
npm install

# 4. Create the SQLite database, run migrations, and seed test data
php artisan migrate:fresh --seed

# 5. Build (or develop) the frontend
npm run build              # production build
# or, in another terminal: npm run dev   (Vite HMR)

# 6. Run the Laravel dev server
php artisan serve
```

Visit `http://127.0.0.1:8000`.

The seeded database has 3 companies, 8 employees, 8 projects, 14 tasks, and
~80 sample time entries from the past week.

## Domain model

```
companies                 employees                   projects
---------                 ---------                   --------
id, name                  id, name, email             id, company_id, name

tasks                     time_entries
-----                     ------------
id, company_id, name      id, company_id, employee_id,
                          project_id, task_id, date,
                          hours, notes
```

Pivots:

- `company_employee` — an employee can belong to many companies, and a
  company has many employees. Unique on `(company_id, employee_id)`.
- `employee_project` — an employee is assigned to one or more projects.
  Unique on `(employee_id, project_id)`.

### Indexes

- `time_entries (employee_id, date)` — speeds up the one-project-per-day
  rule check on inserts and the History query when filtering by employee.
- `time_entries (company_id, date)` — speeds up history scoped to a single
  company.

## Business rules

The brief lists a single non-trivial rule:

> An employee can only work on one project per date. They can work on
> multiple **tasks** within that project on the same date.

This is enforced **on the backend** in `App\Http\Requests\StoreTimeEntryRequest`
(and the equivalent `UpdateTimeEntryRequest`). The check is a `withValidator()`
hook that:

1. Reads existing `time_entries` for each `(employee_id, date)` pair in the
   submitted batch (one query, not one per row).
2. Rejects any new row whose `project_id` differs from an existing row on the
   same date for the same employee.
3. Rejects any cross-row conflicts **inside the same submission** (so a user
   can't sneak two projects past validation by submitting them together).

Other validation enforced in the same place:

- The selected employee actually belongs to the selected company.
- The selected project belongs to the selected company.
- The selected task belongs to the selected company.
- The selected employee is assigned to the selected project.

Errors come back keyed by row index — `entries.0.project_id`, etc. — and the
frontend displays them inline next to the offending cell.

## API surface

All routes are under `/api`.

| Method | Path | Purpose |
|---|---|---|
| GET | `/companies` | List all companies (cached 5 min) |
| GET | `/companies/{company}/employees` | Employees attached to a company (cached 5 min) |
| GET | `/companies/{company}/projects` | Projects in a company (cached 5 min) |
| GET | `/companies/{company}/tasks` | Tasks in a company (cached 5 min) |
| GET | `/companies/{company}/employees/{employee}/projects` | Projects this employee can log against (intersection of company projects + employee assignments) — not cached |
| GET | `/time-entries` | Paginated history; supports `company_id`, `employee_id`, `date_from`, `date_to`, `per_page` |
| GET | `/time-entries/totals` | Aggregated totals: grand total, by employee, by project |
| POST | `/time-entries` | Bulk-create entries; body: `{ entries: [...] }`. Returns 422 with row-keyed errors on validation failure |
| PATCH | `/time-entries/{id}` | Update a single entry |
| DELETE | `/time-entries/{id}` | Delete a single entry |

### Example request — create entries

```http
POST /api/time-entries
Accept: application/json
Content-Type: application/json

{
  "entries": [
    { "company_id": 1, "employee_id": 1, "project_id": 3, "task_id": 3,
      "date": "2027-06-15", "hours": 4 },
    { "company_id": 1, "employee_id": 1, "project_id": 3, "task_id": 4,
      "date": "2027-06-15", "hours": 2, "notes": "afternoon session" }
  ]
}
```

## Frontend

The Vue app is a single-page interface with two tabs:

### New Entries

- A table where each row is a time entry. Columns: Company → Date → Employee
  → Project → Task → Hours → Notes → row actions.
- Dependent dropdowns: picking a company loads its employees + tasks; picking
  an employee loads only the projects that employee is actually assigned to
  inside that company.
- Picking a different company on a row clears the dependent fields so an
  invalid combination can't survive a re-pick.
- **Keyboard:** Tab navigates left-to-right through the row, then to the next
  row. `Alt+N` adds a new row. `Ctrl+Enter` (or `Cmd+Enter`) submits.
- **Duplicate row:** the "Dup" button copies the current row below it — handy
  when logging the same project across many tasks.
- Validation errors from the backend are displayed under the offending cell.
  A general banner summarises that something failed.

### History

- Table of all submitted entries with company, date-range, and free-text
  filters. The company dropdown lives here (it doesn't make sense in the New
  Entries tab — you set the company per row there). Default is "All".
- The summary cards on top show grand total, hours by employee, and hours by
  project — recalculated server-side whenever filters change.
- **Optional pagination:** the user picks a page size (25 / 50 / 100 / 200,
  default 50). Prev/Next buttons appear only when there's more than one page.
- **Sortable columns:** clicking Date, Company, Employee, Project, Task, or
  Hours sorts on that column; clicking again toggles direction. Sorting is
  applied **server-side** so it spans the full result set, not just the
  current page. Active column shows ↑ / ↓.
- **Inline edit:** "Edit" on any row turns its cells into the same dropdown +
  input controls as New Entries (same dependent-lookup logic, same validation
  feedback). `Save` PATCHes `/api/time-entries/{id}` and the row updates in
  place; `Cancel` reverts. Keyboard: `Ctrl+Enter` saves, `Esc` cancels.

## Performance notes

- **Caching dropdown lookups.** The four "list X for a company" endpoints
  cache their result for 5 minutes via `Cache::remember`. These data sets
  rarely change, are read on every page load, and a stale 5-minute window is
  acceptable. The cache is keyed per company so adding a company doesn't
  invalidate the others.
- **Frontend memoisation.** The Vue side keeps an in-memory map of the
  responses already received during the session, so adding a 10th row for
  the same company hits zero new endpoints.
- **Bulk insert in a transaction.** `POST /time-entries` wraps the creates
  in a single DB transaction so a partial failure doesn't leave half the
  rows persisted.
- **Validation N+1 avoidance.** The cross-field rule pre-fetches all
  referenced companies/employees/projects/tasks in four `whereIn` queries,
  then validates rows in memory rather than querying per row.
- **Indexes** on `time_entries(employee_id, date)` and
  `time_entries(company_id, date)` keep the rule check and history queries
  fast as the table grows.

## AI-assisted entry (Super Bonus)

Set `ANTHROPIC_API_KEY` in your `.env` and a "Plain-English entry" panel
appears at the top of the **New Entries** tab. Type something like
*"Alice spent 4 hours on Internal Tools doing bug fixing yesterday"* and the
parsed rows are appended to the table below for review before saving.

How it works:

- `POST /api/ai/parse-entries { text }` calls Claude via the official PHP
  SDK (`anthropic-ai/sdk`) with **tool use** to enforce structured output.
  The model is forced to call a `fill_time_entries` tool whose schema
  matches the table columns.
- The **system prompt** contains the full lookup table (companies,
  employees scoped per company, projects/tasks scoped per company, and
  employee→project assignments) so the model can resolve names to IDs.
- That system prompt is wrapped in a `cache_control: ephemeral` block so
  repeat calls reuse the warm prefix. (Caching only kicks in once the
  lookup grows past ~4K tokens — small datasets won't see the speedup but
  the marker is harmless.)
- Today's date is passed in the **user message** (not the system prompt)
  so the cache prefix doesn't drift each day.
- Default model is `claude-opus-4-7` with adaptive thinking. Override via
  `ANTHROPIC_MODEL` in `.env` (e.g. `claude-haiku-4-5` for cheaper/faster
  parsing — adaptive thinking is auto-disabled for Haiku).
- The model also returns an `ambiguities` array — anything in the input it
  couldn't confidently resolve (e.g. an employee name typo) is shown to
  the user so they can correct it manually.
- `GET /api/ai/status` lets the frontend hide the panel entirely when the
  key isn't configured.

The panel is hidden if no API key is set, so the rest of the app works
without it.

## What's not implemented

- Authentication/multi-user. The brief explicitly excludes this.

## AI conversation export

`ai-conversation.json` in the repo root is the JSON export of the AI
conversation used to build this project, as required by the brief.

## Running the test database from scratch

```bash
php artisan migrate:fresh --seed
```

This drops everything and rebuilds with seeded data.
