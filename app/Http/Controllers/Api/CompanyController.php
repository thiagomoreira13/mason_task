<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class CompanyController extends Controller
{
    public function index(): JsonResponse
    {
        // Companies rarely change; cache for 5 minutes to skip the query on every page load.
        $companies = Cache::remember('companies.all', 300, function () {
            return Company::query()->orderBy('name')->get(['id', 'name']);
        });

        return response()->json(['data' => $companies]);
    }

    public function employees(Company $company): JsonResponse
    {
        $employees = Cache::remember("companies.{$company->id}.employees", 300, function () use ($company) {
            return $company->employees()
                ->orderBy('name')
                ->get(['employees.id', 'employees.name'])
                ->makeHidden('pivot');
        });

        return response()->json(['data' => $employees]);
    }

    public function projects(Company $company): JsonResponse
    {
        $projects = Cache::remember("companies.{$company->id}.projects", 300, function () use ($company) {
            return $company->projects()->orderBy('name')->get(['id', 'name']);
        });

        return response()->json(['data' => $projects]);
    }

    public function tasks(Company $company): JsonResponse
    {
        $tasks = Cache::remember("companies.{$company->id}.tasks", 300, function () use ($company) {
            return $company->tasks()->orderBy('name')->get(['id', 'name']);
        });

        return response()->json(['data' => $tasks]);
    }

    public function employeeProjects(Company $company, Employee $employee): JsonResponse
    {
        // Intersection: projects that belong to the company AND are assigned to the employee.
        $projects = $employee->projects()
            ->where('projects.company_id', $company->id)
            ->orderBy('name')
            ->get(['projects.id', 'projects.name'])
            ->makeHidden('pivot');

        return response()->json(['data' => $projects]);
    }
}
