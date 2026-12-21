<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MemberProfile\DuplicateGuard;
use App\Services\MemberProfile\Identifiers;
use App\Services\MemberProfile\MemberProfileException;
use App\Services\MemberProfile\MemberProfileService as Svc;
use App\Services\MemberProfile\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Distributor self-service: complete the details that are missing for an existing BA ID.
 * Public routes (no login); ownership is proved by an OTP sent to a contact already on file.
 * Header for every call after /verify:  X-Member-Token: <token>
 */
class MemberProfileController extends Controller
{
    public function __construct(private Svc $svc)
    {
    }

    private function run(callable $fn): JsonResponse
    {
        try {
            if (!config('member_profile.enabled', true)) throw new MemberProfileException('PORTAL_DISABLED', 503);
            $status = 200;
            $body = ['status' => true] + $fn();
        } catch (MemberProfileException $e) {
            $status = $e->httpStatus;
            $body = ['status' => false, 'code' => $e->errorCode] + ($e->details ?: []);
        } catch (ValidationException $e) {
            $status = 422;
            $body = ['status' => false, 'code' => 'VALIDATION_FAILED', 'errors' => $e->errors()];
        } catch (\Throwable $e) {
            $status = 503;
            $body = ['status' => false, 'code' => 'UNAVAILABLE'];
            Log::warning('[MemberProfile] failed', ['class' => get_class($e), 'line' => $e->getLine()]);
        }
        return response()->json($body, $status)->header('Cache-Control', 'private, no-store');
    }

    private function member(Request $r): User
    {
        $t = (string) $r->header('X-Member-Token');
        $rec = strlen($t) >= 40 ? Cache::get('mp:tok:' . hash('sha256', $t)) : null;
        $u = is_array($rec) ? User::query()->useWritePdo()->find($rec['user_id']) : null;
        if (!$u || $u->account_type !== 'distributor') throw new MemberProfileException('SESSION_EXPIRED', 401);
        return $u;
    }

    private function input(Request $r, array $rules): array
    {
        return Validator::make($r->all(), $rules)->validate();
    }

    // 1 -------------------------------------------------- BA ID -> OTP to a contact on file
    public function start(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $in = $this->input($r, ['ba_id' => 'required|string|max:60', 'channel' => 'nullable|in:email,phone']);
            $base = Identifiers::baseBa($in['ba_id']);
            $generic = ['sent' => true, 'session_id' => (string) Str::uuid(), 'message' => 'If this BA ID is eligible, an OTP has been sent.'];
            if (!$base) return $generic;

            $key = 'mp:start:' . hash('sha256', $base) . ':' . now()->format('YmdH');
            Cache::add($key, 0, 3600);
            if (Cache::increment($key) > (int) config('member_profile.starts_per_hour', 5)) {
                throw new MemberProfileException('TOO_MANY_REQUESTS', 429);
            }
            $u = Svc::findUser($base);
            if (!$u || Svc::blockedReason($u, Svc::profile($u))) return $generic;

            $channels = array_filter([
                'phone' => Identifiers::phone($u->phone),
                'email' => Identifiers::email($u->email),
            ]);
            if (!$channels) throw new MemberProfileException('NO_CONTACT_ON_FILE', 422);
            $ch = $in['channel'] ?? (count($channels) === 1 ? array_key_first($channels) : null);
            if (!$ch) {
                return ['sent' => false, 'needs_channel' => true, 'channels' => collect($channels)->map(fn($v, $k) => [
                    'channel' => $k, 'hint' => $k === 'phone' ? Identifiers::maskPhone($v) : Identifiers::maskEmail($v)])->values()->all()];
            }
            if (!isset($channels[$ch])) throw new MemberProfileException('CHANNEL_NOT_ON_FILE', 422);

            $sid = (string) Str::uuid();
            OtpService::issue('login:' . $sid, ['user_id' => $u->id, 'channel' => $ch, 'value' => $channels[$ch]], $ch, $channels[$ch], $u);
            return ['sent' => true, 'session_id' => $sid, 'channel' => $ch,
                'hint' => $ch === 'phone' ? Identifiers::maskPhone($channels[$ch]) : Identifiers::maskEmail($channels[$ch]),
                'expires_in' => (int) config('member_profile.otp_minutes', 10) * 60];
        });
    }

    // 2 -------------------------------------------------- OTP -> token
    public function verify(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $in = $this->input($r, ['session_id' => 'required|uuid', 'otp' => 'required|digits:6']);
            $meta = OtpService::check('login:' . $in['session_id'], $in['otp']);
            $u = User::query()->useWritePdo()->findOrFail($meta['user_id']);
            if (Svc::blockedReason($u, Svc::profile($u))) throw new MemberProfileException('PROFILE_LOCKED', 403);
            $field = $meta['channel'] === 'phone' ? 'phone' : 'email';
            $marked = true;
            try {
                $this->svc->applyVerifiedContact($u, $field, $meta['value'], $r->ip());
            } catch (MemberProfileException $e) {
                if (!str_starts_with($e->errorCode, 'DUPLICATE_')) throw $e;
                $marked = false;   // contact is shared with another account: do not mark it verified
            }
            $token = Str::random(64);
            Cache::put('mp:tok:' . hash('sha256', $token), ['user_id' => $u->id], now()->addMinutes((int) config('member_profile.session_minutes', 45)));
            return ['token' => $token, 'expires_in' => (int) config('member_profile.session_minutes', 45) * 60,
                'contact_marked_verified' => $marked, 'profile' => Svc::state($u)];
        });
    }

    // 3 -------------------------------------------------- what is missing / read-only
    public function status(Request $r): JsonResponse
    {
        return $this->run(fn() => ['profile' => Svc::state($this->member($r))]);
    }

    // 4 -------------------------------------------------- sections (blank fields only)
    public function personal(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $u = $this->member($r);
            $in = $this->input($r, [
                'title' => 'nullable|in:Mr.,Mrs.,Ms.,Dr.,Smt.,Sri.,Kumari',
                'full_name' => ['nullable', 'string', 'min:2', 'max:191', 'regex:/^[\p{L}][\p{L} .\'-]*$/u'],
                'date_of_birth' => 'nullable|date_format:Y-m-d|after:1900-01-01|before_or_equal:' . now()->subYears(18)->format('Y-m-d'),
            ]);
            return ['result' => $this->svc->savePersonal($u, $in, $r->ip()), 'profile' => Svc::state($u)];
        });
    }

    public function contactOtp(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $u = $this->member($r);
            $in = $this->input($r, ['field' => 'required|in:phone,email', 'value' => 'required|string|max:191']);
            $f = $in['field'];
            $val = $f === 'phone' ? Identifiers::phone($in['value']) : Identifiers::email($in['value']);
            if (!$val) throw new MemberProfileException($f === 'phone' ? 'INVALID_PHONE' : 'INVALID_EMAIL', 422);
            $st = Svc::state($u)['sections']['contact'];
            $onFile = Identifiers::blank($u->$f) ? null : ($f === 'phone' ? Identifiers::phone($u->$f) : Identifiers::email($u->$f));
            if ($onFile !== null && ($onFile !== $val || $st[$f . '_verified']['filled'])) throw new MemberProfileException('FIELD_ALREADY_SET', 409);
            $limit = 'mp:cotp:' . $u->id . ':' . $f . ':' . now()->format('YmdH');
            Cache::add($limit, 0, 3600);
            if (Cache::increment($limit) > 5) throw new MemberProfileException('TOO_MANY_REQUESTS', 429);
            DuplicateGuard::contact($f, $val, $u->id);   // tell the member now, before an OTP is spent
            OtpService::issue('contact:' . $u->id . ':' . $f, ['field' => $f, 'value' => $val], $f, $val, $u);
            return ['sent' => true, 'field' => $f, 'expires_in' => (int) config('member_profile.otp_minutes', 10) * 60];
        });
    }

    public function contactVerify(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $u = $this->member($r);
            $in = $this->input($r, ['field' => 'required|in:phone,email', 'otp' => 'required|digits:6']);
            $meta = OtpService::check('contact:' . $u->id . ':' . $in['field'], $in['otp']);
            return ['result' => $this->svc->applyVerifiedContact($u, $meta['field'], $meta['value'], $r->ip()), 'profile' => Svc::state($u)];
        });
    }

    public function identity(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $u = $this->member($r);
            $max = (int) config('member_profile.doc_max_kb', 5120);
            $in = $this->input($r, [
                'aadhaar_number' => 'nullable|string|max:20', 'pan_number' => 'nullable|string|max:12',
                'aadhaar_doc' => "nullable|file|mimetypes:image/jpeg,image/png,application/pdf|max:$max",
                'pan_doc' => "nullable|file|mimetypes:image/jpeg,image/png,application/pdf|max:$max",
            ]);
            if (!array_filter([$in['aadhaar_number'] ?? null, $in['pan_number'] ?? null]) && !$r->hasFile('aadhaar_doc') && !$r->hasFile('pan_doc')) {
                throw new MemberProfileException('NOTHING_TO_SAVE', 422);
            }
            $files = array_filter(['aadhaar_doc' => $r->file('aadhaar_doc'), 'pan_doc' => $r->file('pan_doc')]);
            return ['result' => $this->svc->saveIdentity($u, $in, $files, $r->ip()), 'profile' => Svc::state($u)];
        });
    }

    public function bank(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $u = $this->member($r);
            $has = Svc::filled('bank_account', $u, Svc::profile($u));   // account number already on file: not asked again
            $in = $this->input($r, [
                'account' => [$has ? 'nullable' : 'required', 'string', 'regex:/^[0-9]{6,34}$/D'],
                'account_confirmation' => $has ? 'nullable|same:account' : 'required|same:account',
                'ifsc' => ['required', 'string', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/D'],
                'bank_name' => 'required|string|max:191', 'branch_name' => 'required|string|max:191',
                'account_type' => 'required|in:savings,current',
            ]);
            return ['result' => $this->svc->saveBank($u, $in, $r->ip()), 'profile' => Svc::state($u)];
        });
    }

    public function location(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $u = $this->member($r);
            $in = $this->input($r, [
                'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180',
                'city' => 'required|string|max:150', 'state' => 'required|string|max:150', 'pincode' => 'required|digits:6',
                'location_consent' => 'required|accepted',
            ]);
            return ['result' => $this->svc->saveLocation($u, $in, $r->ip()), 'profile' => Svc::state($u)];
        });
    }

    // 5 -------------------------------------------------- review + submit
    public function review(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $st = Svc::state($this->member($r));
            return ['profile' => $st, 'can_submit' => $st['profile_complete'] && !$st['blocked'],
                'declarations' => ['accept_terms', 'accept_agreement', 'accept_code_of_conduct', 'location_consent', 'confirm_details']];
        });
    }

    public function submit(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $u = $this->member($r);
            $this->input($r, ['accept_terms' => 'required|accepted', 'accept_agreement' => 'required|accepted',
                'accept_code_of_conduct' => 'required|accepted', 'location_consent' => 'required|accepted', 'confirm_details' => 'required|accepted']);
            $res = $this->svc->submit($u, $r->all(), $r->ip());
            return ['result' => $res, 'profile' => Svc::state($u)];
        });
    }
}
