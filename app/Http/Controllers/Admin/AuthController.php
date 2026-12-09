<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AdminResetOtpMail;
use App\Models\Admin;
use Illuminate\Http\Request;
use App\Models\AdminPasswordOtp;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use App\Mail\DistributorStatusMail;
use App\Models\Beneficiary;
use Carbon\Carbon;
use App\Models\User;
use App\Models\DistributorProfile;
use Illuminate\Validation\Rule;
use App\Traits\AuditLogTrait;
use App\Models\RejectedUser;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
class AuthController extends Controller
{

    use AuditLogTrait;
    protected NotificationService $notificationService;
    public function __construct(
        NotificationService $notificationService
    ) {
        $this->notificationService = $notificationService;
    }
    public function login(Request $request)
    {
        // Validate input
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
            'remember' => 'nullable|boolean',
        ]);

        $credentials = $request->only('email', 'password');
        $remember = $request->boolean('remember');

        // Attempt login with admin guard
        if (Auth::guard('admin')->attempt($credentials, $remember)) {
            $admin = Auth::guard('admin')->user();
            // Load roles and permissions
            $admin->load('roles.permissions');

            // Get all permissions for the admin
            $permissions = $this->getAdminPermissions($admin);

            // Create token
            $token = $admin->createToken('admin-auth-token', ['admin'])->plainTextToken;

            return response()->json([
                'success' => true,
                'message' => 'Login successful',
                'data' => [
                    'admin' => [
                        'id' => $admin->id,
                        'name' => $admin->name,
                        'email' => $admin->email,
                        'roles' => $admin->roles->map(function ($role) {
                            return [
                                'id' => $role->id,
                                'name' => $role->name,
                                'slug' => $role->slug,
                            ];
                        }),
                        'created_at' => $admin->created_at,
                        'updated_at' => $admin->updated_at,
                    ],
                    'token' => $token,
                    'token_type' => 'Bearer',
                    'permissions' => $permissions
                ]
            ], 200);
        }

        // Check if admin exists for better error messages
        $admin = Admin::where('email', $request->email)->first();

        if (!$admin) {
            return response()->json([
                'success' => false,
                'message' => 'No records found with this email',
                'errors' => [
                    'email' => ['No records found with this email']
                ]
            ], 404);
        }

        if (!Hash::check($request->password, $admin->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Incorrect password provided',
                'errors' => [
                    'password' => ['Incorrect password provided']
                ]
            ], 422);
        }

        // Fallback
        return response()->json([
            'success' => false,
            'message' => 'Invalid credentials provided',
            'errors' => [
                'email' => ['Invalid credentials provided']
            ]
        ], 422);
    }
    // public function login(Request $request)
    // {
    //     try {
    //         $request->validate([
    //             'email'    => 'required|email',
    //             'password' => 'required|string',
    //             'remember' => 'nullable|boolean',
    //         ]);

    //         $credentials = $request->only('email', 'password');
    //         $remember = $request->boolean('remember');

    //         // Attempt login with admin guard
    //         if (Auth::guard('admin')->attempt($credentials, $remember)) {

    //             $admin = Auth::guard('admin')->user();

    //             // ============================================
    //             // LOAD RELATIONSHIPS
    //             // ============================================
    //             $admin->load([
    //                 'roles.permissions',
    //                 'warehouseAssignments' => function ($query) {
    //                     $query->with([
    //                         'warehouse:id,name,code,city,state,is_active,is_default',
    //                         'role:id,name,slug,description',
    //                     ])
    //                         ->orderByDesc('is_primary')
    //                         ->orderBy('warehouse_id');
    //                 },
    //                 'primaryWarehouse.warehouse',
    //             ]);

    //             // ============================================
    //             // CHECK: ROLE ASSIGNED HAI YA NAHI
    //             // ============================================
    //             if ($admin->roles->isEmpty()) {

    //                 // Logout kar do kyunki role ke bina access nahi milega
    //                 Auth::guard('admin')->logout();

    //                 // Log failed login
    //                 $this->logAudit(
    //                     'login_failed',
    //                     'auth',
    //                     null,
    //                     [
    //                         'admin_id' => $admin->id,
    //                         'email'    => $admin->email,
    //                         'status'   => 'failed',
    //                         'reason'   => 'no_role_assigned',
    //                     ],
    //                     $admin->id
    //                 );

    //                 return response()->json([
    //                     'success' => false,
    //                     'message' => 'No role assigned to this admin. Please contact administrator.',
    //                     'errors'  => [
    //                         'role' => [
    //                             'No role assigned to this admin account'
    //                         ]
    //                     ]
    //                 ], 403);
    //             }

    //             // ============================================
    //             // PERMISSIONS
    //             // ============================================
    //             $permissions         = $this->getAdminPermissions($admin);
    //             $detailedPermissions = $this->getDetailedPermissions($admin);

    //             // ============================================
    //             // GLOBAL ROLES
    //             // ============================================
    //             $globalRoles = $admin->roles->map(function ($role) {
    //                 return [
    //                     'id'          => $role->id,
    //                     'name'        => $role->name,
    //                     'slug'        => $role->slug,
    //                     'description' => $role->description,
    //                 ];
    //             })->values();

    //             // ============================================
    //             // WAREHOUSE ASSIGNMENTS
    //             // ============================================
    //             $warehouseAssignments = $admin->warehouseAssignments->map(function ($assignment) {
    //                 return [
    //                     'id' => $assignment->id,

    //                     'warehouse' => $assignment->warehouse ? [
    //                         'id'         => $assignment->warehouse->id,
    //                         'name'       => $assignment->warehouse->name,
    //                         'code'       => $assignment->warehouse->code,
    //                         'city'       => $assignment->warehouse->city,
    //                         'state'      => $assignment->warehouse->state,
    //                         'is_active'  => $assignment->warehouse->is_active,
    //                         'is_default' => $assignment->warehouse->is_default,
    //                     ] : null,

    //                     'role' => $assignment->role ? [
    //                         'id'          => $assignment->role->id,
    //                         'name'        => $assignment->role->name,
    //                         'slug'        => $assignment->role->slug,
    //                         'description' => $assignment->role->description,
    //                     ] : null,

    //                     'role_id'   => $assignment->role_id,
    //                     'role_slug' => $assignment->role?->slug,

    //                     'is_primary' => (bool) $assignment->is_primary,
    //                     'is_active'  => (bool) $assignment->is_active,
    //                     'is_current' => $assignment->is_current,

    //                     'assigned_from'  => $assignment->assigned_from?->toDateString(),
    //                     'assigned_until' => $assignment->assigned_until?->toDateString(),

    //                     'notes'       => $assignment->notes,
    //                     'assigned_by' => $assignment->assigned_by,
    //                     'created_at'  => $assignment->created_at,
    //                     'updated_at'  => $assignment->updated_at,
    //                 ];
    //             });

    //             // ============================================
    //             // GROUP BY ROLE SLUG (warehouse ke bina bhi roles dikhenge)
    //             // ============================================
    //             $warehousesByRole = $admin->roles->mapWithKeys(function ($role) use ($admin) {

    //                 $assignments = $admin->warehouseAssignments
    //                     ->where('is_active', true)
    //                     ->where('role_id', $role->id)
    //                     ->map(function ($assignment) {
    //                         return [
    //                             'id'             => $assignment->id,
    //                             'warehouse_id'   => $assignment->warehouse_id,
    //                             'warehouse_name' => $assignment->warehouse?->name,
    //                             'warehouse_code' => $assignment->warehouse?->code,
    //                             'role_id'        => $assignment->role_id,
    //                             'role_name'      => $assignment->role?->name,
    //                             'role_slug'      => $assignment->role?->slug,
    //                             'is_primary'     => (bool) $assignment->is_primary,
    //                             'assigned_from'  => $assignment->assigned_from?->toDateString(),
    //                             'assigned_until' => $assignment->assigned_until?->toDateString(),
    //                         ];
    //                     })->values();

    //                 return [
    //                     $role->slug => [
    //                         'role_id'              => $role->id,
    //                         'role_name'            => $role->name,
    //                         'role_slug'            => $role->slug,
    //                         'description'          => $role->description,
    //                         'warehouses'           => $assignments,
    //                         'has_warehouse_access' => $assignments->isNotEmpty(),
    //                     ]
    //                 ];
    //             });

    //             // ============================================
    //             // PRIMARY WAREHOUSE
    //             // ============================================
    //             $primaryWarehouse = $admin->primaryWarehouse?->warehouse
    //                 ? [
    //                     'id'        => $admin->primaryWarehouse->warehouse->id,
    //                     'name'      => $admin->primaryWarehouse->warehouse->name,
    //                     'code'      => $admin->primaryWarehouse->warehouse->code,
    //                     'city'      => $admin->primaryWarehouse->warehouse->city,
    //                     'role_id'   => $admin->primaryWarehouse->role_id,
    //                     'role_name' => $admin->primaryWarehouse->role?->name,
    //                     'role_slug' => $admin->primaryWarehouse->role?->slug,
    //                 ]
    //                 : null;

    //             // ============================================
    //             // QUICK CHECKS
    //             // ============================================
    //             $activeWarehouseIds = $admin->warehouseAssignments
    //                 ->where('is_active', true)
    //                 ->pluck('warehouse_id')->unique()->values();

    //             // ============================================
    //             // CREATE TOKEN
    //             // ============================================
    //             $token = $admin->createToken(
    //                 'admin-auth-token',
    //                 ['admin']
    //             )->plainTextToken;

    //             // ============================================
    //             // LOG SUCCESSFUL LOGIN
    //             // ============================================
    //             $this->logAudit(
    //                 'login',
    //                 'auth',
    //                 $admin->toArray(),
    //                 [
    //                     'admin_id'      => $admin->id,
    //                     'email'         => $admin->email,
    //                     'status'        => 'success',
    //                     'login_method'  => 'email_password',
    //                 ],
    //                 $admin->id
    //             );

    //             // ============================================
    //             // RESPONSE
    //             // ============================================
    //             return response()->json([
    //                 'success' => true,
    //                 'message' => 'Login successful',
    //                 'data' => [
    //                     'admin' => [
    //                         'id'            => $admin->id,
    //                         'name'          => $admin->name,
    //                         'email'         => $admin->email,
    //                         'profile_image' => $admin->profile_image
    //                             ? url('storage/' . $admin->profile_image)
    //                             : null,
    //                         'created_at'    => $admin->created_at,
    //                         'updated_at'    => $admin->updated_at,
    //                     ],

    //                     'token'      => $token,
    //                     'token_type' => 'Bearer',

    //                     'roles'                 => $globalRoles,

    //                     'permissions_details'   => $detailedPermissions,
    //                     'permissions_grouped'   => $this->getGroupedPermissions($admin),

    //                     'warehouse_assignments' => $warehouseAssignments,
    //                     'warehouses_by_role'    => $warehousesByRole,

    //                     'primary_warehouse'     => $primaryWarehouse,

    //                     'has_warehouse_access'  => $activeWarehouseIds->isNotEmpty(),
    //                 ]
    //             ], 200);
    //         }

    //         // ============================================
    //         // CHECK IF ADMIN EXISTS
    //         // ============================================
    //         $admin = Admin::where('email', $request->email)->first();

    //         if (!$admin) {

    //             $this->logAudit(
    //                 'login_failed',
    //                 'auth',
    //                 null,
    //                 [
    //                     'email'  => $request->email,
    //                     'status' => 'failed',
    //                     'reason' => 'admin_not_found',
    //                 ],
    //                 null
    //             );

    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'User not found with this email address',
    //                 'errors'  => [
    //                     'email' => [
    //                         'User not found with this email address'
    //                     ]
    //                 ]
    //             ], 404);
    //         }

    //         // ============================================
    //         // CHECK PASSWORD
    //         // ============================================
    //         if (!Hash::check($request->password, $admin->password)) {

    //             $this->logAudit(
    //                 'login_failed',
    //                 'auth',
    //                 null,
    //                 [
    //                     'admin_id' => $admin->id,
    //                     'email'    => $admin->email,
    //                     'status'   => 'failed',
    //                     'reason'   => 'incorrect_password',
    //                 ],
    //                 $admin->id
    //             );

    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Incorrect password provided',
    //                 'errors'  => [
    //                     'password' => [
    //                         'Incorrect password provided'
    //                     ]
    //                 ]
    //             ], 422);
    //         }

    //         // ============================================
    //         // FALLBACK
    //         // ============================================
    //         $this->logAudit(
    //             'login_failed',
    //             'auth',
    //             null,
    //             [
    //                 'admin_id' => $admin->id,
    //                 'email'    => $admin->email,
    //                 'status'   => 'failed',
    //                 'reason'   => 'invalid_credentials',
    //             ],
    //             $admin->id
    //         );

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Invalid credentials provided',
    //             'errors'  => [
    //                 'email' => [
    //                     'Invalid credentials provided'
    //                 ]
    //             ]
    //         ], 422);
    //     } catch (\Exception $e) {

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to login, please try again',
    //             'error'   => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function showHtml($id)
    {
        $user = \App\Models\User::with('distributorProfile')
            ->where('account_type', 'distributor')
            ->where('distributor_id', $id)
            ->firstOrFail();

        return view('distributor.profile', compact('user'));
    }

    public function logout(Request $request)
    {
        try {
            // Revoke the current access token
            $admin = $request->user('admin');

            if ($admin && $admin->currentAccessToken()) {
                $this->logAudit(
                    'logout',
                    'auth',
                    $admin->toArray(),
                    [
                        'admin_id' => $admin->id,
                        'email' => $admin->email,
                        'session_id' => $admin->currentAccessToken()->id ?? null,
                        'status' => 'success'
                    ],
                    $admin->id
                );

                $admin->currentAccessToken()->delete();
            }

            return response()->json([
                'success' => true,
                'message' => 'Logout successful'
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to logout, please try again',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get the authenticated Admin.
     *
     * @return \Illuminate\Http\JsonResponse
     */

    public function me(Request $request)
    {
        try {
            $admin = $request->user();

            if (!$admin || !$admin instanceof \App\Models\Admin) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            // ============================================
            // LOAD RELATIONSHIPS
            // ============================================
            $admin->load([
                'roles.permissions',
                'warehouseAssignments' => function ($query) {
                    $query->with([
                        'warehouse:id,name,code,city,state,is_active,is_default',
                        'role:id,name,slug,description',
                    ])
                        ->orderByDesc('is_primary')
                        ->orderBy('warehouse_id');
                },
                'primaryWarehouse.warehouse',
            ]);

            $permissions         = $this->getAdminPermissions($admin);
            $detailedPermissions = $this->getDetailedPermissions($admin);

            // ============================================
            // WAREHOUSE ASSIGNMENTS
            // ============================================
            $warehouseAssignments = $admin->warehouseAssignments->map(function ($assignment) {
                return [
                    'id' => $assignment->id,

                    'warehouse' => $assignment->warehouse ? [
                        'id'         => $assignment->warehouse->id,
                        'name'       => $assignment->warehouse->name,
                        'code'       => $assignment->warehouse->code,
                        'city'       => $assignment->warehouse->city,
                        'state'      => $assignment->warehouse->state,
                        'is_active'  => $assignment->warehouse->is_active,
                        'is_default' => $assignment->warehouse->is_default,
                    ] : null,

                    'role' => $assignment->role ? [
                        'id'          => $assignment->role->id,
                        'name'        => $assignment->role->name,
                        'slug'        => $assignment->role->slug,
                        'description' => $assignment->role->description,
                    ] : null,

                    // Keep role_id + slug for quick checks
                    'role_id'   => $assignment->role_id,
                    'role_slug' => $assignment->role?->slug,

                    'is_primary' => (bool) $assignment->is_primary,
                    'is_active'  => (bool) $assignment->is_active,
                    'is_current' => $assignment->is_current,

                    'assigned_from'  => $assignment->assigned_from?->toDateString(),
                    'assigned_until' => $assignment->assigned_until?->toDateString(),

                    'notes'       => $assignment->notes,
                    'assigned_by' => $assignment->assigned_by,
                    'created_at'  => $assignment->created_at,
                    'updated_at'  => $assignment->updated_at,
                ];
            });

            // ============================================
            // GLOBAL ROLES (always present, even without warehouse)
            // ============================================
            $globalRoles = $admin->roles->map(function ($role) {
                return [
                    'id'          => $role->id,
                    'name'        => $role->name,
                    'slug'        => $role->slug,
                    'description' => $role->description,
                ];
            })->values();

            // ============================================
            // GROUP BY ROLE SLUG
            // Har global role ke saath uske warehouses (empty bhi ho sakte hain)
            // ============================================
            $warehousesByRole = $admin->roles->mapWithKeys(function ($role) use ($admin) {

                $assignments = $admin->warehouseAssignments
                    ->where('is_active', true)
                    ->where('role_id', $role->id)
                    ->map(function ($assignment) {
                        return [
                            'id'             => $assignment->id,
                            'warehouse_id'   => $assignment->warehouse_id,
                            'warehouse_name' => $assignment->warehouse?->name,
                            'warehouse_code' => $assignment->warehouse?->code,
                            'role_id'        => $assignment->role_id,
                            'role_name'      => $assignment->role?->name,
                            'role_slug'      => $assignment->role?->slug,
                            'is_primary'     => (bool) $assignment->is_primary,
                            'assigned_from'  => $assignment->assigned_from?->toDateString(),
                            'assigned_until' => $assignment->assigned_until?->toDateString(),
                        ];
                    })->values();

                return [
                    $role->slug => [
                        'role_id'     => $role->id,
                        'role_name'   => $role->name,
                        'role_slug'   => $role->slug,
                        'description' => $role->description,
                        'warehouses'  => $assignments,
                        'has_warehouse_access' => $assignments->isNotEmpty(),
                    ]
                ];
            });

            // ============================================
            // PRIMARY WAREHOUSE
            // ============================================
            $primaryWarehouse = $admin->primaryWarehouse?->warehouse
                ? [
                    'id'        => $admin->primaryWarehouse->warehouse->id,
                    'name'      => $admin->primaryWarehouse->warehouse->name,
                    'code'      => $admin->primaryWarehouse->warehouse->code,
                    'city'      => $admin->primaryWarehouse->warehouse->city,
                    'role_id'   => $admin->primaryWarehouse->role_id,
                    'role_name' => $admin->primaryWarehouse->role?->name,
                    'role_slug' => $admin->primaryWarehouse->role?->slug,
                ]
                : null;

            // ============================================
            // QUICK CHECKS
            // ============================================
            $activeWarehouseIds = $admin->warehouseAssignments
                ->where('is_active', true)
                ->pluck('warehouse_id')->unique()->values();

            $activeWarehouseRoles = $admin->warehouseAssignments
                ->where('is_active', true)
                ->pluck('role.slug')
                ->filter()->unique()->values();

            // ============================================
            // RESPONSE
            // ============================================
            return response()->json([
                'success' => true,
                'data' => [
                    'admin' => [
                        'id'            => $admin->id,
                        'name'          => $admin->name,
                        'email'         => $admin->email,
                        'profile_image' => $admin->profile_image
                            ? asset('storage/' . $admin->profile_image) : null,
                        'warehouse_name' => $admin->primaryWarehouse?->warehouse?->name,
                        'warehouse_code' => $admin->primaryWarehouse?->warehouse?->code,


                        'created_at' => $admin->created_at,
                        'updated_at' => $admin->updated_at,
                    ],

                    // 'permissions_details' => $detailedPermissions,
                    'permissions_grouped' => $this->getGroupedPermissions($admin),

                    'roles'                 => $globalRoles,

                    // 'warehouse_assignments' => $warehouseAssignments,
                    // 'warehouses_by_role'    => $warehousesByRole,

                    // 'primary_warehouse'     => $primaryWarehouse,

                    'has_warehouse_access'  => $activeWarehouseIds->isNotEmpty(),
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to get admin data',
                'error'   => $e->getMessage()
            ], 422);
        }
    }

    private function getAdminPermissions($admin): array
    {
        $permissions = [];

        // Global role permissions
        foreach ($admin->roles as $role) {
            foreach ($role->permissions as $permission) {
                $permissions[] = $permission->slug;
            }
        }

        // Warehouse-specific role permissions
        foreach ($admin->warehouseAssignments as $assignment) {
            if (!$assignment->is_active || !$assignment->role) {
                continue;
            }

            foreach ($assignment->role->permissions as $permission) {
                $permissions[] = $permission->slug;
            }
        }

        return array_values(array_unique($permissions));
    }

    private function getDetailedPermissions($admin): array
    {
        $permissions = [];
        $seen = [];

        // Global role permissions
        foreach ($admin->roles as $role) {
            foreach ($role->permissions as $permission) {
                if (in_array($permission->id, $seen)) {
                    continue;
                }

                $permissions[] = [
                    'id'         => $permission->id,
                    'name'       => $permission->name,
                    'slug'       => $permission->slug,
                    'module'     => $permission->module,
                    'action'     => $permission->action,
                    'source'     => 'global_role',
                    'created_at' => $permission->created_at,
                    'updated_at' => $permission->updated_at,
                ];

                $seen[] = $permission->id;
            }
        }

        // Warehouse-specific role permissions
        foreach ($admin->warehouseAssignments as $assignment) {
            if (!$assignment->is_active || !$assignment->role) {
                continue;
            }

            foreach ($assignment->role->permissions as $permission) {
                if (in_array($permission->id, $seen)) {
                    continue;
                }

                $permissions[] = [
                    'id'         => $permission->id,
                    'name'       => $permission->name,
                    'slug'       => $permission->slug,
                    'module'     => $permission->module,
                    'action'     => $permission->action,
                    'source'     => 'warehouse_role',
                    'created_at' => $permission->created_at,
                    'updated_at' => $permission->updated_at,
                ];

                $seen[] = $permission->id;
            }
        }

        return $permissions;
    }
    private function getGroupedPermissions($admin): array
    {
        $grouped = [];
        // dd($admin);
        // Global role permissions
        foreach ($admin->roles as $role) {
            foreach ($role->permissions as $permission) {
                $grouped[$permission->module][] = $permission->action;
            }
        }

        // Warehouse-specific role permissions
        foreach ($admin->warehouseAssignments as $assignment) {
            if (!$assignment->is_active || !$assignment->role) {
                continue;
            }

            foreach ($assignment->role->permissions as $permission) {
                $grouped[$permission->module][] = $permission->action;
            }
        }

        // Deduplicate actions per module
        return array_map(
            fn($actions) => array_values(array_unique($actions)),
            $grouped
        );
    }

    // public function me(Request $request)
    // {
    //     try {
    //         $admin = $request->user();

    //         if (!$admin || !$admin instanceof \App\Models\Admin) {
    //             return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    //         }

    //         // ============================================
    //         // LOAD RELATIONSHIPS
    //         // ============================================
    //         $admin->load([
    //             'roles.permissions',
    //             'warehouseAssignments' => function ($query) {
    //                 $query->with([
    //                     'warehouse:id,name,code,city,state,is_active,is_default',
    //                     'role:id,name,slug,description',
    //                     'role.permissions', //  IMPORTANT: warehouse role ki permissions load karo
    //                 ])
    //                     ->orderByDesc('is_primary')
    //                     ->orderBy('warehouse_id');
    //             },
    //             'primaryWarehouse.warehouse',
    //         ]);

    //         $permissions         = $this->getAdminPermissions($admin);
    //         $detailedPermissions = $this->getDetailedPermissions($admin);

    //         // ============================================
    //         // WAREHOUSE ASSIGNMENTS
    //         // ============================================
    //         $warehouseAssignments = $admin->warehouseAssignments->map(function ($assignment) {
    //             return [
    //                 'id' => $assignment->id,

    //                 'warehouse' => $assignment->warehouse ? [
    //                     'id'         => $assignment->warehouse->id,
    //                     'name'       => $assignment->warehouse->name,
    //                     'code'       => $assignment->warehouse->code,
    //                     'city'       => $assignment->warehouse->city,
    //                     'state'      => $assignment->warehouse->state,
    //                     'is_active'  => $assignment->warehouse->is_active,
    //                     'is_default' => $assignment->warehouse->is_default,
    //                 ] : null,

    //                 'role' => $assignment->role ? [
    //                     'id'          => $assignment->role->id,
    //                     'name'        => $assignment->role->name,
    //                     'slug'        => $assignment->role->slug,
    //                     'description' => $assignment->role->description,
    //                 ] : null,

    //                 'role_id'   => $assignment->role_id,
    //                 'role_slug' => $assignment->role?->slug,

    //                 'is_primary' => (bool) $assignment->is_primary,
    //                 'is_active'  => (bool) $assignment->is_active,
    //                 'is_current' => $assignment->is_current,

    //                 'assigned_from'  => $assignment->assigned_from?->toDateString(),
    //                 'assigned_until' => $assignment->assigned_until?->toDateString(),

    //                 'notes'       => $assignment->notes,
    //                 'assigned_by' => $assignment->assigned_by,
    //                 'created_at'  => $assignment->created_at,
    //                 'updated_at'  => $assignment->updated_at,
    //             ];
    //         });

    //         // ============================================
    //         // GLOBAL ROLES (deduplicated with permissions)
    //         // ============================================
    //         $globalRoles = $admin->roles
    //             ->unique('id')
    //             ->map(function ($role) {
    //                 return [
    //                     'id'          => $role->id,
    //                     'name'        => $role->name,
    //                     'slug'        => $role->slug,
    //                     'description' => $role->description,

    //                     // ðŸ‘‡ Har role ki apni grouped permissions
    //                     'permissions' => $role->permissions
    //                         ->groupBy(fn($p) => $p->module ?? 'general')
    //                         ->map(fn($group) => $group->pluck('action')->unique()->values())
    //                         ->toArray(),

    //                     'permissions_count' => $role->permissions->count(),
    //                 ];
    //             })
    //             ->values();

    //         // ============================================
    //         // PRIMARY WAREHOUSE
    //         // ============================================
    //         $primaryWarehouse = $admin->primaryWarehouse?->warehouse
    //             ? [
    //                 'id'        => $admin->primaryWarehouse->warehouse->id,
    //                 'name'      => $admin->primaryWarehouse->warehouse->name,
    //                 'code'      => $admin->primaryWarehouse->warehouse->code,
    //                 'city'      => $admin->primaryWarehouse->warehouse->city,
    //                 'role_id'   => $admin->primaryWarehouse->role_id,
    //                 'role_name' => $admin->primaryWarehouse->role?->name,
    //                 'role_slug' => $admin->primaryWarehouse->role?->slug,
    //             ]
    //             : null;

    //         // ============================================
    //         // QUICK CHECKS
    //         // ============================================
    //         $activeWarehouseIds = $admin->warehouseAssignments
    //             ->where('is_active', true)
    //             ->pluck('warehouse_id')->unique()->values();

    //         // ============================================
    //         // RESPONSE
    //         // ============================================
    //         return response()->json([
    //             'success' => true,
    //             'data' => [
    //                 'admin' => [
    //                     'id'            => $admin->id,
    //                     'name'          => $admin->name,
    //                     'email'         => $admin->email,
    //                     'profile_image' => $admin->profile_image
    //                         ? asset('storage/' . $admin->profile_image) : null,

    //                     'warehouse_name' => $admin->primaryWarehouse?->warehouse?->name,
    //                     'warehouse_code' => $admin->primaryWarehouse?->warehouse?->code,

    //                     'created_at' => $admin->created_at,
    //                     'updated_at' => $admin->updated_at,
    //                 ],

    //                 'permissions_grouped' => $this->getGroupedPermissions($admin),

    //                 'roles' => $globalRoles,

    //                 'has_warehouse_access' => $activeWarehouseIds->isNotEmpty(),
    //             ]
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to get admin data',
    //             'error'   => $e->getMessage()
    //         ], 422);
    //     }
    // }

    // /**
    //  * Get flat array of permission slugs for an admin.
    //  * Includes both:
    //  *   - Global role permissions
    //  *   - Warehouse-specific role permissions
    //  */
    // private function getAdminPermissions($admin): array
    // {
    //     $permissions = [];

    //     // Global role permissions
    //     foreach ($admin->roles as $role) {
    //         foreach ($role->permissions as $permission) {
    //             $permissions[] = $permission->slug;
    //         }
    //     }

    //     // Warehouse-specific role permissions
    //     foreach ($admin->warehouseAssignments as $assignment) {
    //         if (!$assignment->is_active || !$assignment->role) {
    //             continue;
    //         }

    //         foreach ($assignment->role->permissions as $permission) {
    //             $permissions[] = $permission->slug;
    //         }
    //     }

    //     return array_values(array_unique($permissions));
    // }

    // /**
    //  * Get detailed permission objects for an admin.
    //  * Includes both:
    //  *   - Global role permissions
    //  *   - Warehouse-specific role permissions
    //  */
    // private function getDetailedPermissions($admin): array
    // {
    //     $permissions = [];
    //     $seen = [];

    //     // Global role permissions
    //     foreach ($admin->roles as $role) {
    //         foreach ($role->permissions as $permission) {
    //             if (in_array($permission->id, $seen)) {
    //                 continue;
    //             }

    //             $permissions[] = [
    //                 'id'         => $permission->id,
    //                 'name'       => $permission->name,
    //                 'slug'       => $permission->slug,
    //                 'module'     => $permission->module,
    //                 'action'     => $permission->action,
    //                 'source'     => 'global_role',
    //                 'created_at' => $permission->created_at,
    //                 'updated_at' => $permission->updated_at,
    //             ];

    //             $seen[] = $permission->id;
    //         }
    //     }

    //     // Warehouse-specific role permissions
    //     foreach ($admin->warehouseAssignments as $assignment) {
    //         if (!$assignment->is_active || !$assignment->role) {
    //             continue;
    //         }

    //         foreach ($assignment->role->permissions as $permission) {
    //             if (in_array($permission->id, $seen)) {
    //                 continue;
    //             }

    //             $permissions[] = [
    //                 'id'         => $permission->id,
    //                 'name'       => $permission->name,
    //                 'slug'       => $permission->slug,
    //                 'module'     => $permission->module,
    //                 'action'     => $permission->action,
    //                 'source'     => 'warehouse_role',
    //                 'created_at' => $permission->created_at,
    //                 'updated_at' => $permission->updated_at,
    //             ];

    //             $seen[] = $permission->id;
    //         }
    //     }

    //     return $permissions;
    // }

    // /**
    //  * Get permissions grouped by module.
    //  */
    // private function getGroupedPermissions($admin): array
    // {
    //     $grouped = [];

    //     // ============================================
    //     // SIRF WAREHOUSE-SPECIFIC ROLE PERMISSIONS
    //     // (Global roles ki permissions NOT included)
    //     // ============================================
    //     foreach ($admin->warehouseAssignments as $assignment) {
    //         if (!$assignment->is_active || !$assignment->role) {
    //             continue;
    //         }

    //         foreach ($assignment->role->permissions as $permission) {
    //             $module = $permission->module ?? 'general';
    //             $grouped[$module][] = $permission->action;
    //         }
    //     }

    //     // Deduplicate actions per module
    //     return array_map(
    //         fn($actions) => array_values(array_unique($actions)),
    //         $grouped
    //     );
    // }


    // private function getAdminPermissions($admin)
    // {
    //     $permissions = [];
    //     foreach ($admin->roles as $role) {
    //         foreach ($role->permissions as $permission) {
    //             $permissions[] = $permission->slug;
    //         }
    //     }
    //     return array_values(array_unique($permissions));
    // }

    // /**
    //  * Get detailed permission objects for an admin.
    //  */
    // private function getDetailedPermissions($admin)
    // {
    //     $permissions = [];
    //     $seen = [];

    //     foreach ($admin->roles as $role) {
    //         foreach ($role->permissions as $permission) {
    //             if (!in_array($permission->id, $seen)) {
    //                 $permissions[] = [
    //                     'id' => $permission->id,
    //                     'name' => $permission->name,
    //                     'slug' => $permission->slug,
    //                     'module' => $permission->module,
    //                     'action' => $permission->action,
    //                     'created_at' => $permission->created_at,
    //                     'updated_at' => $permission->updated_at,
    //                 ];
    //                 $seen[] = $permission->id;
    //             }
    //         }
    //     }

    //     return $permissions;
    // }

    // /**
    //  * Get permissions grouped by module.
    //  */
    // private function getGroupedPermissions($admin)
    // {
    //     $grouped = [];
    //     $seen = [];

    //     foreach ($admin->roles as $role) {
    //         foreach ($role->permissions as $permission) {
    //             if (!in_array($permission->id, $seen)) {
    //                 if (!isset($grouped[$permission->module])) {
    //                     $grouped[$permission->module] = [];
    //                 }
    //                 $grouped[$permission->module][] = [
    //                     'id' => $permission->id,
    //                     'name' => $permission->name,
    //                     'slug' => $permission->slug,
    //                     'action' => $permission->action,
    //                 ];
    //                 $seen[] = $permission->id;
    //             }
    //         }
    //     }

    //     return $grouped;
    // }

    /**
     * Get all permissions for an admin.
     *
     * @param \App\Models\Admin $admin
     * @return array
     */
    // private function getAdminPermissions($admin)
    // {
    //     $permissions = [];
    //     foreach ($admin->roles as $role) {
    //         foreach ($role->permissions as $permission) {
    //             $permissions[] = $permission->slug;
    //         }
    //     }
    //     return array_values(array_unique($permissions));
    // }

    public function sendResetOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);
        $admin = Admin::where('email', $request->email)->first();

        if (!$admin) {
            return response()->json([
                'success' => false,
                'message' => 'Admin not found with this email address',
                'errors' => [
                    'email' => ['Admin not found with this email address']
                ]
            ], 404);
        }

        $otp = random_int(100000, 999999);

        AdminPasswordOtp::updateOrCreate(
            ['email' => $request->email],
            [
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(10),
            ]
        );

        // Send OTP email
        // Mail::to($request->email)->send(new AdminResetOtpMail($otp));
        Mail::mailer('mailgun')->to($request->email)->send(new AdminResetOtpMail($otp));

        return response()->json([
            'success' => true,
            'message' => 'OTP sent successfully to your email address',
            'otp'     => $otp,
            'data' => [
                'email' => $request->email,
                'expires_in' => '10 minutes'
            ]
        ], 200);
    }

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'otp'   => 'required|digits:6',
        ]);

        $record = AdminPasswordOtp::where('email', $request->email)->first();

        if (!$record) {
            return response()->json([
                'success' => false,
                'message' => 'OTP record not found. Please request a new OTP',
                'errors' => [
                    'email' => ['OTP record not found. Please request a new OTP']
                ]
            ], 404);
        }

        if (Carbon::now()->gt($record->expires_at)) {
            // Delete expired OTP
            $record->delete();

            return response()->json([
                'success' => false,
                'message' => 'OTP has expired. Please request a new OTP',
                'errors' => [
                    'otp' => ['OTP has expired. Please request a new OTP']
                ]
            ], 410);
        }

        if ($request->otp != $record->otp) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid OTP entered. Please try again',
                'errors' => [
                    'otp' => ['Invalid OTP entered. Please try again']
                ]
            ], 422);
        }

        // Generate a temporary token for password reset
        $admin = Admin::where('email', $request->email)->first();
        $resetToken = $admin->createToken('password-reset-token', ['password-reset'], now()->addMinutes(10))->plainTextToken;

        // Delete OTP record after successful verification
        $record->delete();

        return response()->json([
            'success' => true,
            'message' => 'OTP verified successfully',
            'data' => [
                'email' => $request->email,
                'reset_token' => $resetToken,
                'expires_in' => '10 minutes'
            ]
        ], 200);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|min:8|confirmed',
            'reset_token' => 'required|string'
        ]);

        try {
            // Find the admin by email
            $admin = Admin::where('email', $request->email)->first();

            if (!$admin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Admin not found with this email address',
                    'errors' => [
                        'email' => ['Admin not found with this email address']
                    ]
                ], 404);
            }

            // Find the token in the database
            $tokenRecord = \Laravel\Sanctum\PersonalAccessToken::findToken($request->reset_token);

            if (!$tokenRecord) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid or expired reset token',
                    'errors' => [
                        'reset_token' => ['Invalid or expired reset token']
                    ]
                ], 422);
            }

            // Check if token belongs to the admin
            if ($tokenRecord->tokenable_id != $admin->id || $tokenRecord->tokenable_type != Admin::class) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid reset token',
                    'errors' => [
                        'reset_token' => ['Invalid reset token']
                    ]
                ], 400);
            }

            // Check if token has the correct ability
            if (!$tokenRecord->can('password-reset')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid reset token purpose',
                    'errors' => [
                        'reset_token' => ['Invalid reset token purpose']
                    ]
                ], 400);
            }

            // Check if token is expired
            if ($tokenRecord->expires_at && Carbon::now()->gt($tokenRecord->expires_at)) {
                $tokenRecord->delete();
                return response()->json([
                    'success' => false,
                    'message' => 'Reset token has expired',
                    'errors' => [
                        'reset_token' => ['Reset token has expired']
                    ]
                ], 422);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired reset token',
                'errors' => [
                    'reset_token' => ['Invalid or expired reset token']
                ]
            ], 422);
        }

        // Update password
        $admin->update([
            'password' => Hash::make($request->password),
        ]);

        // Delete all tokens for this admin to force re-login
        $admin->tokens()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Password reset successfully. Please login with your new password'
        ], 200);
    }


    public function update(Request $request)
    {
        try {
            $admin = $request->user();

            if (!$admin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized access'
                ], 401);
            }

            $request->validate([
                'name'         => 'required|string|max:150',
                'email'        => 'required|email|unique:admins,email,' . $admin->id,
                'password'     => 'nullable|string|min:6',
                'profile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            ]);

            $admin->name = $request->name;
            $admin->email = $request->email;

            // Update password
            if ($request->filled('password')) {
                $admin->password = Hash::make($request->password);
            }

            // Update profile image
            if ($request->hasFile('profile_image')) {

                // Delete old profile image
                if ($admin->profile_image && Storage::disk('public')->exists($admin->profile_image)) {
                    Storage::disk('public')->delete($admin->profile_image);
                }

                // Store new image
                $admin->profile_image = $request->file('profile_image')
                    ->store('admin/profile-images', 'public');
            }

            $admin->save();

            return response()->json([
                'success' => true,
                'message' => 'Profile updated successfully',
                'data' => [
                    'admin' => $admin
                ]
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Failed to update profile',
                'errors' => [
                    'auth' => ['Failed to update profile']
                ]
            ], 422);
        }
    }

    // public function update(Request $request)
    // {
    //     try {
    //         $admin = $request->user();

    //         if (!$admin) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Unauthorized access'
    //             ], 401);
    //         }

    //         $request->validate([
    //             'name'         => 'required|string|max:150',
    //             'email'        => 'required|email|unique:admins,email,' . $admin->id,
    //             'password'     => 'nullable|string|min:6',
    //             'profile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
    //         ]);

    //         $admin->name = $request->name;
    //         $admin->email = $request->email;

    //         // Update password
    //         if ($request->filled('password')) {
    //             $admin->password = Hash::make($request->password);
    //         }

    //         // Update profile image
    //         if ($request->hasFile('profile_image')) {

    //             // Delete old profile image
    //             if ($admin->profile_image && Storage::disk('public')->exists($admin->profile_image)) {
    //                 Storage::disk('public')->delete($admin->profile_image);
    //             }

    //             // Store new image
    //             $admin->profile_image = $request->file('profile_image')
    //                 ->store('admin/profile-images', 'public');
    //         }

    //         $admin->save();

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Profile updated successfully',
    //             'data' => [
    //                 'admin' => $admin
    //             ]
    //         ], 200);
    //     } catch (\Illuminate\Validation\ValidationException $e) {

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Validation failed',
    //             'errors' => $e->errors()
    //         ], 422);
    //     } catch (\Exception $e) {

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to update profile',
    //             'errors' => [
    //                 'auth' => ['Failed to update profile']
    //             ]
    //         ], 422);
    //     }
    // }
    public function getRegisteredUsers(Request $request)
    {
        try {
            $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

            // =========================================================
            // 1. GLOBAL STATS (always full system counts)
            // =========================================================
            $stats = [
                'total_users'     => User::count(),
                'active_users'    => User::where('is_active', true)->count(),
                'inactive_users'  => User::where('is_active', false)
                    ->orWhereNull('is_active')->count(),
                'distributors'    => User::where('account_type', 'distributor')->count(),
                'total_customers' => User::where('account_type', 'customer')->count(),
            ];

            // =========================================================
            // 2. Base query
            // =========================================================
            // $query = User::with('role', 'distributorProfile');

            $query = User::with('role', 'distributorProfile')
                ->where('is_registered', true);
            // =========================================================
            // 3. SEARCH (name, email, phone, distributor_id, gst_in)
            // =========================================================
            if ($search = trim((string) $request->input('search'))) {
                $query->where(function ($q) use ($search) {
                    $q->where('full_name', 'LIKE', "%{$search}%")
                        ->orWhere('email', 'LIKE', "%{$search}%")
                        ->orWhere('phone', 'LIKE', "%{$search}%")
                        ->orWhere('distributor_id', 'LIKE', "%{$search}%")
                        ->orWhereHas('distributorProfile', function ($dq) use ($search) {
                            $dq->where('distributor_id', 'LIKE', "%{$search}%")
                                ->orWhere('gst_in', 'LIKE', "%{$search}%");
                        });
                });
            }

            // =========================================================
            // 4. FILTER — based on account_type + is_active
            //    ?filter=active | inactive | customer | distributor
            //    ?filter=active,distributor  (comma = OR)
            // =========================================================
            $filterRaw = trim((string) $request->input('filter'));

            if ($filterRaw !== '') {

                $filters = array_filter(array_map(
                    'trim',
                    explode(',', strtolower($filterRaw))
                ));

                $query->where(function ($outer) use ($filters) {

                    foreach ($filters as $filter) {

                        switch ($filter) {

                            case 'active':
                                $outer->orWhere('is_active', true);
                                break;

                            case 'inactive':
                                $outer->orWhere(function ($q) {
                                    $q->where('is_active', false)
                                        ->orWhereNull('is_active');
                                });
                                break;

                            case 'distributor':
                                $outer->orWhere('account_type', 'distributor');
                                break;

                            case 'customer':
                                $outer->orWhere('account_type', 'customer');
                                break;
                        }
                    }
                });
            }

            // =========================================================
            // 5. Paginate
            // =========================================================
            $users = $query->orderBy('id', 'desc')->paginate($perPage);

            // =========================================================
            // 6. Transform rows
            // =========================================================
            $users->getCollection()->transform(function ($user) {
                if ($user->profile_picture) {
                    $user->profile_picture = asset('storage/' . $user->profile_picture);
                }

                $user->setAttribute(
                    'ignite_payout_summary',
                    $this->buildIgnitePayoutSummary($user)
                );

                return $user;
            });

            // =========================================================
            // 7. Response
            // =========================================================
            return response()->json([
                'success' => true,
                'message' => 'Registered users fetched successfully.',
                'stats'   => [
                    'total_users'     => [
                        'label' => 'Total Users',
                        'value' => $stats['total_users'],
                        'sub'   => 'All registered users',
                    ],
                    'active_users'    => [
                        'label' => 'Active Users',
                        'value' => $stats['active_users'],
                        'sub'   => 'Currently active',
                    ],
                    'inactive_users'  => [
                        'label' => 'Inactive Users',
                        'value' => $stats['inactive_users'],
                        'sub'   => 'Currently inactive',
                    ],
                    'total_customers' => [
                        'label' => 'Customers',
                        'value' => $stats['total_customers'],
                        'sub'   => 'Total registered customers',
                    ],
                    'distributors'    => [
                        'label' => 'Distributors',
                        'value' => $stats['distributors'],
                        'sub'   => 'Registered distributors',
                    ],
                ],
                'data'    => $users->items(),
                'pagination' => [
                    'current_page' => $users->currentPage(),
                    'per_page'     => $users->perPage(),
                    'total'        => $users->total(),
                    'last_page'    => $users->lastPage(),
                    'next_page'    => $users->nextPageUrl(),
                    'prev_page'    => $users->previousPageUrl(),
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch registered users.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }


    // public function getRegisteredUsers(Request $request)
    // {
    //     try {
    //         $perPage = min(
    //             max((int) $request->input('per_page', 20), 1),
    //             100
    //         );

    //         $users = User::with('role', 'distributorProfile')
    //             //->where('is_registered', true)
    //             ->orderBy('id', 'desc')
    //             ->paginate($perPage);

    //         $users->getCollection()->transform(function ($user) {
    //             if ($user->profile_picture) {
    //                 $user->profile_picture = asset(
    //                     'storage/' . $user->profile_picture
    //                 );
    //             }

    //             // Ignite payout summary (only for distributors on Ignite)
    //             $user->setAttribute(
    //                 'ignite_payout_summary',
    //                 $this->buildIgnitePayoutSummary($user)
    //             );

    //             return $user;
    //         });

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Registered users fetched successfully.',
    //             'data' => $users->items(),
    //             'pagination' => [
    //                 'current_page' => $users->currentPage(),
    //                 'per_page'     => $users->perPage(),
    //                 'total'        => $users->total(),
    //                 'last_page'    => $users->lastPage(),
    //                 'next_page'    => $users->nextPageUrl(),
    //                 'prev_page'    => $users->previousPageUrl(),
    //             ]
    //         ], 200);

    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to fetch registered users.',
    //             'error'   => $e->getMessage()
    //         ], 500);
    //     }
    // }

    // public function getRegisteredUsers(Request $request)
    // {
    //     try {
    //         $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

    //         // =========================================================
    //         // 1. GLOBAL STATS (always full system counts — no search/filter)
    //         // =========================================================
    //         $stats = [
    //             'total_users'    => User::count(),
    //             'active_users'   => User::where('is_active', true)->count(),
    //             'inactive_users' => User::where('is_active', false)->count(),
    //             'distributors'   => User::where(function ($q) {
    //                 $q->whereNotNull('distributor_status')
    //                     ->orWhereHas('distributorProfile')
    //                     ->orWhereHas('role', function ($rq) {
    //                         $rq->where('name', 'distributor')
    //                             ->orWhere('slug', 'distributor');
    //                     });
    //             })->count(),
    //         ];

    //         // =========================================================
    //         // 2. Base query (for listing)
    //         // =========================================================
    //         $query = User::with('role', 'distributorProfile');

    //         // =========================================================
    //         // 3. SEARCH (name, email, phone, distributor_id, gst_in)
    //         // =========================================================
    //         if ($search = trim((string) $request->input('search'))) {
    //             $query->where(function ($q) use ($search) {
    //                 $q->where('full_name', 'LIKE', "%{$search}%")
    //                     ->orWhere('email', 'LIKE', "%{$search}%")
    //                     ->orWhere('phone', 'LIKE', "%{$search}%")
    //                     ->orWhere('distributor_id', 'LIKE', "%{$search}%")
    //                     ->orWhereHas('distributorProfile', function ($dq) use ($search) {
    //                         $dq->where('distributor_id', 'LIKE', "%{$search}%")
    //                             ->orWhere('gst_in', 'LIKE', "%{$search}%");
    //                     });
    //             });
    //         }

    //         // =========================================================
    //         // 4. FILTER (kept as-is)
    //         // =========================================================
    //         $filter = strtolower((string) $request->input('filter'));

    //         switch ($filter) {
    //             case 'customer':
    //                 $query->where(function ($q) {
    //                     $q->whereNull('role_id')
    //                         ->orWhereHas('role', function ($rq) {
    //                             $rq->where('name', 'customer')
    //                                 ->orWhere('slug', 'customer');
    //                         })
    //                         ->orWhereNull('distributor_status');
    //                 });
    //                 break;

    //             case 'distributor':
    //                 $query->where(function ($q) {
    //                     $q->whereNotNull('distributor_status')
    //                         ->orWhereHas('role', function ($rq) {
    //                             $rq->where('name', 'distributor')
    //                                 ->orWhere('slug', 'distributor');
    //                         })
    //                         ->orWhereHas('distributorProfile');
    //                 });
    //                 break;

    //             case 'active':
    //                 $query->where('is_active', true);
    //                 break;

    //             case 'inactive':
    //                 $query->where('is_active', false);
    //                 break;
    //         }

    //         // =========================================================
    //         // 5. Paginate
    //         // =========================================================
    //         $users = $query->orderBy('id', 'desc')->paginate($perPage);

    //         // =========================================================
    //         // 6. Transform rows
    //         // =========================================================
    //         $users->getCollection()->transform(function ($user) {
    //             if ($user->profile_picture) {
    //                 $user->profile_picture = asset('storage/' . $user->profile_picture);
    //             }

    //             $user->setAttribute(
    //                 'ignite_payout_summary',
    //                 $this->buildIgnitePayoutSummary($user)
    //             );

    //             return $user;
    //         });

    //         // =========================================================
    //         // 7. Response
    //         // =========================================================
    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Registered users fetched successfully.',
    //             'stats'   => [
    //                 'total_users'    => [
    //                     'label' => 'Total Users',
    //                     'value' => $stats['total_users'],
    //                     'sub'   => 'All registered users',
    //                 ],
    //                 'active_users'   => [
    //                     'label' => 'Active Users',
    //                     'value' => $stats['active_users'],
    //                     'sub'   => 'Currently active',
    //                 ],
    //                 'inactive_users' => [
    //                     'label' => 'Inactive Users',
    //                     'value' => $stats['inactive_users'],
    //                     'sub'   => 'Currently inactive',
    //                 ],
    //                 'distributors'   => [
    //                     'label' => 'Distributors',
    //                     'value' => $stats['distributors'],
    //                     'sub'   => 'Registered distributors',
    //                 ],
    //             ],
    //             'data'    => $users->items(),
    //             'pagination' => [
    //                 'current_page' => $users->currentPage(),
    //                 'per_page'     => $users->perPage(),
    //                 'total'        => $users->total(),
    //                 'last_page'    => $users->lastPage(),
    //                 'next_page'    => $users->nextPageUrl(),
    //                 'prev_page'    => $users->previousPageUrl(),
    //             ]
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to fetch registered users.',
    //             'error'   => $e->getMessage()
    //         ], 500);
    //     }
    // }
    // public function getRegisteredUsers(Request $request)
    // {
    //     try {
    //         $perPage = min(max((int) $request->input('per_page', 20), 1), 100);

    //         // =========================================================
    //         // 1. GLOBAL STATS (always full system counts)
    //         // =========================================================
    //         $stats = [
    //             'total_users'     => User::count(),
    //             'active_users'    => User::where('is_active', true)->count(),
    //             'inactive_users'  => User::where('is_active', false)
    //                 ->orWhereNull('is_active')->count(),
    //             'distributors'    => User::where('account_type', 'distributor')->count(),
    //             'total_customers' => User::where('account_type', 'customer')->count(),
    //         ];

    //         // =========================================================
    //         // 2. Base query
    //         // =========================================================
    //         $query = User::with('role', 'distributorProfile');

    //         // =========================================================
    //         // 3. SEARCH (name, email, phone, distributor_id, gst_in)
    //         // =========================================================
    //         if ($search = trim((string) $request->input('search'))) {
    //             $query->where(function ($q) use ($search) {
    //                 $q->where('full_name', 'LIKE', "%{$search}%")
    //                     ->orWhere('email', 'LIKE', "%{$search}%")
    //                     ->orWhere('phone', 'LIKE', "%{$search}%")
    //                     ->orWhere('distributor_id', 'LIKE', "%{$search}%")
    //                     ->orWhereHas('distributorProfile', function ($dq) use ($search) {
    //                         $dq->where('distributor_id', 'LIKE', "%{$search}%")
    //                             ->orWhere('gst_in', 'LIKE', "%{$search}%");
    //                     });
    //             });
    //         }

    //         // =========================================================
    //         // 4. FILTER — based on account_type + is_active
    //         //    ?filter=active | inactive | customer | distributor
    //         //    ?filter=active,distributor  (comma = OR)
    //         // =========================================================
    //         $filterRaw = trim((string) $request->input('filter'));

    //         if ($filterRaw !== '') {

    //             $filters = array_filter(array_map(
    //                 'trim',
    //                 explode(',', strtolower($filterRaw))
    //             ));

    //             $query->where(function ($outer) use ($filters) {

    //                 foreach ($filters as $filter) {

    //                     switch ($filter) {

    //                         case 'active':
    //                             $outer->orWhere('is_active', true);
    //                             break;

    //                         case 'inactive':
    //                             $outer->orWhere(function ($q) {
    //                                 $q->where('is_active', false)
    //                                     ->orWhereNull('is_active');
    //                             });
    //                             break;

    //                         case 'distributor':
    //                             $outer->orWhere('account_type', 'distributor');
    //                             break;

    //                         case 'customer':
    //                             $outer->orWhere('account_type', 'customer');
    //                             break;
    //                     }
    //                 }
    //             });
    //         }

    //         // =========================================================
    //         // 5. Paginate
    //         // =========================================================
    //         $users = $query->orderBy('id', 'desc')->paginate($perPage);

    //         // =========================================================
    //         // 6. Transform rows
    //         // =========================================================
    //         $users->getCollection()->transform(function ($user) {
    //             if ($user->profile_picture) {
    //                 $user->profile_picture = asset('storage/' . $user->profile_picture);
    //             }

    //             $user->setAttribute(
    //                 'ignite_payout_summary',
    //                 $this->buildIgnitePayoutSummary($user)
    //             );

    //             return $user;
    //         });

    //         // =========================================================
    //         // 7. Response
    //         // =========================================================
    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Registered users fetched successfully.',
    //             'stats'   => [
    //                 'total_users'     => [
    //                     'label' => 'Total Users',
    //                     'value' => $stats['total_users'],
    //                     'sub'   => 'All registered users',
    //                 ],
    //                 'active_users'    => [
    //                     'label' => 'Active Users',
    //                     'value' => $stats['active_users'],
    //                     'sub'   => 'Currently active',
    //                 ],
    //                 'inactive_users'  => [
    //                     'label' => 'Inactive Users',
    //                     'value' => $stats['inactive_users'],
    //                     'sub'   => 'Currently inactive',
    //                 ],
    //                 'total_customers' => [
    //                     'label' => 'Customers',
    //                     'value' => $stats['total_customers'],
    //                     'sub'   => 'Total registered customers',
    //                 ],
    //                 'distributors'    => [
    //                     'label' => 'Distributors',
    //                     'value' => $stats['distributors'],
    //                     'sub'   => 'Registered distributors',
    //                 ],
    //             ],
    //             'data'    => $users->items(),
    //             'pagination' => [
    //                 'current_page' => $users->currentPage(),
    //                 'per_page'     => $users->perPage(),
    //                 'total'        => $users->total(),
    //                 'last_page'    => $users->lastPage(),
    //                 'next_page'    => $users->nextPageUrl(),
    //                 'prev_page'    => $users->previousPageUrl(),
    //             ]
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to fetch registered users.',
    //             'error'   => $e->getMessage()
    //         ], 500);
    //     }
    // }
    /**
     * Lightweight Ignite snapshot for the list view.
     * Only cash_bal + allow_withdraw + last payout — no CV, no pairings.
     * Returns null when the user is not on Ignite.
     */
    private function buildIgnitePayoutSummary(User $user): ?array
    {
        if ($user->account_type !== 'distributor' || empty($user->distributor_id)) {
            return null;
        }

        $baId = $user->distributor_id;

        try {
            $resp = \Illuminate\Support\Facades\Cache::remember(
                "ignite_member_{$baId}",
                60,
                fn() => app(\App\Sdks\Partner\IgniteClient::class)->memberDetails($baId)
            );

            if (($resp['code'] ?? null) !== 0) {
                return [
                    'ba_id'        => $baId,
                    'ignite_error' => $resp['msg'] ?? 'Ignite refused',
                    'code'         => $resp['code'] ?? null,
                ];
            }

            $m = $resp['data'];

            return [
                'ba_id'             => $m['ba_id']             ?? $baId,
                'cash_bal'          => $m['cash_bal']          ?? '0.0000',
                'allow_withdraw'    => $m['allow_withdraw']    ?? null,
                'membership_status' => $m['membership_status'] ?? null,
                'ignite_error'      => null,
            ];
        } catch (\Throwable $e) {
            Log::warning('buildIgnitePayoutSummary failed', [
                'user_id' => $user->id,
                'ba_id'   => $baId,
                'error'   => $e->getMessage(),
            ]);
            return [
                'ba_id'        => $baId,
                'ignite_error' => 'Ignite unreachable',
            ];
        }
    }


    // public function getUserDetails($id)
    // {
    //     try {
    //         $users = User::with('role', 'distributorProfile')
    //             ->where('is_registered', true)
    //             ->where('id', $id)
    //             ->get()
    //             ->map(function ($user) {
    //                 if ($user->profile_picture) {
    //                     $user->profile_picture = asset('storage/' . $user->profile_picture);
    //                 }

    //                 // Ignite payout data inject
    //                 $user->setAttribute('ignite_payout', $this->buildIgnitePayoutDetail($user));

    //                 return $user;
    //             });

    //         if ($users->isEmpty()) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'User not found.',
    //                 'errors'  => ['user_id' => ['User not found.']]
    //             ], 404);
    //         }

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'User details fetched successfully.',
    //             'data'    => $users
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to fetch user details.',
    //             'error'   => $e->getMessage()
    //         ], 500);
    //     }
    // }
    // public function getUserDetails($id)
    // {
    //     try {
    //         $users = User::with('role', 'distributorProfile')
    //             ->where('is_registered', true)
    //             ->where('id', $id)
    //             ->get()
    //             ->map(function ($user) {

    //                 if ($user->profile_picture) {
    //                     $user->profile_picture = asset('storage/' . $user->profile_picture);
    //                 }

    //                 // Ignite payout data
    //                 $user->setAttribute(
    //                     'ignite_payout',
    //                     $this->buildIgnitePayoutDetail($user)
    //                 );

    //                 // Buyback expiry date
    //                 $buybackWindowDays = (int) setting('buyback_window_days', 30);

    //                 $buybackUntil = null;

    //                 if ($user->registration_completed_at) {
    //                     $buybackUntil = \Carbon\Carbon::parse(
    //                         $user->registration_completed_at
    //                     )->addDays($buybackWindowDays);
    //                 }

    //                 $user->setAttribute(
    //                     'buyback_untill',
    //                     $buybackUntil?->format('Y-m-d H:i:s')
    //                 );

    //                 return $user;
    //             });

    //         if ($users->isEmpty()) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'User not found.',
    //                 'errors'  => [
    //                     'user_id' => ['User not found.']
    //                 ]
    //             ], 404);
    //         }

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'User details fetched successfully.',
    //             'data'    => $users
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to fetch user details.',
    //             'error'   => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function getUserDetails($id)
    {
        try {
            $users = User::with('role', 'distributorProfile')
                ->where('is_registered', true)
                ->where('id', $id)
                ->get()
                ->map(function ($user) {

                    if ($user->profile_picture) {
                        $user->profile_picture = asset('storage/' . $user->profile_picture);
                    }

                    // Ignite payout data
                    $user->setAttribute(
                        'ignite_payout',
                        $this->buildIgnitePayoutDetail($user)
                    );

                    // Buyback expiry date
                    $buybackWindowDays = (int) setting('buyback_window_days', 30);

                    $buybackUntil = null;

                    if ($user->registration_completed_at) {
                        $buybackUntil = \Carbon\Carbon::parse(
                            $user->registration_completed_at
                        )->addDays($buybackWindowDays);
                    }

                    $user->setAttribute(
                        'buyback_untill',
                        $buybackUntil?->format('Y-m-d H:i:s')
                    );

                    // Beneficiaries
                    $beneficiaries = Beneficiary::where('user_id', $user->id)
                        ->select('id', 'user_id', 'full_name', 'relationship', 'age')
                        ->orderBy('created_at', 'desc')
                        ->get();

                    $user->setAttribute('beneficiaries', $beneficiaries);

                    return $user;
                });

            if ($users->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found.',
                    'errors' => [
                        'user_id' => ['User not found.']
                    ]
                ], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'User details fetched successfully.',
                'data' => $users
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch user details.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Full Ignite payout detail for one distributor.
     * Called only from getUserDetails() — one user, one page load, so 3 Ignite calls are OK.
     */
    private function buildIgnitePayoutDetail(User $user): ?array
    {
        if ($user->account_type !== 'distributor' || empty($user->distributor_id)) {
            return null;
        }

        $baId   = $user->distributor_id;
        $ignite = app(\App\Sdks\Partner\IgniteClient::class);

        try {
            // 1) Member snapshot
            $memberResp = $ignite->memberDetails($baId);

            if (($memberResp['code'] ?? null) !== 0) {
                return [
                    'ba_id'        => $baId,
                    'ignite_error' => $memberResp['msg'] ?? 'memberDetails refused',
                    'code'         => $memberResp['code'] ?? null,
                ];
            }

            $m = $memberResp['data'];

            // 2) Last payout from pointTxs (last 50 rows)
            $lastPayoutAt     = null;
            $lastPayoutAmount = null;

            try {
                $txResp = $ignite->pointTxs($baId, 0, 50);
                if (($txResp['code'] ?? null) === 0) {
                    foreach (($txResp['data']['rows'] ?? []) as $row) {
                        if ($row['point_type'] === 'cash_bal' && $row['tx_type'] === 'wd') {
                            $lastPayoutAt     = $row['created_at'];
                            $lastPayoutAmount = ltrim($row['amount'], '-');
                            break;
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('pointTxs failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }

            // 3) Current settled week pairings (optional)
            $lastWeekPayout = null;
            $currentWeek    = $this->currentSalesWeek();
            if ($currentWeek) {
                try {
                    $pairResp = $ignite->pairings($currentWeek['year'], $currentWeek['week_no'], $baId);
                    if (($pairResp['code'] ?? null) === 0) {
                        $row = ($pairResp['data']['rows'] ?? [])[0] ?? null;
                        if ($row) {
                            $lastWeekPayout = [
                                'week'         => $currentWeek,
                                'cash_amount'  => $row['cash_amount']  ?? '0.0000',
                                'steps_paid'   => $row['steps_paid']   ?? 0,
                                'steps_burned' => $row['steps_burned'] ?? 0,
                                'steps_yellow' => $row['steps_yellow'] ?? 0,
                            ];
                        }
                    }
                } catch (\Throwable $e) {
                    // silent
                }
            }

            return [
                'ba_id'              => $m['ba_id']              ?? $baId,
                'member_id'          => $m['member_id']          ?? null,
                'rank_no'            => $m['rank_no']            ?? 0,
                'membership_status'  => $m['membership_status']  ?? null,

                'cash_bal'           => $m['cash_bal']           ?? '0.0000',
                'green_bal'          => $m['green_bal']          ?? '0.0000',
                'yellow_bal'         => $m['yellow_bal']         ?? '0.0000',
                'blue_bal'           => $m['blue_bal']           ?? '0.0000',

                'allow_withdraw'     => $m['allow_withdraw']     ?? null,
                'qualified_at'       => $m['qualified_at']       ?? null,
                'total_steps'        => $m['total_steps']        ?? 0,

                'cv_left'            => $m['cv_left']            ?? '0.0000',
                'cv_right'           => $m['cv_right']           ?? '0.0000',
                'floating_cv_left'   => $m['floating_cv_left']   ?? '0.0000',
                'floating_cv_right'  => $m['floating_cv_right']  ?? '0.0000',

                'last_payout_at'     => $lastPayoutAt,
                'last_payout_amount' => $lastPayoutAmount,
                'last_week_payout'   => $lastWeekPayout,

                'ignite_error'       => null,
            ];
        } catch (\Throwable $e) {
            Log::error('buildIgnitePayoutDetail failed', [
                'user_id' => $user->id,
                'ba_id'   => $baId,
                'error'   => $e->getMessage(),
            ]);
            return [
                'ba_id'        => $baId,
                'ignite_error' => 'Ignite unreachable: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Resolve current sales week (cached 6h).
     */
    private function currentSalesWeek(): ?array
    {
        $ignite = app(\App\Sdks\Partner\IgniteClient::class);
        $year   = (int) now()->year;

        foreach ([$year, $year - 1] as $y) {
            try {
                $resp = \Illuminate\Support\Facades\Cache::remember(
                    "ignite_sales_calendar_{$y}",
                    21600,
                    fn() => $ignite->salesCalendar($y)
                );
            } catch (\Throwable $e) {
                continue;
            }

            if (($resp['code'] ?? null) !== 0) continue;

            foreach (($resp['data']['months'] ?? []) as $month) {
                foreach (($month['weeks'] ?? []) as $week) {
                    if (!empty($week['is_current'])) {
                        return [
                            'year'    => (int) $week['year'],
                            'week_no' => (int) $week['week_no'],
                        ];
                    }
                }
            }
        }
        return null;
    }

    // public function toggleUserStatus($id)
    // {
    //     try {
    //         $user = User::find($id);

    //         if (!$user) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'User not found.',
    //                 'errors' => [
    //                     'user_id' => ['User not found.']
    //                 ]
    //             ], 404);
    //         }
    //         // Toggle status
    //         $user->is_active = !$user->is_active;
    //         $user->save();

    //         return response()->json([
    //             'success' => true,
    //             'message' => $user->is_active
    //                 ? 'User activated successfully.'
    //                 : 'User deactivated successfully.',
    //             'data' => [
    //                 'user_id' => $user->id,
    //                 'is_active' => (bool) $user->is_active,
    //                 'status' => $user->is_active ? 'active' : 'inactive'
    //             ]
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to update user status.',
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function toggleUserStatus(Request $request, $id)
    {
        try {
            $request->validate([
                'is_active' => 'required|boolean',
            ]);

            $user = User::find($id);

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found.',
                    'errors' => [
                        'user_id' => ['User not found.']
                    ]
                ], 404);
            }
            $oldStatus = $user->is_active;
            $newStatus = $request->is_active;
            // Update status from request
            $user->is_active = $request->is_active;
            $user->save();

            $this->logAudit(
                'user_status_change',
                'user_management',
                [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'old_status' => $oldStatus ? 'active' : 'inactive',
                    'old_is_active' => $oldStatus,
                ],
                [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'new_status' => $newStatus ? 'active' : 'inactive',
                    'new_is_active' => $newStatus,
                    'changed_by' => $this->getAdminId(),
                    'action' => $newStatus ? 'activation' : 'deactivation'
                ]
            );

            return response()->json([
                'success' => true,
                'message' => $user->is_active
                    ? 'User activated successfully.'
                    : 'User deactivated successfully.',
                'data' => [
                    'user_id' => $user->id,
                    'is_active' => (bool) $user->is_active,
                    'status' => $user->is_active ? 'active' : 'inactive'
                ]
            ], 200);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Failed to update user status.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    // public function updateStatus(Request $request, int $id)
    // {
    //     $request->validate([
    //         'kyc_status' => [
    //             'required',
    //             Rule::in(['verified', 'rejected']),
    //         ],
    //     ]);

    //     try {
    //         // Find distributor
    //         $distributor = User::where('id', $id)
    //             ->where('account_type', 'distributor')
    //             ->first();

    //         if (!$distributor) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Distributor not found.',
    //             ], 404);
    //         }

    //         // Find business profile
    //         $businessProfile = BusinessProfile::where('user_id', $distributor->id)
    //             ->first();

    //         if (!$businessProfile) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Business profile not found.',
    //             ], 404);
    //         }

    //         $newKycStatus = $request->kyc_status;

    //         // Automatically determine distributor status
    //         $newDistributorStatus = match ($newKycStatus) {
    //             'verified' => 'active',
    //             'rejected' => 'suspended',
    //         };

    //         // Check if both statuses are already same
    //         if (
    //             $businessProfile->kyc_status === $newKycStatus &&
    //             $distributor->distributor_status === $newDistributorStatus
    //         ) {
    //             return response()->json([
    //                 'success' => true,
    //                 'message' => 'KYC and distributor status are already updated.',
    //                 'data' => [
    //                     'user_id' => $distributor->id,
    //                     'kyc_status' => $businessProfile->kyc_status,
    //                     'distributor_status' => $distributor->distributor_status,
    //                 ],
    //             ], 200);
    //         }

    //         // Update KYC status
    //         $businessProfile->kyc_status = $newKycStatus;
    //         $businessProfile->save();

    //         // Automatically update distributor status
    //         $distributor->distributor_status = $newDistributorStatus;
    //         $distributor->save();

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'KYC and distributor status updated successfully.',
    //             'data' => [
    //                 'user_id' => $distributor->id,
    //                 'kyc_status' => $businessProfile->kyc_status,
    //                 'distributor_status' => $distributor->distributor_status,
    //             ],
    //         ], 200);
    //     } catch (\Throwable $e) {

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Something went wrong.',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function updateStatus(Request $request, int $id)
    // {
    //     $request->validate([
    //         'kyc_status' => [
    //             'required',
    //             Rule::in(['verified', 'rejected']),
    //         ],
    //         'rejection_reason' => 'required_if:kyc_status,rejected|string|max:500|nullable',
    //     ]);

    //     try {
    //         // Find distributor
    //         $distributor = User::where('id', $id)
    //             ->where('account_type', 'distributor')
    //             ->first();

    //         if (!$distributor) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Distributor not found.',
    //             ], 404);
    //         }

    //         // Find business profile
    //         $businessProfile = DistributorProfile::where('user_id', $distributor->id)
    //             ->first();

    //         if (!$businessProfile) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Business profile not found.',
    //             ], 404);
    //         }

    //         $newKycStatus = $request->kyc_status;
    //         $rejectionReason = $request->rejection_reason ?? null;

    //         // Automatically determine distributor status
    //         $newDistributorStatus = match ($newKycStatus) {
    //             'verified' => 'active',
    //             'rejected' => 'suspended',
    //         };

    //         // Check if both statuses are already same
    //         if (
    //             $businessProfile->kyc_status === $newKycStatus &&
    //             $distributor->distributor_status === $newDistributorStatus
    //         ) {
    //             return response()->json([
    //                 'success' => true,
    //                 'message' => 'KYC and distributor status are already updated.',
    //                 'data' => [
    //                     'user_id' => $distributor->id,
    //                     'kyc_status' => $businessProfile->kyc_status,
    //                     'distributor_status' => $distributor->distributor_status,
    //                     'rejection_reason' => $businessProfile->rejection_reason,
    //                 ],
    //             ], 200);
    //         }

    //         // Update KYC status
    //         $businessProfile->kyc_status = $newKycStatus;
    //         $businessProfile->kyc_status_updated_at = now();

    //         // Store rejection reason if rejected
    //         if ($newKycStatus === 'rejected') {
    //             $businessProfile->rejection_reason = $rejectionReason;
    //         } else {
    //             // Clear rejection reason if verified
    //             $businessProfile->rejection_reason = null;
    //         }

    //         $businessProfile->save();

    //         // Automatically update distributor status
    //         $distributor->distributor_status = $newDistributorStatus;
    //         $distributor->save();

    //         $eventType = $newKycStatus === 'verified'
    //             ? 'distributor_kyc_approved'
    //             : 'distributor_kyc_rejected';

    //         $templateData = [
    //             'title'         => $newKycStatus === 'verified' ? 'KYC Verified' : 'KYC Rejected',
    //             'message'       => $newKycStatus === 'verified'
    //                 ? 'Your KYC has been verified and your distributor account is now active.'
    //                 : "Your KYC was rejected. Reason: {$rejectionReason}",
    //             'customer_name' => $distributor->full_name ?? $distributor->name ?? 'Distributor',
    //             'phone'         => $distributor->phone,
    //             'email'         => $distributor->email,
    //             'approved_at'   => $newKycStatus === 'verified' ? now()->format('d M Y, h:i A') : '',
    //             'rejected_at'   => $newKycStatus === 'rejected' ? now()->format('d M Y, h:i A') : '',
    //             'rejection_reason' => $rejectionReason ?? '',
    //             'url'           => rtrim(config('app.frontend_url', config('app.url')), '/') . '/dashboard',
    //         ];

    //         try {
    //             $this->notificationService->sendUserNotification(
    //                 $distributor,
    //                 $eventType,
    //                 $templateData,
    //                 ['database', 'mail']
    //             );
    //         } catch (\Throwable $e) {
    //             Log::error('KYC status notification failed', [
    //                 'user_id'    => $distributor->id,
    //                 'event_type' => $eventType,
    //                 'error'      => $e->getMessage(),
    //             ]);
    //         }

    //         // Send email notification to user with rejection reason if applicable
    //         // $this->sendKycStatusEmail($distributor, $newKycStatus, $rejectionReason);

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'KYC and distributor status updated successfully.',
    //             'data' => [
    //                 'user_id' => $distributor->id,
    //                 'kyc_status' => $businessProfile->kyc_status,
    //                 'distributor_status' => $distributor->distributor_status,
    //                 'rejection_reason' => $businessProfile->rejection_reason,
    //             ],
    //         ], 200);
    //     } catch (\Throwable $e) {

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Something went wrong.',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function updateStatus(Request $request, int $id)
{
    $request->validate([
        'kyc_status' => [
            'required',
            Rule::in(['verified', 'rejected']),
        ],
        'rejection_reason' =>
            'required_if:kyc_status,rejected|string|max:500|nullable',
    ]);

    try {
        $newKycStatus = $request->kyc_status;

        $rejectionReason = $newKycStatus === 'rejected'
            ? $request->rejection_reason
            : null;

        $newDistributorStatus = match ($newKycStatus) {
            'verified' => 'active',
            'rejected' => 'suspended',
        };

        $result = DB::transaction(function () use (
            $id,
            $newKycStatus,
            $newDistributorStatus,
            $rejectionReason
        ) {
            // Find distributor
            $distributor = User::where('id', $id)
                ->where('account_type', 'distributor')
                ->lockForUpdate()
                ->first();

            if (!$distributor) {
                return [
                    'error' => 'Distributor not found.',
                    'status' => 404,
                ];
            }

            // Find distributor profile
            $profiles = DistributorProfile::where(
                'user_id',
                $distributor->id
            )
                ->lockForUpdate()
                ->limit(2)
                ->get();

            if ($profiles->isEmpty()) {
                return [
                    'error' => 'Business profile not found.',
                    'status' => 404,
                ];
            }

            if ($profiles->count() > 1) {
                return [
                    'error' => 'Multiple distributor profiles found. Please contact support.',
                    'status' => 409,
                ];
            }

            $businessProfile = $profiles->first();

            $now = now();

            $statusChanged =
                $businessProfile->kyc_status !== $newKycStatus ||
                $distributor->distributor_status !== $newDistributorStatus ||
                $businessProfile->rejection_reason !== $rejectionReason;

            /*
            |--------------------------------------------------------------------------
            | KYC VERIFIED
            |--------------------------------------------------------------------------
            */

            if ($newKycStatus === 'verified') {

                // Get original encrypted values
                $encryptedAadhaar = $businessProfile
                    ->getRawOriginal('encrypted_aadhaar');

                $encryptedPan = $businessProfile
                    ->getRawOriginal('encrypted_pan');

                $encryptedBank = $businessProfile
                    ->getRawOriginal('encrypted_bank_account');

                /*
                |--------------------------------------------------------------------------
                | Check required KYC details
                |--------------------------------------------------------------------------
                */

                if (empty($encryptedAadhaar)) {
                    return [
                        'error' => 'Aadhaar details are missing.',
                        'status' => 422,
                    ];
                }

                if (empty($encryptedPan)) {
                    return [
                        'error' => 'PAN details are missing.',
                        'status' => 422,
                    ];
                }

                if (empty($encryptedBank)) {
                    return [
                        'error' => 'Bank account details are missing.',
                        'status' => 422,
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | Decrypt existing KYC details
                |--------------------------------------------------------------------------
                */

                try {
                    $aadhaar = $this->decryptKycValue(
                        $encryptedAadhaar
                    );

                    $pan = $this->decryptKycValue(
                        $encryptedPan
                    );

                    $bankAccount = $this->decryptKycValue(
                        $encryptedBank
                    );

                } catch (\Throwable $e) {

                    Log::warning('KYC decryption failed', [
                        'user_id' => $distributor->id,
                        'exception_type' => get_class($e),
                    ]);

                    return [
                        'error' => 'Unable to read existing KYC details. Please verify the submitted documents.',
                        'status' => 422,
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | Normalize and validate Aadhaar, PAN and bank
                |--------------------------------------------------------------------------
                */

                $aadhaar = preg_replace(
                    '/[\s-]+/',
                    '',
                    trim($aadhaar)
                );

                $pan = strtoupper(trim($pan));

                $bankAccount = trim($bankAccount);

                if (!preg_match('/^[0-9]{12}$/D', $aadhaar)) {
                    return [
                        'error' => 'Invalid Aadhaar details.',
                        'status' => 422,
                    ];
                }

                if (!preg_match(
                    '/^[A-Z]{5}[0-9]{4}[A-Z]$/D',
                    $pan
                )) {
                    return [
                        'error' => 'Invalid PAN details.',
                        'status' => 422,
                    ];
                }

                if (!preg_match('/^[0-9]+$/D', $bankAccount)) {
                    return [
                        'error' => 'Invalid bank account details.',
                        'status' => 422,
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | Generate SHA-256 hashes
                |--------------------------------------------------------------------------
                |
                | Generate from actual decrypted identifiers,
                | not encrypted ciphertext.
                |
                */

                $aadhaarHash = hash('sha256', $aadhaar);

                $panHash = hash('sha256', $pan);

                /*
                |--------------------------------------------------------------------------
                | Check existing Aadhaar/PAN hash conflicts
                |--------------------------------------------------------------------------
                */

                $aadhaarCandidates = array_values(array_unique(
                    array_filter([
                        $aadhaarHash,
                        strtolower(trim(
                            (string) $businessProfile->aadhaar_hash
                        )),
                    ])
                ));

                $panCandidates = array_values(array_unique(
                    array_filter([
                        $panHash,
                        strtolower(trim(
                            (string) $businessProfile->pan_hash
                        )),
                    ])
                ));

                $duplicateAadhaar = DistributorProfile::where(
                    'user_id',
                    '!=',
                    $distributor->id
                )
                    ->whereIn(
                        DB::raw('LOWER(TRIM(aadhaar_hash))'),
                        $aadhaarCandidates
                    )
                    ->exists();

                if ($duplicateAadhaar) {
                    return [
                        'error' => 'Aadhaar is already associated with another distributor account.',
                        'status' => 409,
                    ];
                }

                $duplicatePan = DistributorProfile::where(
                    'user_id',
                    '!=',
                    $distributor->id
                )
                    ->whereIn(
                        DB::raw('LOWER(TRIM(pan_hash))'),
                        $panCandidates
                    )
                    ->exists();

                if ($duplicatePan) {
                    return [
                        'error' => 'PAN is already associated with another distributor account.',
                        'status' => 409,
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | Update missing Aadhaar and PAN hashes
                |--------------------------------------------------------------------------
                |
                | Do not overwrite existing imported hashes.
                |
                */

                if (
                    trim((string) $businessProfile->aadhaar_hash) === ''
                ) {
                    $businessProfile->aadhaar_hash = $aadhaarHash;
                }

                if (
                    trim((string) $businessProfile->pan_hash) === ''
                ) {
                    $businessProfile->pan_hash = $panHash;
                }

                /*
                |--------------------------------------------------------------------------
                | Update Aadhaar verification
                |--------------------------------------------------------------------------
                */

                if (
                    !$businessProfile->aadhaar_verified ||
                    empty($businessProfile->aadhaar_verified_at)
                ) {
                    $businessProfile->aadhaar_verified_at = $now;
                }

                $businessProfile->aadhaar_verified = 1;

                /*
                |--------------------------------------------------------------------------
                | Update PAN verification
                |--------------------------------------------------------------------------
                */

                if (
                    !$businessProfile->pan_verified ||
                    empty($businessProfile->pan_verified_at)
                ) {
                    $businessProfile->pan_verified_at = $now;
                }

                $businessProfile->pan_verified = 1;

                /*
                |--------------------------------------------------------------------------
                | Update Bank verification
                |--------------------------------------------------------------------------
                */

                $businessProfile->bank_verified = 1;

                // Clear previous rejection reason
                $businessProfile->rejection_reason = null;
            }

            /*
            |--------------------------------------------------------------------------
            | KYC REJECTED
            |--------------------------------------------------------------------------
            */

            if ($newKycStatus === 'rejected') {
                $businessProfile->rejection_reason =
                    $rejectionReason;

                // Preserve individual verification history.
                // Overall KYC status will be rejected.
            }

            /*
            |--------------------------------------------------------------------------
            | Update overall KYC and distributor status
            |--------------------------------------------------------------------------
            */

            $businessProfile->kyc_status = $newKycStatus;

            $distributor->distributor_status =
                $newDistributorStatus;

            /*
            |--------------------------------------------------------------------------
            | Check whether anything needs updating
            |--------------------------------------------------------------------------
            |
            | Even if KYC is already verified, missing hashes
            | and verification timestamps can still be updated.
            |
            */

            $hasChanges =
                $businessProfile->isDirty() ||
                $distributor->isDirty() ||
                empty($businessProfile->reviewed_at) ||
                empty($businessProfile->kyc_status_updated_at);

            if ($hasChanges) {

                $businessProfile->kyc_status_updated_at = $now;

                $businessProfile->reviewed_at = $now;

                $businessProfile->save();

                if ($distributor->isDirty()) {
                    $distributor->save();
                }
            }

            return [
                'distributor' => $distributor,
                'profile' => $businessProfile,
                'has_changes' => $hasChanges,
                'status_changed' => $statusChanged,
            ];
        });

        /*
        |--------------------------------------------------------------------------
        | Handle validation errors
        |--------------------------------------------------------------------------
        */

        if (isset($result['error'])) {
            return response()->json([
                'success' => false,
                'message' => $result['error'],
            ], $result['status']);
        }

        $distributor = $result['distributor'];

        $businessProfile = $result['profile'];

        /*
        |--------------------------------------------------------------------------
        | Send KYC notification
        |--------------------------------------------------------------------------
        |
        | Send only if the actual KYC/distributor status
        | or rejection reason has changed.
        |
        */

        if ($result['status_changed']) {

            $eventType = $newKycStatus === 'verified'
                ? 'distributor_kyc_approved'
                : 'distributor_kyc_rejected';

            $templateData = [
                'title' => $newKycStatus === 'verified'
                    ? 'KYC Verified'
                    : 'KYC Rejected',

                'message' => $newKycStatus === 'verified'
                    ? 'Your KYC has been verified and your distributor account status is now active.'
                    : "Your KYC was rejected. Reason: {$rejectionReason}",

                'customer_name' =>
                    $distributor->full_name
                    ?? $distributor->name
                    ?? 'Distributor',

                'phone' => $distributor->phone,

                'email' => $distributor->email,

                'approved_at' => $newKycStatus === 'verified'
                    ? now()->format('d M Y, h:i A')
                    : '',

                'rejected_at' => $newKycStatus === 'rejected'
                    ? now()->format('d M Y, h:i A')
                    : '',

                'rejection_reason' => $rejectionReason ?? '',

                'url' => rtrim(
                    config(
                        'app.frontend_url',
                        config('app.url')
                    ),
                    '/'
                ) . '/dashboard',
            ];

            try {

                $this->notificationService->sendUserNotification(
                    $distributor,
                    $eventType,
                    $templateData,
                    ['database', 'mail']
                );

            } catch (\Throwable $e) {

                Log::error('KYC status notification failed', [
                    'user_id' => $distributor->id,
                    'event_type' => $eventType,
                    'exception_type' => get_class($e),
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Final response
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'success' => true,

            'message' => $result['has_changes']
                ? 'KYC and distributor status updated successfully.'
                : 'KYC and distributor status are already updated.',

            'data' => [
                'user_id' => $distributor->id,

                'distributor_id' =>
                    $distributor->distributor_id,

                'kyc_status' =>
                    $businessProfile->kyc_status,

                'distributor_status' =>
                    $distributor->distributor_status,

                'rejection_reason' =>
                    $businessProfile->rejection_reason,

                'aadhaar_verified' =>
                    (int) $businessProfile->aadhaar_verified,

                'aadhaar_verified_at' =>
                    $businessProfile->aadhaar_verified_at,

                'pan_verified' =>
                    (int) $businessProfile->pan_verified,

                'pan_verified_at' =>
                    $businessProfile->pan_verified_at,

                'bank_verified' =>
                    (int) $businessProfile->bank_verified,

                'aadhaar_hash_status' =>
                    trim((string) $businessProfile->aadhaar_hash) !== ''
                        ? 'AVAILABLE'
                        : 'MISSING',

                'pan_hash_status' =>
                    trim((string) $businessProfile->pan_hash) !== ''
                        ? 'AVAILABLE'
                        : 'MISSING',

                'aadhaar_hash_length' =>
                    strlen((string) $businessProfile->aadhaar_hash),

                'pan_hash_length' =>
                    strlen((string) $businessProfile->pan_hash),

                'kyc_status_updated_at' =>
                    $businessProfile->kyc_status_updated_at,

                'reviewed_at' =>
                    $businessProfile->reviewed_at,
            ],
        ], 200);

    } catch (\Throwable $e) {

        Log::error('KYC status update failed', [
            'user_id' => $id,
            'exception_type' => get_class($e),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Something went wrong while updating KYC status.',
        ], 500);
    }
}

private function decryptKycValue(string $encrypted): string
{
    $value = decrypt($encrypted, false);

    // Handle Laravel encrypt() serialized string
    if (preg_match(
        '/^s:\d+:"([^"]*)";$/sD',
        $value,
        $matches
    )) {
        return trim($matches[1]);
    }

    // Handle serialized integer
    if (preg_match(
        '/^i:(\d+);$/D',
        $value,
        $matches
    )) {
        return $matches[1];
    }

    // Handle Laravel encryptString()
    return trim($value);
}

    /**
     * Send KYC status email to user
     */
    protected function sendKycStatusEmail(User $user, string $status, ?string $rejectionReason = null)
    {
        try {
            $subject = $status === 'verified'
                ? 'Your KYC has been verified'
                : 'Your KYC has been rejected';

            // Build email content
            if ($status === 'verified') {
                $message = "Dear {$user->full_name},\n\n";
                $message .= "Your KYC has been verified successfully. Your distributor account is now active.\n\n";
                $message .= "You can now start using all distributor features.\n\n";
                $message .= "Thank you for choosing " . config('app.name') . ".";
            } else {
                $message = "Dear {$user->full_name},\n\n";
                $message .= "Your KYC has been rejected.\n\n";

                if ($rejectionReason) {
                    $message .= "Reason for rejection:\n";
                    $message .= "----------------------------------------\n";
                    $message .= "{$rejectionReason}\n";
                    $message .= "----------------------------------------\n\n";
                }

                $message .= "Please log in to your account to update your documents and resubmit for verification.\n\n";
                $message .= "If you have any questions, please contact support.\n\n";
                $message .= "Thank you for choosing " . config('app.name') . ".";
            }

            // Mail::raw($message, function ($mail) use ($user, $subject) {
            //     $mail->to($user->email)
            //         ->subject($subject);
            // });
            Mail::mailer('mailgun')->raw($message, function ($mail) use ($user, $subject) {
                $mail->to($user->email)
                    ->subject($subject);
            });

            Log::info('KYC status email sent to user: ' . $user->email . ' with status: ' . $status);
        } catch (\Exception $e) {
            Log::error('Failed to send KYC status email: ' . $e->getMessage());
        }
    }

    public function show(Request $request, $distributor_id)
    {
        $user = User::with([
            'distributorProfile',
            'addresses',
        ])
            ->where('distributor_id', $distributor_id)
            ->where('account_type', 'distributor')
            ->first();

        if (!$user) {
            return response()->json([
                'status'  => false,
                'message' => 'Distributor not found.',
            ], 404);
        }

        // Hide sensitive fields
        $user->makeHidden([
            'password',
            'remember_token',
            'otp',
            'otp_expires_at',
            'temp_verification_token',
            'temp_token',
            'email_otp',
            'email_otp_expires_at',
        ]);

        if ($user->distributorProfile) {
            $user->distributorProfile->makeHidden([
                'encrypted_aadhaar',
                'encrypted_pan',
                'encrypted_bank_account',
            ]);
        }

        if (!empty($user->profile_picture)) {
            $user->profile_picture = url('storage/' . ltrim($user->profile_picture, '/'));
        }

        return response()->json([
            'status' => true,
            'data'   => [
                'user'                => $user,
                'distributor_profile' => $user->distributorProfile,
            ],
        ]);
    }
}