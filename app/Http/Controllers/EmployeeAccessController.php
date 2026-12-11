<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Services\EmployeeAccessDirectory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeAccessController extends Controller
{
    public function __construct(private EmployeeAccessDirectory $directory) {}

    public function employees(Request $request, Team $current_team): Response
    {
        return Inertia::render('employees', [
            'employees' => $this->directory->employees($current_team, $request->user('dashboard')),
        ]);
    }

    public function roles(Request $request, Team $current_team): Response
    {
        return Inertia::render('roles', $this->directory->catalog($current_team, $request->user('dashboard')));
    }
}
