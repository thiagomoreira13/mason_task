<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTimeEntryRequest;
use App\Http\Requests\UpdateTimeEntryRequest;
use App\Http\Resources\TimeEntryResource;
use App\Models\TimeEntry;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TimeEntryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'sort_by' => ['nullable', 'string', 'in:date,hours,company,employee,project,task'],
            'sort_dir' => ['nullable', 'string', 'in:asc,desc'],
        ]);

        $sortBy = (string) $request->string('sort_by', 'date');
        $sortDir = (string) $request->string('sort_dir', 'desc');

        $query = TimeEntry::query()
            ->select('time_entries.*')
            ->with(['company:id,name', 'employee:id,name', 'project:id,name', 'task:id,name'])
            ->when($request->filled('company_id'), fn ($q) => $q->where('time_entries.company_id', $request->integer('company_id')))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('time_entries.employee_id', $request->integer('employee_id')))
            ->when($request->filled('date_from'), fn ($q) => $q->where('time_entries.date', '>=', $request->string('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->where('time_entries.date', '<=', $request->string('date_to')));

        // Sort across the entire result set, not just the visible page — joining
        // the related table only when sorting by its name keeps the common cases
        // (date/hours) free of extra work.
        match ($sortBy) {
            'company' => $query->leftJoin('companies', 'companies.id', '=', 'time_entries.company_id')
                ->orderBy('companies.name', $sortDir),
            'employee' => $query->leftJoin('employees', 'employees.id', '=', 'time_entries.employee_id')
                ->orderBy('employees.name', $sortDir),
            'project' => $query->leftJoin('projects', 'projects.id', '=', 'time_entries.project_id')
                ->orderBy('projects.name', $sortDir),
            'task' => $query->leftJoin('tasks', 'tasks.id', '=', 'time_entries.task_id')
                ->orderBy('tasks.name', $sortDir),
            'hours' => $query->orderBy('time_entries.hours', $sortDir),
            default => $query->orderBy('time_entries.date', $sortDir),
        };
        $query->orderByDesc('time_entries.id'); // stable tiebreaker

        $entries = $query->paginate($request->integer('per_page', 50));

        return TimeEntryResource::collection($entries)->response();
    }

    public function totals(Request $request): JsonResponse
    {
        $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $base = TimeEntry::query()
            ->when($request->filled('company_id'), fn ($q) => $q->where('time_entries.company_id', $request->integer('company_id')))
            ->when($request->filled('date_from'), fn ($q) => $q->where('time_entries.date', '>=', $request->string('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->where('time_entries.date', '<=', $request->string('date_to')));

        $byEmployee = (clone $base)
            ->join('employees', 'employees.id', '=', 'time_entries.employee_id')
            ->groupBy('employees.id', 'employees.name')
            ->orderBy('employees.name')
            ->get([
                'employees.id as employee_id',
                'employees.name as employee_name',
                DB::raw('SUM(hours) as total_hours'),
            ]);

        $byProject = (clone $base)
            ->join('projects', 'projects.id', '=', 'time_entries.project_id')
            ->groupBy('projects.id', 'projects.name')
            ->orderBy('projects.name')
            ->get([
                'projects.id as project_id',
                'projects.name as project_name',
                DB::raw('SUM(hours) as total_hours'),
            ]);

        return response()->json([
            'data' => [
                'grand_total' => (float) (clone $base)->sum('hours'),
                'by_employee' => $byEmployee->map(fn ($r) => [
                    'employee_id' => $r->employee_id,
                    'employee_name' => $r->employee_name,
                    'total_hours' => (float) $r->total_hours,
                ]),
                'by_project' => $byProject->map(fn ($r) => [
                    'project_id' => $r->project_id,
                    'project_name' => $r->project_name,
                    'total_hours' => (float) $r->total_hours,
                ]),
            ],
        ]);
    }

    public function store(StoreTimeEntryRequest $request): JsonResponse
    {
        $entries = $request->validated('entries');

        $created = DB::transaction(function () use ($entries) {
            $rows = [];
            foreach ($entries as $entry) {
                $rows[] = TimeEntry::create($entry);
            }
            return EloquentCollection::make($rows)->load(['company:id,name', 'employee:id,name', 'project:id,name', 'task:id,name']);
        });

        return TimeEntryResource::collection($created)->response()->setStatusCode(201);
    }

    public function update(UpdateTimeEntryRequest $request, TimeEntry $timeEntry): JsonResponse
    {
        $timeEntry->update($request->validated());
        $timeEntry->load(['company:id,name', 'employee:id,name', 'project:id,name', 'task:id,name']);

        return (new TimeEntryResource($timeEntry))->response();
    }

    public function destroy(TimeEntry $timeEntry): JsonResponse
    {
        $timeEntry->delete();
        return response()->json(null, 204);
    }
}
