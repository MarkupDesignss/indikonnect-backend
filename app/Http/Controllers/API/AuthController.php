<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Mail\DistributorRegistrationCompletedMail;
use App\Models\Admin;
use App\Models\User;
use App\Models\Role;
use App\Models\RoleUser;
use App\Models\RefreshToken;
use App\Mail\PasswordResetOtpMail;
use Illuminate\Support\Facades\Cache;
use App\Models\RejectedUser;
use App\Mail\EmailVerificationOtpMail;
use App\Models\AdminNotification;
use App\Models\Beneficiary;
use App\Models\DistributorProfile;
use App\Models\UserNotificationSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Password;
use App\Services\AirtelSmsService;
use App\Services\NotificationService;
use App\Services\KycVerificationService;
use App\Sdks\Partner\IgniteClient;
use App\Sdks\Partner\ResultCode;
use Illuminate\Http\JsonResponse;

class AuthController extends Controller
{
    protected $airtelSmsService;
    protected NotificationService $notificationService;
    protected KycVerificationService $kyc;
    protected IgniteClient $ignite;

    public function __construct(
        AirtelSmsService $airtelSmsService,
        NotificationService $notificationService,
        KycVerificationService $kyc,
        IgniteClient $ignite
    ) {
        $this->airtelSmsService = $airtelSmsService;
        $this->notificationService = $notificationService;
        $this->kyc = $kyc;
        $this->ignite = $ignite;
    }
    /**
     * Get role ID by account type from database
     */
    private function getRoleIdByAccountType($accountType)
    {
        $role = Role::where('slug', $accountType)->first();

        if (!$role) {
            $role = Role::where('name', $accountType)->first();
        }

        return $role ? $role->id : null;
    }

    /**
     * Assign role to user
     */
    private function assignRoleToUser($user)
    {
        try {
            $roleId = $this->getRoleIdByAccountType($user->account_type);

            if (!$roleId) {
                Log::error("Role not found for account type: {$user->account_type}");
                return false;
            }

            $role = Role::find($roleId);
            if (!$role) {
                Log::error("Role not found with ID: {$roleId}");
                return false;
            }

            RoleUser::updateOrInsert(
                ['user_id' => $user->id],
                [
                    'role_id' => $roleId,
                    'created_at' => now(),
                    'updated_at' => now()
                ]
            );

            $user->update(['role_id' => $roleId]);
            $user->refresh();

            Log::info("Role assigned to user: {$user->id} - Role ID: {$roleId}");
            return true;
        } catch (\Exception $e) {
            Log::error("Role assignment failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get user role
     */
    private function getUserRole($user)
    {
        if ($user->role_id) {
            return Role::find($user->role_id);
        }

        $roleUser = RoleUser::where('user_id', $user->id)->first();
        if ($roleUser) {
            $role = Role::find($roleUser->role_id);
            if ($role) {
                $user->update(['role_id' => $role->id]);
                $user->refresh();
            }
            return $role;
        }
        return null;
    }

    /**
     * Verify temporary token
     */
    private function verifyTempToken($user, $token, $phone)
    {
        $dbToken = $user->temp_verification_token;
        $cachedToken = \Illuminate\Support\Facades\Cache::get('registration_token_' . $phone);


        if ($dbToken && $dbToken === $token) {
            return true;
        } elseif ($cachedToken && $cachedToken === $token) {
            return true;
        }

        return false;
    }

    /**
     * Generate token for existing user
     */
    private function generateTokenForExistingUser($user)
    {
        if ($user->is_active == 0) {
            return response()->json([
                'status' => false,
                'message' => 'Your account is blocked by admin. Please contact support.'
            ], 422);
        }

        // For distributors, check if active
        if ($user->account_type === 'distributor' && $user->distributor_status !== 'active') {
            return response()->json([
                'status' => false,
                'message' => 'Your distributor account is not active yet. Please wait for admin .'
            ], 422);
        }

        $token = $user->createToken('auth_token')->plainTextToken;
        $refreshToken = Str::random(100);

        RefreshToken::create([
            'user_id' => $user->id,
            'token' => hash('sha256', $refreshToken),
            'expires_at' => now()->addDays(7),
            'last_used_at' => now()
        ]);

        $role = $this->getUserRole($user);
        $distributorProfile = null;
        if ($user->account_type === 'distributor') {
            $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();
        }

        return response()->json([
            'status' => true,
            'message' => 'Login successful',
            'token' => $token,
            'expires_in' => 3600,
            'refresh_token' => $refreshToken,
            'user' => $user,
            'role' => $role ? [
                'id' => $role->id,
                'name' => $role->name,
                'slug' => $role->slug
            ] : null,
            'distributor_profile' => $distributorProfile
        ]);
    }

    // ============ COMMON APIs (Both Customer & Distributor) ============

    /**
     * STEP 1: Send OTP
     */
    // public function sendOtp(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'required|min:10|max:15'
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)->first();


    //         // Generate 6 digit OTP
    //         $otp = rand(100000, 999999);

    //         if ($user) {
    //             // Existing user
    //             $user->update([
    //                 'otp' => $otp,
    //                 'otp_expires_at' => now()->addMinutes(10),
    //             ]);
    //         } else {
    //             // New user
    //             $user = User::create([
    //                 'phone' => $request->phone,
    //                 'otp' => $otp,
    //                 'otp_expires_at' => now()->addMinutes(10),
    //                 'is_registered' => 0,
    //                 'account_type' => 'customer',
    //             ]);
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'OTP sent successfully',
    //             'phone' => $request->phone,

    //             // Remove this in production
    //             'otp' => $otp,
    //         ]);
    //     } catch (\Exception $e) {

    //         Log::error('Send OTP error: ' . $e->getMessage());

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong'
    //         ], 500);
    //     }
    // }

    public function sendOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = User::where('phone', $request->phone)->first();

            // Check if user exists and is a registered distributor
            if ($user && $user->is_registered == 1 && $user->account_type == 'distributor') {
                return response()->json([
                    'status' => false,
                    'message' => 'This phone number is already registered as a distributor. Please login from the distributor app/screen.',
                    'account_type' => 'distributor',
                    'is_registered' => true,
                    'phone' => $request->phone
                ], 403);
            }

            // ========== STATIC OTP MAPPING ==========
            $staticOtps = app()->environment('testing') ? [
                '+919980980980' => '654321',   // Customer
                '+918800880088' => '756432',   // Distributor (phone)
            ] : [];

            // Generate OTP: static if in mapping, else random
            if (array_key_exists($request->phone, $staticOtps)) {
                $otp = $staticOtps[$request->phone];
            } else {
                $otp = random_int(100000, 999999);
            }
            // ========================================

            if ($user) {
                // Existing user (customer or unregistered distributor)
                $user->update([
                    'otp' => $otp,
                    'otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
                ]);

                $message = $user->account_type == 'distributor'
                    ? 'OTP sent successfully. Please complete your distributor registration.'
                    : 'OTP sent successfully. Please verify to login.';
            } else {
                // New user
                $user = User::create([
                    'phone' => $request->phone,
                    'otp' => $otp,
                    'otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
                    'is_registered' => 0,
                    'account_type' => 'customer',
                ]);

                $message = 'OTP sent successfully. Please verify to complete registration.';
            }

            $this->deliverRegistrationSms($request->phone, $otp);

            return response()->json([
                'status' => true,
                'message' => $message,
                'phone' => $request->phone,
                'is_registered' => $user->is_registered,
                'account_type' => $user->account_type,
                // Remove this in production
                ...(app()->environment('testing') ? ['otp' => $otp] : []),
            ]);
        } catch (\Exception $e) {
            Log::error('Send OTP error: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again later.'
            ], 500);
        }
    }

    /**
     * STEP 2: Verify OTP
     */
    // public function verifyOtp(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'required|min:10|max:15',
    //             'otp' => 'required|digits:6'
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)->first();

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'User not found. Please request OTP first.'
    //             ], 422);
    //         }

    //         // Check OTP
    //         if ($user->otp != $request->otp) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid OTP'
    //             ], 422);
    //         }

    //         // Check OTP expiry
    //         if (!$user->otp_expires_at || now()->gt($user->otp_expires_at)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'OTP has expired. Please request a new OTP.'
    //             ], 422);
    //         }

    //         // Clear OTP after successful verification
    //         $user->update([
    //             'otp' => null,
    //             'otp_expires_at' => null,
    //             'phone_verified' => 1,
    //         ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | EXISTING REGISTERED CUSTOMER
    //         |--------------------------------------------------------------------------
    //         */
    //         if (
    //             $user->is_registered == 1 &&
    //             $user->account_type === 'customer'
    //         ) {
    //             // Generate login token
    //             $token = $user->createToken('customer-login')->plainTextToken;

    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'Login successful',
    //                 'token' => $token,
    //                 'user' => $user,
    //                 'is_registered' => true,
    //                 'requires_registration' => false,
    //             ]);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | NEW / NOT REGISTERED USER
    //         |--------------------------------------------------------------------------
    //         */

    //         $tempToken = Str::random(60);

    //         $user->update([
    //             'temp_verification_token' => $tempToken,
    //             'otp_verified_at' => now(),
    //         ]);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'OTP verified successfully. Please complete your registration.',
    //             'temp_token' => $tempToken,
    //             'phone' => $user->phone,
    //             'is_registered' => false,
    //             'requires_registration' => true,
    //         ]);
    //     } catch (\Exception $e) {

    //         Log::error('Verify OTP error: ' . $e->getMessage());

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong'
    //         ], 500);
    //     }
    // }
    public function verifyOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15',
                'otp' => 'required|digits:6'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found. Please request OTP first.'
                ], 422);
            }

            if ($user->is_active == 0) {
                return response()->json([
                    'status' => false,
                    'message' => 'Your account is blocked by admin. Please contact support.'
                ], 422);
            }

            // Check OTP
            if ($user->otp != $request->otp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid OTP'
                ], 422);
            }

            // Check OTP expiry
            if (!$user->otp_expires_at || now()->gt($user->otp_expires_at)) {
                return response()->json([
                    'status' => false,
                    'message' => 'OTP has expired. Please request a new OTP.'
                ], 422);
            }

            // Clear OTP after successful verification
            $user->update([
                'otp' => null,
                'otp_expires_at' => null,
                'phone_verified' => 1,
            ]);

            /*
        |--------------------------------------------------------------------------
        | EXISTING REGISTERED CUSTOMER
        |--------------------------------------------------------------------------
        */
            if (
                $user->is_registered == 1 &&
                $user->account_type === 'customer'
            ) {
                // Generate login token
                $token = $user->createToken('customer-login')->plainTextToken;

                // Generate refresh token
                $refreshToken = Str::random(100);

                // Store refresh token
                RefreshToken::create([
                    'user_id' => $user->id,
                    'token' => hash('sha256', $refreshToken),
                    'expires_at' => now()->addDays(7),
                    'last_used_at' => now()
                ]);

                return response()->json([
                    'status' => true,
                    'message' => 'Login successful',
                    'token' => $token,
                    'expires_in' => 3600,
                    'refresh_token' => $refreshToken,
                    'user' => $user,
                    'is_registered' => true,
                    'requires_registration' => false,
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | NEW / NOT REGISTERED USER
        |--------------------------------------------------------------------------
        */

            $tempToken = Str::random(60);

            $user->update([
                'temp_verification_token' => $tempToken,
                'otp_verified_at' => now(),
            ]);

            return response()->json([
                'status' => true,
                'message' => 'OTP verified successfully. Please complete your registration.',
                'temp_token' => $tempToken,
                'phone' => $user->phone,
                'is_registered' => false,
                'requires_registration' => true,
            ]);
        } catch (\Exception $e) {

            Log::error('Verify OTP error: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong'
            ], 500);
        }
    }


    // ============ CUSTOMER REGISTRATION ============

    /**
     * CUSTOMER: Complete Registration - Single step
     */
    public function completeCustomerRegistration(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15',
                'temp_token' => 'required|string',
                'full_name' => 'required|string|max:255',
                // 'email' => [
                //     'required',
                //     'email',
                //     Rule::unique('users', 'email')->where(function ($query) {
                //         return $query->where('is_registered', 1);
                //     })
                // ],
                'email' => 'required|email',
                'country' => 'nullable|string|max:255',
                'password' => 'nullable|string|min:8',
                'terms_condition' => 'required|in:0,1',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found. Please request OTP first.'
                ], 422);
            }

            $emailExists = User::where('email', $request->email)
                ->where('is_registered', 1)
                ->when($user->id, function ($query) use ($user) {
                    return $query->where('id', '!=', $user->id);
                })
                ->exists();

            if ($emailExists) {
                return response()->json([
                    'status' => false,
                    'message' => 'Email is already registered. Please use a different email.'
                ], 422);
            }

            if ($user->is_registered == 1) {
                return $this->generateTokenForExistingUser($user);
            }

            // Verify temp token
            if (!$this->verifyTempToken($user, $request->temp_token, $request->phone)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid verification token. Please verify OTP again.'
                ], 422);
            }

            // Complete registration
            $user->update([
                'full_name' => $request->full_name,
                'email' => $request->email,
                'country' => $request->country,
                'account_type' => 'customer',
                'terms_condition' => $request->terms_condition,
                'phone_verified_at' => now(),
                'otp' => null,
                'otp_expires_at' => null,
                'temp_verification_token' => null,
                'otp_verified_at' => null,
                'is_registered' => 1,
                'distributor_status' => 'active',
                'password' => $request->filled('password') ? Hash::make($request->password) : null
            ]);

            $user->refresh();

            // Clear cache
            \Illuminate\Support\Facades\Cache::forget('registration_token_' . $request->phone);

            UserNotificationSetting::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'email_notifications' => true,
                    'order_updates' => true,
                    'payment_alerts' => true,
                    'promotional_emails' => true,
                    'security_alerts' => true,
                ]
            );

            // Assign role
            $this->assignRoleToUser($user);

            // Generate tokens
            $token = $user->createToken('auth_token')->plainTextToken;
            $refreshToken = Str::random(100);

            RefreshToken::create([
                'user_id' => $user->id,
                'token' => hash('sha256', $refreshToken),
                'expires_at' => now()->addDays(7),
                'last_used_at' => now()
            ]);

            $role = $this->getUserRole($user);

            /* =============================================
                | SEND WELCOME SMS (AIRTEL)
                ============================================= */
            $phone = $user->phone;

            if ($phone) {
                $message = "Hi {$user->full_name}! Welcome to " . config('app.name') . ". "
                    . "Your customer account has been created successfully. "
                    . "Start shopping now!";

                try {
                    $this->airtelSmsService->sendWelcomeSms($phone, $user->full_name);
                } catch (\Throwable $e) {
                    Log::error('Customer registration SMS failed', [
                        'user_id' => $user->id,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'status' => true,
                'message' => 'Customer account created successfully',
                'token' => $token,
                'expires_in' => 3600,
                'refresh_token' => $refreshToken,
                'user' => $user,
                'role' => $role ? [
                    'id' => $role->id,
                    'name' => $role->name,
                    'slug' => $role->slug
                ] : null
            ]);
        } catch (\Exception $e) {
            Log::error('Customer registration error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    // ============ DISTRIBUTOR REGISTRATION (Multi-step) ============
    /**
     * Check user status and get current step
     */
    // public function checkUserStatus(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'nullable|min:10|max:15',
    //             'email' => 'nullable|email',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         // At least one identifier is required
    //         if (empty($request->phone) && empty($request->email)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please provide either phone or email.'
    //             ], 422);
    //         }

    //         // Find user
    //         $user = User::where(function ($query) use ($request) {
    //             if ($request->phone) {
    //                 $query->orWhere('phone', $request->phone);
    //             }
    //             if ($request->email) {
    //                 $query->orWhere('email', $request->email);
    //             }
    //         })->first();

    //         // If user doesn't exist, return new user flow
    //         if (!$user) {
    //             return response()->json([
    //                 'status' => true,
    //                 'exists' => false,
    //                 'message' => 'New user. Proceed with registration.',
    //                 'current_step' => 1,
    //                 'next_step' => 1,
    //                 'user_data' => null
    //             ]);
    //         }

    //         // Check if user is registered with customer role
    //         if ($user->account_type !== 'customer' && $user->is_registered == 1) {
    //             $roleName = ucfirst($user->account_type ?? 'Unknown');

    //             return response()->json([
    //                 'status' => false,
    //                 'exists' => true,
    //                 'message' => "This email address is already registered with a {$roleName} account. Please use a different email address to register.",
    //                 'role' => $user->role
    //             ], 403);
    //         }

    //         // Get distributor profile
    //         $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();

    //         // Check if user is already fully registered
    //         if ($user->is_registered == 1) {
    //             return response()->json([
    //                 'status' => true,
    //                 'exists' => true,
    //                 'is_registered' => true,
    //                 'message' => 'User already registered.',
    //                 'current_step' => 7,
    //                 'user_data' => $this->getUserStepData($user, $distributorProfile, 7)
    //             ]);
    //         }

    //         // Get current step data
    //         $currentStep = $user->registration_step ?? 1;

    //         return response()->json([
    //             'status' => true,
    //             'exists' => true,
    //             'is_registered' => false,
    //             'message' => 'User found. Continuing registration.',
    //             'current_step' => $currentStep,
    //             'next_step' => $currentStep + 1,
    //             'user_data' => $this->getUserStepData($user, $distributorProfile, $currentStep)
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Check user status error: ' . $e->getMessage());
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }
    // public function checkUserStatus(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'nullable|min:10|max:15',
    //             'email' => 'nullable|email',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         // At least one identifier is required
    //         if (empty($request->phone) && empty($request->email)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please provide either phone or email.'
    //             ], 422);
    //         }

    //         // Find user
    //         $user = User::where(function ($query) use ($request) {
    //             if ($request->phone) {
    //                 $query->orWhere('phone', $request->phone);
    //             }

    //             if ($request->email) {
    //                 $query->orWhere('email', $request->email);
    //             }
    //         })->first();

    //         // If user doesn't exist, return new distributor registration flow
    //         if (!$user) {
    //             return response()->json([
    //                 'status' => true,
    //                 'exists' => false,
    //                 'message' => 'New user. Proceed with distributor registration.',
    //                 'current_step' => 1,
    //                 'next_step' => 1,
    //                 'user_data' => null
    //             ]);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Customer account protection
    //         |--------------------------------------------------------------------------
    //         | If email/phone belongs to an already registered customer,
    //         | do NOT allow it to continue in distributor registration.
    //         |--------------------------------------------------------------------------
    //         */
    //         if ($user->account_type === 'customer' && $user->is_registered == 1) {
    //             return response()->json([
    //                 'status' => false,
    //                 'exists' => true,
    //                 'is_registered' => true,
    //                 'message' => 'This email address is already registered with a Customer account. Please use a different email address.',
    //                 'role' => $user->role
    //             ], 403);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Other already registered non-distributor accounts
    //         |--------------------------------------------------------------------------
    //         | Only distributor accounts should be allowed in this flow.
    //         |--------------------------------------------------------------------------
    //         */
    //         if ($user->account_type !== 'distributor' && $user->is_registered == 1) {
    //             $roleName = ucfirst($user->account_type ?? 'Unknown');

    //             return response()->json([
    //                 'status' => false,
    //                 'exists' => true,
    //                 'is_registered' => true,
    //                 'message' => "This account is already registered as {$roleName}. Please use a different email address.",
    //                 'role' => $user->role
    //             ], 403);
    //         }

    //         // Get distributor profile
    //         $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();

    //         // Check if distributor is already fully registered
    //         if ($user->account_type === 'distributor' && $user->is_registered == 1) {
    //             return response()->json([
    //                 'status' => true,
    //                 'exists' => true,
    //                 'is_registered' => true,
    //                 'message' => 'Distributor already registered.',
    //                 'current_step' => 7,
    //                 'user_data' => $this->getUserStepData(
    //                     $user,
    //                     $distributorProfile,
    //                     7
    //                 )
    //             ]);
    //         }

    //         // Get current registration step
    //         $currentStep = $user->registration_step ?? 1;

    //         return response()->json([
    //             'status' => true,
    //             'exists' => true,
    //             'is_registered' => false,
    //             'message' => 'User found. Continuing distributor registration.',
    //             'current_step' => $currentStep,
    //             'next_step' => $currentStep + 1,
    //             'user_data' => $this->getUserStepData(
    //                 $user,
    //                 $distributorProfile,
    //                 $currentStep
    //             )
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Check user status error: ' . $e->getMessage());

    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }
    public function checkUserStatus(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'nullable|min:10|max:15',
                'email' => 'nullable|email',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            // At least one identifier is required
            if (empty($request->phone) && empty($request->email)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please provide either phone or email.'
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Find User
        |--------------------------------------------------------------------------
        */
            $user = User::where(function ($query) use ($request) {

                if ($request->filled('phone')) {
                    $query->orWhere('phone', $request->phone);
                }

                if ($request->filled('email')) {
                    $query->orWhere('email', $request->email);
                }
            })->first();

            /*
        |--------------------------------------------------------------------------
        | User Does Not Exist
        |--------------------------------------------------------------------------
        */
            if (!$user) {
                return response()->json([
                    'status' => true,
                    'exists' => false,
                    'message' => 'New user. Proceed with distributor registration.',
                    'current_step' => 1,
                    'next_step' => 1,
                    'user_data' => null
                ]);
            }

            /*
        |--------------------------------------------------------------------------
        | BLOCK ALREADY REGISTERED DISTRIBUTOR
        |--------------------------------------------------------------------------
        | If email/phone already belongs to a registered distributor,
        | stop the flow immediately.
        |--------------------------------------------------------------------------
        */
            if (
                $user->account_type === 'distributor' &&
                (int) $user->is_registered === 1
            ) {
                return response()->json([
                    'status' => false,
                    'exists' => true,
                    'is_registered' => true,
                    'message' => 'This email or phone is already registered with a Distributor account. Please login or use a different email.',
                    'role' => $user->role
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | BLOCK ALREADY REGISTERED CUSTOMER
        |--------------------------------------------------------------------------
        */
            if (
                $user->account_type === 'customer' &&
                (int) $user->is_registered === 1
            ) {
                return response()->json([
                    'status' => false,
                    'exists' => true,
                    'is_registered' => true,
                    'message' => 'This email or phone is already registered with a Customer account. Please use a different email.',
                    'role' => $user->role
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | BLOCK OTHER REGISTERED ACCOUNTS
        |--------------------------------------------------------------------------
        */
            if (
                $user->account_type !== 'distributor' &&
                (int) $user->is_registered === 1
            ) {
                $roleName = ucfirst($user->account_type ?? 'Unknown');

                return response()->json([
                    'status' => false,
                    'exists' => true,
                    'is_registered' => true,
                    'message' => "This account is already registered as {$roleName}. Please use a different email or phone.",
                    'role' => $user->role
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Get Distributor Profile
        |--------------------------------------------------------------------------
        */
            $distributorProfile = DistributorProfile::where(
                'user_id',
                $user->id
            )->first();

            /*
        |--------------------------------------------------------------------------
        | Get Current Registration Step
        |--------------------------------------------------------------------------
        */
            $currentStep = $user->registration_step ?? 1;

            /*
        |--------------------------------------------------------------------------
        | Continue Distributor Registration
        |--------------------------------------------------------------------------
        */
            return response()->json([
                'status' => true,
                'exists' => true,
                'is_registered' => false,
                'message' => 'User found. Continuing distributor registration.',
                'current_step' => $currentStep,
                'next_step' => $currentStep + 1,
                'user_data' => $this->getUserStepData(
                    $user,
                    $distributorProfile,
                    $currentStep
                )
            ]);
        } catch (\Exception $e) {

            Log::error('Check user status error: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get step data for a specific step
     */
    // public function getStepData($step, $identifier, Request $request)
    // {
    //     try {
    //         // Validate step
    //         if (!is_numeric($step) || $step < 1 || $step > 7) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Step must be between 1 and 7.'
    //             ], 422);
    //         }

    //         $step = (int) $step;

    //         // Find user by phone or email
    //         $user = null;

    //         // Check if identifier is email or phone
    //         if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
    //             $user = User::where('email', $identifier)->first();
    //         } else {
    //             // Treat as phone
    //             $user = User::where('phone', $identifier)->first();
    //         }

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Existing email not found, Proceed with registration.'
    //             ], 200);
    //         }

    //         $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();

    //         // ============ NEW LOGIC ============
    //         // Check if all 7 steps are completed
    //         $allStepsCompleted = $user->registration_step >= 7;
    //         $isActive = $distributorProfile && $distributorProfile->status === 'active';
    //         $isPending = $distributorProfile && $distributorProfile->status === 'pending';

    //         // Case 1: All steps completed and profile is ACTIVE
    //         if ($allStepsCompleted && $isActive) {
    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'Registration complete. Proceed to login.',
    //                 'redirect' => 'login',
    //                 'step' => $step,
    //                 'step_data' => $this->getUserStepData($user, $distributorProfile, $step),
    //                 'completed_steps' => $this->getCompletedSteps($user, $distributorProfile),
    //                 'registration_status' => 'active',
    //                 'is_complete' => true
    //             ]);
    //         }

    //         // Case 2: All steps completed but profile is PENDING (waiting for admin approval)
    //         if ($allStepsCompleted && $isPending) {
    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'Distributor registration submitted successfully. Please wait for admin approval.',
    //                 'registration_status' => 'pending',
    //                 'is_complete' => true,
    //                 'step' => $step,
    //                 'step_data' => $this->getUserStepData($user, $distributorProfile, $step),
    //                 'completed_steps' => $this->getCompletedSteps($user, $distributorProfile),
    //             ]);
    //         }

    //         // Case 3: All steps completed but profile status is something else (rejected, inactive, etc.)
    //         // if ($allStepsCompleted && !$isActive && !$isPending) {
    //         //     $statusMessage = $distributorProfile ? $distributorProfile->status : 'unknown';
    //         //     return response()->json([
    //         //         'status' => false,
    //         //         'message' => "Your distributor registration is {$statusMessage}. Please contact support.",
    //         //         'registration_status' => $statusMessage,
    //         //         'is_complete' => true
    //         //     ], 422);
    //         // }

    //         // Case 4: Normal flow - steps not completed yet
    //         // Check if requested step is allowed
    //         if ($step > $user->registration_step + 1) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please complete previous steps first.',
    //                 'current_step' => $user->registration_step
    //             ], 422);
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'step' => $step,
    //             'step_data' => $this->getUserStepData($user, $distributorProfile, $step),
    //             'completed_steps' => $this->getCompletedSteps($user, $distributorProfile),
    //             'registration_status' => $distributorProfile ? $distributorProfile->status : 'not_started',
    //             'is_complete' => false
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Get step data error: ' . $e->getMessage());
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function getStepData($step, $identifier, Request $request)
    {
        try {
            // Validate step
            if (!is_numeric($step) || $step < 1 || $step > 7) {
                return response()->json([
                    'status' => false,
                    'message' => 'Step must be between 1 and 7.'
                ], 422);
            }

            $step = (int) $step;

            // Get Terms & Conditions
            $termsConditions = DB::table('settings')
                ->where('key', 'terms_conditions')
                ->value('value');

            // Find user by email or phone
            if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
                $user = User::where('email', $identifier)->first();
            } else {
                $user = User::where('phone', $identifier)->first();
            }

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Existing email not found, Proceed with registration.'
                ], 200);
            }

            $distributorProfile = DistributorProfile::where('user_id', $user->id)
                ->first();

            // Registration status
            $currentStep = (int) ($user->registration_step ?? 0);
            $registrationStatus = $distributorProfile
                ? strtolower($distributorProfile->status)
                : 'not_started';

            $allStepsCompleted = $currentStep >= 7;

            // Get common step data
            $stepData = $this->getUserStepData(
                $user,
                $distributorProfile,
                $step
            );

            $completedSteps = $this->getCompletedSteps(
                $user,
                $distributorProfile
            );

            // Case 1: Registration completed and ACTIVE
            if ($allStepsCompleted && $registrationStatus === 'active') {
                return response()->json([
                    'status' => true,
                    'message' => 'Registration complete. Proceed to login.',
                    'redirect' => 'login',
                    'step' => $step,
                    'step_data' => $stepData,
                    'completed_steps' => $completedSteps,
                    'registration_status' => 'active',
                    'is_complete' => true,
                    'terms_conditions' => $termsConditions,
                ]);
            }

            // Case 2: Registration completed but PENDING approval
            if ($allStepsCompleted && $registrationStatus === 'pending') {
                return response()->json([
                    'status' => true,
                    'message' => 'Distributor registration submitted successfully. Please wait for admin approval.',
                    'registration_status' => 'pending',
                    'is_complete' => true,
                    'step' => $step,
                    'step_data' => $stepData,
                    'completed_steps' => $completedSteps,
                    'terms_conditions' => $termsConditions,
                ]);
            }

            // Case 3: Registration completed but REJECTED / INACTIVE
            if ($allStepsCompleted && !in_array($registrationStatus, ['active', 'pending'])) {
                return response()->json([
                    'status' => false,
                    'message' => "Your distributor registration is {$registrationStatus}. Please contact support.",
                    'registration_status' => $registrationStatus,
                    'is_complete' => true,
                    'step' => $step,
                    'step_data' => $stepData,
                    'completed_steps' => $completedSteps,
                ], 422);
            }

            // Case 4: Prevent skipping previous steps
            if ($step > ($currentStep + 1)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please complete previous steps first.',
                    'current_step' => $currentStep,
                ], 422);
            }

            // Normal registration flow
            return response()->json([
                'status' => true,
                'step' => $step,
                'step_data' => $stepData,
                'completed_steps' => $completedSteps,
                'registration_status' => $registrationStatus,
                'is_complete' => false,
                'terms_conditions' => $termsConditions,
            ]);
        } catch (\Exception $e) {
            Log::error('Get step data error: ' . $e->getMessage(), [
                'step' => $step,
                'identifier' => $identifier,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong while fetching registration step data.'
            ], 500);
        }
    }


    /**
     * Send OTP for Phone or Email (Before Step 1)
     */
    /**
     * Send OTP for Phone or Email (Before Step 1)
     * Simplified version with better user linking
     */

    // public function sendVerificationOtp(Request $request)
    // {
    //     try {

    //         $validator = Validator::make($request->all(), [
    //             'type' => 'required|in:phone,email',
    //             'phone' => 'required_if:type,phone|min:10|max:15',
    //             'email' => 'required_if:type,email|email',
    //             'temp_token' => 'nullable|string',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         // Try to find user by temp_token first
    //         $userByToken = null;
    //         if ($request->filled('temp_token')) {
    //             $userByToken = User::where('temp_token', $request->temp_token)
    //                 ->where('is_registered', 0)
    //                 ->first();
    //         }

    //         // ========== STATIC OTP MAPPING ==========
    //         $staticOtps = app()->environment('testing') ? [
    //             '+919980980980'           => '654321',   // Customer phone
    //             '+918800880088'           => '756432',   // Distributor phone
    //             'qatest02md@gmail.com'    => '543190',   // Distributor email
    //         ] : [];
    //         // ========================================

    //         // For phone OTP
    //         if ($request->type === 'phone') {
    //             // Check if phone exists and is registered as customer
    //             $user = User::where('phone', $request->phone)
    //                 ->where('account_type', 'customer')
    //                 ->first();

    //             if ($user && $user->is_registered == 1) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'This phone number is already registered as a customer.'
    //                 ], 422);
    //             }

    //             // Check if phone exists with any other role (admin, vendor, etc.)
    //             $userOtherRole = User::where('phone', $request->phone)
    //                 ->where('account_type', '!=', 'customer')
    //                 ->where('is_registered', 1)
    //                 ->first();

    //             if ($userOtherRole) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'This phone number is already registered with a different account type.'
    //                 ], 422);
    //             }

    //             // Generate OTP (static or random)
    //             if (array_key_exists($request->phone, $staticOtps)) {
    //                 $otp = $staticOtps[$request->phone];
    //             } else {
    //                 $otp = random_int(100000, 999999);
    //             }

    //             // Case 1: User exists with this phone
    //             if ($user) {
    //                 $user->update([
    //                     'otp' => $otp,
    //                     'otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
    //                     'phone_verified' => 0,
    //                 ]);
    //                 $foundUser = $user;
    //             }
    //             // Case 2: User exists with temp_token
    //             elseif ($userByToken) {
    //                 $userByToken->update([
    //                     'phone' => $request->phone,
    //                     'otp' => $otp,
    //                     'otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
    //                     'phone_verified' => 0,
    //                 ]);
    //                 $foundUser = $userByToken;
    //             }
    //             // Case 3: Check if phone exists in any unregistered user with email
    //             else {
    //                 $existingUser = User::where(function ($query) use ($request) {
    //                     $query->where('email', $request->email)
    //                         ->orWhere('phone', $request->phone);
    //                 })->where('is_registered', 0)->first();

    //                 if ($existingUser) {
    //                     $existingUser->update([
    //                         'phone' => $request->phone,
    //                         'otp' => $otp,
    //                         'otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
    //                         'phone_verified' => 0,
    //                     ]);
    //                     $foundUser = $existingUser;
    //                 }
    //                 // Case 4: Create new user
    //                 else {
    //                     $foundUser = User::create([
    //                         'phone' => $request->phone,
    //                         'otp' => $otp,
    //                         'otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
    //                         'is_registered' => 0,
    //                         'registration_step' => 0,
    //                         'account_type' => 'customer',
    //                         'temp_token' => Str::random(60),
    //                     ]);
    //                 }
    //             }

    //             if (empty($foundUser->temp_token)) {
    //                 $foundUser->update([
    //                     'temp_token' => Str::random(60)
    //                 ]);
    //                 $foundUser->refresh();
    //             }

    //             // Send SMS OTP
    //             $this->deliverRegistrationSms($foundUser->phone, $otp);

    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'Phone OTP sent successfully',
    //                 'phone' => $foundUser->phone,
    //                 ...(app()->environment('testing') ? ['otp' => $otp] : []),
    //                 'expires_in' => 10,
    //                 'temp_token' => $foundUser->temp_token,
    //             ]);
    //         }

    //         // ============================================================
    //         // For email OTP  ← FIXED BRANCH
    //         // ============================================================

    //         // Check if email exists and is registered as customer
    //         $user = User::where('email', $request->email)
    //             ->where('account_type', 'customer')
    //             ->first();

    //         if ($user && $user->is_registered == 1) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'This email is already registered as a customer.'
    //             ], 422);
    //         }

    //         // Check if email exists with any other role (admin, vendor, etc.)
    //         $userOtherRole = User::where('email', $request->email)
    //             ->where('account_type', '!=', 'customer')
    //             ->where('is_registered', 1)
    //             ->first();

    //         if ($userOtherRole) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'This email is already registered with a different account type.'
    //             ], 422);
    //         }

    //         // Generate OTP (static or random) for email
    //         if (array_key_exists($request->email, $staticOtps)) {
    //             $emailOtp = $staticOtps[$request->email];
    //         } else {
    //             $emailOtp = random_int(100000, 999999);
    //         }

    //         // Case 1: User exists with this email
    //         if ($user) {
    //             $user->update([
    //                 'email_otp' => $emailOtp,
    //                 'email_otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
    //             ]);
    //             $foundUser = $user;
    //         }
    //         // Case 2: User exists with temp_token
    //         elseif ($userByToken) {
    //             $userByToken->update([
    //                 'email' => $request->email,
    //                 'email_otp' => $emailOtp,
    //                 'email_otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
    //             ]);
    //             $foundUser = $userByToken;
    //         }
    //         // Case 3: Check if email or phone exists in any unregistered user
    //         else {
    //             $existingUser = User::where(function ($query) use ($request) {
    //                 $query->where('email', $request->email)
    //                     ->orWhere('phone', $request->phone);
    //             })->where('is_registered', 0)->first();

    //             if ($existingUser) {
    //                 $existingUser->update([
    //                     'email' => $request->email,
    //                     'email_otp' => $emailOtp,
    //                     'email_otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
    //                 ]);
    //                 $foundUser = $existingUser;
    //             }
    //             // Case 4: Create new user
    //             else {
    //                 $foundUser = User::create([
    //                     'email' => $request->email,
    //                     'email_otp' => $emailOtp,
    //                     'email_otp_expires_at' => now()->addMinutes((int) setting('otp_expiry_minutes', 5)),
    //                     'is_registered' => 0,
    //                     'registration_step' => 0,
    //                     'account_type' => 'customer',
    //                     'temp_token' => Str::random(60),
    //                 ]);
    //             }
    //         }

    //         if (empty($foundUser->temp_token)) {
    //             $foundUser->update([
    //                 'temp_token' => Str::random(60)
    //             ]);
    //             $foundUser->refresh();
    //         }

    //         // ============================================================
    //         // Send email OTP
    //         // ============================================================
    //         // Changes vs original:
    //         //   1. Removed `!app()->environment('testing')` guard
    //         //      (testing env relies on MAIL_MAILER config; static OTP
    //         //      is still returned in the response for test assertions).
    //         //   2. Wrapped in try/catch — mail errors are logged with full
    //         //      context (mailer, from, host, port) so you can diagnose.
    //         //   3. Response shape is unchanged.
    //         // ============================================================

    //         $mailFailed = false;

    //         try {
    //             Log::info('Email OTP: attempting send', [
    //                 'user_id'      => $foundUser->id,
    //                 'email'        => $foundUser->email,
    //                 'mailer'       => config('mail.default'),
    //                 'from_address' => config('mail.from.address'),
    //                 'host'         => config('mail.mailers.smtp.host'),
    //                 'port'         => config('mail.mailers.smtp.port'),
    //                 'encryption'   => config('mail.mailers.smtp.encryption'),
    //             ]);

    //             Mail::raw(
    //                 'Your IndieKonnect verification code is ' . $emailOtp,
    //                 function ($message) use ($foundUser) {
    //                     $message->to($foundUser->email)
    //                         ->subject('Email verification OTP');
    //                 }
    //             );

    //             Log::info('Email OTP: sent OK', [
    //                 'user_id' => $foundUser->id,
    //                 'email'   => $foundUser->email,
    //             ]);
    //         } catch (\Throwable $mailEx) {
    //             $mailFailed = true;

    //             Log::error('Email OTP: send FAILED', [
    //                 'user_id' => $foundUser->id,
    //                 'email'   => $foundUser->email,
    //                 'mailer'  => config('mail.default'),
    //                 'error'   => $mailEx->getMessage(),
    //                 'trace'   => $mailEx->getTraceAsString(),
    //             ]);
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'message' => $mailFailed
    //                 ? 'OTP generated but email delivery failed. Please contact support.'
    //                 : 'Email OTP sent successfully',
    //             'email' => $foundUser->email,
    //             ...(app()->environment('testing') ? ['otp' => $emailOtp] : []),
    //             'expires_in' => 10,
    //             'temp_token' => $foundUser->temp_token,
    //         ]);

    //     } catch (\Exception $e) {
    //         Log::error('Send verification OTP error: ' . $e->getMessage(), [
    //             'type'      => $request->type,
    //             'email'     => $request->email,
    //             'phone'     => $request->phone,
    //             'exception' => $e,
    //         ]);

    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function sendVerificationOtp(Request $request)
    {
        try {

            $validator = Validator::make($request->all(), [
                'type' => 'required|in:phone,email',
                'phone' => 'required_if:type,phone|min:10|max:15',
                'email' => 'required_if:type,email|email',
                'temp_token' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            // Try to find user by temp_token first
            $userByToken = null;

            if ($request->filled('temp_token')) {
                $userByToken = User::where('temp_token', $request->temp_token)
                    ->where('is_registered', 0)
                    ->first();
            }

            // ========== STATIC OTP MAPPING ==========
            $staticOtps = app()->environment('testing') ? [
                '+919980980980'        => '654321',
                '+918800880088'        => '756432',
                'qatest02md@gmail.com' => '543190',
            ] : [];
            // ========================================

            /*
            |--------------------------------------------------------------------------
            | PHONE OTP - AIRTEL SMS
            |--------------------------------------------------------------------------
            */

            if ($request->type === 'phone') {

                // Check if phone exists and is registered as customer
                $user = User::where('phone', $request->phone)
                    ->where('account_type', 'customer')
                    ->first();

                if ($user && $user->is_registered == 1) {
                    return response()->json([
                        'status' => false,
                        'message' => 'This phone number is already registered as a customer.'
                    ], 422);
                }

                // Check if phone exists with any other role
                $userOtherRole = User::where('phone', $request->phone)
                    ->where('account_type', '!=', 'customer')
                    ->where('is_registered', 1)
                    ->first();

                if ($userOtherRole) {
                    return response()->json([
                        'status' => false,
                        'message' => 'This phone number is already registered with a different account type.'
                    ], 422);
                }

                // Generate OTP (static or random)
                if (array_key_exists($request->phone, $staticOtps)) {
                    $otp = $staticOtps[$request->phone];
                } else {
                    $otp = random_int(100000, 999999);
                }

                // Case 1: User exists with this phone
                if ($user) {

                    $user->update([
                        'otp' => $otp,
                        'otp_expires_at' => now()->addMinutes(
                            (int) setting('otp_expiry_minutes', 5)
                        ),
                        'phone_verified' => 0,
                    ]);

                    $foundUser = $user;
                }

                // Case 2: User exists with temp_token
                elseif ($userByToken) {

                    $userByToken->update([
                        'phone' => $request->phone,
                        'otp' => $otp,
                        'otp_expires_at' => now()->addMinutes(
                            (int) setting('otp_expiry_minutes', 5)
                        ),
                        'phone_verified' => 0,
                    ]);

                    $foundUser = $userByToken;
                }

                // Case 3: Check existing unregistered user
                else {

                    $existingUser = User::where(function ($query) use ($request) {
                        $query->where('email', $request->email)
                            ->orWhere('phone', $request->phone);
                    })->where('is_registered', 0)->first();

                    if ($existingUser) {

                        $existingUser->update([
                            'phone' => $request->phone,
                            'otp' => $otp,
                            'otp_expires_at' => now()->addMinutes(
                                (int) setting('otp_expiry_minutes', 5)
                            ),
                            'phone_verified' => 0,
                        ]);

                        $foundUser = $existingUser;
                    }

                    // Case 4: Create new user
                    else {

                        $foundUser = User::create([
                            'phone' => $request->phone,
                            'otp' => $otp,
                            'otp_expires_at' => now()->addMinutes(
                                (int) setting('otp_expiry_minutes', 5)
                            ),
                            'is_registered' => 0,
                            'registration_step' => 0,
                            'account_type' => 'customer',
                            'temp_token' => Str::random(60),
                        ]);
                    }
                }

                // Generate temporary token if not available
                if (empty($foundUser->temp_token)) {

                    $foundUser->update([
                        'temp_token' => Str::random(60)
                    ]);

                    $foundUser->refresh();
                }

                // Send SMS OTP - Existing Airtel implementation
                // Do not remove or modify
                $this->deliverRegistrationSms($foundUser->phone, $otp);

                return response()->json([
                    'status' => true,
                    'message' => 'Phone OTP sent successfully',
                    'phone' => $foundUser->phone,
                    ...(app()->environment('testing') ? [
                        'otp' => $otp
                    ] : []),
                    'expires_in' => 10,
                    'temp_token' => $foundUser->temp_token,
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | EMAIL OTP - MAILGUN API
            |--------------------------------------------------------------------------
            */

            // Check if email exists and is registered as customer
            $user = User::where('email', $request->email)
                ->where('account_type', 'customer')
                ->first();

            if ($user && $user->is_registered == 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'This email is already registered as a customer.'
                ], 422);
            }

            // Check if email exists with any other role
            $userOtherRole = User::where('email', $request->email)
                ->where('account_type', '!=', 'customer')
                ->where('is_registered', 1)
                ->first();

            if ($userOtherRole) {
                return response()->json([
                    'status' => false,
                    'message' => 'This email is already registered with a different account type.'
                ], 422);
            }

            // Generate email OTP (static or random)
            if (array_key_exists($request->email, $staticOtps)) {
                $emailOtp = $staticOtps[$request->email];
            } else {
                $emailOtp = random_int(100000, 999999);
            }

            // Case 1: User exists with this email
            if ($user) {

                $user->update([
                    'email_otp' => $emailOtp,
                    'email_otp_expires_at' => now()->addMinutes(
                        (int) setting('otp_expiry_minutes', 5)
                    ),
                ]);

                $foundUser = $user;
            }

            // Case 2: User exists with temp_token
            elseif ($userByToken) {

                $userByToken->update([
                    'email' => $request->email,
                    'email_otp' => $emailOtp,
                    'email_otp_expires_at' => now()->addMinutes(
                        (int) setting('otp_expiry_minutes', 5)
                    ),
                ]);

                $foundUser = $userByToken;
            }

            // Case 3: Check existing unregistered user
            else {

                $existingUser = User::where(function ($query) use ($request) {
                    $query->where('email', $request->email)
                        ->orWhere('phone', $request->phone);
                })->where('is_registered', 0)->first();

                if ($existingUser) {

                    $existingUser->update([
                        'email' => $request->email,
                        'email_otp' => $emailOtp,
                        'email_otp_expires_at' => now()->addMinutes(
                            (int) setting('otp_expiry_minutes', 5)
                        ),
                    ]);

                    $foundUser = $existingUser;
                }

                // Case 4: Create new user
                else {

                    $foundUser = User::create([
                        'email' => $request->email,
                        'email_otp' => $emailOtp,
                        'email_otp_expires_at' => now()->addMinutes(
                            (int) setting('otp_expiry_minutes', 5)
                        ),
                        'is_registered' => 0,
                        'registration_step' => 0,
                        'account_type' => 'customer',
                        'temp_token' => Str::random(60),
                    ]);
                }
            }

            // Generate temporary token if not available
            if (empty($foundUser->temp_token)) {

                $foundUser->update([
                    'temp_token' => Str::random(60)
                ]);

                $foundUser->refresh();
            }

            /*
            |--------------------------------------------------------------------------
            | SEND EMAIL OTP THROUGH MAILGUN API
            |--------------------------------------------------------------------------
            */

            $mailFailed = false;

            try {

                Log::info('Email OTP: Mailgun request started', [
                    'user_id'      => $foundUser->id,
                    'mailer'       => 'mailgun',
                    'from_address' => config('mail.from.address'),
                    'domain'       => config('services.mailgun.domain'),
                    'endpoint'     => config('services.mailgun.endpoint'),
                ]);

                // Mail::raw(
                //     'Your IndieKonnect verification code is ' . $emailOtp,
                //     function ($message) use ($foundUser) {
                //         $message->to($foundUser->email)
                //             ->subject('Email verification OTP');
                //     }
                // );
                // Mail::mailer('mailgun')->raw(
                //     'Your IndieKonnect verification code is ' . $emailOtp,
                //     function ($message) use ($foundUser) {
                //         $message->to($foundUser->email)
                //             ->subject('Email verification OTP');
                //     }
                // );
                Mail::mailer('mailgun')
                    ->to($foundUser->email)
                    ->send(new EmailVerificationOtpMail($foundUser, $emailOtp));

                // if (!$sentMessage) {
                //     throw new \RuntimeException(
                //         'Mailgun did not return a sent message.'
                //     );
                // }

                // Log::info('Email OTP: Mailgun accepted email', [
                //     'user_id'    => $foundUser->id,
                //     'message_id' => $sentMessage->getMessageId(),
                // ]);
            } catch (\Throwable $mailEx) {

                $mailFailed = true;

                Log::error('Email OTP: Mailgun failed', [
                    'user_id'   => $foundUser->id,
                    'mailer'    => 'mailgun',
                    'exception' => get_class($mailEx),
                    'code'      => $mailEx->getCode(),
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | EMAIL OTP RESPONSE - EXISTING STRUCTURE
            |--------------------------------------------------------------------------
            */

            return response()->json([
                'status' => true,
                'message' => $mailFailed
                    ? 'OTP generated but email delivery failed. Please contact support.'
                    : 'Email OTP sent successfully',
                'email' => $foundUser->email,
                ...(app()->environment('testing') ? [
                    'otp' => $emailOtp
                ] : []),
                'expires_in' => 10,
                'temp_token' => $foundUser->temp_token,
            ]);
        } catch (\Exception $e) {

            Log::error('Send verification OTP error: ' . $e->getMessage(), [
                'type'      => $request->type,
                'email'     => $request->email,
                'phone'     => $request->phone,
                'exception' => $e,
            ]);

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function resendOtp(Request $request)
    {
        try {
            $request->validate([
                'phone' => 'required|min:10|max:15'
            ]);

            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found'
                ], 422);
            }

            if ($user->is_registered == 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'User is already registered. Please login.'
                ], 422);
            }

            // ========== STATIC OTP MAPPING ==========
            $staticOtps = app()->environment('testing') ? [
                '+919980980980' => '654321',   // Customer
                '+918800880088' => '756432',   // Distributor (phone)
            ] : [];

            if (array_key_exists($request->phone, $staticOtps)) {
                $otp = $staticOtps[$request->phone];
            } else {
                $otp = random_int(100000, 999999);
            }
            // ========================================

            $user->update([
                'otp' => $otp,
                'otp_expires_at' => now()->addMinutes(10),
                'temp_verification_token' => null,
                'otp_verified_at' => null
            ]);

            $this->deliverRegistrationSms($request->phone, $otp);

            return response()->json([
                'status' => true,
                'message' => 'OTP resent successfully',
                ...(app()->environment('testing') ? ['otp' => $otp] : []),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Verify Phone OTP
     */
    public function verifyPhoneOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15',
                'otp' => 'required|digits:6',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found.'
                ], 422);
            }

            // Check if already registered
            if ($user->is_registered == 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'This phone is already registered.'
                ], 422);
            }

            // Verify OTP
            if ($user->otp != $request->otp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid OTP.'
                ], 422);
            }

            if (now()->gt($user->otp_expires_at)) {
                return response()->json([
                    'status' => false,
                    'message' => 'OTP has expired. Please request a new one.'
                ], 422);
            }

            // Mark phone as verified
            $user->update([
                'phone_verified' => 1,
                'phone_verified_at' => now(),
                'otp' => null,
                'otp_expires_at' => null,
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Phone verified successfully.',
                'phone_verified' => true,
                'user' => $user,
                'temp_token' => $user->temp_token, // Return temp token
                'placement_access_token' => $this->issuePlacementAccessToken($user->fresh()),
            ]);
        } catch (\Exception $e) {
            Log::error('Verify phone OTP error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    // public function verifyPhoneOtp(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'required|min:10|max:15',
    //             'otp' => 'required|digits:6',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         $cacheKey = 'otp_phone_' . $request->phone;
    //         $cached = Cache::get($cacheKey);

    //         if (!$cached) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'OTP not found or expired. Please request a new one.'
    //             ], 422);
    //         }

    //         if ($cached['otp'] != $request->otp) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid OTP.'
    //             ], 422);
    //         }

    //         if (now()->gt($cached['expires_at'])) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'OTP has expired. Please request a new one.'
    //             ], 422);
    //         }

    //         // OTP cache clear karo
    //         Cache::forget($cacheKey);

    //         //  Verified flag sirf 3 minute ke liye (step1 complete karne ke liye kaafi)
    //         Cache::put('phone_verified_' . $request->phone, true, now()->addMinutes(3));

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Phone verified successfully.',
    //             'phone_verified' => true,
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Verify phone OTP error: ' . $e->getMessage());
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    /**
     * Verify Email OTP
     */
    public function verifyEmailOtp(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
                'otp' => 'required|digits:6',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = User::where('email', $request->email)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found.'
                ], 422);
            }

            // Check if already registered
            if ($user->is_registered == 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'This email is already registered.'
                ], 422);
            }

            // Verify OTP
            if ($user->email_otp != $request->otp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid OTP.'
                ], 422);
            }

            if (now()->gt($user->email_otp_expires_at)) {
                return response()->json([
                    'status' => false,
                    'message' => 'OTP has expired. Please request a new one.'
                ], 422);
            }

            // Mark email as verified
            $user->update([
                'email_verified_at' => now(),
                'email_otp' => null,
                'email_otp_expires_at' => null,
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Email verified successfully.',
                'email_verified' => true,
                'temp_token' => $user->temp_token, // Return temp token
                'placement_access_token' => $this->issuePlacementAccessToken($user->fresh()),
            ]);
        } catch (\Exception $e) {
            Log::error('Verify email OTP error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    // public function verifyEmailOtp(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'email' => 'required|email',
    //             'otp' => 'required|digits:6',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         $cacheKey = 'otp_email_' . $request->email;
    //         $cached = Cache::get($cacheKey);

    //         if (!$cached) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'OTP not found or expired. Please request a new one.'
    //             ], 422);
    //         }

    //         if ($cached['otp'] != $request->otp) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid OTP.'
    //             ], 422);
    //         }

    //         if (now()->gt($cached['expires_at'])) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'OTP has expired. Please request a new one.'
    //             ], 422);
    //         }

    //         Cache::forget($cacheKey);

    //         Cache::put('email_verified_' . $request->email, true, now()->addMinutes(3));

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Email verified successfully.',
    //             'email_verified' => true,
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Verify email OTP error: ' . $e->getMessage());
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    /**
     * DISTRIBUTOR: Step 1 - Personal Info (After Phone & Email Verification)
     */
    // public function distributorStep1Personal(Request $request)
    // {
    //     try {
    //         //  Agar request mein phone/email aaye to verified flags turant utha lo
    //         // taaki error case mein bhi cache stale na rahe
    //         $phoneCacheKey = $request->phone ? 'phone_verified_' . $request->phone : null;
    //         $emailCacheKey = $request->email ? 'email_verified_' . $request->email : null;

    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'required|min:10|max:15',
    //             'email' => [
    //                 'required',
    //                 'email',
    //                 Rule::unique('users', 'email')->where(function ($query) {
    //                     return $query->where('is_registered', 1);
    //                 })
    //             ],
    //             'full_name' => 'required|string|max:255',
    //             'account_type' => 'nullable',
    //             'country' => 'nullable|string|max:255',
    //             'password' => 'nullable|string|min:8',
    //             'date_of_birth' => 'required|date|before:-18 years',
    //             'terms_condition' => 'required|in:0,1',
    //         ]);

    //         if ($validator->fails()) {
    //             // ❌ Validation fail → verified flags clear karo
    //             if ($phoneCacheKey) Cache::forget($phoneCacheKey);
    //             if ($emailCacheKey) Cache::forget($emailCacheKey);

    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         // ========== VERIFY FLAGS CHECK (ek hi baar) ==========
    //         if (!Cache::has($phoneCacheKey)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please verify your phone number first.'
    //             ], 422);
    //         }

    //         if (!Cache::has($emailCacheKey)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please verify your email first.'
    //             ], 422);
    //         }

    //         //  Flags turant clear karo — ab inki zaroorat nahi
    //         Cache::forget($phoneCacheKey);
    //         Cache::forget($emailCacheKey);

    //         // Check phone already registered
    //         $existingPhone = User::where('phone', $request->phone)
    //             ->where('is_registered', 1)
    //             ->first();

    //         if ($existingPhone) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'This phone number is already registered.'
    //             ], 422);
    //         }

    //         // Check email already registered
    //         $existingEmail = User::where('email', $request->email)
    //             ->where('is_registered', 1)
    //             ->first();

    //         if ($existingEmail) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'This email is already registered.'
    //             ], 422);
    //         }

    //         // ========== USER CREATE ==========
    //         $user = User::create([
    //             'phone' => $request->phone,
    //             'phone_verified' => 1,
    //             'phone_verified_at' => now(),
    //             'email' => $request->email,
    //             'email_verified_at' => now(),
    //             'full_name' => $request->full_name,
    //             'country' => $request->country,
    //             'account_type' => 'distributor',
    //             'terms_condition' => $request->terms_condition,
    //             'date_of_birth' => $request->date_of_birth,
    //             'password' => $request->filled('password')
    //                 ? Hash::make($request->password)
    //                 : null,
    //             'is_registered' => 0,
    //             'registration_step' => 1,
    //             'temp_token' => Str::random(60),
    //         ]);

    //         DistributorProfile::create([
    //             'user_id' => $user->id,
    //             'kyc_status' => 'pending',
    //         ]);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Personal information saved successfully',
    //             'step' => 1,
    //             'next_step' => 2,
    //             'user' => $user,
    //             'phone_verified' => true,
    //             'email_verified' => true,
    //             'temp_token' => $user->temp_token,
    //         ]);
    //     } catch (\Exception $e) {
    //         //  Exception case mein bhi flags clear
    //         if (isset($phoneCacheKey) && $phoneCacheKey) Cache::forget($phoneCacheKey);
    //         if (isset($emailCacheKey) && $emailCacheKey) Cache::forget($emailCacheKey);

    //         Log::error('Distributor step 1 error: ' . $e->getMessage());
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }
    public function distributorStep1Personal(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15',
                'email' => [
                    'required',
                    'email',
                    Rule::unique('users', 'email')->where(function ($query) {
                        return $query->where('is_registered', 1);
                    })
                ],
                'full_name' => 'required|string|max:255',

                'account_type' => 'nullable',
                'country' => 'nullable|string|max:255',
                'password' => 'nullable|string|min:8',
                'date_of_birth' => 'required|date|before:-18 years',
                'terms_condition' => 'required|in:0,1',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            // Find user by phone
            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found. Please verify your phone first.'
                ], 422);
            }

            // Check if phone is verified
            if (!$user->phone_verified) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please verify your phone number first.'
                ], 422);
            }

            // Check if email is verified
            if (!$user->email_verified_at) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please verify your email first.'
                ], 422);
            }

            // Check if email is already used by another registered user
            $existingEmail = User::where('email', $request->email)
                ->where('is_registered', 1)
                ->where('id', '!=', $user->id)
                ->first();

            if ($existingEmail) {
                return response()->json([
                    'status' => false,
                    'message' => 'This email is already registered with another account.'
                ], 422);
            }

            // Update user with personal information
            $user->update([
                'full_name' => $request->full_name,
                'email' => $request->email,
                'country' => $request->country,

                'account_type' => 'distributor',
                'terms_condition' => $request->terms_condition,
                'date_of_birth' => $request->date_of_birth,
                'password' => $request->filled('password')
                    ? Hash::make($request->password)
                    : $user->password,
                'is_registered' => 0,
                'registration_step' => max($user->registration_step ?? 0, 1),
            ]);

            // Create distributor profile if not exists
            $businessProfile = DistributorProfile::where('user_id', $user->id)->first();
            if (!$businessProfile) {
                $businessProfile = DistributorProfile::create([
                    'user_id' => $user->id,
                    'kyc_status' => 'pending',

                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Personal information saved successfully',
                'step' => 1,
                'next_step' => 2,
                'user' => $user,
                'phone_verified' => true,
                'email_verified' => true,
            ]);
        } catch (\Exception $e) {
            Log::error('Distributor step 1 error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }


    public function checkDistributorAndGenerateSponsor(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'distributor_id'    => 'required|exists:users,distributor_id',
                'custom_sponsor_id' => 'nullable|max:20|unique:users,sponsor_id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            // Find distributor by distributor_id
            $distributor = User::where('distributor_id', $request->distributor_id)->first();

            if (!$distributor) {
                return response()->json([
                    'status' => false,
                    'message' => 'Distributor not found.'
                ], 422);
            }

            // If user provided a custom sponsor id
            if ($request->filled('custom_sponsor_id')) {
                $exists = User::where('sponsor_id', $request->custom_sponsor_id)->exists();

                if ($exists) {
                    return response()->json([
                        'status'               => false,
                        'message'              => 'This Sponsor ID is already taken. Please choose another one.',
                        'suggested_sponsor_id' => $this->generateUniqueSponsorId(),
                    ], 422);
                }

                return response()->json([
                    'status'      => true,
                    'message'     => 'Distributor verified and custom Sponsor ID is available.',
                    'distributor' => [
                        'id'             => $distributor->id,
                        'distributor_id' => $distributor->distributor_id,
                        'full_name'      => $distributor->full_name,
                    ],
                    'sponsor_id'  => $request->custom_sponsor_id,
                    'is_custom'   => true,
                ]);
            }

            // Auto-generate unique sponsor_id
            $sponsorId = $this->generateUniqueSponsorId();

            return response()->json([
                'status'      => true,
                'message'     => 'Distributor verified and Sponsor ID generated.',
                'distributor' => [
                    'id'             => $distributor->id,
                    'distributor_id' => $distributor->distributor_id,
                    'full_name'      => $distributor->full_name,
                ],
                'sponsor_id'  => $sponsorId,
                'is_custom'   => false,
            ]);
        } catch (\Exception $e) {
            Log::error('Check distributor error: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong. Please try again.'
            ], 500);
        }
    }

    /**
     * Generate a unique sponsor_id.
     * Format: SP + 8 uppercase alphanumeric chars
     */
    private function generateUniqueSponsorId()
    {
        do {
            $sponsorId = 'SP' . strtoupper(Str::random(8));
        } while (User::where('sponsor_id', $sponsorId)->exists());

        return $sponsorId;
    }

    /**
     * DISTRIBUTOR: Step 2 - Sponsor & Placement
     */

    // public function distributorStep2Sponsor(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone'         => 'required|min:10|max:15',
    //             'ba_id'         => 'nullable|string|max:50',
    //             'sponsor_id'    => 'required|string|max:50',
    //             'preferred_placement_ba_id' => 'required_without:ba_id|nullable|string|max:50',
    //             'placement_tracking_centre' => 'required_without:ba_id|nullable|in:001,002,003',
    //             'placement_leg' => 'required_without:ba_id|nullable|in:left,right',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)->first();

    //         if (!$user) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'User not found.'
    //             ], 422);
    //         }

    //         if (!$user->phone_verified || !$user->email_verified_at) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Please complete step 1 first.'
    //             ], 422);
    //         }

    //         $sponsorId = trim($request->sponsor_id);

    //         try {
    //             $response = $this->ignite->validateSponsor($sponsorId);
    //         } catch (\Exception $e) {
    //             Log::error('[Step2-Sponsor] Ignite validateSponsor threw', [
    //                 'user_id' => $user->id,
    //                 'sponsor' => $sponsorId,
    //                 'error'   => $e->getMessage(),
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Unable to validate sponsor right now. Please try again.',
    //             ], 503);
    //         }

    //         if (($response['code'] ?? null) !== ResultCode::OK->value) {
    //             Log::warning('[Step2-Sponsor] validateSponsor rejected', [
    //                 'user_id' => $user->id,
    //                 'sponsor' => $sponsorId,
    //                 'code'    => $response['code'] ?? null,
    //                 'msg'     => $response['msg'] ?? null,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid sponsor ID: ' . ($response['msg'] ?? 'Not found'),
    //                 'code'    => $response['code'] ?? null,
    //             ], 422);
    //         }

    //         $sponsorData = $response['data'] ?? [];

    //         $preferredId = null;
    //         $trackingCentre = null;

    //         if (!$request->filled('ba_id')) {

    //             $preferredId = $this->placementMainBaId(
    //                 $request->preferred_placement_ba_id
    //             );

    //             $trackingCentre = $request->placement_tracking_centre;

    //             try {
    //                 $options = $this->getRegistrationPlacementOptions(
    //                     $sponsorId,
    //                     $preferredId
    //                 );

    //                 $selectedTc = collect($options['tracking_centres'])
    //                     ->firstWhere('value', $trackingCentre);

    //                 $selectedSide = collect(
    //                     $selectedTc['placement_sides'] ?? []
    //                 )->firstWhere('value', $request->placement_leg);

    //                 if (!$selectedTc || !$selectedSide) {
    //                     return response()->json([
    //                         'status' => false,
    //                         'message' => 'Invalid placement selection.',
    //                     ], 422);
    //                 }

    //             } catch (\Illuminate\Validation\ValidationException $e) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => $e->getMessage(),
    //                     'errors' => $e->errors(),
    //                 ], 422);
    //             }
    //         }

    //        $updateData = [
    //             'sponsor_id' => $sponsorId,
    //             'preferred_placement_ba_id' => $preferredId,
    //             'placement_tracking_centre' => $trackingCentre,
    //             'placement_leg' => $request->placement_leg,
    //             'registration_step' => max(
    //                 $user->registration_step ?? 0,
    //                 2
    //             ),
    //         ];

    //         if ($request->filled('ba_id')) {
    //             $updateData['distributor_id'] = trim($request->ba_id);
    //         }

    //         $user->update($updateData);

    //         return response()->json([
    //             'status'    => true,
    //             'message'   => 'Sponsor validated and saved.',
    //             'step'      => 2,
    //             'next_step' => 3,
    //             'sponsor'   => [
    //                 'ba_id'      => $sponsorData['ba_id']      ?? $sponsorId,
    //                 'member_id'  => $sponsorData['member_id']  ?? null,
    //                 'full_name'  => $sponsorData['name']       ?? null,
    //                 'fullname_masked' => $sponsorData['fullname_masked'] ?? null,
    //                 'plan'       => $sponsorData['plan']       ?? null,
    //             ],
    //             'user' => $user->fresh(),
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('[Step2-Sponsor] Error: ' . $e->getMessage());
    //         return response()->json([
    //             'status'  => false,
    //             'message' => 'Something went wrong. Please try again.'
    //         ], 500);
    //     }
    // }


    public function distributorStep2Sponsor(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15',
                'ba_id' => 'nullable|string|max:50',
                'sponsor_id' => 'required|string|max:50',
                'preferred_placement_ba_id' => 'required_without:ba_id|nullable|string|max:50',
                'placement_tracking_centre' => 'required_without:ba_id|nullable|in:001,002,003',
                'placement_leg' => 'required_without:ba_id|nullable|in:left,right',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found.',
                ], 422);
            }

            if (!$user->phone_verified || !$user->email_verified_at) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please complete step 1 first.',
                ], 422);
            }

            /*
        |--------------------------------------------------------------------------
        | Normalize Sponsor ID
        |--------------------------------------------------------------------------
        */

            $sponsorId = $this->placementMainBaId(
                $request->sponsor_id
            );

            $sponsorValidationId = preg_replace(
                '/-001$/',
                '',
                $sponsorId
            );

            /*
        |--------------------------------------------------------------------------
        | Validate Sponsor
        |--------------------------------------------------------------------------
        */

            try {
                $response = $this->validatePlacementSponsor($sponsorId);
            } catch (\Exception $e) {
                Log::error('[Step2-Sponsor] Ignite validateSponsor threw', [
                    'user_id' => $user->id,
                    'sponsor' => $sponsorId,
                    'validation_id' => $sponsorValidationId,
                    'error' => $e->getMessage(),
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Unable to validate sponsor right now. Please try again.',
                ], 503);
            }

            if (
                (string) ($response['code'] ?? '') !==
                (string) ResultCode::OK->value
            ) {
                Log::warning('[Step2-Sponsor] validateSponsor rejected', [
                    'user_id' => $user->id,
                    'sponsor' => $sponsorId,
                    'validation_id' => $sponsorValidationId,
                    'code' => $response['code'] ?? null,
                    'msg' => $response['msg']
                        ?? $response['message']
                        ?? null,
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Invalid sponsor ID: ' . (
                        $response['msg']
                        ?? $response['message']
                        ?? 'Not found'
                    ),
                    'code' => $response['code'] ?? null,
                ], 422);
            }

            $sponsorData = $response['data'] ?? [];

            $preferredId = null;
            $trackingCentre = null;

            /*
        |--------------------------------------------------------------------------
        | Validate Placement for New Distributor
        |--------------------------------------------------------------------------
        */

            if (!$request->filled('ba_id')) {

                $preferredId = $this->placementMainBaId(
                    $request->preferred_placement_ba_id
                );

                $trackingCentre = (string) $request->placement_tracking_centre;

                try {
                    $options = $this->getRegistrationPlacementOptions(
                        $sponsorId,
                        $preferredId
                    );

                    $selectedTc = collect(
                        $options['tracking_centres'] ?? []
                    )->firstWhere('value', $trackingCentre);

                    $selectedSide = collect(
                        $selectedTc['placement_sides'] ?? []
                    )->firstWhere(
                        'value',
                        $request->placement_leg
                    );

                    if (!$selectedTc || !$selectedSide) {
                        return response()->json([
                            'status' => false,
                            'message' => 'Invalid placement selection.',
                        ], 422);
                    }
                } catch (\Illuminate\Validation\ValidationException $e) {
                    return response()->json([
                        'status' => false,
                        'message' => $e->getMessage(),
                        'errors' => $e->errors(),
                    ], 422);
                }
            }

            /*
        |--------------------------------------------------------------------------
        | Save Registration Step 2
        |--------------------------------------------------------------------------
        */

            $updateData = [
                'sponsor_id' => $sponsorId,
                'preferred_placement_ba_id' => $preferredId,
                'placement_tracking_centre' => $trackingCentre,
                'placement_leg' => $request->placement_leg,
                'registration_step' => max(
                    $user->registration_step ?? 0,
                    2
                ),
            ];

            if ($request->filled('ba_id')) {
                $updateData['distributor_id'] = trim(
                    $request->ba_id
                );
            }

            $user->update($updateData);

            /*
        |--------------------------------------------------------------------------
        | Final Response
        |--------------------------------------------------------------------------
        */

            return response()->json([
                'status' => true,
                'message' => 'Sponsor validated and saved.',
                'step' => 2,
                'next_step' => 3,
                'sponsor' => [
                    'ba_id' => $sponsorData['ba_id'] ?? $sponsorId,
                    'member_id' => $sponsorData['member_id'] ?? null,
                    'full_name' => $sponsorData['name'] ?? null,
                    'fullname_masked' => $sponsorData['fullname_masked'] ?? null,
                    'plan' => $sponsorData['plan'] ?? null,
                ],
                'user' => $user->fresh(),
            ]);
        } catch (\Exception $e) {
            Log::error('[Step2-Sponsor] Error: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
            ], 500);
        }
    }

    /**
     * DISTRIBUTOR: Step 3 - Aadhaar Verification (OTP based)
     *
     * Flow:
     *   1. First call: send Aadhaar number  => returns reference_id
     *   2. Second call: send reference_id + OTP => marks Aadhaar as verified
     */
    // public function distributorStep3Aadhaar(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone'             => 'required|min:10|max:15',
    //             'encrypted_aadhaar' => 'required|string|size:12',
    //             'aadhaar_consent'   => 'required|in:0,1',
    //             'reference_id'      => 'nullable|string',
    //             'otp'               => 'nullable|digits:6',
    //         ]);

    //         if ($validator->fails()) {
    //             Log::warning('[Step3-Aadhaar] Validation failed', [
    //                 'errors' => $validator->errors()->toArray(),
    //                 'phone'  => $request->phone,
    //             ]);

    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors(),
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)->first();

    //         if (!$user) {
    //             Log::warning('[Step3-Aadhaar] User not found', ['phone' => $request->phone]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'User not found.',
    //             ], 422);
    //         }

    //         $aadhaarNumber = $request->encrypted_aadhaar;

    //         Log::info('[Step3-Aadhaar] Request started', [
    //             'user_id'        => $user->id,
    //             'phone'          => $request->phone,
    //             'aadhaar_masked' => substr($aadhaarNumber, 0, 4) . '********' . substr($aadhaarNumber, -2),
    //             'action'         => ($request->filled('reference_id') && $request->filled('otp'))
    //                 ? 'verify_otp'
    //                 : 'send_otp',
    //         ]);

    //         /*
    //     |--------------------------------------------------------------------------
    //     | CASE 1: verify OTP
    //     |--------------------------------------------------------------------------
    //     */
    //         if ($request->filled('reference_id') && $request->filled('otp')) {

    //             Log::info('[Step3-Aadhaar] Calling verifyAadhaarOtp', [
    //                 'user_id'      => $user->id,
    //                 'reference_id' => $request->reference_id,
    //                 'otp_masked'   => substr($request->otp, 0, 2) . '****',
    //             ]);

    //             $result = $this->kyc->verifyAadhaarOtp(
    //                 $request->reference_id,
    //                 $request->otp
    //             );

    //             Log::info('[Step3-Aadhaar] verifyAadhaarOtp raw response', [
    //                 'user_id' => $user->id,
    //                 'success' => $result['success'] ?? false,
    //                 'status'  => $result['status'] ?? null,
    //                 'data'    => $result['data'] ?? null,
    //             ]);

    //             if (!$result['success']) {
    //                 Log::error('[Step3-Aadhaar] OTP verify failed', [
    //                     'user_id' => $user->id,
    //                     'message' => $result['data']['message'] ?? null,
    //                     'data'    => $result['data'] ?? null,
    //                 ]);

    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => $result['data']['message'] ?? 'Aadhaar OTP verification failed.',
    //                     'errors'  => $result['data'] ?? null,
    //                 ], 422);
    //             }

    //             $aadhaarData = $result['data']['data'] ?? [];

    //             Log::info('[Step3-Aadhaar] Extracted aadhaarData', [
    //                 'user_id'       => $user->id,
    //                 'aadhaar_data'  => $aadhaarData,
    //                 'verified_name' => $aadhaarData['name'] ?? null,
    //             ]);

    //             // Save to DB
    //             $distributorProfile = DistributorProfile::updateOrCreate(
    //                 ['user_id' => $user->id],
    //                 [
    //                     'encrypted_aadhaar'   => encrypt($aadhaarNumber),
    //                     'aadhaar_consent'     => $request->aadhaar_consent,
    //                     'aadhaar_verified'    => 1,
    //                     'aadhaar_verified_at' => now(),
    //                     'kyc_status'          => 'pending',
    //                 ]
    //             );

    //             // $user->update([
    //             //     'registration_step' => max($user->registration_step ?? 0, 3),
    //             //     'aadhaar_last4'     => substr($aadhaarNumber, -4),
    //             // ]);

    //             $user->update([
    //                 'registration_step'    => max($user->registration_step ?? 0, 3),
    //                 'aadhaar_last4'        => substr($aadhaarNumber, -4),
    //                 'complete_aadhar_card' => $request->encrypted_aadhaar,
    //             ]);

    //             // Confirm what was saved
    //             $distributorProfile->refresh();
    //             $user->refresh();

    //             Log::info('[Step3-Aadhaar] Saved to DB', [
    //                 'user_id' => $user->id,
    //                 'distributor_profile' => [
    //                     'id'                  => $distributorProfile->id,
    //                     'aadhaar_verified'    => $distributorProfile->aadhaar_verified,
    //                     'aadhaar_verified_at' => $distributorProfile->aadhaar_verified_at,
    //                     'kyc_status'          => $distributorProfile->kyc_status,
    //                 ],
    //                 'user' => [
    //                     'registration_step' => $user->registration_step,
    //                     'aadhaar_last4'     => $user->aadhaar_last4,
    //                 ],
    //             ]);

    //             return response()->json([
    //                 'status'           => true,
    //                 'message'          => 'Aadhaar verified successfully.',
    //                 'step'             => 3,
    //                 'next_step'        => 4,
    //                 'aadhaar_verified' => true,
    //                 'aadhaar_last4'    => '****' . substr($aadhaarNumber, -4),
    //                 'verified_name'    => $aadhaarData['name'] ?? null,
    //             ]);
    //         }

    //         /*
    //     |--------------------------------------------------------------------------
    //     | CASE 2: send OTP
    //     |--------------------------------------------------------------------------
    //     */
    //         Log::info('[Step3-Aadhaar] Calling sendAadhaarOtp', [
    //             'user_id' => $user->id,
    //         ]);

    //         $result = $this->kyc->sendAadhaarOtp($aadhaarNumber);

    //         Log::info('[Step3-Aadhaar] sendAadhaarOtp raw response', [
    //             'user_id' => $user->id,
    //             'success' => $result['success'] ?? false,
    //             'status'  => $result['status'] ?? null,
    //             'data'    => $result['data'] ?? null,
    //         ]);

    //         if (!$result['success']) {
    //             Log::error('[Step3-Aadhaar] OTP send failed', [
    //                 'user_id' => $user->id,
    //                 'message' => $result['data']['message'] ?? null,
    //                 'data'    => $result['data'] ?? null,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => $result['data']['message'] ?? 'Failed to send Aadhaar OTP.',
    //                 'errors'  => $result['data'] ?? null,
    //             ], 422);
    //         }

    //         $referenceId = $result['data']['data']['reference_id'] ?? null;

    //         Log::info('[Step3-Aadhaar] OTP sent, reference_id extracted', [
    //             'user_id'      => $user->id,
    //             'reference_id' => $referenceId,
    //         ]);

    //         DistributorProfile::updateOrCreate(
    //             ['user_id' => $user->id],
    //             [
    //                 'encrypted_aadhaar' => encrypt($aadhaarNumber),
    //                 'aadhaar_consent'   => $request->aadhaar_consent,
    //                 'kyc_status'        => 'pending',
    //             ]
    //         );

    //         Log::info('[Step3-Aadhaar] Profile staged for OTP verify', [
    //             'user_id' => $user->id,
    //         ]);

    //         return response()->json([
    //             'status'       => true,
    //             'message'      => 'Aadhaar OTP sent successfully. Please verify.',
    //             'step'         => 3,
    //             'reference_id' => $referenceId,
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('[Step3-Aadhaar] Exception', [
    //             'message' => $e->getMessage(),
    //             'line'    => $e->getLine(),
    //             'file'    => $e->getFile(),
    //             'trace'   => $e->getTraceAsString(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function distributorStep3Aadhaar(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'required|string|min:10|max:15',
    //             'action' => 'required|in:initiate,verify',
    //             'aadhaar_consent' => 'required_if:action,initiate|nullable|in:1',
    //             'session_id' => 'required_if:action,verify|nullable|uuid',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors(),
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)
    //             ->where('account_type', 'distributor')
    //             ->where('is_registered', 0)
    //             ->first();

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Distributor not found.',
    //             ], 422);
    //         }

    //         if (
    //             !$user->phone_verified ||
    //             !$user->email_verified_at
    //         ) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please verify your phone and email first.',
    //             ], 422);
    //         }

    //         if ((int) $user->registration_step < 2) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please complete previous registration steps.',
    //             ], 422);
    //         }

    //         $cacheKey = 'digilocker_aadhaar_session_' . $user->id;

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Prevent concurrent verification requests
    //         |--------------------------------------------------------------------------
    //         */

    //         $lock = Cache::lock(
    //             'digilocker_aadhaar_lock_' . $user->id,
    //             180
    //         );

    //         if (!$lock->get()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Verification is already in progress.',
    //             ], 429);
    //         }

    //         try {
    //             $user->refresh();

    //             if (
    //                 (int) $user->is_registered === 1 ||
    //                 $user->account_type !== 'distributor' ||
    //                 (string) $user->phone !== (string) $request->phone ||
    //                 !$user->phone_verified ||
    //                 !$user->email_verified_at ||
    //                 (int) $user->registration_step < 2
    //             ) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Registration session is no longer valid.',
    //                 ], 403);
    //             }

    //             $distributorProfile = DistributorProfile::where(
    //                 'user_id',
    //                 $user->id
    //             )->first();

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Already verified
    //             |--------------------------------------------------------------------------
    //             */

    //             if (
    //                 $distributorProfile &&
    //                 (int) $distributorProfile->aadhaar_verified === 1
    //             ) {
    //                 return response()->json([
    //                     'status' => true,
    //                     'message' => 'Aadhaar already verified.',
    //                     'step' => 3,
    //                     'next_step' => 4,
    //                     'aadhaar_verified' => true,
    //                     'aadhaar_last4' => $user->aadhaar_last4
    //                         ? '****' . $user->aadhaar_last4
    //                         : null,
    //                 ]);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | CASE 1: Initiate DigiLocker session
    //             |--------------------------------------------------------------------------
    //             */

    //             if ($request->action === 'initiate') {

    //                 $result = $this->kyc
    //                     ->initiateDigiLockerSession();

    //                 if (!($result['success'] ?? false)) {
    //                     return response()->json([
    //                         'status' => false,
    //                         'message' => $result['message']
    //                             ?? 'Unable to initiate DigiLocker session.',
    //                     ], 422);
    //                 }

    //                 $sessionId = data_get(
    //                     $result,
    //                     'data.data.session_id'
    //                 );

    //                 $authorizationUrl = data_get(
    //                     $result,
    //                     'data.data.authorization_url'
    //                 );

    //                 if (
    //                     empty($sessionId) ||
    //                     empty($authorizationUrl)
    //                 ) {
    //                     return response()->json([
    //                         'status' => false,
    //                         'message' => 'Invalid DigiLocker session response.',
    //                     ], 502);
    //                 }

    //                 /*
    //                 |--------------------------------------------------------------------------
    //                 | Bind DigiLocker session to registration user
    //                 |--------------------------------------------------------------------------
    //                 */

    //                 Cache::put(
    //                     $cacheKey,
    //                     [
    //                         'session_id' => $sessionId,
    //                         'user_id' => $user->id,
    //                         'aadhaar_consent' => 1,
    //                         'created_at' => now()->timestamp,
    //                     ],
    //                     now()->addHour()
    //                 );

    //                 Log::info('[Step3-DigiLocker] Session initiated', [
    //                     'user_id' => $user->id,
    //                 ]);

    //                 return response()->json([
    //                     'status' => true,
    //                     'message' => 'DigiLocker session initiated successfully.',
    //                     'step' => 3,
    //                     'aadhaar_verified' => false,
    //                     'session_id' => $sessionId,
    //                     'authorization_url' => $authorizationUrl,
    //                 ]);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | CASE 2: Verify DigiLocker session
    //             |--------------------------------------------------------------------------
    //             */

    //             $sessionId = $request->session_id;

    //             $cachedSession = Cache::get($cacheKey);

    //             if (
    //                 !is_array($cachedSession) ||
    //                 (string) ($cachedSession['user_id'] ?? '')
    //                 !== (string) $user->id ||
    //                 !hash_equals(
    //                     (string) ($cachedSession['session_id'] ?? ''),
    //                     $sessionId
    //                 )
    //             ) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Invalid or expired DigiLocker session. Please initiate again.',
    //                 ], 422);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Download Aadhaar XML
    //             |--------------------------------------------------------------------------
    //             | Service internally checks:
    //             | 1. Session status succeeded
    //             | 2. Aadhaar consent
    //             | 3. UIDAI issuer
    //             | 4. Trusted signed URL
    //             |--------------------------------------------------------------------------
    //             */

    //             $result = $this->kyc
    //                 ->downloadDigiLockerAadhaarXml($sessionId);

    //             if (!($result['success'] ?? false)) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => $result['message']
    //                         ?? 'Aadhaar verification is not completed.',
    //                     'session_status' => $result['session_status']
    //                         ?? null,
    //                     'aadhaar_verified' => false,
    //                 ], 422);
    //             }

    //             $xmlContent = $result['xml'] ?? null;

    //             if (
    //                 !is_string($xmlContent) ||
    //                 empty($xmlContent) ||
    //                 strlen($xmlContent) > 2 * 1024 * 1024 ||
    //                 preg_match('/<!DOCTYPE|<!ENTITY/i', $xmlContent)
    //             ) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Invalid Aadhaar XML document.',
    //                 ], 422);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Parse Aadhaar XML securely
    //             |--------------------------------------------------------------------------
    //             */

    //             $previousXmlSetting = libxml_use_internal_errors(true);

    //             try {
    //                 $xml = simplexml_load_string(
    //                     $xmlContent,
    //                     \SimpleXMLElement::class,
    //                     LIBXML_NONET
    //                 );
    //             } finally {
    //                 libxml_clear_errors();

    //                 libxml_use_internal_errors(
    //                     $previousXmlSetting
    //                 );
    //             }

    //             if ($xml === false) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Unable to parse Aadhaar XML.',
    //                 ], 422);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Extract UIDAI Aadhaar identity details
    //             |--------------------------------------------------------------------------
    //             | Supports the expected UIDAI XML structures:
    //             | CertificateData/KycRes/UidData/Poi
    //             | OfflinePaperlessKyc/UidData/Poi
    //             |--------------------------------------------------------------------------
    //             */

    //             $uidNodes = $xml->xpath(
    //                 '//*[local-name()="UidData"]'
    //             );

    //             $poiNodes = $xml->xpath(
    //                 '//*[local-name()="UidData"]/*[local-name()="Poi"]'
    //             );

    //             if (
    //                 count($uidNodes ?: []) !== 1 ||
    //                 count($poiNodes ?: []) !== 1
    //             ) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Unsupported Aadhaar XML structure. Please contact support.',
    //                 ], 422);
    //             }

    //             $uidNode = $uidNodes[0];
    //             $poiNode = $poiNodes[0];

    //             $verifiedName = trim(
    //                 (string) ($poiNode['name'] ?? '')
    //             );

    //             $verifiedDob = trim(
    //                 (string) ($poiNode['dob'] ?? '')
    //             );

    //             $aadhaarValue = trim(
    //                 (string) ($uidNode['uid'] ?? '')
    //             );

    //             if (
    //                 empty($verifiedName) ||
    //                 empty($verifiedDob) ||
    //                 empty($aadhaarValue)
    //             ) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Required Aadhaar identity details are missing.',
    //                 ], 422);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Validate name against registration details
    //             |--------------------------------------------------------------------------
    //             */

    //             $normalizeName = static function ($name) {
    //                 $name = preg_replace(
    //                     '/\s+/u',
    //                     ' ',
    //                     trim((string) $name)
    //                 );

    //                 return mb_strtolower($name, 'UTF-8');
    //             };

    //             if (
    //                 $normalizeName($verifiedName) !==
    //                 $normalizeName($user->full_name)
    //             ) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Name does not match Aadhaar records. Please check your personal details.',
    //                     'aadhaar_verified' => false,
    //                 ], 422);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Validate date of birth
    //             |--------------------------------------------------------------------------
    //             */

    //             $aadhaarDob = null;

    //             foreach (
    //                 [
    //                     'd-m-Y',
    //                     'd/m/Y',
    //                     'Y-m-d',
    //                 ] as $format
    //             ) {
    //                 try {
    //                     $parsedDob = Carbon::createFromFormat(
    //                         '!' . $format,
    //                         $verifiedDob
    //                     );

    //                     if (
    //                         $parsedDob &&
    //                         $parsedDob->format($format) === $verifiedDob
    //                     ) {
    //                         $aadhaarDob = $parsedDob->format('Y-m-d');
    //                         break;
    //                     }
    //                 } catch (\Throwable $e) {
    //                     // Try the next supported date format.
    //                 }
    //             }

    //             if (
    //                 !$aadhaarDob ||
    //                 empty($user->date_of_birth) ||
    //                 $aadhaarDob !== Carbon::parse(
    //                     $user->date_of_birth
    //                 )->format('Y-m-d')
    //             ) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Date of birth does not match Aadhaar records.',
    //                     'aadhaar_verified' => false,
    //                 ], 422);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Extract Aadhaar last four digits
    //             |--------------------------------------------------------------------------
    //             */

    //             $aadhaarValue = preg_replace(
    //                 '/[\s-]+/',
    //                 '',
    //                 $aadhaarValue
    //             );

    //             if (!preg_match(
    //                 '/^(?:[0-9]{12}|[xX*]{8}[0-9]{4})$/',
    //                 $aadhaarValue
    //             )) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Invalid Aadhaar identifier in document.',
    //                 ], 422);
    //             }

    //             $aadhaarLast4 = substr($aadhaarValue, -4);

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Document authenticity validation gate
    //             |--------------------------------------------------------------------------
    //             | Do not mark Aadhaar verified until the UIDAI document
    //             | authenticity has been validated.
    //             |--------------------------------------------------------------------------
    //             */

    //             if (!method_exists(
    //                 $this->kyc,
    //                 'validateAadhaarXmlSignature'
    //             )) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Aadhaar document received. Document authenticity validation is pending.',
    //                     'aadhaar_verified' => false,
    //                 ], 503);
    //             }

    //             if (
    //                 $this->kyc->validateAadhaarXmlSignature(
    //                     $xmlContent
    //                 ) !== true
    //             ) {
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Aadhaar document authenticity validation failed.',
    //                     'aadhaar_verified' => false,
    //                 ], 422);
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Save verified Aadhaar details
    //             |--------------------------------------------------------------------------
    //             */

    //             DB::transaction(function () use (
    //                 $user,
    //                 $aadhaarLast4,
    //                 $request
    //             ) {
    //                 $lockedUser = User::whereKey($user->id)
    //                     ->lockForUpdate()
    //                     ->firstOrFail();

    //                 if (
    //                     (int) $lockedUser->is_registered === 1 ||
    //                     $lockedUser->account_type !== 'distributor' ||
    //                     (string) $lockedUser->phone !== (string) $request->phone ||
    //                     !$lockedUser->phone_verified ||
    //                     !$lockedUser->email_verified_at ||
    //                     (int) $lockedUser->registration_step < 2 ||
    //                     $lockedUser->full_name !== $user->full_name ||
    //                     (string) $lockedUser->date_of_birth
    //                     !== (string) $user->date_of_birth
    //                 ) {
    //                     throw new \RuntimeException(
    //                         'Registration details changed during verification.'
    //                     );
    //                 }

    //                 DistributorProfile::updateOrCreate(
    //                     ['user_id' => $lockedUser->id],
    //                     [
    //                         'encrypted_aadhaar' => encrypt(
    //                             'XXXXXXXX' . $aadhaarLast4
    //                         ),
    //                         'aadhaar_consent' => 1,
    //                         'aadhaar_verified' => 1,
    //                         'aadhaar_verified_at' => now(),
    //                         'kyc_status' => 'pending',
    //                     ]
    //                 );

    //                 $lockedUser->update([
    //                     'registration_step' => max(
    //                         (int) $lockedUser->registration_step,
    //                         3
    //                     ),
    //                     'aadhaar_last4' => $aadhaarLast4,
    //                 ]);
    //             });

    //             Cache::forget($cacheKey);

    //             Log::info('[Step3-DigiLocker] Aadhaar verified', [
    //                 'user_id' => $user->id,
    //             ]);

    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'Aadhaar verified successfully.',
    //                 'step' => 3,
    //                 'next_step' => 4,
    //                 'aadhaar_verified' => true,
    //                 'aadhaar_last4' => '****' . $aadhaarLast4,
    //                 'verified_name' => $verifiedName,
    //             ]);
    //         } finally {
    //             $lock->release();
    //         }
    //     } catch (\Throwable $e) {
    //         Log::error('[Step3-DigiLocker] Verification failed', [
    //             'exception' => get_class($e),
    //             'line' => $e->getLine(),
    //         ]);

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Something went wrong during Aadhaar verification. Please try again.',
    //         ], 500);
    //     }
    // }

    //    public function distributorStep3Aadhaar(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone'             => 'required|min:10|max:15',
    //             'encrypted_aadhaar' => 'required|digits:12',
    //             'aadhaar_consent'   => 'required|in:1',
    //             'reference_id'      => 'nullable|string',
    //             'otp'               => 'nullable|digits:6',
    //         ]);

    //         if ($validator->fails()) {
    //             Log::warning('[Step3-Aadhaar] Validation failed', [
    //                 'errors' => $validator->errors()->toArray(),
    //                 'phone'  => $request->phone,
    //             ]);

    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors(),
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)->first();

    //         if (!$user) {
    //             Log::warning('[Step3-Aadhaar] User not found', ['phone' => $request->phone]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'User not found.',
    //             ], 422);
    //         }

    //         if ($user->is_registered || $user->account_type !== 'distributor') {
    //             return response()->json(['status' => false, 'message' => 'Invalid registration request.'], 422);
    //         }


    //         if ($user->registration_step < 2) {
    //             return response()->json(['status' => false, 'message' => 'Invalid registration step.'], 422);
    //         }

    //         $aadhaarNumber = $request->encrypted_aadhaar;

    //         DB::transaction(function () use ($user, $request, $aadhaarNumber) {
    //             DistributorProfile::updateOrCreate(
    //                 ['user_id' => $user->id],
    //                 [
    //                     'encrypted_aadhaar' => encrypt($aadhaarNumber),
    //                     'aadhaar_consent' => $request->aadhaar_consent,
    //                     'aadhaar_verified' => 0,
    //                     'aadhaar_verified_at' => null,
    //                     'kyc_status' => 'pending',
    //                 ]
    //             );
    //             $user->update([
    //                 'registration_step' => max($user->registration_step ?? 0, 3),
    //                 'aadhaar_last4' => substr($aadhaarNumber, -4),
    //             ]);
    //         });

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Aadhaar details saved successfully.',
    //             'step' => 3,
    //             'next_step' => 4,
    //             'aadhaar_verified' => false,
    //             'aadhaar_submitted' => true,
    //             'otp_required' => false,
    //             'aadhaar_last4' => '****' . substr($aadhaarNumber, -4),
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('[Step3-Aadhaar] Save failed', ['exception_type' => get_class($e)]);
    //         return response()->json(['status' => false, 'message' => 'Unable to save Aadhaar details.'], 500);
    //     }
    // }

    public function distributorStep3Aadhaar(Request $request)
{
    $documentPath = null;

    try {
        $validator = Validator::make($request->all(), [
            'phone'             => 'required|min:10|max:15',
            'encrypted_aadhaar' => 'required|digits:12',
            'aadhaar_consent'   => 'required|in:1',
            'reference_id'      => 'nullable|string',
            'otp'               => 'nullable|digits:6',
            'adhar_doc'         => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:10240',
        ]);

        if ($validator->fails()) {
            Log::warning('[Step3-Aadhaar] Validation failed', [
                'errors' => $validator->errors()->toArray(),
                'phone'  => $request->phone,
            ]);

            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::where('phone', $request->phone)->first();

        if (!$user) {
            return response()->json([
                'status'  => false,
                'message' => 'User not found.',
            ], 422);
        }

        if ($user->is_registered || $user->account_type !== 'distributor') {
            return response()->json([
                'status'  => false,
                'message' => 'Invalid registration request.',
            ], 422);
        }

        if ($user->registration_step < 2) {
            return response()->json([
                'status'  => false,
                'message' => 'Invalid registration step.',
            ], 422);
        }

        $aadhaarNumber = $request->encrypted_aadhaar;

        /*
        |--------------------------------------------------------------------------
        | Upload Aadhaar Document
        |--------------------------------------------------------------------------
        */

        if ($request->hasFile('adhar_doc')) {
            $documentPath = $request->file('adhar_doc')
                ->store('aadhaar_documents', 'local');

            if (!$documentPath) {
                throw new \RuntimeException('Document upload failed.');
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Save Aadhaar Details Without Third-Party Verification
        |--------------------------------------------------------------------------
        */

        DB::transaction(function () use (
            $user,
            $request,
            $aadhaarNumber,
            $documentPath
        ) {
            DistributorProfile::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'encrypted_aadhaar'   => encrypt($aadhaarNumber),
                    'aadhaar_consent'     => $request->aadhaar_consent,
                    'aadhaar_verified'    => 0,
                    'aadhaar_verified_at' => null,
                    'kyc_status'          => 'pending',
                ]
            );

            $userData = [
                'registration_step' => max(
                    $user->registration_step ?? 0,
                    3
                ),
                'aadhaar_last4' => substr($aadhaarNumber, -4),
            ];

            // Update document only when a new file is uploaded
            if ($documentPath !== null) {
                $userData['adhar_doc'] = $documentPath;
            }

            $user->update($userData);
        });

        return response()->json([
            'status'             => true,
            'message'            => 'Aadhaar details saved successfully.',
            'step'               => 3,
            'next_step'          => 4,
            'aadhaar_verified'   => false,
            'aadhaar_submitted'  => true,
            'otp_required'       => false,
            'aadhaar_last4'      => '****' . substr($aadhaarNumber, -4),
            'adhar_doc_uploaded' => !empty($user->adhar_doc),
        ]);

    } catch (\Exception $e) {

        // Remove uploaded file if database operation fails
        if ($documentPath) {
            Storage::disk('local')->delete($documentPath);
        }

        Log::error('[Step3-Aadhaar] Save failed', [
            'exception_type' => get_class($e),
        ]);

        return response()->json([
            'status'  => false,
            'message' => 'Unable to save Aadhaar details.',
        ], 500);
    }
}


    /**
     * DISTRIBUTOR: Step 4 - PAN Verification
     *
     * Uses KycVerificationService to verify PAN details (name + DOB).
     * Note: Aadhaar-PAN link check is NOT performed here because Aadhaar
     * is already verified via OTP in Step 3.
     */
    // public function distributorStep4Pan(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone'           => 'required|min:10|max:15',
    //             'encrypted_pan'   => 'required|string|size:10',
    //             'name_as_per_pan' => 'required|string|max:255',
    //             'date_of_birth'   => 'required|date_format:d/m/Y',
    //         ]);

    //         if ($validator->fails()) {
    //             Log::warning('[Step4-PAN] Validation failed', [
    //                 'errors' => $validator->errors()->toArray(),
    //                 'phone'  => $request->phone,
    //             ]);

    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors(),
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)->first();

    //         if (!$user) {
    //             Log::warning('[Step4-PAN] User not found', ['phone' => $request->phone]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'User not found.',
    //             ], 422);
    //         }

    //         $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();

    //         if (!$distributorProfile || !$distributorProfile->aadhaar_verified) {
    //             Log::warning('[Step4-PAN] Aadhaar not verified', [
    //                 'user_id'          => $user->id,
    //                 'profile_exists'   => (bool) $distributorProfile,
    //                 'aadhaar_verified' => $distributorProfile->aadhaar_verified ?? null,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Please complete Aadhaar verification first.',
    //             ], 422);
    //         }

    //         $pan = strtoupper($request->encrypted_pan);

    //         Log::info('[Step4-PAN] Request started', [
    //             'user_id'    => $user->id,
    //             'pan_masked' => substr($pan, 0, 3) . '****' . substr($pan, -3),
    //             'name'       => $request->name_as_per_pan,
    //             'dob'        => $request->date_of_birth,
    //         ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | PAN verify
    //         |--------------------------------------------------------------------------
    //         */
    //         Log::info('[Step4-PAN] Calling verifyPan', ['user_id' => $user->id]);

    //         $panResult = $this->kyc->verifyPan(
    //             $pan,
    //             $request->name_as_per_pan,
    //             $request->date_of_birth
    //         );

    //         Log::info('[Step4-PAN] verifyPan raw response', [
    //             'user_id' => $user->id,
    //             'success' => $panResult['success'] ?? false,
    //             'status'  => $panResult['status'] ?? null,
    //             'data'    => $panResult['data'] ?? null,
    //         ]);

    //         if (!$panResult['success']) {
    //             Log::error('[Step4-PAN] PAN verify failed', [
    //                 'user_id' => $user->id,
    //                 'message' => $panResult['data']['message'] ?? null,
    //                 'data'    => $panResult['data'] ?? null,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => $panResult['data']['message'] ?? 'PAN verification failed.',
    //                 'errors'  => $panResult['data'] ?? null,
    //             ], 422);
    //         }

    //         $panData = $panResult['data']['data'] ?? [];

    //         Log::info('[Step4-PAN] Extracted panData', [
    //             'user_id'    => $user->id,
    //             'pan_data'   => $panData,
    //             'pan_status' => $panData['status'] ?? null,
    //         ]);

    //         if (($panData['status'] ?? '') !== 'valid') {
    //             Log::warning('[Step4-PAN] Invalid PAN or name mismatch', [
    //                 'user_id'  => $user->id,
    //                 'response' => $panData,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Invalid PAN or name mismatch.',
    //                 'data'    => $panData,
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Save to DB
    //         |--------------------------------------------------------------------------
    //         */
    //         $distributorProfile->update([
    //             'encrypted_pan'   => encrypt($pan),
    //             'pan_verified'    => 1,
    //             'pan_verified_at' => now(),
    //             'kyc_status'      => 'pending',
    //         ]);

    //         $user->update([
    //             'registration_step' => max($user->registration_step ?? 0, 4),
    //             'pan_last4'         => substr($pan, -4),
    //             'complete_pan_card' => strtoupper($request->encrypted_pan),
    //         ]);

    //         $distributorProfile->refresh();
    //         $user->refresh();

    //         Log::info('[Step4-PAN] Saved to DB', [
    //             'user_id' => $user->id,
    //             'distributor_profile' => [
    //                 'pan_verified'    => $distributorProfile->pan_verified,
    //                 'pan_verified_at' => $distributorProfile->pan_verified_at,
    //                 'kyc_status'      => $distributorProfile->kyc_status,
    //             ],
    //             'user' => [
    //                 'registration_step' => $user->registration_step,
    //                 'pan_last4'         => $user->pan_last4,
    //             ],
    //         ]);

    //         return response()->json([
    //             'status'       => true,
    //             'message'      => 'PAN verified successfully.',
    //             'step'         => 4,
    //             'next_step'    => 5,
    //             'pan_verified' => true,
    //             'pan_last4'    => '****' . substr($pan, -4),
    //             'pan_name'     => $panData['name_as_per_pan'] ?? null,
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('[Step4-PAN] Exception', [
    //             'message' => $e->getMessage(),
    //             'line'    => $e->getLine(),
    //             'file'    => $e->getFile(),
    //             'trace'   => $e->getTraceAsString(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function distributorStep4Pan(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone'           => 'required|min:10|max:15',
    //             'encrypted_pan'   => ['required', 'string', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
    //             'name_as_per_pan' => 'required|string|max:255',
    //             'date_of_birth'   => 'required|date_format:d/m/Y',
    //         ]);

    //         if ($validator->fails()) {
    //             Log::warning('[Step4-PAN] Validation failed', [
    //                 'errors' => $validator->errors()->toArray(),
    //                 'phone'  => $request->phone,
    //             ]);

    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors(),
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)->first();

    //         if (!$user) {
    //             Log::warning('[Step4-PAN] User not found', ['phone' => $request->phone]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'User not found.',
    //             ], 422);
    //         }

    //         if ($user->is_registered || $user->account_type !== 'distributor') {
    //             return response()->json(['status' => false, 'message' => 'Invalid registration request.'], 422);
    //         }


    //         $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();

    //         if (!$distributorProfile || empty($distributorProfile->encrypted_aadhaar)) {
    //             Log::warning('[Step4-PAN] Aadhaar not verified', [
    //                 'user_id'          => $user->id,
    //                 'profile_exists'   => (bool) $distributorProfile,
    //                 'aadhaar_verified' => $distributorProfile->aadhaar_verified ?? null,
    //             ]);

    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Please submit Aadhaar details first.',
    //             ], 422);
    //         }

    //         $pan = strtoupper($request->encrypted_pan);

    //         $distributorProfile->update([
    //             'encrypted_pan'   => encrypt($pan),
    //             'pan_verified'    => 0,
    //             'pan_verified_at' => null,
    //             'kyc_status'      => 'pending',
    //         ]);

    //         $user->update([
    //             'registration_step' => max($user->registration_step ?? 0, 4),
    //             'pan_last4'         => substr($pan, -4),
    //         ]);

    //         $distributorProfile->refresh();
    //         $user->refresh();

    //         Log::info('[Step4-PAN] Saved to DB', [
    //             'user_id' => $user->id,
    //             'distributor_profile' => [
    //                 'pan_verified'    => $distributorProfile->pan_verified,
    //                 'pan_verified_at' => $distributorProfile->pan_verified_at,
    //                 'kyc_status'      => $distributorProfile->kyc_status,
    //             ],
    //             'user' => [
    //                 'registration_step' => $user->registration_step,
    //                 'pan_last4'         => $user->pan_last4,
    //             ],
    //         ]);

    //         return response()->json([
    //             'status'       => true,
    //             'message'      => 'PAN details saved successfully.',
    //             'step'         => 4,
    //             'next_step'    => 5,
    //             'pan_verified' => false,
    //             'pan_submitted' => true,
    //             'pan_last4'    => '****' . substr($pan, -4),
    //             'pan_name'     => $request->name_as_per_pan,
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('[Step4-PAN] Exception', [
    //             'message' => $e->getMessage(),
    //             'line'    => $e->getLine(),
    //             'file'    => $e->getFile(),
    //             'trace'   => $e->getTraceAsString(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function distributorStep4Pan(Request $request)
{
    $documentPath = null;

    try {
        $validator = Validator::make($request->all(), [
            'phone'           => 'required|min:10|max:15',
            'encrypted_pan'   => [
                'required',
                'string',
                'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'
            ],
            'name_as_per_pan' => 'required|string|max:255',
            'date_of_birth'   => 'required|date_format:d/m/Y',
            'pan_doc'         => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:10240',
        ]);

        if ($validator->fails()) {
            Log::warning('[Step4-PAN] Validation failed', [
                'errors' => $validator->errors()->toArray(),
                'phone'  => $request->phone,
            ]);

            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::where('phone', $request->phone)->first();

        if (!$user) {
            Log::warning('[Step4-PAN] User not found', [
                'phone' => $request->phone
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'User not found.',
            ], 422);
        }

        if ($user->is_registered || $user->account_type !== 'distributor') {
            return response()->json([
                'status'  => false,
                'message' => 'Invalid registration request.',
            ], 422);
        }

        $distributorProfile = DistributorProfile::where(
            'user_id',
            $user->id
        )->first();

        if (
            !$distributorProfile ||
            empty($distributorProfile->encrypted_aadhaar)
        ) {
            Log::warning('[Step4-PAN] Aadhaar details not submitted', [
                'user_id'        => $user->id,
                'profile_exists' => (bool) $distributorProfile,
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Please submit Aadhaar details first.',
            ], 422);
        }

        $pan = strtoupper($request->encrypted_pan);

        /*
        |--------------------------------------------------------------------------
        | Upload PAN Document
        |--------------------------------------------------------------------------
        */

        if ($request->hasFile('pan_doc')) {

            $documentPath = $request->file('pan_doc')
                ->store('pan_documents', 'local');

            if (!$documentPath) {
                throw new \RuntimeException(
                    'PAN document upload failed.'
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Save PAN Details Without Third-Party Verification
        |--------------------------------------------------------------------------
        */

        DB::transaction(function () use (
            $user,
            $distributorProfile,
            $pan,
            $documentPath
        ) {
            $distributorProfile->update([
                'encrypted_pan'   => encrypt($pan),
                'pan_verified'    => 0,
                'pan_verified_at' => null,
                'kyc_status'      => 'pending',
            ]);

            $userData = [
                'registration_step' => max(
                    $user->registration_step ?? 0,
                    4
                ),
                'pan_last4' => substr($pan, -4),
            ];

            // Update document only if a new file is uploaded
            if ($documentPath !== null) {
                $userData['pan_doc'] = $documentPath;
            }

            $user->update($userData);
        });

    } catch (\Exception $e) {

        // Delete newly uploaded document if saving fails
        if ($documentPath) {
            Storage::disk('local')->delete($documentPath);
        }

        Log::error('[Step4-PAN] Exception', [
            'exception_type' => get_class($e),
            'line'           => $e->getLine(),
            'file'           => $e->getFile(),
        ]);

        return response()->json([
            'status'  => false,
            'message' => 'Unable to save PAN details.',
        ], 500);
    }

    Log::info('[Step4-PAN] Saved to DB', [
        'user_id'           => $user->id,
        'registration_step' => $user->registration_step,
        'pan_verified'      => false,
        'kyc_status'        => 'pending',
        'pan_doc_uploaded'  => !empty($user->pan_doc),
    ]);

    return response()->json([
        'status'           => true,
        'message'          => 'PAN details saved successfully.',
        'step'             => 4,
        'next_step'        => 5,
        'pan_verified'     => false,
        'pan_submitted'    => true,
        'pan_last4'        => '****' . substr($pan, -4),
        'pan_name'         => $request->name_as_per_pan,
        'pan_doc_uploaded' => !empty($user->pan_doc),
    ]);
}

    /**
     * DISTRIBUTOR: Step 5 - Bank Account Details
     */

    // public function distributorStep5Bank(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'required|min:10|max:15',
    //             'bank_holder_name' => 'required|string|max:255',
    //             'bank_name' => 'required|string|max:255',
    //             'title' => 'required|string|max:255',
    //             'type_of_entity' => 'required|string|max:255',
    //             'branch_name' => 'required|string|max:255',
    //             'gst_in' => 'nullable|string|max:15',
    //             'company_name' => 'nullable|string|required_with:gst_in',
    //             'encrypted_bank_account' => 'required|string|max:50',
    //             'confirm_account_number' => 'required|string|max:50',
    //             'bank_ifsc' => 'required|string|max:20',
    //             'account_type' => 'required|in:current,savings',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         // Check if account numbers match
    //         if ($request->encrypted_bank_account !== $request->confirm_account_number) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Account numbers do not match.'
    //             ], 422);
    //         }

    //         $user = User::where('phone', $request->phone)->first();

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'User not found.'
    //             ], 422);
    //         }

    //         // Check if step 4 is completed
    //         if ($user->registration_step < 4) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please complete step 4 (PAN) first.'
    //             ], 422);
    //         }

    //         // Check if PAN is verified
    //         $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();
    //         if (!$distributorProfile || !$distributorProfile->pan_verified) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please complete PAN verification first.'
    //             ], 422);
    //         }

    //         // ============ Bank Verification via Penny Less ============
    //         Log::info('[Step5-Bank] Calling Penny Less verification', [
    //             'user_id' => $user->id,
    //             'ifsc'    => $request->bank_ifsc,
    //             'account' => substr($request->encrypted_bank_account, -4),
    //         ]);

    //         $bankVerified     = false;
    //         $nameAtBank       = null;
    //         $verificationNote = null;

    //         try {
    //             $bankResult = $this->kyc->verifyBankAccountPennyLess(
    //                 $request->bank_ifsc,
    //                 $request->encrypted_bank_account
    //             );

    //             Log::info('[Step5-Bank] Penny Less raw response', [
    //                 'user_id' => $user->id,
    //                 'success' => $bankResult['success'] ?? false,
    //                 'status'  => $bankResult['status'] ?? null,
    //                 'data'    => $bankResult['data'] ?? null,
    //             ]);

    //             if ($bankResult['success']) {
    //                 $bankData      = $bankResult['data']['data'] ?? [];
    //                 $accountExists = $bankData['account_exists'] ?? null;

    //                 if ($accountExists === true || $accountExists === null) {
    //                     // API ne success diya aur account exists
    //                     $bankVerified = true;
    //                     $nameAtBank   = $bankData['name_at_bank'] ?? null;
    //                 } else {
    //                     // API ne success diya lekin account_exists = false
    //                     $verificationNote = 'API returned account_exists = false';

    //                     Log::warning('[Step5-Bank] Account does not exist per API', [
    //                         'user_id' => $user->id,
    //                         'data'    => $bankData,
    //                     ]);
    //                 }
    //             } else {
    //                 // API call fail (403, 404, timeout, etc.)
    //                 $verificationNote = $bankResult['data']['message']
    //                     ?? $bankResult['data']['error']['message']
    //                     ?? 'Bank API verification failed';

    //                 Log::warning('[Step5-Bank] Penny Less API failed, saving with pending verification', [
    //                     'user_id' => $user->id,
    //                     'status'  => $bankResult['status'] ?? null,
    //                     'note'    => $verificationNote,
    //                     'data'    => $bankResult['data'] ?? null,
    //                 ]);
    //             }
    //         } catch (\Throwable $e) {
    //             // Koi bhi exception aaye toh bhi block nahi karenge
    //             $verificationNote = 'Exception: ' . $e->getMessage();

    //             Log::error('[Step5-Bank] Penny Less threw exception, saving with pending verification', [
    //                 'user_id' => $user->id,
    //                 'error'   => $e->getMessage(),
    //             ]);
    //         }

    //         // ============ Save Bank Details (Always) ============
    //         $distributorProfile->update([
    //             'encrypted_bank_account' => encrypt($request->encrypted_bank_account),
    //             'complete_bank_account' => $request->encrypted_bank_account,
    //             'bank_ifsc'              => $request->bank_ifsc,
    //             'title'                  => $request->title,
    //             'type_of_entity'         => $request->type_of_entity,
    //             'bank_holder_name'       => $request->bank_holder_name,
    //             'gst_in'                 => $request->gst_in ?? 'URP',
    //             'company_name'           => $request->company_name,
    //             'bank_name'              => $request->bank_name,
    //             'branch_name'            => $request->branch_name,
    //             'account_type'           => $request->account_type,
    //             'bank_verified'          => $bankVerified ? 1 : 0,
    //         ]);

    //         $user->update([
    //             'registration_step' => max($user->registration_step ?? 0, 5),
    //             'account_last4'     => substr($request->encrypted_bank_account, -4),
    //         ]);

    //         Log::info('[Step5-Bank] Bank details saved', [
    //             'user_id'           => $user->id,
    //             'ifsc'              => $request->bank_ifsc,
    //             'last4'             => substr($request->encrypted_bank_account, -4),
    //             'bank_verified'     => $bankVerified,
    //             'verification_note' => $verificationNote,
    //         ]);

    //         // ============ Response ============
    //         $message = $bankVerified
    //             ? 'Bank details verified and saved successfully'
    //             : 'Bank details saved successfully. Verification will be completed shortly.';

    //         return response()->json([
    //             'status'            => true,
    //             'message'           => $message,
    //             'step'              => 5,
    //             'next_step'         => 6,
    //             'bank_verified'     => $bankVerified,
    //             'verification_note' => $verificationNote,
    //             'bank_details'      => [
    //                 'bank_name'        => $request->bank_name,
    //                 'title'            => $request->title,
    //                 'bank_holder_name' => $request->bank_holder_name,
    //                 'account_last4'    => '****' . substr($request->encrypted_bank_account, -4),
    //                 'bank_ifsc'        => $request->bank_ifsc,
    //                 'verified_name'    => $nameAtBank,
    //             ],
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Distributor step 5 bank error: ' . $e->getMessage(), [
    //             'line' => $e->getLine(),
    //             'file' => $e->getFile(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function distributorStep5Bank(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15',
                'bank_holder_name' => 'required|string|max:255',
                'bank_name' => 'required|string|max:255',
                'title' => 'required|string|max:255',
                'type_of_entity' => 'required|string|max:255',
                'branch_name' => 'required|string|max:255',
                'gst_in' => 'nullable|string|max:15',
                'company_name' => 'nullable|string|required_with:gst_in',
                'encrypted_bank_account' => 'required|string|max:50',
                'confirm_account_number' => 'required|string|max:50',
                'bank_ifsc' => 'required|string|max:20',
                'account_type' => 'required|in:current,savings',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            // Check if account numbers match
            if ($request->encrypted_bank_account !== $request->confirm_account_number) {
                return response()->json([
                    'status' => false,
                    'message' => 'Account numbers do not match.'
                ], 422);
            }

            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found.'
                ], 422);
            }

            if ($user->is_registered || $user->account_type !== 'distributor') {
                return response()->json(['status' => false, 'message' => 'Invalid registration request.'], 422);
            }


            // Check if step 4 is completed
            if ($user->registration_step < 4) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please complete step 4 (PAN) first.'
                ], 422);
            }

            // Check if PAN is verified
            $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();
            if (!$distributorProfile || empty($distributorProfile->encrypted_pan)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please submit PAN details first.'
                ], 422);
            }

            $bankVerified = false;
            $nameAtBank = null;
            $verificationNote = 'Pending manual verification.';

            // ============ Save Bank Details (Always) ============
            $distributorProfile->update([
                'encrypted_bank_account' => encrypt($request->encrypted_bank_account),
                'bank_ifsc'              => $request->bank_ifsc,
                'title'                  => $request->title,
                'type_of_entity'         => $request->type_of_entity,
                'bank_holder_name'       => $request->bank_holder_name,
                'gst_in'                 => $request->gst_in ?? 'URP',
                'company_name'           => $request->company_name,
                'bank_name'              => $request->bank_name,
                'branch_name'            => $request->branch_name,
                'account_type'           => $request->account_type,
                'bank_verified'          => 0,
                'kyc_status' => 'pending',
            ]);

            $user->update([
                'registration_step' => max($user->registration_step ?? 0, 5),
                'account_last4'     => substr($request->encrypted_bank_account, -4),
            ]);

            Log::info('[Step5-Bank] Bank details saved', [
                'user_id'           => $user->id,
                'ifsc'              => $request->bank_ifsc,
                'last4'             => substr($request->encrypted_bank_account, -4),
                'bank_verified'     => $bankVerified,
                'verification_note' => $verificationNote,
            ]);

            // ============ Response ============
            $message = $bankVerified
                ? 'Bank details verified and saved successfully'
                : 'Bank details saved successfully. Verification will be completed shortly.';

            return response()->json([
                'status'            => true,
                'message'           => $message,
                'step'              => 5,
                'next_step'         => 6,
                'bank_verified'     => $bankVerified,
                'verification_note' => $verificationNote,
                'bank_details'      => [
                    'bank_name'        => $request->bank_name,
                    'title'            => $request->title,
                    'bank_holder_name' => $request->bank_holder_name,
                    'account_last4'    => '****' . substr($request->encrypted_bank_account, -4),
                    'bank_ifsc'        => $request->bank_ifsc,
                    'verified_name'    => $nameAtBank,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Distributor step 5 bank error: ' . $e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * DISTRIBUTOR: Step 6 - Location Consent
     */
    public function distributorStep6Location(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15',
                'location_consent' => 'required|in:0,1',
                'latitude' => 'nullable|numeric',
                'longitude' => 'nullable|numeric',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found.'
                ], 422);
            }

            // Check if step 5 is completed
            if ($user->registration_step < 5) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please complete step 5 (Bank) first.'
                ], 422);
            }

            // Store location consent
            $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();
            if ($distributorProfile) {
                $distributorProfile->update([
                    'location_consent' => $request->location_consent,
                    'latitude' => $request->latitude,
                    'longitude' => $request->longitude,
                    'location_consent_at' => $request->location_consent == 1 ? now() : null
                ]);
            }

            $user->update([
                'registration_step' => max($user->registration_step ?? 0, 6),
                'location_consent_given' => $request->location_consent
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Location consent saved successfully',
                'step' => 6,
                'next_step' => 7,
                'location_consent' => $request->location_consent == 1
            ]);
        } catch (\Exception $e) {
            Log::error('Distributor step 6 location error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Case-insensitive, spelling-exact match against settings value.
     */
    private function matchesSettingText(string $input, string $expected): bool
    {
        // Normalize unicode if needed
        $input    = trim($input);
        $expected = trim($expected);

        // Case-insensitive compare (spelling must still match exactly)
        return mb_strtolower($input) === mb_strtolower($expected);
    }
    /**
     * DISTRIBUTOR: Step 7 - Review & Submit
     */
    // public function distributorStep7Submit(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'phone' => 'required|min:10',
    //             'accept_terms' => 'required|in:0,1',
    //             'accept_agreement' => 'required|in:0,1',
    //             'accept_code_of_conduct' => 'required|in:0,1',
    //             'accept_terms_text' => 'nullable|string',
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Match acceptance text with settings (case-insensitive, spelling exact)
    //         |--------------------------------------------------------------------------
    //         */
    //         // $termsText = DB::table('settings')->where('key', 'terms_conditions')->value('value');

    //         // if (empty($termsText)) {
    //         //     return response()->json([
    //         //         'status'  => false,
    //         //         'message' => 'Terms and conditions are not configured.',
    //         //     ], 422);
    //         // }

    //         // $submittedTerms = (string) $request->input('accept_terms_text', $request->input('terms_text', ''));

    //         // if (!$this->matchesSettingText($submittedTerms, $termsText)) {
    //         //     return response()->json([
    //         //         'status'  => false,
    //         //         'message' => 'Terms and conditions text does not match. Please read and accept the exact terms.',
    //         //         'errors'  => [
    //         //             'accept_terms_text' => ['The accepted terms text does not match the official terms.'],
    //         //         ],
    //         //     ], 422);
    //         // }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Check All Acceptances
    //         |--------------------------------------------------------------------------
    //         */
    //         if (
    //             $request->accept_terms != 1 ||
    //             $request->accept_agreement != 1 ||
    //             $request->accept_code_of_conduct != 1
    //         ) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please accept all terms and conditions.'
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Find User By Phone OR Email
    //         |--------------------------------------------------------------------------
    //         | Request will contain only `phone`.
    //         | Example:
    //         | phone = 9876543210
    //         | OR
    //         | phone = user@example.com
    //         |--------------------------------------------------------------------------
    //         */
    //         $user = User::where('phone', $request->phone)
    //             ->orWhere('email', $request->phone)
    //             ->first();

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'User not found.'
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Check Step 6 Completion
    //         |--------------------------------------------------------------------------
    //         */
    //         if (($user->registration_step ?? 0) < 6) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please complete step 6 (Location) first.'
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Check Distributor Profile
    //         |--------------------------------------------------------------------------
    //         */
    //         $distributorProfile = DistributorProfile::where(
    //             'user_id',
    //             $user->id
    //         )->first();

    //         if (!$distributorProfile) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please complete all previous steps.'
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Verify Phone & Email
    //         |--------------------------------------------------------------------------
    //         */
    //         if (!$user->phone_verified || !$user->email_verified_at) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Phone and email verification required.'
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Verify Aadhaar
    //         |--------------------------------------------------------------------------
    //         */
    //         if (!$distributorProfile->aadhaar_verified) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Aadhaar verification required.'
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Verify PAN
    //         |--------------------------------------------------------------------------
    //         */
    //         if (!$distributorProfile->pan_verified) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'PAN verification required.'
    //             ], 422);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Verify Bank Details
    //         |--------------------------------------------------------------------------
    //         */
    //         if (empty($distributorProfile->encrypted_bank_account)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Bank details required.'
    //             ], 422);
    //         }

    //         /* ============ SPONSOR CHECK ============ */
    //         if (empty($user->sponsor_id)) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Sponsor is required. Please go back to Step 2.',
    //             ], 422);
    //         }

    //         /* ============ IGNITE: Register Member ============ */
    //         if (empty($user->distributor_id)) {
    //             $partnerRef = 'IDK-' . $user->id . '-' . time();

    //             try {
    //                 if (
    //                     empty($user->preferred_placement_ba_id) ||
    //                     empty($user->placement_tracking_centre) ||
    //                     !in_array($user->placement_leg, ['left', 'right'], true)
    //                 ) {
    //                     return response()->json([
    //                         'status' => false,
    //                         'message' => 'Please complete placement details in Step 2.',
    //                     ], 422);
    //                 }

    //                 try {
    //                     $options = $this->getRegistrationPlacementOptions(
    //                         $user->sponsor_id,
    //                         $user->preferred_placement_ba_id
    //                     );
    //                 } catch (\Illuminate\Validation\ValidationException $e) {
    //                     return response()->json([
    //                         'status' => false,
    //                         'message' => $e->getMessage(),
    //                         'errors' => $e->errors(),
    //                     ], 422);
    //                 }

    //                 $selectedTc = collect($options['tracking_centres'])
    //                     ->firstWhere('value', $user->placement_tracking_centre);

    //                 $selectedSide = collect(
    //                     $selectedTc['placement_sides'] ?? []
    //                 )->firstWhere('value', $user->placement_leg);

    //                 if (
    //                     !$selectedTc ||
    //                     !$selectedSide ||
    //                     empty($selectedSide['placement_member_id'])
    //                 ) {
    //                     return response()->json([
    //                         'status' => false,
    //                         'message' => 'Selected placement is no longer available.',
    //                     ], 422);
    //                 }

    //                 // $igniteResponse = $this->ignite->registerMember(
    //                 //     partnerMemberRef: $partnerRef,
    //                 //     sponsorBaId: $user->sponsor_id,
    //                 //     fullname: $user->full_name,
    //                 //     placementParent: (int) $selectedSide['placement_member_id'],
    //                 //     side: (int) $selectedSide['side'],
    //                 // );
    //                 $sponsorBaId = preg_replace(
    //                     '/(?:-\d{3,})+$/',
    //                     '',
    //                     strtoupper(trim($user->sponsor_id))
    //                 );

    //                 $igniteResponse = $this->ignite->registerMember(
    //                     partnerMemberRef: $partnerRef,
    //                     sponsorBaId: $sponsorBaId,
    //                     fullname: $user->full_name,
    //                     placementParent: (int) $selectedSide['placement_member_id'],
    //                     side: (int) $selectedSide['side'],
    //                 );
    //             } catch (\Exception $e) {
    //                 Log::error('[Step7-Submit] Ignite call failed', [
    //                     'user_id' => $user->id,
    //                     'error'   => $e->getMessage(),
    //                 ]);

    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'Unable to register with Ignite right now. Please try again.',
    //                 ], 503);
    //             }

    //             // Handle duplicate
    //             if ($igniteResponse['code'] === ResultCode::ORDER_DUPLICATE->value) {
    //                 $igniteResponse = $this->ignite->getOrder($partnerRef);
    //             }

    //             if ($igniteResponse['code'] !== ResultCode::OK->value) {
    //                 Log::error('[Step7-Submit] Ignite error', [
    //                     'user_id' => $user->id,
    //                     'code'    => $igniteResponse['code'],
    //                     'msg'     => $igniteResponse['msg'],
    //                 ]);

    //                 return response()->json([
    //                     'status'  => false,
    //                     'message' => 'Ignite registration failed: ' . ($igniteResponse['msg'] ?? ''),
    //                     'code'    => $igniteResponse['code'],
    //                 ], 422);
    //             }

    //             $igniteData = $igniteResponse['data'];

    //             // Save BA ID
    //             $user->update([
    //                 'distributor_id' => $igniteData['ba_id'],
    //             ]);

    //             Log::info('[Step7-Submit] Ignite member registered', [
    //                 'user_id'   => $user->id,
    //                 'ba_id'     => $igniteData['ba_id'],
    //                 'member_id' => $igniteData['member_id'],
    //             ]);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Finalize Registration
    //         |--------------------------------------------------------------------------
    //         */
    //         $user->update([
    //             'is_registered' => 1,
    //             'distributor_status' => 'pending',
    //             'registration_step' => max(
    //                 $user->registration_step ?? 0,
    //                 7
    //             ),
    //             'registration_completed_at' => now(),

    //             // Clear OTPs
    //             'otp' => null,
    //             'otp_expires_at' => null,
    //             'email_otp' => null,
    //             'email_otp_expires_at' => null,

    //             // Acceptances
    //             'accept_terms' => $request->accept_terms,
    //             'accept_agreement' => $request->accept_agreement,
    //             'accept_code_of_conduct' => $request->accept_code_of_conduct,
    //         ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Update Distributor Profile
    //         |--------------------------------------------------------------------------
    //         */
    //         $distributorProfile->update([
    //             'registration_completed' => 1,
    //             'submitted_at' => now(),
    //             'terms_accepted_at' => now(),
    //             'kyc_status' => 'pending',
    //             'application_status' => 'submitted',
    //         ]);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Assign Distributor Role
    //         |--------------------------------------------------------------------------
    //         */
    //         $this->assignRoleToUser($user);

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Send Notification To Admin
    //         |--------------------------------------------------------------------------
    //         */
    //         $admin = DB::table('admins')->first();

    //         if ($admin) {
    //             DB::table('admin_notifications')->insert([
    //                 'admin_id' => $admin->id ?? 1,
    //                 'type' => 'new_distributor_registration',
    //                 'title' => 'New Distributor Registration',
    //                 'message' => "{$user->full_name} has completed distributor registration.",
    //                 'reference_type' => 'user',
    //                 'reference_id' => $user->id,
    //                 'priority' => 'high',

    //                 'extra_data' => json_encode([
    //                     'distributor_id' => $user->id,
    //                     'name' => $user->full_name,
    //                     'phone' => $user->phone,
    //                     'email' => $user->email,
    //                     'distributor_profile' => $distributorProfile,
    //                 ]),

    //                 'created_at' => now(),
    //                 'updated_at' => now(),
    //             ]);
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | User Notification Settings
    //         |--------------------------------------------------------------------------
    //         */
    //         UserNotificationSetting::updateOrCreate(
    //             [
    //                 'user_id' => $user->id
    //             ],
    //             [
    //                 'email_notifications' => true,
    //                 'order_updates' => true,
    //                 'payment_alerts' => true,
    //                 'promotional_emails' => true,
    //                 'security_alerts' => true,
    //             ]
    //         );

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Send User Notification
    //         |--------------------------------------------------------------------------
    //         */
    //         try {
    //             $this->notificationService->sendUserNotification(
    //                 $user,
    //                 'distributor_registration_completed',
    //                 [
    //                     'title' => 'Registration Submitted Successfully',

    //                     'message' =>
    //                     'Your distributor registration has been submitted successfully. ' .
    //                         'We will notify you once the KYC review is complete.',

    //                     'customer_name' =>
    //                     $user->full_name ??
    //                         $user->name ??
    //                         'Distributor',

    //                     'phone' => $user->phone,
    //                     'email' => $user->email,

    //                     'submitted_at' =>
    //                     now()->format('d M Y, h:i A'),

    //                     'url' =>
    //                     rtrim(
    //                         config(
    //                             'app.frontend_url',
    //                             config('app.url')
    //                         ),
    //                         '/'
    //                     ) . '/dashboard',
    //                 ],
    //                 ['database', 'mail']
    //             );
    //         } catch (\Throwable $e) {

    //             Log::error(
    //                 'Distributor registration notification failed',
    //                 [
    //                     'user_id' => $user->id,
    //                     'error' => $e->getMessage(),
    //                 ]
    //             );
    //         }

    //         /* =============================================
    //     | SEND REGISTRATION SUBMITTED SMS (AIRTEL)
    //     ============================================= */
    //         $phone = $user->phone;

    //         // if ($phone) {
    //         //     $message = "Hi {$user->full_name}! Your distributor registration has been "
    //         //         . "submitted successfully. We will notify you once KYC review is complete.";

    //         //     try {
    //         //         $this->airtelSmsService->sendWelcomeSms($phone, $user->full_name);
    //         //     } catch (\Throwable $e) {
    //         //         Log::error('Distributor registration SMS failed', [
    //         //             'user_id' => $user->id,
    //         //             'error'   => $e->getMessage(),
    //         //         ]);
    //         //     }
    //         // }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Clear Registration Token
    //         |--------------------------------------------------------------------------
    //         */
    //         Cache::forget(
    //             'registration_token_' . $request->phone
    //         );

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Success Response
    //         |--------------------------------------------------------------------------
    //         */
    //         return response()->json([
    //             'status' => true,
    //             'message' =>
    //             'Distributor registration submitted successfully. ' .
    //                 'Please wait for admin approval.',

    //             'user' => $user,

    //             'distributor_profile' => $distributorProfile,

    //             'registration_status' => 'pending_approval',
    //         ]);
    //     } catch (\Exception $e) {

    //         Log::error(
    //             'Distributor step 7 submit error: ' . $e->getMessage()
    //         );

    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

        public function distributorStep7Submit(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10',
                'accept_terms' => 'required|in:0,1',
                'accept_agreement' => 'required|in:0,1',
                'accept_code_of_conduct' => 'required|in:0,1',
                'accept_terms_text' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Match acceptance text with settings (case-insensitive, spelling exact)
            |--------------------------------------------------------------------------
            */
            // $termsText = DB::table('settings')->where('key', 'terms_conditions')->value('value');

            // if (empty($termsText)) {
            //     return response()->json([
            //         'status'  => false,
            //         'message' => 'Terms and conditions are not configured.',
            //     ], 422);
            // }

            // $submittedTerms = (string) $request->input('accept_terms_text', $request->input('terms_text', ''));

            // if (!$this->matchesSettingText($submittedTerms, $termsText)) {
            //     return response()->json([
            //         'status'  => false,
            //         'message' => 'Terms and conditions text does not match. Please read and accept the exact terms.',
            //         'errors'  => [
            //             'accept_terms_text' => ['The accepted terms text does not match the official terms.'],
            //         ],
            //     ], 422);
            // }

            /*
            |--------------------------------------------------------------------------
            | Check All Acceptances
            |--------------------------------------------------------------------------
            */
            if (
                $request->accept_terms != 1 ||
                $request->accept_agreement != 1 ||
                $request->accept_code_of_conduct != 1
            ) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please accept all terms and conditions.'
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Find User By Phone OR Email
            |--------------------------------------------------------------------------
            | Request will contain only `phone`.
            | Example:
            | phone = 9876543210
            | OR
            | phone = user@example.com
            |--------------------------------------------------------------------------
            */
            $user = User::where('phone', $request->phone)
                ->orWhere('email', $request->phone)
                ->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found.'
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Check Step 6 Completion
            |--------------------------------------------------------------------------
            */
            if (($user->registration_step ?? 0) < 6) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please complete step 6 (Location) first.'
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Check Distributor Profile
            |--------------------------------------------------------------------------
            */
            $distributorProfile = DistributorProfile::where(
                'user_id',
                $user->id
            )->first();

            if (!$distributorProfile) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please complete all previous steps.'
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Verify Phone & Email
            |--------------------------------------------------------------------------
            */
            if (!$user->phone_verified || !$user->email_verified_at) {
                return response()->json([
                    'status' => false,
                    'message' => 'Phone and email verification required.'
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Verify Aadhaar
            |--------------------------------------------------------------------------
            */
            if (empty($distributorProfile->encrypted_aadhaar)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Aadhaar details required.'
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Verify PAN
            |--------------------------------------------------------------------------
            */
            if (empty($distributorProfile->encrypted_pan)) {
                return response()->json([
                    'status' => false,
                    'message' => 'PAN details required.'
                ], 422);
            }

            /*
            |--------------------------------------------------------------------------
            | Verify Bank Details
            |--------------------------------------------------------------------------
            */
            if (empty($distributorProfile->encrypted_bank_account)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Bank details required.'
                ], 422);
            }

            /* ============ SPONSOR CHECK ============ */
            if (empty($user->sponsor_id)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Sponsor is required. Please go back to Step 2.',
                ], 422);
            }

            /* ============ IGNITE: Register Member ============ */
            if (empty($user->distributor_id)) {
                $partnerRef = 'IDK-' . $user->id . '-' . time();

                try {
                    if (
                        empty($user->preferred_placement_ba_id) ||
                        empty($user->placement_tracking_centre) ||
                        !in_array($user->placement_leg, ['left', 'right'], true)
                    ) {
                        return response()->json([
                            'status' => false,
                            'message' => 'Please complete placement details in Step 2.',
                        ], 422);
                    }

                    try {
                        $options = $this->getRegistrationPlacementOptions(
                            $user->sponsor_id,
                            $user->preferred_placement_ba_id
                        );
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        return response()->json([
                            'status' => false,
                            'message' => $e->getMessage(),
                            'errors' => $e->errors(),
                        ], 422);
                    }

                    $selectedTc = collect($options['tracking_centres'])
                        ->firstWhere('value', $user->placement_tracking_centre);

                    $selectedSide = collect(
                        $selectedTc['placement_sides'] ?? []
                    )->firstWhere('value', $user->placement_leg);

                    if (
                        !$selectedTc ||
                        !$selectedSide ||
                        empty($selectedSide['placement_member_id'])
                    ) {
                        return response()->json([
                            'status' => false,
                            'message' => 'Selected placement is no longer available.',
                        ], 422);
                    }

                    // $igniteResponse = $this->ignite->registerMember(
                    //     partnerMemberRef: $partnerRef,
                    //     sponsorBaId: $user->sponsor_id,
                    //     fullname: $user->full_name,
                    //     placementParent: (int) $selectedSide['placement_member_id'],
                    //     side: (int) $selectedSide['side'],
                    // );
                    $sponsorBaId = preg_replace(
                        '/(?:-\d{3,})+$/',
                        '',
                        strtoupper(trim($user->sponsor_id))
                    );

                    $igniteResponse = $this->ignite->registerMember(
                        partnerMemberRef: $partnerRef,
                        sponsorBaId: $sponsorBaId,
                        fullname: $user->full_name,
                        placementParent: (int) $selectedSide['placement_member_id'],
                        side: (int) $selectedSide['side'],
                    );
                } catch (\Exception $e) {
                    Log::error('[Step7-Submit] Ignite call failed', [
                        'user_id' => $user->id,
                        'error'   => $e->getMessage(),
                    ]);

                    return response()->json([
                        'status'  => false,
                        'message' => 'Unable to register with Ignite right now. Please try again.',
                    ], 503);
                }

                // Handle duplicate
                if ($igniteResponse['code'] === ResultCode::ORDER_DUPLICATE->value) {
                    $igniteResponse = $this->ignite->getOrder($partnerRef);
                }

                if ($igniteResponse['code'] !== ResultCode::OK->value) {
                    Log::error('[Step7-Submit] Ignite error', [
                        'user_id' => $user->id,
                        'code'    => $igniteResponse['code'],
                        'msg'     => $igniteResponse['msg'],
                    ]);

                    return response()->json([
                        'status'  => false,
                        'message' => 'Ignite registration failed: ' . ($igniteResponse['msg'] ?? ''),
                        'code'    => $igniteResponse['code'],
                    ], 422);
                }

                $igniteData = $igniteResponse['data'];

                // Save BA ID
                $user->update([
                    'distributor_id' => $igniteData['ba_id'],
                ]);

                Log::info('[Step7-Submit] Ignite member registered', [
                    'user_id'   => $user->id,
                    'ba_id'     => $igniteData['ba_id'],
                    'member_id' => $igniteData['member_id'],
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Finalize Registration
            |--------------------------------------------------------------------------
            */
            $user->update([
                'is_registered' => 1,
                'distributor_status' => 'pending',
                'registration_step' => max(
                    $user->registration_step ?? 0,
                    7
                ),
                'registration_completed_at' => now(),

                // Clear OTPs
                'otp' => null,
                'otp_expires_at' => null,
                'email_otp' => null,
                'email_otp_expires_at' => null,

                // Acceptances
                'accept_terms' => $request->accept_terms,
                'accept_agreement' => $request->accept_agreement,
                'accept_code_of_conduct' => $request->accept_code_of_conduct,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Update Distributor Profile
            |--------------------------------------------------------------------------
            */
            $distributorProfile->update([
                'registration_completed' => 1,
                'submitted_at' => now(),
                'terms_accepted_at' => now(),
                'kyc_status' => 'pending',
                'application_status' => 'submitted',
            ]);

            /*
            |--------------------------------------------------------------------------
            | Assign Distributor Role
            |--------------------------------------------------------------------------
            */
            $this->assignRoleToUser($user);

            /*
            |--------------------------------------------------------------------------
            | Send Notification To Admin
            |--------------------------------------------------------------------------
            */
            $admin = DB::table('admins')->first();

            if ($admin) {
                DB::table('admin_notifications')->insert([
                    'admin_id' => $admin->id ?? 1,
                    'type' => 'new_distributor_registration',
                    'title' => 'New Distributor Registration',
                    'message' => "{$user->full_name} has completed distributor registration.",
                    'reference_type' => 'user',
                    'reference_id' => $user->id,
                    'priority' => 'high',

                    'extra_data' => json_encode([
                        'distributor_id' => $user->id,
                        'name' => $user->full_name,
                        'phone' => $user->phone,
                        'email' => $user->email,
                        'distributor_profile' => $distributorProfile,
                    ]),

                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | User Notification Settings
            |--------------------------------------------------------------------------
            */
            UserNotificationSetting::updateOrCreate(
                [
                    'user_id' => $user->id
                ],
                [
                    'email_notifications' => true,
                    'order_updates' => true,
                    'payment_alerts' => true,
                    'promotional_emails' => true,
                    'security_alerts' => true,
                ]
            );

            /*
            |--------------------------------------------------------------------------
            | Send User Notification
            |--------------------------------------------------------------------------
            */
            try {
                $this->notificationService->sendUserNotification(
                    $user,
                    'distributor_registration_completed',
                    [
                        'title' => 'Registration Submitted Successfully',

                        'message' =>
                        'Your distributor registration has been submitted successfully. ' .
                            'We will notify you once the KYC review is complete.',

                        'customer_name' =>
                        $user->full_name ??
                            $user->name ??
                            'Distributor',

                        'phone' => $user->phone,
                        'email' => $user->email,

                        'submitted_at' =>
                        now()->format('d M Y, h:i A'),

                        'url' =>
                        rtrim(
                            config(
                                'app.frontend_url',
                                config('app.url')
                            ),
                            '/'
                        ) . '/dashboard',
                    ],
                    ['database', 'mail']
                );
            } catch (\Throwable $e) {

                Log::error(
                    'Distributor registration notification failed',
                    [
                        'user_id' => $user->id,
                        'error' => $e->getMessage(),
                    ]
                );
            }

            /* =============================================
        | SEND REGISTRATION SUBMITTED SMS (AIRTEL)
        ============================================= */
            $phone = $user->phone;

            // if ($phone) {
            //     $message = "Hi {$user->full_name}! Your distributor registration has been "
            //         . "submitted successfully. We will notify you once KYC review is complete.";

            //     try {
            //         $this->airtelSmsService->sendWelcomeSms($phone, $user->full_name);
            //     } catch (\Throwable $e) {
            //         Log::error('Distributor registration SMS failed', [
            //             'user_id' => $user->id,
            //             'error'   => $e->getMessage(),
            //         ]);
            //     }
            // }

            /*
            |--------------------------------------------------------------------------
            | Clear Registration Token
            |--------------------------------------------------------------------------
            */
            Cache::forget(
                'registration_token_' . $request->phone
            );

            /*
            |--------------------------------------------------------------------------
            | Success Response
            |--------------------------------------------------------------------------
            */
            return response()->json([
                'status' => true,
                'message' =>
                'Distributor registration submitted successfully. ' .
                    'Please wait for admin approval.',

                'user' => $user,

                'distributor_profile' => $distributorProfile,

                'registration_status' => 'pending_approval',
            ]);
        } catch (\Exception $e) {

            Log::error(
                'Distributor step 7 submit error: ' . $e->getMessage()
            );

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Distributor Login with Email and Password
     */
    // public function distributorLogin(Request $request)
    // {
    //     try {
    //         $validator = Validator::make($request->all(), [
    //             'email' => 'required|email',
    //             'password' => 'required|string'
    //         ]);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         // Find user by email
    //         $user = User::where('email', $request->email)
    //             ->where('account_type', 'distributor')
    //             ->first();

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'No distributor account found with this email.'
    //             ], 422);
    //         }

    //         // Check if user is registered
    //         if ($user->is_registered == 0) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Please complete your registration first.'
    //             ], 422);
    //         }

    //         // Check if password exists and verify
    //         if (empty($user->password)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Password not set. Please use OTP login or reset your password.'
    //             ], 422);
    //         }

    //         if (!Hash::check($request->password, $user->password)) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Invalid password.'
    //             ], 422);
    //         }

    //         // Check if account is active
    //         if ($user->is_active == 0) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Your account is blocked by admin. Please contact support.'
    //             ], 422);
    //         }

    //         // Check distributor status
    //         // if ($user->distributor_status !== 'active') {
    //         //     $statusMessage = $user->distributor_status === 'pending'
    //         //         ? 'Your distributor account is pending admin approval.'
    //         //         : 'Your distributor account is not active. Status: ' . $user->distributor_status;

    //         //     return response()->json([
    //         //         'status' => false,
    //         //         'message' => $statusMessage,
    //         //         'distributor_status' => $user->distributor_status
    //         //     ], 422);
    //         // }

    //         // Generate tokens
    //         $token = $user->createToken('distributor-auth')->plainTextToken;
    //         $refreshToken = Str::random(100);

    //         RefreshToken::create([
    //             'user_id' => $user->id,
    //             'token' => hash('sha256', $refreshToken),
    //             'expires_at' => now()->addDays(7),
    //             'last_used_at' => now()
    //         ]);

    //         // Get role
    //         $role = $this->getUserRole($user);

    //         // Get distributor profile
    //         $distributorProfile = BusinessProfile::where('user_id', $user->id)->first();

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Distributor login successful',
    //             'token' => $token,
    //             'expires_in' => 3600,
    //             'refresh_token' => $refreshToken,
    //             'user' => [
    //                 'id' => $user->id,
    //                 'full_name' => $user->full_name,
    //                 'email' => $user->email,
    //                 'phone' => $user->phone,
    //                 'account_type' => $user->account_type,
    //                 'distributor_status' => $user->distributor_status,
    //                 'profile_picture' => $user->profile_picture ? asset('storage/' . $user->profile_picture) : null,
    //             ],
    //             'role' => $role ? [
    //                 'id' => $role->id,
    //                 'name' => $role->name,
    //                 'slug' => $role->slug
    //             ] : null,
    //             'distributor_profile' => $distributorProfile ? [
    //                 'id' => $distributorProfile->id,
    //                 'kyc_status' => $distributorProfile->kyc_status,
    //                 'bank_name' => $distributorProfile->bank_name,
    //                 'bank_holder_name' => $distributorProfile->bank_holder_name,
    //                 'bank_ifsc' => $distributorProfile->bank_ifsc,
    //                 'aadhaar_verified' => $distributorProfile->aadhaar_verified,
    //                 'pan_verified' => $distributorProfile->pan_verified,
    //                 'registration_completed' => $distributorProfile->registration_completed,
    //             ] : null
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Distributor login error: ' . $e->getMessage());
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }
    public function distributorLogin(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email'          => 'nullable|required_without:distributor_id|email',
                'distributor_id' => 'nullable|required_without:email|string',
                'password'       => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            /*
             * Build the base query — only distributor accounts.
             */
            $userQuery = User::where('account_type', 'distributor');

            /*
             * Determine which credential was supplied.
             * (Both could technically be sent — email takes priority,
             *  but you can also reject that case if you want strictness.)
             */
            if ($request->filled('email')) {
                $userQuery->where('email', $request->email);
                $loginType = 'email';
            } else {
                $userQuery->where('distributor_id', $request->distributor_id);
                $loginType = 'distributor_id';
            }

            $user = $userQuery->first();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => $loginType === 'email'
                        ? 'No distributor account found with this email.'
                        : 'No distributor account found with this distributor ID.',
                ], 422);
            }

            // Check if user is registered
            if ($user->is_registered == 0) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Please complete your registration first.',
                ], 422);
            }

            // Check if password exists and verify
            if (empty($user->password)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Password not set. Please use OTP login or reset your password.',
                ], 422);
            }

            if (!Hash::check($request->password, $user->password)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Invalid password.',
                ], 422);
            }

            // Check if account is active
            if ($user->is_active == 0) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Your account is blocked by admin. Please contact support.',
                ], 422);
            }

            // Check distributor status
            // if ($user->distributor_status !== 'active') {
            //     $statusMessage = $user->distributor_status === 'pending'
            //         ? 'Your distributor account is pending admin approval.'
            //         : 'Your distributor account is not active. Status: ' . $user->distributor_status;
            //
            //     return response()->json([
            //         'status' => false,
            //         'message' => $statusMessage,
            //         'distributor_status' => $user->distributor_status
            //     ], 422);
            // }

            // Generate tokens
            $token        = $user->createToken('distributor-auth')->plainTextToken;
            $refreshToken = Str::random(100);

            RefreshToken::create([
                'user_id'      => $user->id,
                'token'        => hash('sha256', $refreshToken),
                'expires_at'   => now()->addDays(7),
                'last_used_at' => now(),
            ]);

            // Get role
            $role = $this->getUserRole($user);

            // Get distributor profile
            $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();

            // Log which credential was used (helpful for audits)
            Log::info('Distributor login', [
                'user_id'    => $user->id,
                'login_via'  => $loginType,
                'ip'         => $request->ip(),
            ]);

            return response()->json([
                'status'        => true,
                'message'       => 'Distributor login successful',
                'token'         => $token,
                'expires_in'    => 3600,
                'refresh_token' => $refreshToken,
                'user'          => [
                    'id'                 => $user->id,
                    'full_name'          => $user->full_name,
                    'email'              => $user->email,
                    'phone'              => $user->phone,
                    'distributor_id'     => $user->distributor_id,
                    'account_type'       => $user->account_type,
                    'distributor_status' => $user->distributor_status,
                    'profile_picture'    => $user->profile_picture
                        ? asset('storage/' . $user->profile_picture)
                        : null,
                ],
                'role' => $role ? [
                    'id'   => $role->id,
                    'name' => $role->name,
                    'slug' => $role->slug,
                ] : null,
                'distributor_profile' => $distributorProfile ? [
                    'id'                     => $distributorProfile->id,
                    'kyc_status'             => $distributorProfile->kyc_status,
                    'bank_name'              => $distributorProfile->bank_name,
                    'bank_holder_name'       => $distributorProfile->bank_holder_name,
                    'bank_ifsc'              => $distributorProfile->bank_ifsc,
                    'aadhaar_verified'       => $distributorProfile->aadhaar_verified,
                    'pan_verified'           => $distributorProfile->pan_verified,
                    'registration_completed' => $distributorProfile->registration_completed,
                ] : null,
            ]);
        } catch (\Exception $e) {
            Log::error('Distributor login error: ' . $e->getMessage());
            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get distributor registration progress
     */
    public function getDistributorProgress(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|min:10|max:15'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = User::where('phone', $request->phone)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found.'
                ], 422);
            }

            $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();

            return response()->json([
                'status' => true,
                'registration_step' => $user->registration_step ?? 0,
                'completed_steps' => [
                    'personal_info' => !empty($user->full_name) && !empty($user->email),
                    'phone_verified' => $user->phone_verified ?? false,
                    'email_verified' => !empty($user->email_verified_at),
                    'sponsor' => !empty($user->placement_leg),
                    'aadhaar_verified' => $distributorProfile && $distributorProfile->aadhaar_verified ?? false,
                    'pan_verified' => $distributorProfile && $distributorProfile->pan_verified ?? false,
                    'bank_details' => $distributorProfile && !empty($distributorProfile->encrypted_bank_account),
                    'location_consent' => $user->location_consent_given ?? false,
                ],
                'is_registered' => $user->is_registered,
                'distributor_status' => $user->distributor_status,
                'distributor_profile' => $distributorProfile
            ]);
        } catch (\Exception $e) {
            Log::error('Get distributor progress error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get user step data for response
     */
    private function getUserStepData($user, $distributorProfile, $step)
    {
        $data = [
            'user' => [
                'id' => $user->id,
                'distributor_id' => $user->distributor_id,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'phone' => $user->phone,
                'country' => $user->country,
                'date_of_birth' => $user->date_of_birth,
                'account_type' => $user->account_type,
                'registration_step' => $user->registration_step,
                'is_registered' => $user->is_registered,
                'distributor_status' => $user->distributor_status,
                'phone_verified' => $user->phone_verified,
                'phone_verified_at' => $user->phone_verified_at,
                'email_verified_at' => $user->email_verified_at,
                'sponsor_id' => $user->sponsor_id,
                'preferred_placement_ba_id' => $user->preferred_placement_ba_id,
                'placement_tracking_centre' => $user->placement_tracking_centre,
                'placement_leg' => $user->placement_leg,
                'location_consent_given' => $user->location_consent_given,
                'aadhaar_last4' => $user->aadhaar_last4 ? '****' . $user->aadhaar_last4 : null,
                'pan_last4' => $user->pan_last4 ? '****' . $user->pan_last4 : null,
                'account_last4' => $user->account_last4 ? '****' . $user->account_last4 : null,
            ]
        ];

        if ($distributorProfile) {
            $data['distributor_profile'] = [
                'id' => $distributorProfile->id,
                'kyc_status' => $distributorProfile->kyc_status,
                'aadhaar_verified' => $distributorProfile->aadhaar_verified,
                'encrypted_aadhaar' => $distributorProfile->encrypted_aadhaar,
                'aadhaar_verified_at' => $distributorProfile->aadhaar_verified_at,
                'pan_verified' => $distributorProfile->pan_verified,
                'encrypted_pan' => $distributorProfile->encrypted_pan,
                'pan_verified_at' => $distributorProfile->pan_verified_at,
                'type_of_entity' => $distributorProfile->type_of_entity,
                'title' => $distributorProfile->title,
                'bank_verified' => $distributorProfile->bank_verified,
                'bank_name' => $distributorProfile->bank_name,
                'bank_holder_name' => $distributorProfile->bank_holder_name,
                'bank_ifsc' => $distributorProfile->bank_ifsc,
                'branch_name' => $distributorProfile->branch_name,
                'account_type' => $distributorProfile->account_type,
                'location_consent' => $distributorProfile->location_consent,
                'latitude' => $distributorProfile->latitude,
                'longitude' => $distributorProfile->longitude,
                'registration_completed' => $distributorProfile->registration_completed,
            ];
        }

        return $data;
    }

    /**
     * Get completed steps status
     */
    // private function getCompletedSteps($user, $distributorProfile)
    // {
    //     return [
    //         'step_1_personal_info' => !empty($user->full_name) && !empty($user->email) && $user->phone_verified == 1 && !empty($user->email_verified_at),
    //         'step_2_sponsor' => !empty($user->placement_leg),
    //         'step_3_aadhaar' => $distributorProfile && $distributorProfile->aadhaar_verified == 1,
    //         'step_4_pan' => $distributorProfile && $distributorProfile->pan_verified == 1,
    //         'step_5_bank' => $distributorProfile && !empty($distributorProfile->encrypted_bank_account),
    //         'step_6_location' => !is_null($user->location_consent_given),
    //         'step_7_submitted' => $user->is_registered == 1,
    //     ];
    // }

    private function getCompletedSteps($user, $distributorProfile)
    {
        return [
            'step_1_personal_info' => !empty($user->full_name) && !empty($user->email) && $user->phone_verified == 1 && !empty($user->email_verified_at),
            'step_2_sponsor' => !empty($user->placement_leg),
            'step_3_aadhaar' => $distributorProfile && !empty($distributorProfile->encrypted_aadhaar),
            'step_4_pan' => $distributorProfile && !empty($distributorProfile->encrypted_pan),
            'step_5_bank' => $distributorProfile && !empty($distributorProfile->encrypted_bank_account),
            'step_6_location' => !is_null($user->location_consent_given),
            'step_7_submitted' => $user->is_registered == 1,
        ];
    }
    
    /**
     * Get Current User with Role
     */
    public function getCurrentUser(Request $request)
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $role = $this->getUserRole($user);

            $distributorProfile = null;
            if ($user->account_type === 'distributor') {
                $distributorProfile = DistributorProfile::where('user_id', $user->id)->first();
            }

            return response()->json([
                'status' => true,
                'user' => $user,
                'role' => $role ? [
                    'id' => $role->id,
                    'name' => $role->name,
                    'slug' => $role->slug
                ] : null,
                'distributor_profile' => $distributorProfile
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Logout user
     */
    public function logout(Request $request)
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            $request->user()->currentAccessToken()->delete();
            RefreshToken::where('user_id', $user->id)->delete();

            return response()->json([
                'status' => true,
                'message' => 'Logged out successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Refresh Token
     */
    public function refreshToken(Request $request)
    {
        try {
            $request->validate([
                'refresh_token' => 'required'
            ]);

            $hashedToken = hash('sha256', $request->refresh_token);

            $refreshToken = RefreshToken::where('token', $hashedToken)->first();

            if (!$refreshToken) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid refresh token'
                ], 422);
            }

            if ($refreshToken->expires_at->isPast()) {
                $refreshToken->delete();
                return response()->json([
                    'status' => false,
                    'message' => 'Refresh token expired. Please login again.'
                ], 422);
            }

            $user = User::find($refreshToken->user_id);
            $newAccessToken = $user->createToken('auth_token')->plainTextToken;

            $newRefreshToken = Str::random(100);

            $refreshToken->update([
                'token' => hash('sha256', $newRefreshToken),
                'expires_at' => now()->addDays(7),
                'last_used_at' => now()
            ]);

            return response()->json([
                'status' => true,
                'access_token' => $newAccessToken,
                'expires_in' => 3600,
                'refresh_token' => $newRefreshToken
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Change Password
     */
    public function changePassword(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'current_password' => ['required', 'string'],
                'new_password' => [
                    'required',
                    'confirmed'
                ],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            if (!Hash::check($request->current_password, $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Current password is incorrect'
                ], 400);
            }

            if (Hash::check($request->new_password, $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'New password cannot be same as current password'
                ], 400);
            }

            $user->update([
                'password' => Hash::make($request->new_password)
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Password changed successfully',
            ], 200);
        } catch (\Exception $e) {
            Log::error('changePassword error', [
                'error' => $e->getMessage(),
                'user_id' => Auth::id()
            ]);

            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    /**
     * Get user profile
     */



    // public function profile()
    // {
    //     try {
    //         $user = Auth::user();

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Unauthorized'
    //             ], 401);
    //         }

    //         // Load user relationships
    //         $user->load([
    //             'roles',
    //             'latestCorrectionRequest'
    //         ]);
    //         if ($user->date_of_birth) {
    //             $user->date_of_birth = \Carbon\Carbon::parse($user->date_of_birth)->format('Y-m-d');
    //         }
    //         // Load distributor profile if distributor
    //         if ($user->account_type === 'distributor') {
    //             $user->load('distributorProfile');
    //         }

    //         // Profile picture full URL
    //         if (!empty($user->profile_picture)) {
    //             $user->profile_picture = asset(
    //                 'storage/profile_pictures/' . basename($user->profile_picture)
    //             );
    //         }

    //         // Extra distributor link
    //         $extra = [];

    //         if ($user->account_type === 'distributor') {
    //             $extra['distributor_link'] =
    //                 'https://www.markupdesigns.net/indikonnect/distributor/'
    //                 . $user->distributor_id;
    //         }

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Profile fetched successfully',
    //             'user' => $user,
    //             'extra' => $extra,
    //         ], 200);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    private function getCorrectionRejectionDays(): int
    {
        return (int) DB::table('settings')
            ->where('group', 'Correction')
            ->where('key', 'correction_rejection_duation')
            ->value('value');
    }

    // public function profile()
    // {
    //     try {

    //         $user = Auth::user();

    //         if (!$user) {
    //             return response()->json([
    //                 'status'  => false,
    //                 'message' => 'Unauthorized',
    //             ], 401);
    //         }

    //         // Load user relationships
    //         $user->load([
    //             'roles',
    //             'latestCorrectionRequest',
    //         ]);

    //         // ─────────────────────────────────────────────
    //         // Latest pending PHONE request
    //         // ─────────────────────────────────────────────
    //         $latestPendingPhoneRequest = \App\Models\CorrectionRequest::where('user_id', $user->id)
    //             ->where('type', 'phone_request')
    //             ->where('status', 'pending')
    //             ->latest('id')
    //             ->first();

    //         // ─────────────────────────────────────────────
    //         // Latest pending EMAIL request
    //         // ─────────────────────────────────────────────
    //         $latestPendingEmailRequest = \App\Models\CorrectionRequest::where('user_id', $user->id)
    //             ->where('type', 'email_request')
    //             ->where('status', 'pending')
    //             ->latest('id')
    //             ->first();

    //         // Auto-heal legacy email request (reason me email pada ho)
    //         if (
    //             $latestPendingEmailRequest &&
    //             empty($latestPendingEmailRequest->new_email) &&
    //             !empty($latestPendingEmailRequest->reason) &&
    //             filter_var($latestPendingEmailRequest->reason, FILTER_VALIDATE_EMAIL)
    //         ) {
    //             $latestPendingEmailRequest->new_email = $latestPendingEmailRequest->reason;
    //             $latestPendingEmailRequest->reason    = 'Email change requested by user';
    //         }

    //         // Format DOB
    //         if ($user->date_of_birth) {
    //             $user->date_of_birth = Carbon::parse($user->date_of_birth)
    //                 ->format('Y-m-d');
    //         }

    //         $hasPurchasedMandatoryProduct = DB::table('order_lines')
    //             ->join('orders', 'orders.id', '=', 'order_lines.order_id')
    //             ->where('orders.user_id', $user->id)
    //             ->where('order_lines.product_id', 32)
    //             ->whereIn('orders.status', [
    //                 'confirmed',
    //                 'dispatched',
    //                 'partial_dispatched',
    //                 'shipped',
    //                 'partial_shipped',
    //                 'partial_delivered',
    //                 'delivered',
    //             ])
    //             ->whereNull('orders.deleted_at')
    //             ->exists();

    //         $hasMandatoryProductInCart = \App\Models\Cart::where('user_id', $user->id)
    //             ->whereHas('items', function ($query) {
    //                 $query->where('product_id', 32);
    //             })
    //             ->exists();

    //         $canBuy = (
    //             $hasPurchasedMandatoryProduct ||
    //             $hasMandatoryProductInCart
    //         ) ? 1 : 0;

    //         // Get rejection duration from settings
    //         $rejectionDays = $this->getCorrectionRejectionDays();

    //         $nextAllowedAt = null;
    //         $canResubmit = true;

    //         $latestCorrection = $user->latestCorrectionRequest;

    //         if (
    //             $latestCorrection &&
    //             $latestCorrection->status === 'rejected' &&
    //             $latestCorrection->rejected_at
    //         ) {
    //             $nextAllowedAt = Carbon::parse($latestCorrection->rejected_at)
    //                 ->addDays($rejectionDays);

    //             $canResubmit = now()->greaterThanOrEqualTo($nextAllowedAt);
    //         }

    //         // Load distributor profile if distributor
    //         if ($user->account_type === 'distributor') {
    //             $user->load('distributorProfile');

    //             if (!empty($user->distributor_id)) {
    //                 $user->distributor_id = preg_replace('/-\d+$/', '', $user->distributor_id);
    //             }
    //         }

    //         // Profile picture full URL
    //         if (!empty($user->profile_picture)) {
    //             $user->profile_picture = asset(
    //                 'storage/profile_pictures/' . basename($user->profile_picture)
    //             );
    //         }

    //         // Extra distributor link
    //         $extra = [];

    //         if ($user->account_type === 'distributor') {
    //             $extra['distributor_link'] =
    //                 'https://www.markupdesigns.net/indikonnect/distributor/'
    //                 . $user->distributor_id;
    //         }

    //         $buybackActivateRaw = DB::table('settings')
    //             ->where('key', 'buyback_activate')
    //             ->value('value');
    //         $buybackActivate = filter_var($buybackActivateRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    //         $buybackActivate = $buybackActivate ?? false;

    //         // ─────────────────────────────────────────────
    //         //  user ko array me convert karo aur
    //         // latest_correction_request ko OVERRIDE karo
    //         // (dono pending requests yahi key me bhejo)
    //         // ─────────────────────────────────────────────
    //         $userArray = $user->toArray();

    //         $userArray['latest_correction_request'] = [
    //             'phone' => $latestPendingPhoneRequest,
    //             'email' => $latestPendingEmailRequest,
    //         ];

    //         return response()->json([
    //             'status'  => true,
    //             'message' => 'Profile fetched successfully',
    //             'user'    => $userArray,
    //             'extra'   => $extra,
    //             'can_buy' => $canBuy,

    //             // Correction rejection information
    //             'buyback_activate'          => $buybackActivate,
    //             'correction_rejection_days' => $rejectionDays,
    //             'next_allowed_at'           => $nextAllowedAt
    //                 ? $nextAllowedAt->format('Y-m-d H:i:s')
    //                 : null,
    //             'can_resubmit_correction'   => $canResubmit,

    //         ], 200);
    //     } catch (\Exception $e) {

    //         Log::error('Profile API failed.', [
    //             'user_id' => Auth::id(),
    //             'error'   => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'status'  => false,
    //             'message' => $e->getMessage(),
    //         ], 500);
    //     }
    // }
    public function profile()
    {
        try {

            //$user = Auth::user();
            $user = auth('sanctum')->user();

            if (!$user) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            // Load user relationships
            $user->load([
                'roles',
                'latestCorrectionRequest',
            ]);

            // ─────────────────────────────────────────────
            // Latest pending PHONE request
            // ─────────────────────────────────────────────
            $latestPendingPhoneRequest = \App\Models\CorrectionRequest::where('user_id', $user->id)
                ->where('type', 'phone_request')
                ->where('status', 'pending')
                ->latest('id')
                ->first();

            // ─────────────────────────────────────────────
            // Latest pending EMAIL request
            // ─────────────────────────────────────────────
            $latestPendingEmailRequest = \App\Models\CorrectionRequest::where('user_id', $user->id)
                ->where('type', 'email_request')
                ->where('status', 'pending')
                ->latest('id')
                ->first();

            // Get user beneficiaries
            $beneficiaries = Beneficiary::where('user_id', $user->id)
                ->select('id', 'user_id', 'full_name', 'relationship', 'age')
                ->orderBy('created_at', 'desc')
                ->get();

            // Auto-heal legacy email request (reason me email pada ho)
            if (
                $latestPendingEmailRequest &&
                empty($latestPendingEmailRequest->new_email) &&
                !empty($latestPendingEmailRequest->reason) &&
                filter_var($latestPendingEmailRequest->reason, FILTER_VALIDATE_EMAIL)
            ) {
                $latestPendingEmailRequest->new_email = $latestPendingEmailRequest->reason;
                $latestPendingEmailRequest->reason    = 'Email change requested by user';
            }

            // Format DOB
            if ($user->date_of_birth) {
                $user->date_of_birth = Carbon::parse($user->date_of_birth)
                    ->format('Y-m-d');
            }

            $hasPurchasedMandatoryProduct = DB::table('order_lines')
                ->join('orders', 'orders.id', '=', 'order_lines.order_id')
                ->where('orders.user_id', $user->id)
                ->where('order_lines.product_id', 32)
                ->whereIn('orders.status', [
                    'confirmed',
                    'dispatched',
                    'partial_dispatched',
                    'shipped',
                    'partial_shipped',
                    'partial_delivered',
                    'delivered',
                ])
                ->whereNull('orders.deleted_at')
                ->exists();

            $hasMandatoryProductInCart = \App\Models\Cart::where('user_id', $user->id)
                ->whereHas('items', function ($query) {
                    $query->where('product_id', 32);
                })
                ->exists();

            $canBuy = (
                $hasPurchasedMandatoryProduct ||
                $hasMandatoryProductInCart
            ) ? 1 : 0;

            // Get rejection duration from settings
            $rejectionDays = $this->getCorrectionRejectionDays();

            $nextAllowedAt = null;
            $canResubmit = true;

            $latestCorrection = $user->latestCorrectionRequest;

            if (
                $latestCorrection &&
                $latestCorrection->status === 'rejected' &&
                $latestCorrection->rejected_at
            ) {
                $nextAllowedAt = Carbon::parse($latestCorrection->rejected_at)
                    ->addDays($rejectionDays);

                $canResubmit = now()->greaterThanOrEqualTo($nextAllowedAt);
            }

            // Load distributor profile if distributor
            if ($user->account_type === 'distributor') {
                $user->load('distributorProfile');

                if (!empty($user->distributor_id)) {
                    $user->distributor_id = preg_replace('/-\d+$/', '', $user->distributor_id);
                }
            }

            // Profile picture full URL
            if (!empty($user->profile_picture)) {
                $user->profile_picture = asset(
                    'storage/profile_pictures/' . basename($user->profile_picture)
                );
            }

            // Extra distributor link
            $extra = [];

            if ($user->account_type === 'distributor') {
                $extra['distributor_link'] =
                    'https://www.markupdesigns.net/indikonnect/distributor/'
                    . $user->distributor_id;
            }

            $buybackActivateRaw = DB::table('settings')
                ->where('key', 'buyback_activate')
                ->value('value');
            $buybackActivate = filter_var($buybackActivateRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $buybackActivate = $buybackActivate ?? false;

            // ─────────────────────────────────────────────
            //  user ko array me convert karo aur
            // latest_correction_request ko OVERRIDE karo
            // (dono pending requests yahi key me bhejo)
            // ─────────────────────────────────────────────
            $userArray = $user->toArray();

            $userArray['latest_correction_request'] = [
                'phone' => $latestPendingPhoneRequest,
                'email' => $latestPendingEmailRequest,
            ];

            return response()->json([
                'status'  => true,
                'message' => 'Profile fetched successfully',
                'user'    => $userArray,
                'extra'   => $extra,
                'can_buy' => $canBuy,
                'beneficiaries' => $beneficiaries,
                // Correction rejection information
                'buyback_activate'          => $buybackActivate,
                'correction_rejection_days' => $rejectionDays,
                'next_allowed_at'           => $nextAllowedAt
                    ? $nextAllowedAt->format('Y-m-d H:i:s')
                    : null,
                'can_resubmit_correction'   => $canResubmit,

            ], 200);
        } catch (\Exception $e) {

            Log::error('Profile API failed.', [
                'user_id' => Auth::id(),
                'error'   => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Update Profile - Updated with new BusinessProfile fields
     */
    // public function updateProfile(Request $request)
    // {
    //     try {
    //         $user = Auth::user();

    //         if (!$user) {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'Unauthorized'
    //             ], 401);
    //         }

    //         /*
    //         --------------------------------
    //         PREVENT INVALID SWITCH
    //         --------------------------------
    //         */
    //         if ($user->account_type === 'distributor' && $request->account_type === 'customer') {
    //             return response()->json([
    //                 'status' => false,
    //                 'message' => 'distributor account cannot be converted to customer'
    //             ], 403);
    //         }

    //         /*
    //         --------------------------------
    //         DYNAMIC VALIDATION
    //         --------------------------------
    //         */
    //         $accountType = $request->account_type ?? $user->account_type;

    //         $rules = [
    //             'full_name' => 'nullable|string|max:255',
    //             'phone' => [
    //                 'nullable',
    //                 'string',
    //                 'min:10',
    //                 'max:15',
    //             ],
    //             'country' => 'nullable|string|max:255',
    //             'profile_picture' => 'nullable|image|mimes:jpg,jpeg,png',
    //             'account_type' => 'nullable|in:customer,distributor',
    //         ];

    //         /*
    //         --------------------------------
    //         PASSWORD VALIDATION (OPTIONAL)
    //         --------------------------------
    //         */
    //         if ($request->filled('password')) {
    //             $rules['password'] = [
    //                 'required',
    //                 'string',
    //                 Password::min(8)
    //                     ->mixedCase()
    //                     ->numbers()
    //                     ->symbols()
    //             ];

    //             if ($accountType === 'customer') {
    //                 $rules['password'][] = 'confirmed';
    //             }
    //         }

    //         /*
    //         --------------------------------
    //         distributor VALIDATION - Updated with new fields
    //         --------------------------------
    //         */
    //         if ($accountType === 'distributor') {
    //             $rules = array_merge($rules, [
    //                 'encrypted_aadhaar' => 'nullable|string',
    //                 'encrypted_pan' => 'nullable|string',
    //                 'encrypted_bank_account' => 'nullable|string',
    //                 'bank_ifsc' => 'nullable|string|max:20',
    //                 'bank_holder_name' => 'nullable|string|max:255',
    //             ]);
    //         }

    //         $validator = Validator::make($request->all(), $rules);

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'status' => false,
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         /*
    //         --------------------------------
    //         UPDATE USER DATA
    //         --------------------------------
    //         */
    //         $data = [
    //             'full_name' => $request->full_name ?? $user->full_name,
    //             'phone' => $request->phone ?? $user->phone,
    //             'country' => $request->country ?? $user->country,
    //         ];

    //         $logoutRequired = false;
    //         $businessProfile = null;

    //         /*
    //         --------------------------------
    //         SWITCH customer → distributor
    //         --------------------------------
    //         */
    //         if ($user->account_type === 'customer' && $accountType === 'distributor') {
    //             $data['account_type'] = 'distributor';
    //             $data['distributor_status'] = 'pending';

    //             // Update role to distributor
    //             $distributorRole = Role::where('slug', 'distributor')->first();
    //             if ($distributorRole) {
    //                 RoleUser::updateOrCreate(
    //                     ['user_id' => $user->id],
    //                     ['role_id' => $distributorRole->id]
    //                 );
    //                 $user->update(['role_id' => $distributorRole->id]);
    //             } else {
    //                 Log::error("distributor role not found in database");
    //                 return response()->json([
    //                     'status' => false,
    //                     'message' => 'Role configuration error. Please contact admin.'
    //                 ], 500);
    //             }

    //             $logoutRequired = true;
    //         }

    //         // Password update
    //         if ($request->filled('password')) {
    //             $data['password'] = Hash::make($request->password);
    //         }

    //         /*
    //         --------------------------------
    //         PROFILE IMAGE
    //         --------------------------------
    //         */
    //         if ($request->hasFile('profile_picture')) {
    //             if ($user->profile_picture && Storage::disk('public')->exists($user->profile_picture)) {
    //                 Storage::disk('public')->delete($user->profile_picture);
    //             }

    //             $data['profile_picture'] = $request->file('profile_picture')
    //                 ->store('profile_pictures', 'public');
    //         }

    //         $user->update($data);

    //         /*
    //         --------------------------------
    //         BUSINESS PROFILE - Updated with new fields
    //         --------------------------------
    //         */
    //         if ($accountType === 'distributor') {
    //             $businessData = [
    //                 'user_id' => $user->id,
    //             ];

    //             // Only update KYC fields if provided
    //             if ($request->has('encrypted_aadhaar')) {
    //                 $businessData['encrypted_aadhaar'] = $request->encrypted_aadhaar;
    //             }
    //             if ($request->has('encrypted_pan')) {
    //                 $businessData['encrypted_pan'] = $request->encrypted_pan;
    //             }
    //             if ($request->has('encrypted_bank_account')) {
    //                 $businessData['encrypted_bank_account'] = $request->encrypted_bank_account;
    //             }
    //             if ($request->has('bank_ifsc')) {
    //                 $businessData['bank_ifsc'] = $request->bank_ifsc;
    //             }
    //             if ($request->has('bank_holder_name')) {
    //                 $businessData['bank_holder_name'] = $request->bank_holder_name;
    //             }

    //             $businessProfile = BusinessProfile::updateOrCreate(
    //                 ['user_id' => $user->id],
    //                 $businessData
    //             );
    //             // Distributor suspended => pending
    //             if (
    //                 $user->account_type === 'distributor' &&
    //                 $user->distributor_status === 'suspended'
    //             ) {
    //                 $user->update([
    //                     'distributor_status' => 'pending'
    //                 ]);
    //             }

    //             // KYC rejected => pending
    //             if ($businessProfile->kyc_status === 'rejected') {
    //                 $user->businessProfile->update([
    //                     'kyc_status' => 'pending'
    //                 ]);
    //             }
    //         }

    //         /*
    //         --------------------------------
    //         FORCE LOGOUT IF SWITCHED
    //         --------------------------------
    //         */
    //         if ($logoutRequired) {
    //             Auth::logout();
    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'Your business request has been submitted for admin approval',
    //                 'logout' => true
    //             ]);
    //         }

    //         // Get user role
    //         $role = $this->getUserRole($user);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Profile updated successfully',
    //             'user' => $user->fresh(),
    //             'role' => $role ? [
    //                 'id' => $role->id,
    //                 'name' => $role->name,
    //                 'slug' => $role->slug
    //             ] : null,
    //             'business_profile' => $businessProfile
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function updateProfile(Request $request)
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            /*
        --------------------------------
        PREVENT INVALID SWITCH
        --------------------------------
        */
            if ($user->account_type === 'distributor' && $request->account_type === 'customer') {
                return response()->json([
                    'status' => false,
                    'message' => 'distributor account cannot be converted to customer'
                ], 403);
            }

            /*
        --------------------------------
        DYNAMIC VALIDATION
        --------------------------------
        */
            $accountType = $request->account_type ?? $user->account_type;

            $rules = [
                'full_name' => 'nullable|string|max:255',
                'phone' => [
                    'nullable',
                    'string',
                    'min:10',
                    'max:15',
                ],
                'country' => 'nullable|string|max:255',
                'profile_picture' => 'nullable|image|mimes:jpg,jpeg,png,webp',
                'account_type' => 'nullable|in:customer,distributor',
            ];

            /*
        --------------------------------
        PASSWORD VALIDATION (OPTIONAL)
        --------------------------------
        */
            if ($request->filled('password')) {
                $rules['password'] = [
                    'required',
                    'string',
                    Password::min(8)
                        ->mixedCase()
                        ->numbers()
                        ->symbols()
                ];

                if ($accountType === 'customer') {
                    $rules['password'][] = 'confirmed';
                }
            }

            /*
        --------------------------------
        distributor VALIDATION - Updated with new fields
        --------------------------------
        */
            if ($accountType === 'distributor') {
                $rules = array_merge($rules, [
                    'encrypted_aadhaar' => 'nullable|string',
                    'encrypted_pan' => 'nullable|string',
                    'encrypted_bank_account' => 'nullable|string',
                    'bank_ifsc' => 'nullable|string|max:20',
                    'gst_in' => 'nullable|string|max:15',
                    'company_name' => 'nullable|string',
                    'bank_holder_name' => 'nullable|string|max:255',
                ]);
            }

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            /*
        --------------------------------
        UPDATE USER DATA
        --------------------------------
        */
            $data = [
                'full_name' => $request->full_name ?? $user->full_name,
                'phone' => $request->phone ?? $user->phone,
                'country' => $request->country ?? $user->country,
            ];

            $logoutRequired = false;
            $businessProfile = null;
            $statusChanged = false;
            $oldDistributorStatus = $user->distributor_status;
            $oldKycStatus = $user->distributorProfile?->kyc_status;

            /*
        --------------------------------
        SWITCH customer → distributor
        --------------------------------
        */
            if ($user->account_type === 'customer' && $accountType === 'distributor') {
                $data['account_type'] = 'distributor';
                $data['distributor_status'] = 'pending';

                // Update role to distributor
                $distributorRole = Role::where('slug', 'distributor')->first();
                if ($distributorRole) {
                    RoleUser::updateOrCreate(
                        ['user_id' => $user->id],
                        ['role_id' => $distributorRole->id]
                    );
                    $user->update(['role_id' => $distributorRole->id]);
                } else {
                    Log::error("distributor role not found in database");
                    return response()->json([
                        'status' => false,
                        'message' => 'Role configuration error. Please contact admin.'
                    ], 500);
                }

                $logoutRequired = true;
            }

            // Password update
            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->password);
            }

            /*
        --------------------------------
        PROFILE IMAGE
        --------------------------------
        */
            if ($request->hasFile('profile_picture')) {
                if ($user->profile_picture && Storage::disk('public')->exists($user->profile_picture)) {
                    Storage::disk('public')->delete($user->profile_picture);
                }

                $data['profile_picture'] = $request->file('profile_picture')
                    ->store('profile_pictures', 'public');
            }

            $user->update($data);

            /*
        --------------------------------
        BUSINESS PROFILE - Updated with new fields
        --------------------------------
        */
            if ($accountType === 'distributor') {
                $businessData = [
                    'user_id' => $user->id,
                ];

                // Only update KYC fields if provided
                if ($request->has('encrypted_aadhaar')) {
                    $businessData['encrypted_aadhaar'] = $request->encrypted_aadhaar;
                }
                if ($request->has('encrypted_pan')) {
                    $businessData['encrypted_pan'] = $request->encrypted_pan;
                }
                if ($request->has('encrypted_bank_account')) {
                    $businessData['encrypted_bank_account'] = $request->encrypted_bank_account;
                }
                if ($request->has('bank_ifsc')) {
                    $businessData['bank_ifsc'] = $request->bank_ifsc;
                }
                if ($request->has('bank_holder_name')) {
                    $businessData['bank_holder_name'] = $request->bank_holder_name;
                }

                $businessProfile = DistributorProfile::updateOrCreate(
                    ['user_id' => $user->id],
                    $businessData
                );

                // Distributor suspended => pending
                if (
                    $user->account_type === 'distributor' &&
                    $user->distributor_status === 'suspended'
                ) {
                    $user->update([
                        'distributor_status' => 'pending'
                    ]);
                    $statusChanged = true;
                }

                // KYC rejected => pending
                if ($businessProfile->kyc_status === 'rejected') {
                    $businessProfile->update([
                        'kyc_status' => 'pending'
                    ]);
                    $statusChanged = true;
                    $this->sendAdminNotification(
                        'distributor_status_change',
                        "Distributor {$user->full_name} has updated their profile and is pending approval",
                        $user->id,
                        [
                            'old_status' => $oldDistributorStatus,
                            'new_status' => $user->distributor_status,
                            'user_id' => $user->id
                        ]
                    );
                }
            }

            /*
        --------------------------------
        FORCE LOGOUT IF SWITCHED
        --------------------------------
        */
            if ($logoutRequired) {
                Auth::logout();
                return response()->json([
                    'status' => true,
                    'message' => 'Your business request has been submitted for admin approval',
                    'logout' => true
                ]);
            }

            // Get user role
            $role = $this->getUserRole($user);

            return response()->json([
                'status' => true,
                'message' => 'Profile updated successfully',
                'user' => $user->fresh(),
                'role' => $role ? [
                    'id' => $role->id,
                    'name' => $role->name,
                    'slug' => $role->slug
                ] : null,
                'business_profile' => $businessProfile
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    protected function sendAdminNotification(
        string $type,
        string $message,
        int $userId,
        array $extraData = []
    ) {
        try {
            // Get first admin from admins table
            $admin = Admin::first();

            if (!$admin) {
                Log::warning('No admin found in admins table');
                return;
            }

            AdminNotification::create([
                'admin_id' => $admin->id,
                'type' => $type,
                'title' => ucfirst(str_replace('_', ' ', $type)),
                'message' => $message,
                'reference_type' => 'user',
                'reference_id' => $userId,
                'priority' => 'high',
                'extra_data' => json_encode($extraData),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Exception $e) {
            Log::error(
                'Failed to send admin notification: ' . $e->getMessage(),
                [
                    'type' => $type,
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]
            );
        }
    }

    /**
     * Remove Profile Picture
     */
    public function removeProfilePicture()
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized'
                ], 401);
            }

            if (!$user->profile_picture) {
                return response()->json([
                    'status' => false,
                    'message' => 'No profile picture to remove'
                ], 404);
            }

            if (Storage::disk('public')->exists($user->profile_picture)) {
                Storage::disk('public')->delete($user->profile_picture);
            }

            $user->update([
                'profile_picture' => null
            ]);

            return response()->json([
                'status' => true,
                'message' => 'Profile picture removed successfully',
                'user' => $user->fresh()
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Forgot Password - Send OTP
     */
    public function forgotPassword(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email|max:255',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $user = User::where('email', $request->email)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'Email not registered',
                ], 422);
            }

            if ($user->is_registered == 0) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please complete your registration first',
                ], 422);
            }

            if ($user->account_type == 'customer') {
                return response()->json([
                    'status' => false,
                    'message' => 'Please enter a valid email address registered with a Distributor account.',
                ], 422);
            }

            // Generate secure OTP
            $otp = random_int(100000, 999999);

            // Store OTP with expiry
            $user->update([
                'otp' => $otp,
                'otp_expires_at' => now()->addMinutes(10),
            ]);

            // Send OTP through Mailgun API
            try {
                // Mail::raw(
                //     "Your IndieKonnect password reset OTP is {$otp}. "
                //     . "This OTP is valid for 10 minutes. "
                //     . "Please do not share this OTP with anyone.",
                //     function ($message) use ($user) {
                //         $message->to($user->email)
                //             ->subject('IndieKonnect Password Reset OTP');
                //     }
                // );
                // Mail::mailer('mailgun')->raw(
                //     "Your IndieKonnect password reset OTP is {$otp}. "
                //         . "This OTP is valid for 10 minutes. "
                //         . "Please do not share this OTP with anyone.",
                //     function ($message) use ($user) {
                //         $message->to($user->email)
                //             ->subject('IndieKonnect Password Reset OTP');
                //     }
                // );
                Mail::mailer('mailgun')->to($user->email)
                    ->send(new PasswordResetOtpMail($user, $otp));

                Log::info('Password reset OTP accepted by Mailgun', [
                    'user_id' => $user->id,
                    'mailer' => config('mail.default'),
                ]);
            } catch (\Throwable $mailEx) {

                Log::error('Mailgun password reset OTP failed', [
                    'user_id' => $user->id,
                    'exception' => get_class($mailEx),
                    'code' => $mailEx->getCode(),
                ]);

                return response()->json([
                    'status' => false,
                    'message' => 'Unable to send OTP. Please try again.',
                ], 503);
            }

            return response()->json([
                'status' => true,
                'message' => 'OTP sent to your email',
                ...(app()->environment('testing') ? [
                    'otp' => $otp,
                ] : []),
            ]);
        } catch (\Throwable $e) {

            Log::error('Forgot password failed', [
                'exception' => get_class($e),
                'code' => $e->getCode(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again later.',
            ], 500);
        }
    }

    /**
     * Verify reset password OTP
     */
    public function verifyResetOtp(Request $request)
    {
        try {
            $request->validate([
                'email' => 'required|email|max:255',
                'otp' => 'required|digits:6'
            ]);

            $user = User::where('email', $request->email)->first();

            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not found'
                ], 422);
            }

            if ($user->otp != $request->otp) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid OTP'
                ], 422);
            }

            if (Carbon::now()->gt($user->otp_expires_at)) {
                return response()->json([
                    'status' => false,
                    'message' => 'OTP expired'
                ], 422);
            }

            return response()->json([
                'status' => true,
                'message' => 'OTP verified successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    /**
     * Reset password
     */
    public function resetPassword(Request $request)
    {
        try {
            $request->validate([
                'email' => 'required|email|max:255|exists:users,email',
                'password' => 'required|string|min:8|confirmed'
            ]);

            $user = User::where('email', $request->email)->first();

            $updateData = [
                'otp' => null,
                'otp_expires_at' => null,
                'password' => Hash::make($request->password)
            ];

            $user->update($updateData);

            return response()->json([
                'status' => true,
                'message' => 'Password reset successfully'
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get distributor application status for authenticated user.
     * GET /api/user/application-status
     */
    public function applicationStatus(Request $request)
    {
        $user = Auth::user();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized'
            ], 401);
        }

        // If user is customer, no distributor application
        if ($user->account_type === 'customer') {
            return response()->json([
                'status' => true,
                'account_type' => 'customer',
                'application_status' => null,
                'message' => 'You are registered as a customer.'
            ]);
        }

        $profile = DistributorProfile::where('user_id', $user->id)->first();

        if (!$profile) {
            return response()->json([
                'status' => true,
                'account_type' => 'distributor',
                'application_status' => 'draft',
                'message' => 'Distributor application not found. Please complete registration.'
            ]);
        }

        $status = $profile->application_status ?? 'draft';
        $messages = [
            'draft' => 'Your application is incomplete. Please complete all steps.',
            'submitted' => 'Your application has been submitted and is awaiting review.',
            'under_review' => 'Your application is currently being reviewed by our team.',
            'returned' => 'Your application needs corrections. Please check the reason provided.',
            'approved' => 'Congratulations! Your application is approved. You can now access your distributor dashboard.',
            'rejected' => 'Your application was rejected. Please contact support for more information.'
        ];

        // Get reviewer name if reviewed
        $reviewerName = null;
        if ($profile->reviewed_by) {
            $admin = Admin::find($profile->reviewed_by);
            $reviewerName = $admin ? $admin->name : null;
        }

        $response = [
            'status' => true,
            'account_type' => 'distributor',
            'application_status' => $status,
            'message' => $messages[$status] ?? 'Unknown status',
            'submitted_at' => $profile->submitted_at?->toDateTimeString(),
            'reviewed_at' => $profile->reviewed_at?->toDateTimeString(),
            'reviewed_by' => $reviewerName,
            'rejection_reason' => $profile->rejection_reason,
            'kyc_status' => $profile->kyc_status,
            'is_editable' => in_array($status, ['draft', 'returned']),
            'can_resubmit' => $status === 'returned',
            'is_completed' => in_array($status, ['approved', 'rejected']),
        ];

        // If returned, include correction details
        if ($status === 'returned' && $profile->rejection_reason) {
            $response['correction_needed'] = $profile->rejection_reason;
        }

        return response()->json($response);
    }

    // public function verifyPlacementDistributor(Request $request)
    // {
    //     $validator = Validator::make($request->all(), [
    //         'phone' => 'required|string|min:10|max:15',
    //         'sponsor_id' => 'required|string|max:50',
    //         'preferred_placement_ba_id' => 'nullable|string|max:50',
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json([
    //             'status' => false,
    //             'errors' => $validator->errors(),
    //         ], 422);
    //     }

    //     try {
    //         $sponsorId = $this->placementMainBaId(
    //             $request->sponsor_id
    //         );

    //         $preferredId = $this->placementMainBaId(
    //             $request->preferred_placement_ba_id ?: $sponsorId
    //         );

    //         $data = $this->getRegistrationPlacementOptions(
    //             $sponsorId,
    //             $preferredId
    //         );

    //         foreach ($data['tracking_centres'] as &$centre) {
    //             foreach ($centre['placement_sides'] as &$side) {
    //                 unset($side['placement_member_id']);
    //             }
    //             unset($side);
    //         }
    //         unset($centre);

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Distributor verified successfully.',
    //             'data' => $data,
    //         ]);
    //     } catch (\Illuminate\Validation\ValidationException $e) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => $e->getMessage(),
    //             'errors' => $e->errors(),
    //         ], 422);
    //     } catch (\Throwable $e) {
    //         Log::error('[Verify Placement] ' . $e->getMessage());

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Unable to verify placement right now.',
    //         ], 503);
    //     }
    // }

    public function verifyPlacementDistributor(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|min:10|max:15',
            'sponsor_id' => 'required_without:ba_id|nullable|string|max:50',
            'ba_id' => 'required_without:sponsor_id|nullable|string|max:50',
            'placement_access_token' => 'nullable|string|size:64',
            'preferred_placement_ba_id' => 'nullable|string|max:50',
            'expansion_token' => 'nullable|string|size:64',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        try {

            $sponsorId = $this->placementMainBaId(
                $request->sponsor_id ?: $request->ba_id
            );

            $preferredId = $this->placementMainBaId(
                $request->preferred_placement_ba_id ?: $sponsorId
            );

            $fullTreeAccess = $this->hasPlacementAccess($request);
            if ($request->filled('placement_access_token') && !$fullTreeAccess) {
                return response()->json([
                    'status' => false,
                    'message' => 'Placement session expired. Verify your phone and email again.',
                ], 403);
            }
            if ($fullTreeAccess) {
                $rateKey = 'placement-tree:' . hash('sha256', (string) $request->phone);
                if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($rateKey, 15)) {
                    return response()->json(['status' => false, 'message' => 'Too many tree requests. Please retry shortly.'], 429);
                }
                \Illuminate\Support\Facades\RateLimiter::hit($rateKey, 60);
            }

            // A branch request must carry its server-issued continuation token.
            if ($request->filled('sponsor_id') && $request->filled('ba_id') && !$request->filled('expansion_token')) {
                return response()->json(['status' => false, 'message' => 'Missing expansion_token for branch request.'], 422);
            }
            // A cursor can only expand a previously verified boundary node.
            if ($request->filled('expansion_token')) {
                if (!$fullTreeAccess) {
                    return response()->json(['status' => false, 'message' => 'A verified placement session is required. Verify phone and email OTP again.'], 403);
                }
                return $this->expandPreferredDistributors($request, $sponsorId, $fullTreeAccess);
            }

            // Existing sponsor and placement verification.
            $data = $this->getRegistrationPlacementOptions(
                $sponsorId,
                $preferredId,
                $fullTreeAccess
            );

            // Fetch preferred distributors from sponsor network.
            try {

                $tree = $this->getSponsorBinaryTree($sponsorId);
                $page = $fullTreeAccess
                    ? $this->collectPreferredTree($sponsorId, (string) $request->phone, $tree['data']['rows'], [], $preferredId)
                    : $this->preferredExpansionPage($sponsorId, (string) $request->phone, $tree['data']['rows'], []);
                $page['full_tree_access'] = $fullTreeAccess;
                if (!$fullTreeAccess) $page['tree_complete'] = false;
                $data = array_merge($data, $page);

                $data['preferred_distributors_available'] = true;

            } catch (\Throwable $e) {

                Log::warning('[Verify Placement] Sponsor network unavailable', [
                    'sponsor_id' => $sponsorId,
                    'error' => $e->getMessage(),
                ]);

                // Preserve existing registration flow if listing fails.
                $baseId = preg_replace('/-001$/', '', $sponsorId);

                $data['preferred_distributors'] = [
                    [
                        'member_id' => null,
                        'ba_id' => $sponsorId,
                        'display_ba_id' => $baseId,
                        'full_name' => $data['fullname_masked'] ?? null,
                        'level' => 0,
                        'is_sponsor' => true,
                        'label' => $baseId . ' - Sponsor',
                    ],
                ];

                $data['preferred_distributors_available'] = false;
                $data['preferred_expansions'] = [];
                $data['has_more_preferred_distributors'] = false;
                $data['preferred_network_limited'] = true;
                $data['tree_complete'] = false;
                $data['binary_tree'] = null;
                $data['preferred_binary_tree'] = null;
                $data['full_tree_access'] = $fullTreeAccess;
            }

            // Hide internal placement member IDs.
            foreach ($data['tracking_centres'] as &$centre) {

                foreach ($centre['placement_sides'] as &$side) {
                    unset($side['placement_member_id']);
                }

                unset($side);
            }

            unset($centre);

            return response()->json([
                'status' => true,
                'message' => 'Distributor verified successfully.',
                'data' => $data,
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (\Throwable $e) {

            Log::error('[Verify Placement] Failed', [
                'sponsor_id' => $request->sponsor_id,
                'preferred_placement_ba_id' =>
                    $request->preferred_placement_ba_id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Unable to verify placement right now.',
            ], 503);
        }
    }


    private function placementMainBaId(string $baId): string
    {
        $baId = strtoupper(trim($baId));

        return preg_replace('/(?:-\d{3,})+$/', '', $baId) . '-001';
    }

    // private function getPlacementMemberDetails(string $baId): array
    // {
    //     $baId = strtoupper(trim($baId));

    //     // Add default TC suffix if missing.
    //     if (!preg_match('/-\d{3,}$/', $baId)) {
    //         $baId .= '-001';
    //     }

    //     // First try with tracking centre suffix.
    //     $response = $this->ignite->memberDetails($baId);

    //     Log::info('[Ignite] Member details validation', [
    //         'ba_id' => $baId,
    //         'code' => $response['code'] ?? null,
    //         'message' => $response['message'] ?? null,
    //     ]);

    //     if (
    //         (string) ($response['code'] ?? '') ===
    //         (string) ResultCode::OK->value
    //         && !empty($response['data']['member_id'])
    //     ) {
    //         return $response;
    //     }

    //     // Only TC-001 can be retried using the base BA ID.
    //     if (str_ends_with($baId, '-001')) {

    //         $baseBaId = preg_replace('/-001$/', '', $baId);

    //         $fallback = $this->ignite->memberDetails($baseBaId);

    //         Log::info('[Ignite] Member details fallback', [
    //             'ba_id' => $baseBaId,
    //             'code' => $fallback['code'] ?? null,
    //             'message' => $fallback['message'] ?? null,
    //         ]);

    //         $returnedBaId = strtoupper(trim(
    //             (string) data_get($fallback, 'data.ba_id', '')
    //         ));

    //         if (
    //             (string) ($fallback['code'] ?? '') ===
    //             (string) ResultCode::OK->value
    //             && !empty($fallback['data']['member_id'])
    //             && $returnedBaId === $baId
    //         ) {
    //             return $fallback;
    //         }
    //     }

    //     return $response;
    // }


    private function getPlacementMemberDetails(string $baId): array
    {
        $baId = strtoupper(trim($baId));

        /*
    |--------------------------------------------------------------------------
    | Normalize Tracking Centre ID
    |--------------------------------------------------------------------------
    */

        if (!preg_match('/-\d{3,}$/', $baId)) {
            $baId .= '-001';
        }

        /*
    |--------------------------------------------------------------------------
    | First Attempt: With TC Suffix
    |--------------------------------------------------------------------------
    */

        $response = $this->ignite->memberDetails($baId);

        Log::info('[Ignite] Member details validation', [
            'ba_id' => $baId,
            'code' => $response['code'] ?? null,
            'message' => $response['msg']
                ?? $response['message']
                ?? null,
        ]);

        if (
            (string) ($response['code'] ?? '') ===
            (string) ResultCode::OK->value
            && !empty($response['data']['member_id'])
        ) {
            return $response;
        }

        /*
    |--------------------------------------------------------------------------
    | Second Attempt: Without TC-001 Suffix
    |--------------------------------------------------------------------------
    | Fallback is applicable only for the primary tracking centre.
    |--------------------------------------------------------------------------
    */

        if (str_ends_with($baId, '-001')) {

            $baseBaId = preg_replace('/-001$/', '', $baId);

            $fallback = $this->ignite->memberDetails(
                $baseBaId
            );

            $returnedBaId = strtoupper(trim(
                (string) data_get($fallback, 'data.ba_id', '')
            ));

            Log::info('[Ignite] Member details fallback', [
                'requested_ba_id' => $baseBaId,
                'returned_ba_id' => $returnedBaId,
                'code' => $fallback['code'] ?? null,
                'message' => $fallback['msg']
                    ?? $fallback['message']
                    ?? null,
                'member_id' => data_get($fallback, 'data.member_id'),
            ]);

            if (
                (string) ($fallback['code'] ?? '') ===
                (string) ResultCode::OK->value
                && !empty($fallback['data']['member_id'])
                && in_array(
                    $returnedBaId,
                    [$baId, $baseBaId],
                    true
                )
            ) {
                return $fallback;
            }
        }

        return $response;
    }


    // private function getRegistrationPlacementOptions(
    // string $sponsorId,
    // string $preferredId
    // ): array {
    //     //$sponsorResponse = $this->ignite->validateSponsor($sponsorId);
    //     $sponsorValidationId = preg_replace(
    //         '/(?:-\d{3,})+$/',
    //         '',
    //         strtoupper(trim($sponsorId))
    //     );

    //     $sponsorResponse = $this->ignite->validateSponsor(
    //         $sponsorValidationId
    //     );

    //     if (($sponsorResponse['code'] ?? null) !== ResultCode::OK->value) {
    //         throw \Illuminate\Validation\ValidationException::withMessages([
    //             'sponsor_id' => 'Unable to validate sponsor ID.',
    //         ]);
    //     }

    //     $preferredResponse = $this->ignite->memberDetails($preferredId);

    //     if (($preferredResponse['code'] ?? null) !== ResultCode::OK->value) {
    //         throw \Illuminate\Validation\ValidationException::withMessages([
    //             'preferred_placement_ba_id' =>
    //                 'Unable to verify preferred distributor.',
    //         ]);
    //     }

    //     $preferredMember = $preferredResponse['data'] ?? [];

    //     // Verify preferred distributor within sponsor's binary tree.
    //     if ($preferredId !== $sponsorId) {
    //         $treeResponse = $this->ignite->binaryTree($sponsorId, 5);

    //         if (($treeResponse['code'] ?? null) !== ResultCode::OK->value) {
    //             throw \Illuminate\Validation\ValidationException::withMessages([
    //                 'sponsor_id' => 'Unable to verify sponsor network.',
    //             ]);
    //         }

    //         $isEligible = collect(
    //             $treeResponse['data']['rows'] ?? []
    //         )->contains(function ($row) use ($preferredMember) {
    //             return !empty($preferredMember['member_id'])
    //                 && (int) ($row['member_id'] ?? 0)
    //                     === (int) $preferredMember['member_id'];
    //         });

    //         if (!$isEligible) {
    //             throw \Illuminate\Validation\ValidationException::withMessages([
    //                 'preferred_placement_ba_id' =>
    //                     'Distributor could not be verified within the sponsor network.',
    //             ]);
    //         }
    //     }

    //     $baseBaId = preg_replace('/-001$/', '', $preferredId);

    //     $trackingCentres = [];

    //     foreach (['001', '002', '003'] as $tc) {
    //         $tcBaId = $baseBaId . '-' . $tc;

    //         $response = $tc === '001'
    //             ? $preferredResponse
    //             : $this->ignite->memberDetails($tcBaId);

    //         if (($response['code'] ?? null) !== ResultCode::OK->value) {
    //             continue;
    //         }

    //         $member = $response['data'] ?? [];

    //         if (empty($member['member_id'])) {
    //             continue;
    //         }

    //         $trackingCentres[] = [
    //             'label' => 'TC-' . $tc,
    //             'value' => $tc,
    //             'ba_id' => $tcBaId,

    //             'placement_sides' => [
    //                 [
    //                     'label' => 'Left',
    //                     'value' => 'left',
    //                     'side' => 1,
    //                     'placement_member_id' =>
    //                         (int) ($member['far_left_id']
    //                             ?? $member['member_id']),
    //                 ],
    //                 [
    //                     'label' => 'Right',
    //                     'value' => 'right',
    //                     'side' => 2,
    //                     'placement_member_id' =>
    //                         (int) ($member['far_right_id']
    //                             ?? $member['member_id']),
    //                 ],
    //             ],
    //         ];
    //     }

    //     $distributor = User::where(
    //         'distributor_id',
    //         $preferredId
    //     )->first();

    //     $sponsorName = $sponsorResponse['data']['fullname_masked'] ?? null;

    //     $distributorName = $preferredId === $sponsorId
    //         ? $sponsorName
    //         : ($preferredMember['fullname_masked'] ?? $distributor?->full_name);

    //     return [
    //         'sponsor_id' => $sponsorId,
    //         'preferred_placement_ba_id' => $preferredId,
    //         'fullname_masked' => $sponsorName,
    //         'distributor_name' => $distributorName,
    //         'tracking_centres' => $trackingCentres,
    //     ];
    // }


    private function getRegistrationPlacementOptions(
        string $sponsorId,
        string $preferredId,
        bool $allowDeepSearch = false
    ): array {

        // Normalize both IDs for internal placement.
        $sponsorId = $this->placementMainBaId($sponsorId);
        $preferredId = $this->placementMainBaId($preferredId);

        /*
        |--------------------------------------------------------------------------
        | Validate Sponsor Without TC Suffix
        |--------------------------------------------------------------------------
        */

        $sponsorValidationId = preg_replace(
            '/-001$/',
            '',
            $sponsorId
        );

        $sponsorResponse = $this->validatePlacementSponsor($sponsorId);

        if (
            (string) ($sponsorResponse['code'] ?? '') !==
            (string) ResultCode::OK->value
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'sponsor_id' => 'Unable to validate sponsor ID.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Verify Preferred Distributor
        |--------------------------------------------------------------------------
        */

        $preferredResponse = $this->getPlacementMemberDetails(
            $preferredId
        );

        if (
            (string) ($preferredResponse['code'] ?? '') !==
            (string) ResultCode::OK->value
            || empty($preferredResponse['data']['member_id'])
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'preferred_placement_ba_id' =>
                'Unable to verify preferred distributor.',
            ]);
        }

        $preferredMember = $preferredResponse['data'] ?? [];
        if (!$this->preferredNodeMatches($preferredMember, $preferredId, (int) $preferredMember['member_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'preferred_placement_ba_id' => 'Preferred distributor response did not match the requested BA ID.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Verify Preferred Distributor Within Sponsor Network
        |--------------------------------------------------------------------------
        */

        if ($preferredId !== $sponsorId) {
            $this->assertPreferredNetworkMember(
                $sponsorId, $preferredId, (int) $preferredMember['member_id'], $preferredMember, $allowDeepSearch
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Get Available Tracking Centres
        |--------------------------------------------------------------------------
        */

        $baseBaId = preg_replace('/-001$/', '', $preferredId);

        $trackingCentres = [];

        foreach (['001', '002', '003'] as $tc) {

            $tcBaId = $baseBaId . '-' . $tc;

            $response = $tc === '001'
                ? $preferredResponse
                : $this->getPlacementMemberDetails($tcBaId);

            if (
                (string) ($response['code'] ?? '') !==
                (string) ResultCode::OK->value
            ) {
                continue;
            }

            $member = $response['data'] ?? [];

            if (empty($member['member_id'])) {
                continue;
            }

            $trackingCentres[] = [
                'label' => 'TC-' . $tc,
                'value' => $tc,
                'ba_id' => $tcBaId,

                'placement_sides' => [
                    [
                        'label' => 'Left',
                        'value' => 'left',
                        'side' => 1,
                        'placement_member_id' =>
                        (int) (
                            $member['far_left_id']
                            ?? $member['member_id']
                        ),
                    ],
                    [
                        'label' => 'Right',
                        'value' => 'right',
                        'side' => 2,
                        'placement_member_id' =>
                        (int) (
                            $member['far_right_id']
                            ?? $member['member_id']
                        ),
                    ],
                ],
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Distributor Information
        |--------------------------------------------------------------------------
        */

        $distributor = User::whereIn('distributor_id', [
            $preferredId, preg_replace('/-001$/', '', $preferredId),
        ])->first();

        $sponsorName = $sponsorResponse['data']['fullname_masked'] ?? null;
        if (!$sponsorName) {
            $sponsorLocal = User::whereIn('distributor_id', [$sponsorId, $sponsorValidationId])->value('full_name');
            $sponsorName = $sponsorLocal ? Str::mask($sponsorLocal, '*', 2) : null;
        }
        $localName = $distributor?->full_name;
        $distributorName = $preferredId === $sponsorId
            ? $sponsorName
            : ($preferredMember['fullname_masked'] ?? null);
        if (!$distributorName && $localName) {
            $distributorName = Str::mask($localName, '*', 2);
        }

        /*
        |--------------------------------------------------------------------------
        | Final Response
        |--------------------------------------------------------------------------
        */

        return [
            'sponsor_id' => $sponsorId,
            'preferred_placement_ba_id' => $preferredId,
            'fullname_masked' => $sponsorName,
            'distributor_name' => $distributorName,
            'tracking_centres' => $trackingCentres,
        ];
    }


    // private function deliverRegistrationSms(string $phone, string $otp): void
    // {
    //     if (!app()->environment('testing') && !$this->airtelSmsService->sendOtp($phone, $otp)) {
    //         throw new \RuntimeException('Unable to send SMS OTP. Please try again.');
    //     }
    // }

    private function deliverRegistrationSms(
        string $phone,
        string $otp
    ): void {
        if (!$this->airtelSmsService->sendOtp($phone, $otp)) {
            throw new \RuntimeException(
                'Unable to send SMS OTP. Please try again.'
            );
        }
    }

    public function hqWithoutKit(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'page'     => 'nullable|integer|min:1',
                'per_page' => 'nullable|integer|min:1|max:500',
                'search'   => 'nullable|string|max:191',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Validation failed.',
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $perPage = (int) $request->input('per_page', 100);
            $kitProductId = 32;

            $query = User::query()
                ->select([
                    'users.id',
                    'users.distributor_id',
                    'users.full_name',
                    'users.email',
                    'users.phone',
                    'users.sponsor_id',
                    'users.account_type',
                    'users.distributor_status',
                    'users.is_registered',
                    'users.is_active',
                    'users.activation_date',
                    'users.registration_completed_at',
                    'users.created_at',
                ])
                ->where('users.account_type', 'distributor')
                ->where('users.is_registered', 1)
                ->whereNotNull('users.distributor_id')
                ->where('users.distributor_id', '!=', '')
                ->whereNotExists(function ($subQuery) use ($kitProductId) {
                    $subQuery->selectRaw('1')
                        ->from('orders')
                        ->join(
                            'order_lines',
                            'order_lines.order_id',
                            '=',
                            'orders.id'
                        )
                        ->whereColumn('orders.user_id', 'users.id')
                        ->where('order_lines.product_id', $kitProductId)
                        ->whereNotNull('orders.confirmed_at')
                        ->whereNull('orders.deleted_at')
                        ->whereNull('orders.cancelled_at')
                        ->whereNull('order_lines.cancelled_at')
                        ->whereNull('order_lines.buyback_refunded_at')
                        ->whereColumn(
                            'order_lines.quantity',
                            '>',
                            'order_lines.returned_quantity'
                        );
                });

            // Optional search
            if ($request->filled('search')) {
                $search = trim($request->input('search'));

                $query->where(function ($q) use ($search) {
                    $q->where('users.distributor_id', 'like', "%{$search}%")
                        ->orWhere('users.full_name', 'like', "%{$search}%")
                        ->orWhere('users.email', 'like', "%{$search}%")
                        ->orWhere('users.phone', 'like', "%{$search}%");
                });
            }

            $members = $query
                ->orderBy('users.id', 'asc')
                ->paginate($perPage);

            return response()->json([
                'status'  => true,
                'message' => 'Members without KIT fetched successfully.',
                'kit_product_id' => $kitProductId,
                'total_members'  => $members->total(),
                'data'           => $members->items(),
                'pagination'     => [
                    'current_page' => $members->currentPage(),
                    'per_page'     => $members->perPage(),
                    'total'        => $members->total(),
                    'last_page'    => $members->lastPage(),
                    'from'         => $members->firstItem(),
                    'to'           => $members->lastItem(),
                    'has_more'     => $members->hasMorePages(),
                ],
            ], 200);
        } catch (\Throwable $e) {

            Log::error('[HQ][WithoutKit] Failed to fetch members', [
                'error' => $e->getMessage(),
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'Unable to fetch members without KIT.',
            ], 500);
        }
    }

    // private function getPreferredDistributors(string $sponsorId): array
    // {
    //     $sponsorId = $this->placementMainBaId($sponsorId);

    //     $response = $this->ignite->binaryTree($sponsorId, 5);

    //     if (
    //         (string) ($response['code'] ?? '') !==
    //         (string) ResultCode::OK->value
    //     ) {
    //         throw \Illuminate\Validation\ValidationException::withMessages([
    //             'sponsor_id' => 'Unable to fetch sponsor network.',
    //         ]);
    //     }

    //     $rows = collect($response['data']['rows'] ?? [])
    //         ->filter(function ($row) {
    //             return !empty($row['ba_id'])
    //                 && str_ends_with($row['ba_id'], '-001');
    //         })
    //         ->unique('ba_id')
    //         ->values();

    //     $lookupIds = $rows->pluck('ba_id')
    //         ->flatMap(function ($baId) {
    //             return [
    //                 $baId,
    //                 preg_replace('/-001$/', '', $baId),
    //             ];
    //         })
    //         ->unique()
    //         ->values()
    //         ->all();

    //     $users = User::whereIn('distributor_id', $lookupIds)
    //         ->get(['distributor_id', 'full_name'])
    //         ->keyBy('distributor_id');

    //     return $rows->map(function ($row) use ($users, $sponsorId) {

    //         $baId = $row['ba_id'];
    //         $baseId = preg_replace('/-001$/', '', $baId);

    //         $localUser = $users->get($baId)
    //             ?? $users->get($baseId);

    //         return [
    //             'member_id' => $row['member_id'] ?? null,
    //             'ba_id' => $baId,
    //             'display_ba_id' => $baseId,
    //             'full_name' => $localUser?->full_name,
    //             'level' => $row['level'] ?? null,
    //             'is_sponsor' => $baId === $sponsorId,
    //             'label' => $baseId . (
    //                 $localUser?->full_name
    //                     ? ' - ' . $localUser->full_name
    //                     : ''
    //             ),
    //         ];

    //     })->values()->all();
    // }

    private function getPreferredDistributors(string $sponsorId, array $rows): array
    {
        $sponsorId = $this->placementMainBaId($sponsorId);
        $rows = collect($rows);

        /*
        |--------------------------------------------------------------------------
        | Filter Main BA Accounts Only
        |--------------------------------------------------------------------------
        |
        | AIA4940313          => Accept
        | AIA4940313-001      => Accept
        | AIA4940313-002      => Exclude
        | AIA4940313-003      => Exclude
        | AIA4940313-001-004  => Exclude
        | null               => Exclude
        |
        */

        $rows = $rows
            ->filter(function ($row) {

                $baId = strtoupper(trim(
                    (string) ($row['ba_id'] ?? '')
                ));

                if ($baId === '') {
                    return false;
                }

                return preg_match(
                    '/^[A-Z0-9]+(?:-001)?$/',
                    $baId
                ) === 1;
            })
            ->unique(function ($row) {
                return $this->placementMainBaId($row['ba_id']);
            })
            ->sortBy('level')
            ->values();

        // Prepare local database lookup IDs.
        $lookupIds = $rows->flatMap(function ($row) {

            $baId = $this->placementMainBaId($row['ba_id']);

            return [
                $baId,
                preg_replace('/-001$/', '', $baId),
            ];

        })->unique()->values()->all();

        // Fetch distributor names in a single database query.
        $users = User::whereIn('distributor_id', $lookupIds)
            ->get([
                'distributor_id',
                'full_name',
            ])
            ->keyBy('distributor_id');

        $distributors = $rows->map(function ($row) use (
            $users,
            $sponsorId
        ) {

            $baId = $this->placementMainBaId($row['ba_id']);

            $baseId = preg_replace('/-001$/', '', $baId);

            $localUser = $users->get($baId)
                ?? $users->get($baseId);

            $isSponsor = $baId === $sponsorId;

            // Mask names for the pre-registration endpoint.
            $fullName = $localUser?->full_name;

            $maskedName = $fullName
                ? \Illuminate\Support\Str::mask($fullName, '*', 2)
                : null;

            return [
                'member_id' => $row['member_id'] ?? null,
                'ba_id' => $baId,
                'display_ba_id' => $baseId,
                'full_name' => $maskedName,
                'level' => (int) ($row['level'] ?? 0),
                'is_sponsor' => $isSponsor,
                'label' => $baseId . (
                    $isSponsor
                        ? ' - Sponsor'
                        : ($maskedName ? ' - ' . $maskedName : '')
                ),
            ];

        })->values();

        return $distributors->all();
    }

    private function getSponsorBinaryTree(string $sponsorId): array
{
    $sponsorId = $this->placementMainBaId($sponsorId);

    $baseSponsorId = preg_replace('/-001$/', '', $sponsorId);

    foreach ([$sponsorId, $baseSponsorId] as $baId) {

        $response = $this->ignite->binaryTree($baId, 5);

        if (
            (string) ($response['code'] ?? '') !==
            (string) ResultCode::OK->value
        ) {
            continue;
        }

        $root = collect($response['data']['rows'] ?? [])
            ->first(fn ($row) =>
                (int) ($row['level'] ?? -1) === 0
            );

        $rootBaId = strtoupper(trim(
            (string) ($root['ba_id'] ?? '')
        ));

        if (
            !empty($root['member_id']) &&
            in_array(
                $rootBaId,
                [$sponsorId, $baseSponsorId],
                true
            )
        ) {
            return $response;
        }
    }

    throw \Illuminate\Validation\ValidationException::withMessages([
        'sponsor_id' => 'Unable to verify sponsor network.',
    ]);
}


    // A path contains only boundary nodes observed in the original sponsor's tree.
    // Cache is a lookup aid, never a substitute for fresh membership verification.
    private function preferredPathKey(string $sponsorId, string $preferredId): string
    {
        return 'placement:path:v1:' . hash('sha256', $sponsorId . '|' . $preferredId);
    }

    private function preferredNodeMatches(array $row, string $baId, int $memberId): bool
    {
        $actual = strtoupper(trim((string) ($row['ba_id'] ?? '')));
        $expected = strtoupper(trim($baId));
        // Only main BA IDs may be compared with or without -001.
        $sameId = $actual === $expected || (
            preg_match('/^[A-Z0-9]+(?:-001)?$/', $actual) === 1 &&
            preg_match('/^[A-Z0-9]+(?:-001)?$/', $expected) === 1 &&
            $this->placementMainBaId($actual) === $this->placementMainBaId($expected)
        );
        return $memberId > 0 && $sameId && (int) ($row['member_id'] ?? 0) === $memberId;
    }

    private function preferredSubtree(string $baId, int $memberId, ?float $timeout = null): array
    {
        // Preserve the exact TC ID. Main accounts alone may use a suffix fallback.
        $ids = [$baId];
        if (preg_match('/^[A-Z0-9]+(?:-001)?$/', $baId) === 1) {
            $ids[] = $this->placementMainBaId($baId);
            $ids[] = preg_replace('/-001$/', '', $baId);
        }
        foreach (array_unique($ids) as $id) {
            $response = $this->ignite->binaryTree($id, 5, $timeout);
            if ((string) ($response['code'] ?? '') !== (string) ResultCode::OK->value) {
                continue;
            }
            $rows = $response['data']['rows'] ?? [];
            $root = collect($rows)->first(fn ($row) => (int) ($row['level'] ?? -1) === 0);
            if (is_array($root) && $this->preferredNodeMatches($root, $baId, $memberId)) {
                return $rows;
            }
        }
        throw new \RuntimeException('Unable to retrieve verified placement subtree.');
    }

    private function preferredPathRows(string $sponsorId, array $path): array
    {
        // Limit synchronous requests: at most 20 expansions (100 further binary levels).
        if (count($path) > 20) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'preferred_placement_ba_id' => 'Placement expansion limit reached.',
            ]);
        }
        $rows = $this->getSponsorBinaryTree($sponsorId)['data']['rows'];
        $seen = [];
        foreach ($path as $anchor) {
            $id = (string) ($anchor['ba_id'] ?? '');
            $memberId = (int) ($anchor['member_id'] ?? 0);
            $valid = collect($rows)->contains(fn ($row) =>
                (int) ($row['level'] ?? -1) === 5 &&
                $this->preferredNodeMatches($row, $id, $memberId)
            );
            if (!$valid || isset($seen[$memberId])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'preferred_placement_ba_id' => 'Sponsor network changed. Verify and expand again.',
                ]);
            }
            $seen[$memberId] = true;
            $rows = $this->preferredSubtree($id, $memberId);
        }
        return $rows;
    }

    private function assertPreferredNetworkMember(string $sponsorId, string $preferredId, int $memberId, array $member = [], bool $allowDeepSearch = false): void
    {
        $rows = $this->preferredPathRows($sponsorId, []);
        $trace = [];
        $reason = '';
        if ($this->hasVerifiedPlacementAncestor($member, $rows, $trace, $reason)) {
            return;
        }
        $proof = Cache::get($this->preferredPathKey($sponsorId, $preferredId));
        if (is_array($proof) && (int) ($proof['member_id'] ?? 0) === $memberId && !empty($proof['path'])) {
            try {
                $proofRows = $this->preferredPathRows($sponsorId, $proof['path']);
                // Re-check the actual branch, including its known descendant IDs.
                if ($this->placementRowsContainTrace($proofRows, $trace)) return;
            } catch (\Throwable $e) {
                Cache::forget($this->preferredPathKey($sponsorId, $preferredId));
                Log::warning('[Placement membership] Cached branch no longer verifiable');
            }
        }
        $scan = ['path' => null, 'complete' => false, 'requests' => 0];
        // Extra upstream calls require a verified registration session.
        if ($allowDeepSearch) {
            $scan = $this->searchPlacementProof($rows, $trace);
            if ($scan['path'] !== null) {
                Cache::put($this->preferredPathKey($sponsorId, $preferredId), [
                    'member_id' => $memberId, 'path' => $scan['path'],
                ], now()->addHours(24));
                return;
            }
        }
        Log::warning('[Placement membership] Verification incomplete or rejected', [
            'sponsor_id' => $sponsorId, 'preferred_id' => $preferredId,
            'preferred_member_id' => $memberId, 'ancestor_reason' => $reason,
            'ancestor_count' => count($trace), 'deep_search_authorized' => $allowDeepSearch,
            'branch_requests' => $scan['requests'], 'scan_complete' => $scan['complete'],
        ]);
        $message = 'Distributor could not be verified within the sponsor network. ';
        if (!$allowDeepSearch) {
            $message .= 'Verify phone and email again if your placement session is missing.';
        } elseif ($scan['complete']) {
            $message .= 'The BA ID was not found in the accessible binary network. Confirm its placement with support.';
        } else {
            $message .= 'The network search is incomplete or an upstream branch is restricted. Verify sponsor and expand the network again if needed.';
        }
        throw \Illuminate\Validation\ValidationException::withMessages([
            'preferred_placement_ba_id' => $message,
        ]);
    }

    // Actual binary rows and documented far-end IDs prove descent. The trace
    // contains only the target and ancestors established by Ignite parent links.
    private function placementRowsContainTrace(array $rows, array $trace): bool
    {
        foreach ($rows as $row) {
            foreach (['member_id', 'far_left_id', 'far_right_id'] as $field) {
                $id = (int) ($row[$field] ?? 0);
                if ($id > 0 && isset($trace[$id])) return true;
            }
        }
        return false;
    }

    // Bounded BFS, following only actual visible boundary nodes. Save a path
    // for Step 2/7 to verify freshly rather than trusting browser input.
    private function searchPlacementProof(array $initialRows, array $trace): array
    {
        $queue = new \SplQueue();
        $seen = [];
        $complete = true;
        $enqueue = function (array $rows, array $path) use ($queue, &$seen, &$complete): void {
            foreach ($rows as $row) {
                if ((int) ($row['level'] ?? -1) !== 5 ||
                    (empty($row['far_left_id']) && empty($row['far_right_id']))) continue;
                $id = (int) ($row['member_id'] ?? 0);
                $ba = strtoupper(trim((string) ($row['ba_id'] ?? '')));
                if (!$id || !$ba || count($path) >= 20) { $complete = false; continue; }
                if (isset($seen[$id])) continue;
                $seen[$id] = true;
                $queue->enqueue(array_merge($path, [['ba_id' => $ba, 'member_id' => $id]]));
            }
        };
        $enqueue($initialRows, []);
        $deadline = microtime(true) + 8;
        $requests = 0;
        while (!$queue->isEmpty() && $requests < 12 && microtime(true) < $deadline) {
            $path = $queue->dequeue();
            $anchor = $path[count($path) - 1];
            $requests++;
            try {
                $rows = $this->preferredSubtree($anchor['ba_id'], $anchor['member_id'], max(0.1, min(2.5, $deadline - microtime(true))));
                if ($this->placementRowsContainTrace($rows, $trace)) {
                    return ['path' => $path, 'complete' => false, 'requests' => $requests];
                }
                $enqueue($rows, $path);
            } catch (\Throwable $e) {
                $complete = false;
            }
        }
        return ['path' => null, 'complete' => $complete && $queue->isEmpty(), 'requests' => $requests];
    }

    private function preferredExpansionPage(string $sponsorId, string $phone, array $rows, array $path): array
    {
        $offset = count($path) * 5;
        $options = $this->getPreferredDistributors($sponsorId, $rows);
        foreach ($options as &$option) {
            $option['level'] += $offset;
            // Keep the path for subsequent verification, Step 2 and Step 7.
            if ($path && !$option['is_sponsor'] && !empty($option['member_id'])) {
                Cache::put($this->preferredPathKey($sponsorId, $option['ba_id']), [
                    'member_id' => (int) $option['member_id'], 'path' => $path,
                ], now()->addHours(24));
            }
        }
        unset($option);
        $expansions = [];
        $limited = false;
        $seen = [];
        foreach ($rows as $row) {
            if ((int) ($row['level'] ?? -1) !== 5 ||
                (empty($row['far_left_id']) && empty($row['far_right_id']))) {
                continue;
            }
            $baId = strtoupper(trim((string) ($row['ba_id'] ?? '')));
            $memberId = (int) ($row['member_id'] ?? 0);
            if (!$baId || !$memberId || count($path) >= 20) {
                $limited = true;
                continue;
            }
            if (isset($seen[$memberId])) continue;
            $seen[$memberId] = true;
            $nextPath = array_merge($path, [['ba_id' => $baId, 'member_id' => $memberId]]);
            $token = Str::random(64);
            Cache::put('placement:expand:v1:' . hash('sha256', $token), [
                'sponsor_id' => $sponsorId,
                'phone' => $phone,
                'path' => $nextPath,
            ], now()->addMinutes(30));
            $expansions[] = [
                'ba_id' => $baId,
                'level' => $offset + 5,
                'expansion_token' => $token,
            ];
        }
        return [
            'preferred_distributors' => $options,
            'preferred_distributors_available' => true,
            'preferred_expansions' => $expansions,
            'has_more_preferred_distributors' => count($expansions) > 0,
            'preferred_network_limited' => $limited,
        ];
    }

    /** A separate, short-lived credential issued only after successful OTP verification. */
    private function issuePlacementAccessToken(User $user): ?string
    {
        if (!$user->phone_verified || !$user->email_verified_at || $user->is_registered || !$user->is_active) {
            return null;
        }
        $token = Str::random(64);
        Cache::put('placement:access:v1:' . hash('sha256', $token), [
            'user_id' => $user->id, 'phone' => preg_replace('/\D/', '', (string) $user->phone),
        ], now()->addHours(2));
        return $token;
    }

    private function hasPlacementAccess(Request $request): bool
    {
        if (!$request->filled('placement_access_token')) return false;
        $access = Cache::get('placement:access:v1:' . hash('sha256', (string) $request->placement_access_token));
        if (!is_array($access) || preg_replace('/\D/', '', (string) ($access['phone'] ?? '')) !== preg_replace('/\D/', '', (string) $request->phone)) return false;
        return User::whereKey($access['user_id'])->whereIn('phone', [$request->phone, '+' . ltrim($request->phone, '+'), ltrim($request->phone, '+')])
            ->where('is_registered', 0)->where('is_active', 1)->where('phone_verified', 1)
            ->whereNotNull('email_verified_at')->exists();
    }

    private function validatePlacementSponsor(string $sponsorId): array
    {
        $sponsorId = $this->placementMainBaId($sponsorId);
        $response = $this->ignite->validateSponsor($sponsorId);
        // Some deployments expect the base ID instead of the documented -001 form.
        if (in_array((int) ($response['code'] ?? -1), [2001, 3001], true)) {
            return $this->ignite->validateSponsor(preg_replace('/-001$/', '', $sponsorId));
        }
        return $response;
    }

    /** Verify a manually entered deep BA ID via actual binary parent links, not sponsor links. */
    private function hasVerifiedPlacementAncestor(array $member, array $verifiedRows, array &$trace = [], string &$reason = ''): bool
    {
        $trace = [];
        $seen = [];
        $deadline = microtime(true) + 8;
        for ($i = 0; $i < 100 && microtime(true) < $deadline; $i++) {
            $id = (int) ($member['member_id'] ?? 0);
            if (!$id || isset($seen[$id])) { $reason = 'invalid_or_cyclic_member'; return false; }
            $seen[$id] = true;
            $trace[$id] = true;
            if ($this->placementRowsContainTrace($verifiedRows, $trace)) return true;
            $parentId = (int) ($member['binary_parent_id'] ?? 0);
            if (!$parentId) { $reason = 'no_binary_parent'; return false; }
            if (isset($seen[$parentId])) { $reason = 'cyclic_parent'; return false; }
            // A parent ID from the authenticated Ignite reply is valid evidence
            // even if Ignite hides the corresponding BA ID.
            $trace[$parentId] = true;
            if ($this->placementRowsContainTrace($verifiedRows, $trace)) return true;
            $parentBa = strtoupper(trim((string) ($member['binary_parent_ba_id'] ?? '')));
            if ($parentBa === '') { $reason = 'parent_ba_hidden'; return false; }
            $ids = [$parentBa];
            if (preg_match('/^[A-Z0-9]+(?:-001)?$/', $parentBa)) {
                $ids[] = $this->placementMainBaId($parentBa);
                $ids[] = preg_replace('/-001$/', '', $parentBa);
            }
            $parent = null;
            foreach (array_unique($ids) as $candidate) {
                if (microtime(true) >= $deadline) break;
                try {
                    $response = $this->ignite->memberDetails($candidate, max(0.1, min(2.5, $deadline - microtime(true))));
                    $data = $response['data'] ?? null;
                    if ((string) ($response['code'] ?? '') === (string) ResultCode::OK->value &&
                        is_array($data) && $this->preferredNodeMatches($data, $parentBa, $parentId)) {
                        $parent = $data;
                        break;
                    }
                } catch (\Throwable $e) { $reason = 'parent_lookup_failed'; }
            }
            if ($parent === null) { $reason = $reason ?: 'parent_lookup_refused_or_mismatch'; return false; }
            $member = $parent;
        }
        $reason = 'ancestor_search_budget';
        return false;
    }

    /** Follow every reachable boundary automatically, with a continuation for large networks. */
    private function collectPreferredTree(string $sponsorId, string $phone, array $initialRows, array $initialPath, ?string $preferredId = null): array
    {
        $rowsById = [];
        $optionsById = [];
        $pending = [];
        $expanded = [];
        $limited = false;
        $root = collect($initialRows)->first(fn ($row) => (int) ($row['level'] ?? -1) === 0);
        if (!is_array($root) || empty($root['member_id'])) {
            throw new \RuntimeException('Missing binary tree root.');
        }
        $rootId = (int) $root['member_id'];
        $absorb = function (array $rows, array $path) use ($sponsorId, $phone, &$rowsById, &$optionsById, &$pending, &$expanded, &$limited): void {
            $offset = count($path) * 5;
            $page = $this->preferredExpansionPage($sponsorId, $phone, $rows, $path);
            $limited = $limited || $page['preferred_network_limited'];
            foreach ($rows as $row) {
                $id = (int) ($row['member_id'] ?? 0);
                if (!$id) continue;
                $row['level'] = $offset + (int) ($row['level'] ?? 0);
                $rowsById[$id] = $row;
            }
            foreach ($page['preferred_distributors'] as $option) {
                $optionsById[$option['ba_id']] = $option;
            }
            foreach ($page['preferred_expansions'] as $expansion) {
                $anchor = collect($rows)->first(fn ($row) =>
                    (int) ($row['level'] ?? -1) === 5 &&
                    strtoupper(trim((string) ($row['ba_id'] ?? ''))) === $expansion['ba_id']);
                if (!is_array($anchor)) continue;
                $id = (int) $anchor['member_id'];
                if (isset($expanded[$id]) || isset($pending[$id])) continue;
                $pending[$id] = [
                    'path' => array_merge($path, [['ba_id' => $expansion['ba_id'], 'member_id' => $id]]),
                    'expansion' => $expansion,
                ];
            }
        };
        $absorb($initialRows, $initialPath);
        $deadline = microtime(true) + 8;
        $attempts = 0;
        $queue = array_keys($pending);
        while ($queue && $attempts < 12 && microtime(true) < $deadline) {
            $id = array_shift($queue);
            if (!isset($pending[$id]) || isset($expanded[$id])) continue;
            $entry = $pending[$id];
            $anchor = $entry['path'][count($entry['path']) - 1];
            $attempts++;
            try {
                $more = $this->preferredSubtree($anchor['ba_id'], $id, max(0.1, min(3.0, $deadline - microtime(true))));
                $expanded[$id] = true;
                unset($pending[$id]);
                $before = array_keys($pending);
                $absorb($more, $entry['path']);
                $queue = array_merge($queue, array_values(array_diff(array_keys($pending), $before)));
            } catch (\Throwable $e) {
                // Preserve the cursor; a temporary upstream failure is not an empty branch.
                Log::warning('[Placement tree] Branch unavailable', ['error' => $e->getMessage()]);
            }
        }
        $children = [];
        foreach ($rowsById as $id => $row) {
            $parent = (int) ($row['binary_parent_id'] ?? 0);
            $side = (int) ($row['binary_side'] ?? 0);
            if ($id !== $rootId && isset($rowsById[$parent]) && in_array($side, [1, 2], true)) {
                $children[$parent][$side] = $id;
            }
        }
        $seen = [];
        $build = function (int $id) use (&$build, &$seen, &$limited, $rowsById, $children, $optionsById, $pending): ?array {
            if (isset($seen[$id]) || !isset($rowsById[$id])) { $limited = true; return null; }
            $seen[$id] = true;
            $row = $rowsById[$id];
            $ba = strtoupper(trim((string) ($row['ba_id'] ?? '')));
            $main = $ba !== '' && preg_match('/^[A-Z0-9]+(?:-001)?$/', $ba) === 1;
            $option = $main ? ($optionsById[$this->placementMainBaId($ba)] ?? null) : null;
            $left = isset($children[$id][1]) ? $build($children[$id][1]) : null;
            $right = isset($children[$id][2]) ? $build($children[$id][2]) : null;
            $leftMore = $left === null && !empty($row['far_left_id']);
            $rightMore = $right === null && !empty($row['far_right_id']);
            if (($leftMore || $rightMore) && !isset($pending[$id])) $limited = true;
            return [
                'ba_id' => $ba !== '' ? $ba : null,
                'full_name' => $option['full_name'] ?? null,
                'level' => (int) $row['level'],
                'is_selectable' => $option !== null,
                'is_external' => $ba === '',
                'left' => $left, 'right' => $right,
                'left_has_more' => $leftMore, 'right_has_more' => $rightMore,
                'expansion_token' => $pending[$id]['expansion']['expansion_token'] ?? null,
            ];
        };
        $tree = $build($rootId);
        $find = function (?array $node) use (&$find, $preferredId): ?array {
            if (!$node || !$preferredId) return null;
            $ba = (string) ($node['ba_id'] ?? '');
            if ($ba !== '' && $node['is_selectable'] && $this->placementMainBaId($ba) === $preferredId) return $node;
            return $find($node['left']) ?? $find($node['right']);
        };
        $preferredTree = $find($tree);
        $options = array_values($optionsById);
        usort($options, fn ($a, $b) => $a['level'] <=> $b['level']);
        return [
            'preferred_distributors' => $options,
            'preferred_distributors_available' => true,
            'preferred_expansions' => array_values(array_column($pending, 'expansion')),
            'has_more_preferred_distributors' => !empty($pending),
            'preferred_network_limited' => $limited,
            'tree_complete' => !$limited && empty($pending),
            'binary_tree' => $tree,
            'preferred_binary_tree' => $preferredTree,
            'loaded_node_count' => count($seen),
        ];
    }

    private function expandPreferredDistributors(Request $request, string $sponsorId, bool $fullTreeAccess = false): JsonResponse
    {
        $access = Cache::get('placement:expand:v1:' . hash('sha256', $request->expansion_token));
        if (!is_array($access) || ($access['sponsor_id'] ?? null) !== $sponsorId ||
            ($access['phone'] ?? null) !== (string) $request->phone || empty($access['path'])) {
            return response()->json([
                'status' => false, 'message' => 'Invalid or expired expansion. Verify sponsor again.',
            ], 403);
        }
        // Existing registration uses phone-only identification. Check eligibility,
        // but this is not authentication of the caller's identity.
        $eligible = User::whereIn('phone', [$request->phone, '+' . ltrim($request->phone, '+'), ltrim($request->phone, '+')])
            ->where('is_registered', 0)->where('phone_verified', 1)
            ->whereNotNull('email_verified_at')->exists();
        if (!$eligible) {
            return response()->json([
                'status' => false, 'message' => 'Complete phone and email verification first.',
            ], 403);
        }
        $sponsor = $this->validatePlacementSponsor($sponsorId);
        if ((string) ($sponsor['code'] ?? '') !== (string) ResultCode::OK->value) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'sponsor_id' => 'Unable to validate sponsor ID.',
            ]);
        }
        $rows = $this->preferredPathRows($sponsorId, $access['path']);
        $page = $fullTreeAccess
            ? $this->collectPreferredTree($sponsorId, (string) $request->phone, $rows, $access['path'])
            : $this->preferredExpansionPage($sponsorId, (string) $request->phone, $rows, $access['path']);
        $page['full_tree_access'] = $fullTreeAccess;
        return response()->json([
            'status' => true,
            'message' => 'Preferred distributor network expanded successfully.',
            'data' => array_merge([
                'sponsor_id' => $sponsorId,
                'expanded_ba_id' => $access['path'][count($access['path']) - 1]['ba_id'],
            ], $page),
        ]);
    }
}
