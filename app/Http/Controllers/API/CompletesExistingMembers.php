<?php
namespace App\Http\Controllers\API;

use App\Models\{Admin,User,DistributorProfile};
use App\Services\Identity\{DigiLockerClient as Provider,VerifiedKyc as K,RegistrationContact as Contact};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Crypt,Hash,Mail,Cache,Validator};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\QueryException;

/** Mixed into AuthController to share its BA, portal and KYC checks. */
trait CompletesExistingMembers
{
    private function mcResponse(callable $run)
    {
        $status=200;
        try {
            $body=['status'=>true]+$run();
        } catch (ValidationException $e) {
            $status=$e->status;
            $body=['status'=>false,'code'=>'CHECK_FAILED','errors'=>$e->errors()];
        } catch (\Throwable $e) {
            $status=$e instanceof QueryException && ($e->errorInfo[1]??0)==1062 ? 409 : 503;
            $body=['status'=>false,'code'=>$status===409?'IDENTITY_CONFLICT':'COMPLETION_UNAVAILABLE'];
            self::runLogSafely(fn()=>logger()->warning('Member completion failed',['class'=>get_class($e),'line'=>$e->getLine()]));
        }
        return response()->json($body,$status)->header('Cache-Control','private, no-store');
    }

    private function mcRequire($ok,string $error='REVIEW_REQUIRED',int $status=409): void
    {
        if (!$ok) throw ValidationException::withMessages(['completion'=>$error])->status($status);
    }

    private function mcAdmin(Request $r): Admin
    {
        $admin=$r->user();
        $this->mcRequire($admin instanceof Admin && $admin->hasPermission(config('digilocker.approval_permission','kyc.approve')),
            'FORBIDDEN',403);
        return $admin;
    }

    private function mcFind(string $ba,bool $lock=false): array
    {
        $base=$this->registrationBaBase($ba);
        $this->mcRequire(preg_match('/^[A-Z0-9]{1,50}$/D',$base),'INVALID_BA',422);
        $query=User::query()->useWritePdo()->whereIn(DB::raw('UPPER(TRIM(distributor_id))'),[$base,$base.'-001']);
        if ($lock) $query->where('idk_kyc_ba_key',$base)->lockForUpdate();
        $matches=$query->limit(2)->get();
        $this->mcRequire($matches->count()>0,'MEMBER_NOT_FOUND',404);
        $this->mcRequire($matches->count()===1,'BA_CONFLICT');
        $u=$matches->first();
        $this->mcRequire($u->account_type==='distributor','NOT_DISTRIBUTOR');
        $profiles=DistributorProfile::query()->useWritePdo()->where('user_id',$u->id);
        if ($lock) $profiles->lockForUpdate();
        $rows=$profiles->limit(2)->get();
        $this->mcRequire($rows->count()<2,'PROFILE_CONFLICT');
        return [$u,$rows->first()];
    }

    private function mcSnapshot($u,$p): string
    {
        return hash_hmac('sha256',serialize([$u->getRawOriginal(),$p?->getRawOriginal()]),config('app.key'));
    }

    private function mcEligible(User $u,?DistributorProfile $p): void
    {
        $this->mcRequire($u->is_active && in_array($u->distributor_status,['pending','active'],true),'ACCOUNT_RESTRICTED',403);
        $this->mcRequire(!$u->is_registered || !$u->signup_completed || !$p?->registration_completed || $u->registration_step<7
            || !$u->password || !$u->phone_verified || !$u->email_verified_at || !$p?->bank_verified || !$p?->pan_verified
            || !$p?->aadhaar_verified || !$p?->location_consent,'ALREADY_COMPLETE');
        $this->mcRequire(!$p || (in_array($p->application_status,['draft','submitted','under_review'],true)
            && $p->kyc_status==='pending' && !$p->withdrawn_at),'PROFILE_REVIEW_REQUIRED');
        $this->assertUniqueRegistrationBa($u,$u->distributor_id);
        foreach (['registration_pending_applications','registration_manual_kyc_reviews','registration_manual_application_details',
            'idk_manual_verified_evidence','idk_kyc_evidence','legacy_kyc_document_resubmissions','rejected_users'] as $table) {
            $this->mcRequire(!DB::table($table)->useWritePdo()->where('user_id',$u->id)->exists(),'EXISTING_REVIEW_OR_EVIDENCE');
        }
        $this->mcRequire(!$p?->type_of_entity || $p->type_of_entity==='individual','ENTITY_REVIEW');
        $this->mcRequire(!$u->complete_aadhar_card && !$p?->encrypted_aadhaar && !$p?->aadhaar_hash
            && !$p?->aadhaar_verified && !$p?->pan_verified && !$p?->bank_verified,'HISTORICAL_KYC_REVIEW');
        $this->mcRequire(!DB::table('correction_requests')->useWritePdo()->where('user_id',$u->id)
            ->whereIn('status',['pending','approved'])->exists(),'OPEN_CORRECTION');
    }

    public function completionRead(Request $r,string $ba,Provider $api)
    {
        return $this->mcResponse(function()use($r,$ba,$api) {
            $this->mcAdmin($r);
            [$u,$p]=$this->mcFind($ba);
            $missing=[];
            foreach (['full_name','email','phone','date_of_birth','password','sponsor_id','email_verified_at','phone_verified_at'] as $f)
                if (blank($u->$f)) $missing[]=$f;
            foreach (['aadhaar_verified','pan_verified','bank_verified','location_consent','registration_completed'] as $f)
                if (!$p?->$f) $missing[]=$f;
            $block=null;
            try { $this->mcEligible($u,$p); } catch (ValidationException $e) { $block=$e->errors(); }
            $case=DB::table('member_completions')->useWritePdo()->where('user_id',$u->id)
                ->where('expires_at','>',now())->whereIn('state',['otp','verified','submitted'])->latest('created_at')->first();
            $review=null;
            if ($case && $case->state==='submitted') {
                $d=$this->mcDecode($case);
                $review=['name'=>$d['full_name'],'phone_suffix'=>substr($d['phone'],-4),'bank_suffix'=>substr($d['account'],-4),
                    'email_hint'=>substr($d['email'],0,1).'***','ticket'=>$case->ticket,'id'=>$case->id];
            }
            return ['ba_id'=>$u->distributor_id,'is_registered'=>(bool)$u->is_registered,'step'=>$u->registration_step,
                'member_status'=>$u->distributor_status,'kyc_status'=>$p?->kyc_status,'missing'=>$missing,
                'phone_suffix'=>$u->phone?substr($u->phone,-4):null,'email_hint'=>$u->email?substr($u->email,0,1).'***':null,
                'case_id'=>$case?->id,'blocked_by'=>$block,'state'=>$case?->state,'review'=>$review,'readiness'=>$api->readinessReport(),
                'mode'=>config('registration_kyc.mode','digilocker')];
        });
    }

    private function mcInput(Request $r,array $rules): array
    {
        $this->mcRequire($r->isJson() && !$r->query() && !array_diff(array_keys($r->all()),array_keys($rules),['action']),
            'UNEXPECTED_INPUT',422);
        return Validator::make($r->all(),$rules)->validate();
    }

    private function mcReady(Provider $api): void
    {
        $this->mcRequire(config('registration_kyc.mode','digilocker')==='digilocker','PROVIDER_ON_HOLD',503);
        $api->ready();
        $indexes=collect(DB::select('SHOW INDEX FROM users',[],false))->where('Non_unique',0)->pluck('Key_name')->all();
        $this->mcRequire(!array_diff(['mc_phone','mc_email','mc_ba'],$indexes),'INDEXES_REQUIRED',503);
    }

    public function completionWrite(Request $r,string $ba,Provider $api)
    {
        return $this->mcResponse(function()use($r,$ba,$api) {
            $admin=$this->mcAdmin($r);
            [$u,$p]=$this->mcFind($ba);
            if ($r->input('action')==='cancel') {
                $in=$this->mcInput($r,['id'=>'required|string|uuid']);
                $this->mcRequire(DB::table('member_completions')->where('id',$in['id'])->where('user_id',$u->id)
                    ->whereIn('state',['otp','verified','submitted'])->update(['state'=>'cancelled','payload'=>null,
                    'cancelled_by'=>$admin->id,'cancelled_at'=>now()])===1,'CASE_NOT_OPEN');
                return ['state'=>'cancelled'];
            }
            $this->mcEligible($u,$p);
            $this->mcReady($api);
            if ($r->input('action')==='approve') {
                $in=$this->mcInput($r,['id'=>'required|uuid','ownership_confirmed'=>'required|accepted']);
                return $this->mcApprove($u,$admin,$in['id']);
            }
            $this->mcRequire($r->input('action')==='start','INVALID_ACTION',422);
            $d=$this->mcInput($r,['ticket'=>'required|string|regex:/^[A-Za-z0-9_-]{3,64}$/D',
                'ownership_confirmed'=>'required|accepted','full_name'=>'required|string|max:191',
                'date_of_birth'=>'required|date_format:Y-m-d|before_or_equal:-18 years',
                'email'=>'required|string|email|max:191','phone'=>'required|string|max:32']);
            $d['phone']=Contact::phoneKey($d['phone']);
            $d['email']=Contact::emailKey($d['email']);
            $this->mcRequire(preg_match('/^\+91[6-9][0-9]{9}$/D',$d['phone']),'INVALID_PHONE',422);
            $this->mcRequire((!$u->email || Contact::emailKey($u->email)===$d['email'])
                && (!$u->phone || Contact::phoneKey($u->phone)===$d['phone'])
                && (!$u->full_name || K::name($u->full_name)===K::name($d['full_name']))
                && (!$u->date_of_birth || K::dob($u->date_of_birth)===$d['date_of_birth']),'EXISTING_IDENTITY_MISMATCH');
            $this->mcContacts($u,$d);
            $this->migrationMember($this->registrationBaBase($u->distributor_id));
            $id=(string)Str::uuid();
            $d['ba']=$u->distributor_id;
            $email=(string)random_int(100000,999999);
            $sms=(string)random_int(100000,999999);
            $d['proof']=hash_hmac('sha256',$id.$email.$sms,config('app.key'));
            DB::transaction(function()use($id,$admin,$u,$p,$d){
                User::whereKey($u->id)->lockForUpdate()->firstOrFail();
                $q=DB::table('member_completions')->where('user_id',$u->id);
                $this->mcRequire(!(clone $q)->where('expires_at','>',now())->where(function($q){
                    $q->whereIn('state',['verified','submitted'])->orWhere('created_at','>',now()->subMinute());
                })->exists(),'CASE_IN_PROGRESS',429);
                $q->whereIn('state',['otp','verified','submitted'])->update(['state'=>'cancelled','payload'=>null]);
                DB::table('member_completions')->insert(['id'=>$id,'started_by'=>$admin->id,'user_id'=>$u->id,
                    'ticket'=>$d['ticket'],'snapshot'=>$this->mcSnapshot($u,$p),'payload'=>$this->mcEncode($d),
                    'state'=>'otp','created_at'=>now(),'expires_at'=>now()->addMinutes(10)]);
            });
            try {
                $this->deliverRegistrationSms($d['phone'],$sms);
                Mail::mailer('mailgun')->to($d['email'])->send(new \App\Mail\EmailVerificationOtpMail($u,$email));
            } catch (\Throwable $e) {
                DB::table('member_completions')->where('id',$id)->where('state','otp')->update(['state'=>'failed','payload'=>null]);
                throw $e;
            }
            return ['id'=>$id,'state'=>'otp'];
        });
    }

    private function mcEncode(array $d): string { return Crypt::encryptString(json_encode($d,JSON_THROW_ON_ERROR)); }
    private function mcDecode($case): array { return json_decode(Crypt::decryptString($case->payload),true,16,JSON_THROW_ON_ERROR); }

    private function mcCase(string $id,string $state,bool $lock=false): object
    {
        $q=DB::table('member_completions')->useWritePdo()->where('id',$id)->where('state',$state)->where('expires_at','>',now());
        if ($lock) $q->lockForUpdate();
        $row=$q->first();
        $this->mcRequire($row,'INVALID_OR_EXPIRED_CASE',409);
        return $row;
    }

    private function mcCandidate($case,array $d,bool $lock=false): array
    {
        [$u,$p]=$this->mcFind($d['ba'],$lock);
        $this->mcRequire($u->id==$case->user_id && hash_equals($case->snapshot,$this->mcSnapshot($u,$p)),'MEMBER_CHANGED');
        $this->mcEligible($u,$p);
        $u->forceFill(array_intersect_key($d,array_flip(['full_name','date_of_birth','phone','email'])));
        $this->mcContacts($u,$d);
        return [$u,$p];
    }

    public function completionMember(Request $r,Provider $api)
    {
        return $this->mcResponse(function()use($r,$api) {
            $verify=$r->input('action')==='verify';
            $this->mcRequire($verify || $r->input('action')==='submit','INVALID_ACTION',422);
            $v=$this->mcInput($r,['id'=>'required|string|uuid']+($verify ? [
                'email_otp'=>'required|string|digits:6','phone_otp'=>'required|string|digits:6','consent'=>'required|accepted'
            ] : [
                'proof'=>'required|string|size:64','account'=>'required|string|regex:/^[0-9]{6,34}$/D',
                'ifsc'=>'required|string|regex:/^[A-Z]{4}0[A-Z0-9]{6}$/D','bank_name'=>'required|string|max:191',
                'branch_name'=>'required|string|max:191','account_type'=>'required|in:savings,current',
                'title'=>'required|in:Mr.,Mrs.,Ms.,Dr.,Smt.,Sri.,Kumari','account_confirmation'=>'required|string|same:account',
                'latitude'=>'required|numeric|between:-90,90','longitude'=>'required|numeric|between:-180,180',
                'city'=>'required|string|max:150','state'=>'required|string|max:150','pincode'=>'required|digits:6',
                'accept_terms'=>'required|accepted','accept_agreement'=>'required|accepted',
                'accept_code_of_conduct'=>'required|accepted','location_consent'=>'required|accepted',
                'password'=>'required|string|min:12|max:72|confirmed','password_confirmation'=>'required|string'
            ]));
            $id=$v['id'];
            $guard=Cache::lock('mc:'.$id,180);
            $this->mcRequire($guard->get(),'BUSY',429);
            try {
                $case=$this->mcCase($id,$verify?'otp':'verified');
                $this->mcReady($api);
                $d=$this->mcDecode($case);
                if ($verify) {
                    $this->mcRequire(DB::table('member_completions')->where('id',$id)->where('state','otp')
                        ->where('attempts','<',5)->increment('attempts')===1,'ATTEMPTS_EXHAUSTED',429);
                    $this->mcRequire(hash_equals($d['proof'],hash_hmac('sha256',$id.$v['email_otp'].$v['phone_otp'],config('app.key'))),
                        'INVALID_OTP',422);
                    [$u]=$this->mcCandidate($case,$d);
                    $session=$api->start(substr($d['phone'],-10));
                    $proof=bin2hex(random_bytes(32));
                    $d['proof']=hash('sha256',$proof);
                    $d['verify_ip']=$r->ip();
                    $d['provider']=$session['id'];
                    $d['url']=$session['url'];
                    $ttl=min(30,(int)config('digilocker.ttl_minutes'));
                    $this->mcRequire($ttl>0,'INVALID_TTL',503);
                    $this->mcRequire(DB::table('member_completions')->where('id',$id)->where('state','otp')
                        ->where('expires_at','>',now())->update(['state'=>'verified','verified_at'=>now(),
                            'payload'=>$this->mcEncode($d),'expires_at'=>now()->addMinutes($ttl)])===1,'EXPIRED');
                    return ['state'=>'verified','proof'=>$proof,'authorization_url'=>$session['url']];
                }
                $this->mcRequire(hash_equals($d['proof'],hash('sha256',$v['proof'])),'INVALID_PROOF',403);
                [$u,$p]=$this->mcCandidate($case,$d);
                $remote=$api->status($d['provider']);
                $this->mcRequire($remote['status']===config('digilocker.success_status'),'DIGILOCKER_INCOMPLETE',422);
                $this->mcRequire(is_array($remote['documents_consented']??null)
                    && !array_diff(['aadhaar','pan'],$remote['documents_consented']),'CONSENT_REQUIRED',422);
                $docs=K::extract($api,$d['provider'],$u);
                $this->mcRequire(!$docs['subject_equals_session'],'UNSTABLE_SUBJECT',503);
                $this->mcRequire(strlen($v['password'])<=72,'PASSWORD_TOO_LONG',422);
                $d['password_hash']=Hash::make($v['password']);
                unset($v['account_confirmation'],$v['password'],$v['password_confirmation'],$v['proof'],$d['proof']);
                $d+=$v;
                $d['docs']=$docs;
                $d['submit_ip']=$r->ip();
                $d['session_expiry']=$case->expires_at;
                $this->mcKyc($u,$p,$d);
                $d['bank_tx']=$api->verifyBank($d['ifsc'],$d['account'],$u->full_name);
                $this->mcRequire(DB::table('member_completions')->where('id',$id)->where('state','verified')
                    ->where('expires_at','>',now())->update(['state'=>'submitted','submitted_at'=>now(),
                        'payload'=>$this->mcEncode($d),'expires_at'=>now()->addHours(24)])===1,'EXPIRED');
                return ['state'=>'submitted','login_ready'=>false];
            } finally { $guard->release(); }
        });
    }

    private function mcContacts(User $u,array $d): void
    {
        foreach (['phone','email'] as $field) {
            $this->assertHistoricalContactOwner($field,$d[$field],$u->id);
            $this->mcRequire(!Contact::query($field,$d[$field])->useWritePdo()->where('id','<>',$u->id)->exists(),
                'DUPLICATE_'.strtoupper($field));
        }
        $this->mcRequire(!DB::table('admins')->useWritePdo()->whereRaw('LOWER(TRIM(email))=?',[$d['email']])->exists(),'DUPLICATE_EMAIL');
        foreach (['rejected_users','correction_requests','legacy_import_customers_bas'] as $table) {
            $others=DB::table($table)->useWritePdo()->where(fn($q)=>$q->whereNull('user_id')->orWhere('user_id','<>',$u->id));
            $phone='phone'; $email='email';
            if ($table==='legacy_import_customers_bas') {
                $phone="JSON_UNQUOTE(JSON_EXTRACT(source_data,'$.contact_number'))";
                $email="JSON_UNQUOTE(JSON_EXTRACT(source_data,'$.email'))";
                $ba="UPPER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(source_data,'$.ba_id'))))";
                $base=$this->registrationBaBase($u->distributor_id);
                $this->mcRequire(!(clone $others)->whereIn(DB::raw($ba),[$base,$base.'-001'])->exists(),'LEGACY_BA_CONFLICT');
            }
            if ($table==='correction_requests') {
                $others->whereIn('status',['pending','approved']);
                $this->mcRequire(!(clone $others)->whereRaw('LOWER(TRIM(new_email))=?',[$d['email']])->exists(),'DUPLICATE_EMAIL');
            }
            $this->mcRequire(!(clone $others)->whereRaw("LOWER(TRIM($email))=?",[$d['email']])->exists(),'DUPLICATE_EMAIL');
            $this->mcRequire(!(clone $others)->whereIn(DB::raw("REGEXP_REPLACE($phone,'[[:space:]().-]','')"),
                Contact::phoneAliases($d['phone']))->exists(),'DUPLICATE_PHONE');
        }
    }

    private function mcKyc($u,$p,array $d): array
    {
        $docs=$d['docs'];
        $pan=$docs['pan'];
        $id=(int)$u->id;
        $panHash=K::fingerprint('pan',$pan);
        $bankHash=K::fingerprint('bank',K::bankKey($d['ifsc'],$d['account']));
        $hashes=[hash('sha256',$pan),self::registrationKycHash('pan',$pan)];
        foreach ([$u->complete_pan_card,$p?->encrypted_pan] as $stored)
            if (filled($stored)) $this->mcRequire(self::readRegistrationKyc('pan',$stored)===$pan,'OWN_PAN_MISMATCH');
        if ($p?->pan_hash) $this->mcRequire(in_array(strtolower(trim($p->pan_hash)),$hashes,true),'OWN_PAN_HASH_MISMATCH');
        foreach ([$p?->encrypted_bank_account,$p?->complete_bank_account] as $stored)
            if (filled($stored)) $this->mcRequire(K::readStored($stored)===$d['account']
                && strtoupper(trim((string)$p->bank_ifsc))===$d['ifsc'],'OWN_BANK_MISMATCH');
        foreach (['aadhaar_last4'=>$docs['last4'],'pan_last4'=>substr($pan,-4),'account_last4'=>substr($d['account'],-4)] as $f=>$last)
            $this->mcRequire(blank($u->$f) || (string)$u->$f===$last,'OWN_IDENTITY_MISMATCH');
        $this->assertUniqueRegistrationKyc('pan',$pan,$id);
        K::assertDocumentClaimsAvailableForReview($u,$docs,$panHash);
        K::assertClaimAvailableForReview($id,'bank',$bankHash);
        // Reserve account digits across banks for this completion flow.
        // The normal provider claim additionally uses bank prefix + account.
        foreach (DB::table('distributor_profiles')->useWritePdo()->where('user_id','<>',$id)
            ->where(fn($q)=>$q->whereNotNull('encrypted_bank_account')->orWhereNotNull('complete_bank_account'))
            ->select('id','encrypted_bank_account','complete_bank_account')->lazyById(250) as $row) {
            foreach ([$row->encrypted_bank_account,$row->complete_bank_account] as $stored) {
                if (blank($stored)) continue;
                $plain=K::readStored($stored);
                $this->mcRequire($plain && preg_match('/^[0-9]{6,34}$/D',$plain),'BANK_RECONCILIATION',503);
                $this->mcRequire(!hash_equals($plain,$d['account']),'DUPLICATE_BANK');
            }
        }
        foreach (DB::table('registration_manual_application_details')->useWritePdo()->where('user_id','<>',$id)
            ->select('user_id','bank_payload')->lazyById(250,'user_id') as $row) {
            $bank=json_decode(Crypt::decryptString($row->bank_payload),true,16,JSON_THROW_ON_ERROR);
            $this->mcRequire(is_string($bank['account_number']??null),'BANK_RECONCILIATION',503);
            $this->mcRequire($bank['account_number']!==$d['account'],'DUPLICATE_BANK');
        }
        foreach (['idk_kyc_evidence','idk_manual_verified_evidence','registration_manual_application_details'] as $t) {
            $other=DB::table($t)->useWritePdo()->where('user_id','<>',$id);
            $this->mcRequire(!(clone $other)->where('bank_fingerprint',$bankHash)->exists(),'DUPLICATE_BANK');
            if ($t!=='registration_manual_application_details')
                $this->mcRequire(!(clone $other)->where('pan_fingerprint',$panHash)->exists(),'DUPLICATE_PAN');
            if ($t==='idk_kyc_evidence')
                $this->mcRequire(!(clone $other)->where('subject_fingerprint',$docs['subject'])->exists(),'DUPLICATE_SUBJECT');
        }
        foreach (DB::table('registration_manual_kyc_reviews')->useWritePdo()->where('user_id','<>',$id)
            ->whereNotNull('encrypted_pan')->select('user_id','encrypted_pan')->lazyById(250,'user_id') as $row) {
            $saved=self::readRegistrationKyc('pan',$row->encrypted_pan);
            $this->mcRequire($saved!==null,'PAN_RECONCILIATION',503);
            $this->mcRequire($saved!==$pan,'DUPLICATE_PAN');
        }
        $legacy=DB::table('legacy_import_customers_bas')->useWritePdo()
            ->where(fn($q)=>$q->whereNull('user_id')->orWhere('user_id','<>',$id));
        $this->mcRequire(!(clone $legacy)->whereIn(DB::raw("LOWER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(source_data,'$.pan_hash'))))"),$hashes)->exists(),'DUPLICATE_PAN');
        $this->mcRequire(!(clone $legacy)->whereRaw("REGEXP_REPLACE(JSON_UNQUOTE(JSON_EXTRACT(source_data,'$.bank_account_number_decrypted')),'[[:space:]-]','')=?",[$d['account']])->exists(),'DUPLICATE_BANK');
        return ['bank_digits'=>K::fingerprint('bank_digits',$d['account']),'pan'=>$panHash,'subject'=>$docs['subject'],'bank'=>$bankHash];
    }

    private function mcApprove(User $original,Admin $admin,string $id): array
    {
        $case=$this->mcCase($id,'submitted');
        $this->mcRequire($case->user_id==$original->id,'CASE_MISMATCH');
        $d=$this->mcDecode($case);
        $base=$this->registrationBaBase($original->distributor_id);
        $tree=$this->existingRegistrationFields($this->migrationMember($base));
        unset($tree['distributor_id']);
        $locks=[]; $contacts=[];
        $account=$this->portalAccountLock($original->id);
        try {
            $contacts=$this->registrationContactLocks(Request::create('/','POST',['phone'=>$d['phone'],'email'=>$d['email']]));
            foreach (['user:'.$original->id,'pan:'.$d['docs']['pan'],'bank:'.K::bankKey($d['ifsc'],$d['account']),'bank_digits:'.$d['account']] as $scope)
                $this->acquireRegistrationKycLock($scope,$locks);
            return DB::transaction(function()use($case,$id,$d,$admin,$base,$tree) {
                [$u,$p]=$this->mcCandidate($case,$d,true);
                $current=$this->mcCase($id,'submitted',true);
                $this->mcRequire(hash_equals($case->payload,$current->payload),'CASE_CHANGED');
                $uid=$u->id;
                $now=now();
                $p??=new DistributorProfile(['user_id'=>$uid]);
                $claims=$this->mcKyc($u,$p,$d);
                foreach ($claims as $kind=>$hash) K::claim($uid,$kind,$hash);
                foreach ($tree as $field=>$value) {
                    if (blank($value)) continue;
                    $existing=$u->$field;
                    if (filled($existing)) {
                        $this->mcRequire(str_ends_with($field,'_id')
                            ? $this->registrationBaBase($existing)===$this->registrationBaBase($value)
                            : (string)$existing===(string)$value,'PLACEMENT_MISMATCH');
                    } else $u->$field=$value;
                }
                $this->mcRequire(filled($u->sponsor_id) && $this->registrationBaBase($u->sponsor_id)!==$base,'SPONSOR_REVIEW');
                foreach (DB::table('genealogy_placements')->where('user_id',$uid)->where('status','active')->lockForUpdate()->get() as $link) {
                    $this->mcRequire((!$link->sponsor_id || $this->registrationBaBase($link->sponsor_id)===$this->registrationBaBase($u->sponsor_id))
                        && (!$link->position || !$u->placement_leg || $link->position===$u->placement_leg),'GENEALOGY_CONFLICT');
                }
                $this->mcBindOwner($u,$base);
                $docs=$d['docs'];
                $u->forceFill(['phone_verified'=>1,'phone_verified_at'=>$case->verified_at,'email_verified_at'=>$case->verified_at,
                    'password'=>$d['password_hash'],'remember_token'=>null,'otp'=>null,'otp_expires_at'=>null,'otp_verified_at'=>null,
                    'email_otp'=>null,'email_otp_expires_at'=>null,'temp_token'=>null,'temp_verification_token'=>null,
                    'aadhaar_last4'=>$docs['last4'],'pan_last4'=>substr($docs['pan'],-4),'account_last4'=>substr($d['account'],-4),
                    'is_registered'=>1,'signup_completed'=>1,'signup_completed_at'=>$u->signup_completed_at??$now,
                    'registration_step'=>max(7,(int)$u->registration_step),'registration_completed_at'=>$u->registration_completed_at??$now,
                    'distributor_status'=>'pending','terms_condition'=>1,'accept_terms'=>1,'accept_agreement'=>1,
                    'accept_code_of_conduct'=>1,'location_consent_given'=>1])->saveOrFail();
                $p->forceFill(['aadhaar_consent'=>1,'aadhaar_verified'=>1,'aadhaar_verified_at'=>$case->submitted_at,
                    'encrypted_pan'=>encrypt($docs['pan']),'pan_hash'=>$p->pan_hash?:self::registrationKycHash('pan',$docs['pan']),
                    'pan_verified'=>1,'pan_verified_at'=>$case->submitted_at,'bank_verified'=>1,'bank_ifsc'=>$d['ifsc'],
                    'encrypted_bank_account'=>encrypt($d['account']),'bank_holder_name'=>$u->full_name,
                    'title'=>$d['title'],'type_of_entity'=>'individual','bank_name'=>$d['bank_name'],'branch_name'=>$d['branch_name'],'account_type'=>$d['account_type'],
                    'latitude'=>$d['latitude'],'longitude'=>$d['longitude'],'city'=>$d['city'],'state'=>$d['state'],
                    'pincode'=>$d['pincode'],'location_consent'=>1,'location_consent_at'=>$case->submitted_at,
                    'registration_completed'=>1,'application_status'=>'submitted','submitted_at'=>$case->submitted_at,
                    'terms_accepted_at'=>$case->submitted_at])->saveOrFail();
                DB::table('idk_digilocker_sessions')->where('user_id',$uid)->where('state','created')
                    ->update(['state'=>'superseded','updated_at'=>$now]);
                DB::table('idk_digilocker_sessions')->insert(['id'=>$id,'user_id'=>$uid,'provider_session_id'=>$d['provider'],
                    'binding'=>K::binding($u),'authorization_url_encrypted'=>Crypt::encryptString($d['url']),
                    'state'=>'verified','consented_at'=>$case->verified_at,'expires_at'=>$d['session_expiry'],
                    'created_at'=>$case->verified_at,'updated_at'=>$now]);
                DB::table('idk_kyc_evidence')->insert(['user_id'=>$uid,'session_id'=>$id,
                    'subject_fingerprint'=>$claims['subject'],'pan_fingerprint'=>$claims['pan'],'personal_fingerprint'=>K::personal($u),
                    'aadhaar_last4'=>$docs['last4'],'pan_transaction_id'=>$docs['pan_tx'],'documents_verified_at'=>$case->submitted_at,
                    'bank_fingerprint'=>$claims['bank'],'bank_transaction_id'=>$d['bank_tx'],'bank_verified_at'=>$case->submitted_at,
                    'created_at'=>$now,'updated_at'=>$now]);
                $role=$this->getRoleIdByAccountType('distributor');
                $roles=DB::table('role_users')->where('user_id',$uid)->lockForUpdate()->pluck('role_id');
                $this->mcRequire($role && (!$u->role_id || $u->role_id==$role) && $roles->count()<=1
                    && ($roles->isEmpty() || $roles->first()==$role),'ROLE_CONFLICT');
                if ($roles->isEmpty()) DB::table('role_users')->insert(['user_id'=>$uid,'role_id'=>$role,'created_at'=>$now,'updated_at'=>$now]);
                $u->forceFill(['role_id'=>$role])->saveOrFail();
                foreach (['digilocker','terms','agreement','code_of_conduct','location'] as $kind) {
                    $verify=$kind==='digilocker';
                    DB::table('consent_records')->insert(['user_id'=>$uid,'consent_type'=>'member_completion:v1:'.$kind,
                        'is_agreed'=>1,'status'=>'active','ip_address'=>$d[$verify?'verify_ip':'submit_ip'],
                        'agreed_at'=>$verify?$case->verified_at:$case->submitted_at,'created_at'=>$now,'updated_at'=>$now]);
                }
                K::approve($uid,$admin);
                $u->refresh();
                K::assertApproved($u,K::profile($u));
                $this->enforcePortalIdentity($u);
                $u->tokens()->delete();
                DB::table('refresh_tokens')->where('user_id',$uid)->delete();
                DB::table('member_completions')->where('id',$id)->update(['state'=>'approved','payload'=>null,
                    'approved_by'=>$admin->id,'approved_at'=>$now]);
                return ['state'=>'approved','ba_id'=>$u->distributor_id,'login_ready'=>true];
            });
        } finally {
            $this->releaseRegistrationKycLocks($locks);
            foreach (array_reverse($contacts) as $lock) $lock->release();
            $account->release();
        }
    }

    private function mcBindOwner(User $u,string $base): void
    {
        $id=$u->id;
        $state=DB::table('ignite_registration_states')->where('user_id',$id)->lockForUpdate()->first();
        $legacy=DB::table('ignite_registration_legacy_identities')->where('user_id',$id)->lockForUpdate()->first();
        if ($legacy) $this->mcRequire($this->historicalRegistrationIdentity($u),'HISTORICAL_OWNER_MISMATCH');
        $hash=$this->registrationIdentityHash($u);
        $configured=config('services.ignite.verified_existing_ba_identities',[])[$id]??null;
        if ($configured) $this->mcRequire(hash_equals((string)($configured['identity_hash']??''),$hash),'CONFIGURED_OWNER_MISMATCH');
        if ($state) {
            $this->mcRequire(in_array($state->attempt_status,['none','issued'],true),'IGNITE_ATTEMPT_PENDING');
            if ($state->attempt_status==='issued') $this->mcRequire($state->issued_ba_id===$base
                && hash_equals((string)$state->attempt_identity_hash,$hash),'ISSUED_OWNER_MISMATCH');
            if ($state->approved_identity_hash) $this->mcRequire(hash_equals($state->approved_identity_hash,$hash),'OWNER_MISMATCH');
        }
        $values=['approved_ba_id'=>$base,'approved_identity_hash'=>$hash,'updated_at'=>now()];
        if ($state) DB::table('ignite_registration_states')->where('user_id',$id)->update($values);
        else DB::table('ignite_registration_states')->insert($values+['user_id'=>$id,'created_at'=>now()]);
        $this->mcRequire($this->registrationBaOwnerApproved($u,$base),'BA_OWNER_REVIEW');
    }
}
