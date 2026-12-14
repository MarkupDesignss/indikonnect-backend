<?php
namespace App\Services\Identity;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use DOMDocument;
use DOMXPath;

/** Only server-to-server provider calls. No client-supplied documents or verification flags. */
final class DigiLockerClient
{
    public static function fail(string $message = 'Identity verification is temporarily unavailable.', int $status = 503): never {
        throw ValidationException::withMessages(['kyc' => $message])->status($status);
    }
    /** Starting a hosted session does not establish or approve identity ownership. */
    public function readyForInitiation(): void {
        if (!config('digilocker.contract_verified') ||
            strlen((string)config('digilocker.fingerprint_key')) < 43 ||
            !config('digilocker.success_status') || !config('digilocker.pan_issuer') ||
            !config('digilocker.redirect_url') || !config('services.kyc.api_key') ||
            !config('services.kyc.api_secret')) self::fail();
        $base = (string)config('services.kyc.base_url');
        if (!in_array($base, ['https://api.sandbox.co.in','https://test-api.sandbox.co.in'], true)) self::fail();
        if (app()->environment('production') && ($base !== 'https://api.sandbox.co.in' || config('services.kyc.environment') !== 'live')) self::fail();
        $redirect = (string)config('digilocker.redirect_url');
        if (parse_url($redirect, PHP_URL_SCHEME) !== 'https' || !parse_url($redirect, PHP_URL_HOST)) self::fail();
    }
    public function ready(): void {
        if (!config('digilocker.contract_verified') || !config('digilocker.legacy_reconciled') || !config('digilocker.subject_stability_confirmed') ||
            strlen((string)config('digilocker.fingerprint_key')) < 43 || !config('digilocker.success_status') ||
            !config('digilocker.pan_issuer') || !config('digilocker.redirect_url') ||
            !config('services.kyc.api_key') || !config('services.kyc.api_secret')) self::fail();
        try {
            $missing = $this->missingIdentityIndexes();
        } catch (\Throwable $e) {
            self::fail('Identity database constraints could not be verified.',503);
        }
        if ($missing !== []) self::fail('Identity database constraints are not installed.',503);
        $base = (string)config('services.kyc.base_url');
        if (!in_array($base, ['https://api.sandbox.co.in','https://test-api.sandbox.co.in'], true)) self::fail();
        if (app()->environment('production') && ($base !== 'https://api.sandbox.co.in' || config('services.kyc.environment') !== 'live')) self::fail();
    }
    /** Preserve all existing identity storage and provider readiness checks. */
    public function readyForIdentityStorage(): void {
        $this->ready();
    }
    /** Read-only local diagnostics. Never exposes credentials or identity values. */
    public function readinessReport(): array {
        $checks = [
            'contract_verified' => (bool) config('digilocker.contract_verified'),
            'legacy_reconciled' => (bool) config('digilocker.legacy_reconciled'),
            'subject_stability_confirmed' => (bool) config('digilocker.subject_stability_confirmed'),
            'fingerprint_key_valid' => strlen((string) config('digilocker.fingerprint_key')) >= 43,
            'success_status_configured' => (bool) config('digilocker.success_status'),
            'pan_issuer_configured' => (bool) config('digilocker.pan_issuer'),
            'redirect_url_configured' => (bool) config('digilocker.redirect_url'),
            'api_key_configured' => (bool) config('services.kyc.api_key'),
            'api_secret_configured' => (bool) config('services.kyc.api_secret'),
        ];
        $base = (string) config('services.kyc.base_url');
        $checks['provider_url_allowed'] = in_array($base, ['https://api.sandbox.co.in','https://test-api.sandbox.co.in'], true);
        $checks['production_provider_mode_valid'] = !app()->environment('production') || ($base === 'https://api.sandbox.co.in' && config('services.kyc.environment') === 'live');
        try {
            $missing = $this->missingIdentityIndexes();
            $checks['database_constraints_installed'] = count($missing) === 0;
        } catch (\Throwable $e) {
            $missing = null;
            $checks['database_constraints_installed'] = false;
        }
        return ['ready' => !in_array(false, $checks, true), 'checks' => $checks, 'missing_indexes' => $missing];
    }

    /** Candidate-specific readiness for approval; never changes global readiness. */
    public function registrationReadinessReport(bool $subjectEqualsSession): array {
        $report = $this->readinessReport();
        $report['checks']['stable_subject_reference'] = !$subjectEqualsSession;
        $report['ready'] = !in_array(false, $report['checks'], true);
        return $report;
    }

    /** Require a full-column, single-column unique index for each identity field.
     * Index names are diagnostic labels only; composite or prefix indexes do not qualify.
     * Read the primary connection, not a potentially lagging read replica.
     */
    private function missingIdentityIndexes(): array {
        $required = [
            'email' => 'idk_kyc_email_unique',
            'phone' => 'idk_kyc_phone_unique',
            'distributor_id' => 'idk_kyc_ba_unique',
        ];
        $rows = \Illuminate\Support\Facades\DB::connection()->select(
            "SELECT INDEX_NAME AS idx, COLUMN_NAME AS col, SUB_PART AS sub_part, NON_UNIQUE AS non_unique
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'", [], false
        );
        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->idx][] = $row;
        }
        foreach ($indexes as $parts) {
            if (count($parts) !== 1) continue;
            $part = $parts[0];
            if ((int)$part->non_unique === 0 && $part->sub_part === null && is_string($part->col)) {
                unset($required[$part->col]);
            }
        }
        return array_values($required);
    }

    /** CLI-only provider probe on an isolated non-production installation with test credentials.
     * Creates a provider test session only; does not create local sessions, claims or approval.
     * Never returns credentials, authorization URLs or session identifiers.
     */
    public function probeSandboxSession(string $mobile): array {
        if (!app()->runningInConsole() || !app()->environment(['local','testing','staging']) ||
            config('services.kyc.base_url') !== 'https://test-api.sandbox.co.in' ||
            config('services.kyc.environment') !== 'sandbox') {
            self::fail('Sandbox probe requires a non-production CLI and test provider configuration.', 403);
        }
        if (!preg_match('/^\+91[6-9][0-9]{9}$/D', $mobile)) self::fail('Use an authorized test mobile in +91 format.', 422);
        $redirect = (string) config('digilocker.redirect_url');
        if (parse_url($redirect, PHP_URL_SCHEME) !== 'https' || !parse_url($redirect, PHP_URL_HOST) ||
            !config('services.kyc.api_key') || !config('services.kyc.api_secret')) self::fail('Test provider configuration is incomplete.');
        $stage = 'authenticate';
        try {
            $headers = ['x-api-key'=>config('services.kyc.api_key'), 'x-api-version'=>config('services.kyc.api_version','1.0.0')];
            $http = static fn () => Http::acceptJson()->asJson()->withOptions(['allow_redirects'=>false])->connectTimeout(5)->timeout(20);
            $auth = $http()->withHeaders($headers + ['x-api-secret'=>config('services.kyc.api_secret')])->post('https://test-api.sandbox.co.in/authenticate');
            $token = $auth->json('access_token');
            if (!$auth->successful() || !is_string($token) || $token === '') return ['stage'=>$stage,'http_status'=>$auth->status(),'success'=>false];
            $stage = 'session_initiation';
            $r = $http()->withHeaders($headers + ['Authorization'=>$token])->post('https://test-api.sandbox.co.in/kyc/digilocker/sessions/init', [
                '@entity'=>'in.co.sandbox.kyc.digilocker.session.request','flow'=>'signin','redirect_url'=>$redirect,
                'doc_types'=>['aadhaar','pan'],'options'=>['verification_method'=>['aadhaar'],'pinless'=>true,'usernameless'=>true,'verified_mobile'=>$mobile],
            ]);
            $d = $r->json('data');
            $id = is_array($d) ? ($d['session_id'] ?? null) : null;
            $url = is_array($d) ? ($d['authorization_url'] ?? null) : null;
            $idValid = is_string($id) && preg_match('/^[a-f0-9-]{36}$/iD',$id) === 1;
            $urlValid = is_string($url) && self::safeUrl($url,'digilocker.meripehchaan.gov.in');
            $code = $r->json('code');
            return ['stage'=>$stage,'http_status'=>$r->status(),'provider_code'=>is_int($code) ? $code : null,
                'session_id_valid'=>$idValid,'authorization_url_valid'=>$urlValid,
                'success'=>$r->successful() && $code === 200 && $idValid && $urlValid];
        } catch (\Throwable $e) {
            return ['stage'=>$stage,'success'=>false,'error_class'=>get_class($e)];
        }
    }

    private function token(): string {
        $key = 'idk:digilocker:access:' . hash('sha256',config('services.kyc.base_url').'|'.config('services.kyc.api_key'));
        $token = Cache::get($key);
        if (is_string($token) && $token !== '') return $token;
        try {
            $r = Http::acceptJson()->withHeaders(['x-api-key'=>config('services.kyc.api_key'), 'x-api-secret'=>config('services.kyc.api_secret'), 'x-api-version'=>config('services.kyc.api_version','1.0.0')])->withOptions(['allow_redirects'=>false])->connectTimeout(5)->timeout(15)->post(config('services.kyc.base_url').'/authenticate');
            $token = $r->json('access_token');
            if (!$r->successful() || !is_string($token) || $token === '') self::fail();
            Cache::put($key, $token, now()->addMinutes(5));
            return $token;
        } catch (ValidationException $e) { throw $e; } catch (\Throwable $e) { self::fail(); }
    }
    private function call(string $method,string $path,array $body = [],bool $forReview = false): array {
        // Only these provider operations can be used for a consented, owner-bound
        // document inspection. Inspection never creates local identity claims or approval.
        $sessionPath = '~^/kyc/digilocker/sessions/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/';
        $reviewAllowed = ($method === 'GET' && preg_match($sessionPath.'(?:user/profile|documents/(?:aadhaar|pan))$~iD', $path) === 1) ||
            ($method === 'POST' && $path === '/kyc/pan/verify');
        if ($forReview && !$reviewAllowed) self::fail('Unsupported document inspection operation.',403);
        if (($method === 'POST' && $path === '/kyc/digilocker/sessions/init') ||
            ($method === 'GET' && preg_match('~^/kyc/digilocker/sessions/[a-f0-9-]{36}/status$~iD', $path) === 1) ||
            ($forReview && $reviewAllowed)) {
            $this->readyForInitiation();
        } else {
            $this->ready();
        }
        try {
            // Only DigiLocker initiation and status requests need explicit fresh responses.
            $isInitiation = $method === 'POST' && $path === '/kyc/digilocker/sessions/init';
            $isStatus = $method === 'GET' &&
                preg_match('~^/kyc/digilocker/sessions/[a-f0-9-]{36}/status$~iD', $path) === 1;
            $freshDigiLocker = $isInitiation || $isStatus;

            $headers = [
                'Authorization' => $this->token(),
                'x-api-key' => config('services.kyc.api_key'),
                'x-api-version' => config('services.kyc.api_version', '1.0.0'),
            ];
            if ($freshDigiLocker) {
                $headers['X-Accept-Cache'] = 'false';
            }

            $client = Http::acceptJson()->asJson()->withHeaders($headers)
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(5)->timeout(20);

            $r = $method === 'GET'
                ? $client->get(config('services.kyc.base_url').$path)
                : $client->post(config('services.kyc.base_url').$path, $body);

            $j = $r->json();
            if ($freshDigiLocker) {
                try {
                    $cacheHeader = $r->header('X-Cache');
                    $knownCache = in_array($cacheHeader, [
                        'Hit from cloudfront', 'Miss from cloudfront', 'Error from cloudfront',
                        'Hit from Cloudfront', 'Miss from Cloudfront', 'Error from Cloudfront',
                    ], true) ? $cacheHeader : ($cacheHeader ? 'other' : 'absent');
                    $data = is_array($j) && is_array($j['data'] ?? null) ? $j['data'] : [];
                    $docs = $data['documents_consented'] ?? null;
                    $providerStatus = $data['status'] ?? null;
                    \Illuminate\Support\Facades\Log::info('[DIGILOCKER][CACHE_DIAGNOSTICS]', [
                        'operation' => $isInitiation ? 'initiate' : 'status',
                        'http_status' => $r->status(),
                        'cache_status' => $knownCache,
                        'cache_requested' => false,
                        'provider_status' => in_array($providerStatus, ['created', 'pending', 'succeeded', 'failed', 'expired'], true) ? $providerStatus : null,
                        'aadhaar_consented' => is_array($docs) ? in_array('aadhaar', $docs, true) : null,
                        'pan_consented' => is_array($docs) ? in_array('pan', $docs, true) : null,
                    ]);
                } catch (\Throwable $ignored) {
                    // Diagnostics must not interrupt verification.
                }
            }
            if (!$r->successful() || !is_array($j) || ($j['code'] ?? null) !== 200 || !is_array($j['data'] ?? null)) self::fail('Provider verification is incomplete or unavailable. Please retry or contact support.');
            return $j;
        } catch (ValidationException $e) { throw $e; } catch (\Throwable $e) { self::fail(); }
    }
    public function start(string $mobile): array {
        $redirect = (string)config('digilocker.redirect_url');
        if (parse_url($redirect,PHP_URL_SCHEME) !== 'https' || !parse_url($redirect,PHP_URL_HOST)) self::fail();
        $j = $this->call('POST','/kyc/digilocker/sessions/init',[
            '@entity'=>'in.co.sandbox.kyc.digilocker.session.request','flow'=>'signin','redirect_url'=>$redirect,
            'doc_types'=>['aadhaar','pan'],'options'=>['verification_method'=>['aadhaar'],'pinless'=>true,'usernameless'=>true,'verified_mobile'=>$mobile],
        ])['data'];
        $id = $j['session_id'] ?? null; $url = $j['authorization_url'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9-]{36}$/iD',$id) || !is_string($url) || !self::safeUrl($url,'digilocker.meripehchaan.gov.in')) self::fail();
        return ['id'=>$id,'url'=>$url];
    }
    private static function safeUrl(string $url,string $host): bool {
        $p = parse_url($url); return is_array($p) && ($p['scheme']??'')==='https' && strcasecmp($p['host']??'', $host)===0 && !isset($p['user'],$p['pass']) && !isset($p['user']) && !isset($p['pass']) && (!isset($p['port']) || $p['port']===443) && !isset($p['fragment']);
    }
    public function status(string $id): array {
        $d=$this->call('GET','/kyc/digilocker/sessions/'.rawurlencode($id).'/status')['data'];
        if (($d['id']??null)!==$id || !is_string($d['status']??null)) self::fail();
        if (($d['@entity']??null)!=='in.co.sandbox.kyc.digilocker.session') self::fail();
        return $d;
    }
    public function profile(string $id,bool $forReview=false): array {
        return $this->call('GET','/kyc/digilocker/sessions/'.rawurlencode($id).'/user/profile',[],$forReview)['data'];
    }
    public function document(string $id,string $type,bool $forReview=false): DOMDocument {
        if (!in_array($type,['aadhaar','pan'],true)) self::fail();
        $issuer=$type==='aadhaar'?'in.gov.uidai':(string)config('digilocker.pan_issuer');
        $files=$this->call('GET','/kyc/digilocker/sessions/'.rawurlencode($id).'/documents/'.$type,[],$forReview)['data']['files']??null;
        if (!is_array($files)) self::fail();
        $matches=array_values(array_filter($files,fn($f)=>is_array($f)&&($f['metadata']['issuer_id']??null)===$issuer&&($f['metadata']['ContentType']??null)==='application/xml'));
        if (count($matches)!==1) self::fail('Required issuer XML is missing or ambiguous.',422);
        $f=$matches[0]; $url=$f['url']??null; $size=$f['size']??null;
        if (!is_string($url)||!self::safeUrl($url,(string)parse_url($url,PHP_URL_HOST))||!is_int($size)||$size<1||$size>1048576) self::fail();
        try {
            // Dynamic provider URL, unchanged; pin public IPv4 DNS result to prevent rebinding.
            // No redirects, proxy, cookies or API credentials. TLS peer and hostname checks stay enabled.
            $host=(string)parse_url($url,PHP_URL_HOST);
            if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*$/iD',$host)) self::fail();
            $ips=gethostbynamel($host);
            if (!$ips) self::fail();
            foreach ($ips as $ip) {
                if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE) || !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)) self::fail();
            }
            if (!function_exists('curl_init')) self::fail();
            $xml=''; $ch=curl_init($url);
            curl_setopt_array($ch,[CURLOPT_RESOLVE=>[$host.':443:'.$ips[0]],CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$xml):int{if(strlen($xml)+strlen($chunk)>1048576)return 0;$xml.=$chunk;return strlen($chunk);}]);
            try {$ok=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);}finally{curl_close($ch);}
            if ($ok!==true || $code!==200) self::fail();
            if (strlen($xml)!==$size) self::fail();
            return self::parseXml($xml);
        } catch (ValidationException $e) { throw $e; } catch (\Throwable $e) { self::fail(); }
    }
    public static function parseXml(string $xml): DOMDocument {
        if (strlen($xml)>1048576 || str_contains($xml,"\0") || preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)) self::fail('Unsupported issuer document.',422);
        $old=libxml_use_internal_errors(true);
        try { $doc=new DOMDocument(); if(!$doc->loadXML($xml,LIBXML_NONET)||$doc->doctype) self::fail('Invalid issuer document.',422); return $doc; }
        finally {libxml_clear_errors();libxml_use_internal_errors($old);}
    }
    public static function one(DOMXPath $x,string $path): \DOMElement {
        $n=$x->query($path); if(!$n||$n->length!==1||!($n->item(0) instanceof \DOMElement)) self::fail('Required issuer identity details are missing or ambiguous.',422); return $n->item(0);
    }
    public function verifyPan(
        string $pan,
        string $name,
        string $dob,
        bool $forReview = false
    ): string {
        $j = $this->call('POST', '/kyc/pan/verify', [
            '@entity' => 'in.co.sandbox.kyc.pan_verification.request',
            'pan' => $pan,
            'name_as_per_pan' => $name,
            'date_of_birth' => $dob,
            'consent' => 'Y',
            'reason' => 'Distributor onboarding',
        ], $forReview);

        $d = $j['data'];

        $checks = [
            'entity_match' => ($d['@entity'] ?? null) === 'in.co.sandbox.kyc.pan_verification.response',
            'pan_match' => ($d['pan'] ?? null) === $pan,
            'category_match' => ($d['category'] ?? null) === 'individual',
            'status_valid' => ($d['status'] ?? null) === 'valid',
            'status_code_valid' => ($d['status_code'] ?? null) === 'E',
            'remarks_clear' => ($d['remarks'] ?? null) === null,
            'name_match' => ($d['name_as_per_pan_match'] ?? null) === true,
            'dob_match' => ($d['date_of_birth_match'] ?? null) === true,
        ];

        $failedChecks = array_keys(array_filter(
            $checks,
            static fn ($ok) => $ok === false
        ));

        try {
            \Illuminate\Support\Facades\Log::info(
                '[DIGILOCKER][PAN_VERIFICATION_DIAGNOSTICS]',
                $checks + [
                    'remarks_present' => array_key_exists('remarks', $d),
                    'failed_checks' => $failedChecks,
                ]
            );
        } catch (\Throwable $ignored) {
            // Logging must not interrupt verification.
        }

        if ($failedChecks !== []) {
            self::fail('PAN identity verification did not match.', 422);
        }

        return self::transaction($j);
    }

public function verifyBank(
    string $ifsc,
    string $account,
    string $name
): string {

    try {
        $j = $this->call(
            'GET',
            '/bank/' . rawurlencode($ifsc)
            . '/accounts/' . rawurlencode($account)
            . '/penniless-verify'
        );
    } catch (\Illuminate\Validation\ValidationException $e) {
        try {
            \Illuminate\Support\Facades\Log::warning(
                '[KYC][BANK_PROVIDER_REJECTED]',
                ['http_status' => $e->status]
            );
        } catch (\Throwable $ignored) {
        }

        throw $e;
    }

    $d = $j['data'];

    $checks = [
        'entity_match' => in_array(
            $d['@entity'] ?? null,
            [
                '@in.co.sandbox.bank.account.penny_less_verification_response',
                'in.co.sandbox.bank.account.penny_less_verification_response'
            ],
            true
        ),

   'message_clear' =>
    !isset($d['message'])
    || (
        is_string($d['message'])
        && in_array(
            strtolower(trim($d['message'])),
            [
                '',
                'bank account details verified successfully',
                'bank account details verified successfully.',
            ],
            true
        )
    ),

        'account_exists' =>
            ($d['account_exists'] ?? null) === true,

        'bank_name_present' =>
            is_string($d['name_at_bank'] ?? null),

        'name_match' =>
            is_string($d['name_at_bank'] ?? null)
            && VerifiedKyc::name($d['name_at_bank'])
                === VerifiedKyc::name($name),
    ];

    $failedChecks = array_keys(
        array_filter(
            $checks,
            static fn ($ok) => $ok === false
        )
    );

    try {
        \Illuminate\Support\Facades\Log::info(
            '[KYC][BANK_VERIFICATION_DIAGNOSTICS]',
            $checks + [
                'failed_checks' => $failedChecks
            ]
        );
    } catch (\Throwable $ignored) {
    }

    if ($failedChecks !== []) {
        self::fail(
            'Bank account ownership could not be verified.',
            422
        );
    }

    return self::transaction($j);
}
    
    private static function transaction(array $j): string {
        $id=$j['transaction_id']??null; if(!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id)) self::fail(); return $id;
    }
}
