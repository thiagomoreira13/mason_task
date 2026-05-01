<?php

use App\Http\Controllers\Api\AIEntryController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\TimeEntryController;
use Illuminate\Support\Facades\Route;

Route::get('/companies', [CompanyController::class, 'index']);
Route::get('/companies/{company}/employees', [CompanyController::class, 'employees']);
Route::get('/companies/{company}/projects', [CompanyController::class, 'projects']);
Route::get('/companies/{company}/tasks', [CompanyController::class, 'tasks']);

// Returns the projects available to a specific employee inside a company.
// Used so the project dropdown shows only projects the employee is assigned to.
Route::get('/companies/{company}/employees/{employee}/projects', [CompanyController::class, 'employeeProjects']);

Route::get('/ai/status', [AIEntryController::class, 'status']);
Route::post('/ai/parse-entries', [AIEntryController::class, 'parse']);

Route::get('/time-entries', [TimeEntryController::class, 'index']);
Route::get('/time-entries/totals', [TimeEntryController::class, 'totals']);
Route::post('/time-entries', [TimeEntryController::class, 'store']);
Route::patch('/time-entries/{timeEntry}', [TimeEntryController::class, 'update']);
Route::delete('/time-entries/{timeEntry}', [TimeEntryController::class, 'destroy']);
