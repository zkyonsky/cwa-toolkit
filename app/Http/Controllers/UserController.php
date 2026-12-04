<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use App\Models\User;
use App\Models\Gov;
use App\Models\Assessee;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class UserController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return Inertia::render("users/Index", [
            "users" => User::with('roles')->get(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return Inertia::render("users/Create", [
            "roles" => Role::pluck("name")->all(),
            "govs" => Gov::select('id', 'name', 'level')->get(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            "name" => "required",
            "email" => "required",
            "password" => "required",
            "role" => "required",
        ]);

        $user = User::create([
            "name" => $data["name"],
            "email" => $data["email"],
            "password" => bcrypt($data["password"])
        ]);
        
        if ($request->assessee) { 

            $request->validate([
                "gov" => "required",
            ]);

            Assessee::create([
                "user_id" => $user->id,
                "gov_id" => $request->gov,
            ]);
        }
        
        
        $user->assignRole($data["role"]);

        return redirect()->route("users.index")->with("message", "User created successfully!");
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(User $user)
    {
        $userRole = $user->roles->pluck('name')->first();
        return Inertia::render("users/Edit", [
            "user" => $user,
            "roles" => Role::pluck("name")->all(),
            "userRole" => $userRole
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, User $user)
    {
        $data = $request->validate([
            "name" => "required",
            "email" => "required",
            "password" => "nullable",
            "role" => "required",
        ]);

        $updateData = [
            "name" => $data["name"],
            "email" => $data["email"]
        ];

        if ($data["password"]) {
            $updateData["password"] = bcrypt($data["password"]);
        }
        
        $user->update($updateData);
        $user->syncRoles($data["role"]);

        return redirect()->route("users.index")->with("message", "User updated successfully!");
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(User $user)
    {
        $user->delete();
        return redirect()->route("users.index")->with("message", "User deleted successfully!");
    }

    /**
     * Import users from CSV file.
     */
    public function importCsv(Request $request)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:2048',
        ]);

        $file = $request->file('csv_file');
        $handle = fopen($file->getRealPath(), 'r');

        // Read header row
        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            return redirect()->route("users.index")->with("message", "CSV file is empty or invalid.");
        }

        // Normalize header names (trim whitespace)
        $header = array_map('trim', $header);

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $rowNumber = 1;
        $parsedRows = [];

        while (($row = fgetcsv($handle)) !== false) {
            $rowNumber++;

            // Skip empty rows
            if (count(array_filter($row)) === 0) {
                continue;
            }

            $data = [];
            foreach ($header as $index => $key) {
                if (trim($key) !== '') {
                    $data[trim($key)] = isset($row[$index]) ? $row[$index] : null;
                }
            }

            // Validate required fields
            if (empty($data['name']) || empty($data['email']) || empty($data['password']) || empty($data['role'])) {
                $skipped++;
                $errors[] = "Row {$rowNumber}: Missing required fields (name, email, password, or role).";
                continue;
            }

            $parsedRows[] = [
                'row_number' => $rowNumber,
                'name' => trim($data['name']),
                'email' => trim($data['email']),
                'password' => trim($data['password']),
                'role' => trim($data['role']),
                'is_assessee' => isset($data['assessee']) && strtolower(trim($data['assessee'])) === 'yes',
                'gov_id' => !empty($data['gov_id']) ? trim($data['gov_id']) : null,
            ];
        }

        fclose($handle);

        if (!empty($parsedRows)) {
            // Preload existing emails, roles, and gov IDs in 3 queries instead of N queries per row
            $csvEmails = array_values(array_unique(array_column($parsedRows, 'email')));
            $csvRoles = array_values(array_unique(array_column($parsedRows, 'role')));
            $csvGovIds = array_values(array_unique(array_filter(array_column($parsedRows, 'gov_id'))));

            $existingEmails = User::whereIn('email', $csvEmails)->pluck('email')->flip()->all();
            $validRoles = Role::whereIn('name', $csvRoles)->pluck('id', 'name')->all();
            $validGovIds = !empty($csvGovIds)
                ? Gov::whereIn('id', $csvGovIds)->pluck('id')->flip()->all()
                : [];

            $now = now();
            $usersToInsert = [];
            $pendingAssignments = [];

            foreach ($parsedRows as $item) {
                $rn = $item['row_number'];

                if (isset($existingEmails[$item['email']])) {
                    $skipped++;
                    $errors[] = "Row {$rn}: Email '{$item['email']}' already exists.";
                    continue;
                }

                if (!isset($validRoles[$item['role']])) {
                    $skipped++;
                    $errors[] = "Row {$rn}: Role '{$item['role']}' does not exist.";
                    continue;
                }

                // Mark email as seen to prevent duplicates within the same CSV
                $existingEmails[$item['email']] = true;

                $usersToInsert[] = [
                    'name' => $item['name'],
                    'email' => $item['email'],
                    'password' => bcrypt($item['password']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $pendingAssignments[$item['email']] = [
                    'row_number' => $rn,
                    'role_id' => $validRoles[$item['role']],
                    'is_assessee' => $item['is_assessee'],
                    'gov_id' => $item['gov_id'],
                ];
            }

            if (!empty($usersToInsert)) {
                DB::transaction(function () use ($usersToInsert, $pendingAssignments, $validGovIds, $now, &$errors, &$imported) {
                    foreach (array_chunk($usersToInsert, 500) as $chunk) {
                        User::insert($chunk);
                    }

                    $insertedEmails = array_keys($pendingAssignments);
                    $userIdByEmail = User::whereIn('email', $insertedEmails)->pluck('id', 'email')->all();

                    $rolePivotTable = config('permission.table_names.model_has_roles', 'model_has_roles');
                    $rolePivotKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
                    $modelMorphKey = config('permission.column_names.model_morph_key', 'model_id');
                    $morphClass = (new User())->getMorphClass();

                    $roleRows = [];
                    $assesseeRows = [];

                    foreach ($pendingAssignments as $email => $meta) {
                        $userId = $userIdByEmail[$email] ?? null;
                        if (!$userId) {
                            continue;
                        }

                        $roleRows[] = [
                            $rolePivotKey => $meta['role_id'],
                            'model_type' => $morphClass,
                            $modelMorphKey => $userId,
                        ];

                        if ($meta['is_assessee']) {
                            if ($meta['gov_id'] !== null) {
                                if (isset($validGovIds[$meta['gov_id']])) {
                                    $assesseeRows[] = [
                                        'user_id' => $userId,
                                        'gov_id' => $meta['gov_id'],
                                        'created_at' => $now,
                                        'updated_at' => $now,
                                    ];
                                } else {
                                    $errors[] = "Row {$meta['row_number']}: User created but Gov ID '{$meta['gov_id']}' does not exist, assessee not assigned.";
                                }
                            } else {
                                $errors[] = "Row {$meta['row_number']}: User created but Gov ID is missing, assessee not assigned.";
                            }
                        }

                        $imported++;
                    }

                    foreach (array_chunk($roleRows, 500) as $chunk) {
                        DB::table($rolePivotTable)->insert($chunk);
                    }

                    foreach (array_chunk($assesseeRows, 500) as $chunk) {
                        Assessee::insert($chunk);
                    }
                });

                app(PermissionRegistrar::class)->forgetCachedPermissions();
            }
        }

        $message = "{$imported} user(s) imported successfully.";
        if ($skipped > 0) {
            $message .= " {$skipped} row(s) skipped.";
        }
        if (!empty($errors)) {
            $message .= " Details: " . implode(' | ', array_slice($errors, 0, 5));
            if (count($errors) > 5) {
                $message .= " ... and " . (count($errors) - 5) . " more.";
            }
        }

        return redirect()->route("users.index")->with("message", $message);
    }

    /**
     * Download CSV template for user import.
     */
    public function downloadTemplate()
    {
        $filePath = public_path('templates/user_import_template.csv');
        return response()->download($filePath, 'user_import_template.csv', [
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0'
        ]);
    }
}
