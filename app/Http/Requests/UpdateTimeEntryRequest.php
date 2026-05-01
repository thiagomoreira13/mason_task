<?php

namespace App\Http\Requests;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateTimeEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'task_id' => ['required', 'integer', 'exists:tasks,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'hours' => ['required', 'numeric', 'min:0.25', 'max:24'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $companyId = (int) $this->input('company_id');
            $employeeId = (int) $this->input('employee_id');
            $projectId = (int) $this->input('project_id');
            $taskId = (int) $this->input('task_id');
            $date = $this->input('date');

            $company = Company::with(['employees:id', 'projects:id,company_id', 'tasks:id,company_id'])->find($companyId);
            $employee = Employee::with('projects:id')->find($employeeId);
            $project = Project::find($projectId);
            $task = Task::find($taskId);

            if ($company && $employee && ! $company->employees->contains('id', $employee->id)) {
                $validator->errors()->add('employee_id', 'This employee does not belong to the selected company.');
            }
            if ($company && $project && $project->company_id !== $company->id) {
                $validator->errors()->add('project_id', 'This project does not belong to the selected company.');
            }
            if ($company && $task && $task->company_id !== $company->id) {
                $validator->errors()->add('task_id', 'This task does not belong to the selected company.');
            }
            if ($employee && $project && ! $employee->projects->contains('id', $project->id)) {
                $validator->errors()->add('project_id', 'This employee is not assigned to the selected project.');
            }

            if ($employee && $project && $date) {
                /** @var TimeEntry|null $current */
                $current = $this->route('timeEntry');
                $conflict = TimeEntry::where('employee_id', $employee->id)
                    ->whereDate('date', $date)
                    ->when($current, fn ($q) => $q->where('id', '!=', $current->id))
                    ->where('project_id', '!=', $project->id)
                    ->exists();

                if ($conflict) {
                    $validator->errors()->add('project_id', 'This employee already has a different project logged on this date.');
                }
            }
        });
    }
}
