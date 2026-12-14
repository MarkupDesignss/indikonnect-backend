<?php
namespace App\Services\Identity;

use App\Models\User;
use App\Models\DistributorProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Database\QueryException;
use DOMXPath;
use DateTimeImmutable;
use DateTimeZone;

final class VerifiedKyc
{
    public static function name(string $name): string {
        return mb_strtoupper(trim(preg_replace('/\s+/u',' ', $name) ?? ''),'UTF-8');
    }
    public static function dob(mixed $v): string {
        if ($v instanceof \DateTimeInterface) return $v->format('Y-m-d');
        if (is_int($v) && $v > 0) return (new DateTimeImmutable('@'.intdiv($v,1000)))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d');
        if (!is_string($v)) DigiLockerClient::fail('Date of birth requires review.',422);
        foreach (['Y-m-d','d/m/Y','d-m-Y'] as $format) {
            $d=DateTimeImmutable::createFromFormat('!'.$format,$v,new DateTimeZone('Asia/Kolkata'));
            if ($d && $d->format($format)===$v) return $d->format('Y-m-d');
        }
        DigiLockerClient::fail('Date of birth requires review.',422);
    }
    public static function fingerprint(string $kind,string $value): string {
        $key=(string)config('digilocker.fingerprint_key');
        if(strlen($key)<43) DigiLockerClient::fail();
        return hash_hmac('sha256','idk:verified-kyc:v1:'.$kind.':'.$value,$key);
    }
    public static function binding(User $u): string {
        return self::fingerprint('session',json_encode([(int)$u->id,(string)$u->temp_token,(string)$u->phone,(string)$u->email,self::personal($u)],JSON_THROW_ON_ERROR));
    }
    public static function personal(User $u): string {
        return self::fingerprint('personal',self::name((string)$u->full_name).'|'.self::dob($u->date_of_birth));
    }
    public static function bankKey(string $ifsc,string $account): string {
        $ifsc=strtoupper(trim($ifsc)); $account=trim($account);
        if(!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D',$ifsc)||!preg_match('/^[0-9]{6,34}$/D',$account)) DigiLockerClient::fail('Invalid bank account or IFSC.',422);
        // First four IFSC letters identify the bank; catches duplicate accounts across its branches.
        // Bank mergers and bank-specific numbering exceptions require separate reconciliation.
        return substr($ifsc,0,4).':'.$account;
    }
    public static function readStored(mixed $value): ?string {
        if(!is_string($value)||trim($value)==='') return null;
        try { $s=Crypt::decryptString($value); if(preg_match('/^s:[0-9]+:"([^"]*)";$/sD',$s,$m)) return $m[1]; return $s; }
        catch(\Throwable $e) { return preg_match('/^[A-Z0-9]+$/iD',trim($value))?trim($value):null; }
    }
    public static function profile(User $u): DistributorProfile {
        $p=DistributorProfile::query()->useWritePdo()->where('user_id',$u->id)->limit(2)->get();
        if($p->count()!==1) DigiLockerClient::fail('Distributor profile requires review.',409);
        return $p->first();
    }
    /** Provider's verified issued-document retrieval is the trust boundary. No unsigned client XML is accepted. */
    public static function extract(DigiLockerClient $api,string $session,User $u,bool $forReview=false): array {
        // $forReview is selected exclusively by the server. All document, profile,
        // issuer and PAN validation is identical; no identity writes occur here.
        $p=$api->profile($session,$forReview);
        $subject=$p['id']??null; $name=$p['name']??null; $mobile=$p['mobile']??null;
        if(($p['@entity']??null)!=='in.co.sandbox.kyc.digilocker.user.profile'||($p['eaadhaar']??null)!==true||!is_string($subject)||!preg_match('/^[a-f0-9-]{36}$/iD',$subject)||!is_string($name)||self::name($name)===''||self::name($name)!==self::name((string)$u->full_name)||self::dob($p['date_of_birth']??null)!==self::dob($u->date_of_birth)||!is_string($mobile)||!preg_match('/^(?:\+91|91)?([0-9]{10})$/D',$mobile,$m)||!preg_match('/^(?:\+91|91|0)?([0-9]{10})$/D',(string)$u->phone,$local)||$m[1]!==$local[1]) DigiLockerClient::fail('DigiLocker identity does not match the verified registration details.',422);
        $a=$api->document($session,'aadhaar',$forReview); $x=new DOMXPath($a);
        $root=$a->documentElement;
        // Supported provider shapes: UIDAI KycRes or DigiLocker Certificate wrapping KycRes.
        // Reject every other shape; confirm against actual provider fixtures before enabling.
        if ($root && $root->localName==='Certificate') {
            $uid=DigiLockerClient::one($x,'/*[local-name()="Certificate"]/*[local-name()="CertificateData"]/*[local-name()="KycRes"]/*[local-name()="UidData"]');
        } elseif ($root && $root->localName==='KycRes') {
            $uid=DigiLockerClient::one($x,'/*[local-name()="KycRes"]/*[local-name()="UidData"]');
        } else DigiLockerClient::fail('Unsupported Aadhaar issuer document format.',422);
        $poi=DigiLockerClient::one($x,'//*[local-name()="UidData"]/*[local-name()="Poi"]');
        if ($uid->parentNode->getAttribute('ret')!=='Y') DigiLockerClient::fail('Aadhaar issuer verification did not succeed.',422);
        if(self::name($poi->getAttribute('name'))!==self::name($name)||self::dob($poi->getAttribute('dob'))!==self::dob($u->date_of_birth)) DigiLockerClient::fail('Aadhaar document identity mismatch.',422);
        $masked=preg_replace('/[\s-]/','',$uid->getAttribute('uid'));
        if(!preg_match('/^[Xx*]{8}([0-9]{4})$/D',(string)$masked,$last)) DigiLockerClient::fail('Aadhaar reference is unavailable.',422);
        // Deliberately do not persist or hash the full Aadhaar number, XML, or photograph.
        $panDoc=$api->document($session,'pan',$forReview); $px=new DOMXPath($panDoc);
        $cert=DigiLockerClient::one($px,'/*[local-name()="Certificate"]');
        $person=DigiLockerClient::one($px,'/*[local-name()="Certificate"]/*[local-name()="IssuedTo"]/*[local-name()="Person"]');
        $pan=strtoupper(trim($cert->getAttribute('number')));
        $panNode=DigiLockerClient::one($px,'/*[local-name()="Certificate"]/*[local-name()="CertificateData"]/*[local-name()="PAN"]');
        if ($panNode->getAttribute('num')!==$pan) DigiLockerClient::fail('PAN certificate fields disagree.',422);
        if($cert->getAttribute('type')!=='PANCR'||$cert->getAttribute('status')!=='A'||!preg_match('/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/D',$pan)||self::name($person->getAttribute('name'))!==self::name($name)||self::dob($person->getAttribute('dob'))!==self::dob($u->date_of_birth)) DigiLockerClient::fail('PAN document identity mismatch or unsupported entity type.',422);
        $tx=$api->verifyPan($pan,$person->getAttribute('name'),(new DateTimeImmutable(self::dob($u->date_of_birth)))->format('d/m/Y'),$forReview);
        return [
            'subject' => self::fingerprint('subject', strtolower($subject)),
            'pan' => $pan,
            'last4' => $last[1],
            'pan_tx' => $tx,
            // A different ID is necessary, but does not prove cross-session stability.
            'subject_equals_session' => hash_equals(strtolower($session), strtolower($subject)),
        ];
    }
    /** Read-only conflict detection for review, not a reservation or proof of uniqueness.
     * Final approval still requires readiness and atomic claim insertion.
     */
    public static function assertClaimAvailableForReview(int $id,string $kind,string $hash): void {
        $table=DB::table('idk_kyc_claims')->useWritePdo();
        if((clone $table)->where('kind',$kind)->where('fingerprint',$hash)->where('user_id','<>',$id)->exists()) {
            DigiLockerClient::fail('Identity is already associated with an account. Contact support.',409);
        }
        $own=(clone $table)->where('user_id',$id)->where('kind',$kind)->first();
        if($own && !hash_equals((string)$own->fingerprint,$hash)) {
            DigiLockerClient::fail('Existing verified identity cannot be replaced. Contact support.',409);
        }
    }

    /** Read-only candidate claim checks; not an identity approval. */
    public static function assertDocumentClaimsAvailableForReview(
        User $u, array $v, string $panHash
    ): void {
        $pan = $v['pan'] ?? null;
        $subject = $v['subject'] ?? null;
        if ((int)$u->id <= 0 ||
            !is_string($pan) || !preg_match('/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/D', $pan) ||
            !is_string($subject) || !preg_match('/^[a-f0-9]{64}$/D', $subject) ||
            !is_bool($v['subject_equals_session'] ?? null) ||
            !hash_equals(self::fingerprint('pan', $pan), $panHash)) {
            DigiLockerClient::fail('Invalid identity verification evidence.', 422);
        }

        self::assertClaimAvailableForReview((int)$u->id, 'pan', $panHash);
        self::assertClaimAvailableForReview((int)$u->id, 'subject', $subject);
    }

    /** Recheck the locked draft immediately before atomic evidence/claim creation. */
    public static function assertUnassignedDocumentIdentity(
        User $u, DistributorProfile $p, array $v
    ): void {
        if (DB::connection()->transactionLevel() < 1) {
            DigiLockerClient::fail('Identity assignment requires a database transaction.', 503);
        }

        if (($v['subject_equals_session'] ?? null) !== false) {
            DigiLockerClient::fail('Stable identity reference requires provider confirmation.', 503);
        }

        if ((int)$p->user_id !== (int)$u->id ||
            $u->is_registered || !$u->is_active || $u->account_type !== 'distributor' ||
            !empty($u->complete_aadhar_card) || !empty($u->complete_pan_card) ||
            !empty($p->encrypted_aadhaar) || !empty($p->encrypted_pan) ||
            !empty($p->aadhaar_hash) || !empty($p->pan_hash) ||
            $p->aadhaar_verified || $p->pan_verified ||
            DB::table('idk_kyc_evidence')->useWritePdo()->where('user_id', $u->id)->exists()) {
            DigiLockerClient::fail('Existing identity requires ownership review.', 409);
        }

        if (!is_string($v['pan'] ?? null)) {
            DigiLockerClient::fail('Invalid PAN verification evidence.', 422);
        }

        self::assertDocumentClaimsAvailableForReview($u, $v, self::fingerprint('pan', $v['pan']));
    }

    /** Must run in a transaction. Unique indexes arbitrate concurrent claims; no upsert or transfer. */
    public static function claim(int $id,string $kind,string $hash): void {
        $table=DB::table('idk_kyc_claims');
        $own=(clone $table)->where('user_id',$id)->where('kind',$kind)->lockForUpdate()->first();
        if($own) { if(!hash_equals($own->fingerprint,$hash)) DigiLockerClient::fail('Existing verified identity cannot be replaced. Contact support.',409); return; }
        try { $table->insert(['user_id'=>$id,'kind'=>$kind,'fingerprint'=>$hash,'created_at'=>now(),'updated_at'=>now()]); }
        catch(QueryException $e) { if((int)($e->errorInfo[1]??0)===1062) DigiLockerClient::fail('Identity is already associated with an account. Contact support.',409); throw $e; }
    }
    public static function checkClaim(int $id,string $kind,string $hash): bool {
        return DB::table('idk_kyc_claims')->useWritePdo()->where(['user_id'=>$id,'kind'=>$kind,'fingerprint'=>$hash])->exists();
    }
    /** Receipt status only. This is not verified identity evidence or approval. */
    public static function hasSubmittedManualApplication(User $u): bool {
        if (!\Illuminate\Support\Facades\Schema::hasTable('registration_pending_applications')) {
            return false;
        }
        return DB::table('registration_pending_applications')->useWritePdo()
            ->where('user_id', $u->id)
            ->whereNotNull('submitted_at')->exists();
    }

    public static function manualEvidence(User $u): ?object {
        if (!\Illuminate\Support\Facades\Schema::hasTable('idk_manual_verified_evidence')) return null;
        return DB::table('idk_manual_verified_evidence')->useWritePdo()->where('user_id',$u->id)->first();
    }

    public static function manualLocationFingerprint(mixed $lat, mixed $lng): string {
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat)>90 || abs((float)$lng)>180) DigiLockerClient::fail('Location requires review.',422);
        return self::fingerprint('manual-location',sprintf('%.5F|%.5F',(float)$lat,(float)$lng));
    }

    public static function assertDocuments(User $u,DistributorProfile $p,bool $checkPersonal=true): object {
        $manual=self::manualEvidence($u);
        if ($manual) {
            $pan=self::readStored($p->getRawOriginal('encrypted_pan'));
            if ((int)$p->user_id !== (int)$u->id || DB::table('idk_kyc_evidence')->useWritePdo()->where('user_id',$u->id)->exists() ||
                !$manual->approved_by || !$manual->approved_at || !$manual->documents_verified_at || in_array($p->application_status,['rejected','returned'],true) || !$p->aadhaar_verified || !$p->pan_verified || !$p->aadhaar_consent || !$pan ||
                !hash_equals((string)$manual->pan_fingerprint,self::fingerprint('pan',strtoupper($pan))) ||
                !hash_equals((string)$manual->aadhaar_last4,(string)$u->aadhaar_last4) ||
                !self::checkClaim($u->id,'pan',$manual->pan_fingerprint) ||
                ($checkPersonal && !hash_equals((string)$manual->personal_fingerprint,self::personal($u)))) {
                DigiLockerClient::fail('Manual identity evidence requires review.',403);
            }
            return $manual;
        }

        $e=DB::table('idk_kyc_evidence')->useWritePdo()->where('user_id',$u->id)->first();
        $pan=self::readStored($p->getRawOriginal('encrypted_pan'));
        if(!$e||!$p->aadhaar_verified||!$p->pan_verified||!$p->aadhaar_consent||!$e->documents_verified_at||!$pan||!hash_equals($e->pan_fingerprint,self::fingerprint('pan',strtoupper($pan)))||!hash_equals($e->aadhaar_last4,(string)$u->aadhaar_last4)||!self::checkClaim($u->id,'pan',$e->pan_fingerprint)||!self::checkClaim($u->id,'subject',$e->subject_fingerprint)||($checkPersonal&&!hash_equals($e->personal_fingerprint,self::personal($u)))) DigiLockerClient::fail('Complete verified DigiLocker Aadhaar and PAN checks first.',403);
        if(!DB::table('idk_digilocker_sessions')->useWritePdo()->where(['id'=>$e->session_id,'user_id'=>$u->id,'state'=>'verified'])->exists()) DigiLockerClient::fail('Verification evidence is not linked to a completed session.',403);
        return $e;
    }
    public static function assertComplete(User $u,DistributorProfile $p,bool $checkPersonal=true): void {
        $e=self::assertDocuments($u,$p,$checkPersonal);
        if (isset($e->location_fingerprint) && (!$p->location_consent || !$u->location_consent_given || !hash_equals((string)$e->location_fingerprint,self::manualLocationFingerprint($p->latitude,$p->longitude)))) DigiLockerClient::fail('Reviewed location has changed.',403);
        $account=self::readStored($p->getRawOriginal('encrypted_bank_account'));
        if(!$account||substr($account,-4)!==(string)$u->account_last4||!$p->bank_verified||!$e->bank_verified_at||!is_string($e->bank_fingerprint)||!hash_equals($e->bank_fingerprint,self::fingerprint('bank',self::bankKey((string)$p->bank_ifsc,$account)))||!self::checkClaim($u->id,'bank',$e->bank_fingerprint)) DigiLockerClient::fail('Complete verified bank ownership checks first.',403);
    }
    public static function assertNoLegacyBank(int $id,string $ifsc,string $account): void {
        $key=self::bankKey($ifsc,$account);
        foreach(DB::table('distributor_profiles')->useWritePdo()->where('user_id','<>',$id)->select('id','bank_ifsc','encrypted_bank_account','complete_bank_account')->lazyById(250) as $r) {
            foreach([$r->encrypted_bank_account,$r->complete_bank_account] as $stored) {
                if($stored===null||trim((string)$stored)==='') continue;
                $plain=self::readStored($stored);
                if(!$plain||!preg_match('/^[0-9]{6,34}$/D',$plain)||!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D',strtoupper(trim((string)$r->bank_ifsc)))) DigiLockerClient::fail('Historical bank ownership requires reconciliation.',503);
                if(hash_equals($key,self::bankKey($r->bank_ifsc,$plain))) DigiLockerClient::fail('Bank details conflict with an existing account.',409);
            }
        }
    }
    public static function assertApproval(User $u,DistributorProfile $p): void {
        if($u->account_type!=='distributor'||!$u->is_registered||(int)$u->registration_step<7||!$u->is_active||empty($u->distributor_id)||!$p->registration_completed||!in_array($p->application_status,['submitted','under_review','approved'],true)||in_array($u->distributor_status,['suspended','withdrawn','closed'],true)) DigiLockerClient::fail('Registration is not eligible for approval.',403);
        self::assertComplete($u,$p,false);
    }
    public static function assertApproved(User $u,DistributorProfile $p): void {
        self::assertApproval($u,$p);
        $e=self::manualEvidence($u) ?? DB::table('idk_kyc_evidence')->useWritePdo()->where('user_id',$u->id)->first();
        if(!$e||!$e->approved_at||!$e->approved_by||$p->application_status!=='approved'||$p->kyc_status!=='verified'||$u->distributor_status!=='active') DigiLockerClient::fail('KYC approval is required before portal access.',403);
    }
    public static function approve(int $id,\App\Models\Admin $admin): void {
        if (!$admin->hasPermission((string)config('digilocker.approval_permission','kyc.approve'))) DigiLockerClient::fail('KYC approval permission required.',403);
        DB::transaction(function()use($id,$admin){
            $u=User::whereKey($id)->lockForUpdate()->firstOrFail();
            $p=self::profile($u);
            $p=DistributorProfile::whereKey($p->id)->lockForUpdate()->firstOrFail();
            self::assertApproval($u,$p);
            // Match enrollment identity at first approval. Authorized display-name changes after approval remain possible.
            self::assertComplete($u,$p,true);
            if(!in_array($p->application_status,['submitted','under_review','approved'],true)) DigiLockerClient::fail('Application is not eligible for approval.',409);
            if (self::manualEvidence($u)) {
                if (in_array($u->distributor_status, ['rejected','blocked'], true)) DigiLockerClient::fail('Account requires review.',403);
                // Preserve the independent pre-registration evidence and its reviewer.
                // Final portal approval is a separate authorized operation after BA issuance.
                if ($p->application_status==='approved' && $p->kyc_status==='verified' && $u->distributor_status==='active') { self::assertApproved($u,$p); return; }
                $p->forceFill(['application_status'=>'approved','kyc_status'=>'verified','reviewed_at'=>now(),'reviewed_by'=>$admin->id,'rejection_reason'=>null,'kyc_status_updated_at'=>now()])->saveOrFail();
                $u->forceFill(['distributor_status'=>'active','activation_date'=>$u->activation_date??now()])->saveOrFail();
                self::assertApproved($u,$p);
                return;
            }
            $e=DB::table('idk_kyc_evidence')->where('user_id',$id)->lockForUpdate()->first();
            if($e->approved_at && $p->application_status==='approved' && $u->distributor_status==='active') return;
            DB::table('idk_kyc_evidence')->where('user_id',$id)->update(['approved_at'=>now(),'approved_by'=>$admin->id,'updated_at'=>now()]);
            $p->forceFill(['application_status'=>'approved','kyc_status'=>'verified','reviewed_at'=>now(),'reviewed_by'=>$admin->id,'rejection_reason'=>null,'kyc_status_updated_at'=>now()])->saveOrFail();
            $u->forceFill(['distributor_status'=>'active','activation_date'=>$u->activation_date??now()])->saveOrFail();
        });
    }
}
