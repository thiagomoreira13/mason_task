<?php

namespace App\Http\Requests;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreTimeEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.company_id' => ['required', 'integer', 'exists:companies,id'],
            'entries.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
            'entries.*.project_id' => ['required', 'integer', 'exists:projects,id'],
            'entries.*.task_id' => ['required', 'integer', 'exists:tasks,id'],
            'entries.*.date' => ['required', 'date_format:Y-m-d'],
            'entries.*.hours' => ['required', 'numeric', 'min:0.25', 'max:24'],
            'entries.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // Skip cross-field checks if basic validation already failed for the entries.
            if (! is_array($this->input('entries'))) {
                return;
            }

            $entries = $this->input('entries');
            $companyIds = collect($entries)->pluck('company_id')->filter()->unique()->values();
            $employeeIds = collect($entries)->pluck('employee_id')->filter()->unique()->values();
            $projectIds = collect($entries)->pluck('project_id')->filter()->unique()->values();
            $taskIds = collect($entries)->pluck('task_id')->filter()->unique()->values();

            // Eager-load all referenced records once to avoid per-row queries.
            $companies = Company::with(['employees:id', 'projects:id,company_id', 'tasks:id,company_id'])
                ->whereIn('id', $companyIds)
                ->get()
                ->keyBy('id');
            $employees = Employee::with('projects:id')->whereIn('id', $employeeIds)->get()->keyBy('id');
            $projects = Project::whereIn('id', $projectIds)->get()->keyBy('id');
            $tasks = Task::whereIn('id', $taskIds)->get()->keyBy('id');

            // Pre-fetch existing time entries that share an (employee, date) with any new row,
            // so we can enforce one-project-per-day without N+1 queries.
            $datesByEmployee = collect($entries)
                ->filter(fn ($e) => isset($e['employee_id'], $e['date']))
                ->groupBy('employee_id')
                ->map(fn ($rows) => collect($rows)->pluck('date')->unique()->values()->all());

            $existingByEmployeeDate = collect();
            foreach ($datesByEmployee as $employeeId => $dates) {
                $rows = TimeEntry::where('employee_id', $employeeId)
                    ->whereIn('date', $dates)
                    ->get(['employee_id', 'date', 'project_id']);

                foreach ($rows as $row) {
                    $key = $row->employee_id.'|'.$row->date->format('Y-m-d');
                    $existingByEmployeeDate->put($key, $row->project_id);
                }
            }

            $batchByEmployeeDate = [];

            foreach ($entries as $index => $entry) {
                $companyId = $entry['company_id'] ?? null;
                $employeeId = $entry['employee_id'] ?? null;
                $projectId = $entry['project_id'] ?? null;
                $taskId = $entry['task_id'] ?? null;
                $date = $entry['date'] ?? null;

                $company = $companyId ? $companies->get($companyId) : null;
                $employee = $employeeId ? $employees->get($employeeId) : null;
                $project = $projectId ? $projects->get($projectId) : null;
                $task = $taskId ? $tasks->get($taskId) : null;

                if ($company && $employee && ! $company->employees->contains('id', $employee->id)) {
                    $validator->errors()->add(
                        "entries.$index.employee_id",
                        'This employee does not belong to the selected company.'
                    );
                }

                if ($company && $project && $project->company_id !== $company->id) {
                    $validator->errors()->add(
                        "entries.$index.project_id",
                        'This project does not belong to the selected company.'
                    );
                }

                if ($company && $task && $task->company_id !== $company->id) {
                    $validator->errors()->add(
                        "entries.$index.task_id",
                        'This task does not belong to the selected company.'
                    );
                }

                if ($employee && $project && ! $employee->projects->contains('id', $project->id)) {
                    $validator->errors()->add(
                        "entries.$index.project_id",
                        'This employee is not assigned to the selected project.'
                    );
                }

                // One project per employee per date — across both existing DB rows and the current batch.
                if ($employee && $project && $date) {
                    $key = $employee->id.'|'.$date;
                    $existingProjectId = $existingByEmployeeDate->get($key);
                    if ($existingProjectId !== null && $existingProjectId !== $project->id) {
                        $validator->errors()->add(
                            "entries.$index.project_id",
                            'This employee already has a different project logged on this date.'
                        );
                    }

                    if (isset($batchByEmployeeDate[$key]) && $batchByEmployeeDate[$key] !== $project->id) {
                        $validator->errors()->add(
                            "entries.$index.project_id",
                            'Another row in this submission has a different project for this employee on this date.'
                        );
                    } else {
                        $batchByEmployeeDate[$key] = $project->id;
                    }
                }
            }
        });
    }
}
