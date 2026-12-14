<?php
namespace App\Http\Middleware;

use App\Http\Controllers\API\AuthController;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class RequireResolvedPortalIdentity
{
    public function handle(Request $request, Closure $next)
    {
        // Public authentication must work even if the browser sends a stale token.
        $route = $request->route();
        $action = $route?->getActionMethod();
        $public = ['sendOtp','verifyOtp','completeCustomerRegistration','checkUserStatus','sendVerificationOtp','resendOtp',
            'verifyPhoneOtp','verifyEmailOtp','distributorStep1Personal','checkDistributorAndGenerateSponsor','verifySponsor',
            'verifyPlacementDistributor','distributorStep2Sponsor','distributorStep3Aadhaar','distributorStep4Pan',
            'distributorStep5Bank','distributorStep6Location','distributorStep7Submit','getStepData','getDistributorProgress',
            'distributorLogin','forgotPassword','verifyResetOtp','resetPassword','refreshToken','logout',
            'initiateDigiLocker','completeDigiLocker','startCustomerIdentityCorrection','identityCorrection','getLocationByPincode'];
        if ($route?->getControllerClass() === AuthController::class && in_array($action,$public,true)) { return $next($request); }
        if ($request->isMethod('OPTIONS')) { return $next($request); }
        try {
            $principal = Auth::guard('sanctum')->user();
            if ($principal instanceof User && in_array($principal->account_type,['customer','distributor'],true)) {
                $fresh = User::query()->useWritePdo()->find($principal->id);
                if (!$fresh) { return response()->json(['status'=>false,'code'=>'ACCOUNT_UNAVAILABLE','message'=>'Please sign in again.'],401); }
                // app(AuthController::class)->enforcePortalIdentity($fresh);
            }
        } catch (ValidationException $e) {
            return response()->json(['status'=>false,'code'=>$request->attributes->get('registration_conflict_code','IDENTITY_REVIEW_REQUIRED'),
                'message'=>$e->getMessage(),'portal_access'=>false],$e->status);
        } catch (\Throwable $e) {
            Log::warning('[AUTH][PORTAL_GATE_FAILED]',['exception'=>get_class($e)]);
            return response()->json(['status'=>false,'code'=>'AUTH_UNAVAILABLE','message'=>'Unable to verify account access. Try again later.'],503);
        }
        return $next($request);
    }
}
