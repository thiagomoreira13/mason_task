<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Employee;
use App\Models\TimeEntry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $companyData = [
            'Acme Corp' => [
                'projects' => ['Website Redesign', 'Mobile App', 'Internal Tools'],
                'tasks' => ['Development', 'Code Review', 'Bug Fixing', 'Meetings', 'Documentation'],
            ],
            'Globex Industries' => [
                'projects' => ['Data Pipeline', 'Customer Portal', 'Analytics Dashboard'],
                'tasks' => ['Engineering', 'QA', 'Planning', 'Deployment', 'Support'],
            ],
            'Initech LLC' => [
                'projects' => ['Cleanup Initiative', 'Migration Project'],
                'tasks' => ['Cleanup', 'Migration', 'Testing', 'Documentation'],
            ],
        ];

        $companies = collect($companyData)->map(function ($config, $name) {
            $company = Company::create(['name' => $name]);
            foreach ($config['projects'] as $projectName) {
                $company->projects()->create(['name' => $projectName]);
            }
            foreach ($config['tasks'] as $taskName) {
                $company->tasks()->create(['name' => $taskName]);
            }
            return $company;
        });

        $employeeData = [
            ['name' => 'Alice Johnson', 'email' => 'alice@example.com', 'companies' => ['Acme Corp']],
            ['name' => 'Bob Smith', 'email' => 'bob@example.com', 'companies' => ['Acme Corp', 'Globex Industries']],
            ['name' => 'Carol Davis', 'email' => 'carol@example.com', 'companies' => ['Acme Corp']],
            ['name' => 'David Wilson', 'email' => 'david@example.com', 'companies' => ['Globex Industries']],
            ['name' => 'Eve Martinez', 'email' => 'eve@example.com', 'companies' => ['Globex Industries', 'Initech LLC']],
            ['name' => 'Frank Brown', 'email' => 'frank@example.com', 'companies' => ['Initech LLC']],
            ['name' => 'Grace Lee', 'email' => 'grace@example.com', 'companies' => ['Acme Corp', 'Initech LLC']],
            ['name' => 'Henry Taylor', 'email' => 'henry@example.com', 'companies' => ['Globex Industries']],
        ];

        foreach ($employeeData as $data) {
            $employee = Employee::create([
                'name' => $data['name'],
                'email' => $data['email'],
            ]);

            foreach ($data['companies'] as $companyName) {
                $company = $companies->get($companyName);
                $employee->companies()->attach($company);

                $projects = $company->projects()->inRandomOrder()->take(rand(1, 3))->get();
                $employee->projects()->attach($projects);
            }
        }

        $this->seedSampleTimeEntries();
    }

    private function seedSampleTimeEntries(): void
    {
        $employees = Employee::with(['companies.tasks', 'projects.company'])->get();
        $today = Carbon::today();

        foreach ($employees as $employee) {
            for ($daysBack = 1; $daysBack <= 7; $daysBack++) {
                $date = $today->copy()->subDays($daysBack);
                if ($date->isWeekend()) {
                    continue;
                }

                if ($employee->projects->isEmpty()) {
                    continue;
                }

                // Rule: one project per employee per date.
                $project = $employee->projects->random();
                $company = $project->company;

                if (! $employee->companies->contains($company)) {
                    continue;
                }

                $tasks = $company->tasks->random(min(2, $company->tasks->count()));

                foreach ($tasks as $task) {
                    TimeEntry::create([
                        'company_id' => $company->id,
                        'employee_id' => $employee->id,
                        'project_id' => $project->id,
                        'task_id' => $task->id,
                        'date' => $date,
                        'hours' => round(rand(50, 400) / 100, 2),
                    ]);
                }
            }
        }
    }
}
