<?php
// CLI only. Copy to Laravel project root, run with trusted ORIGINAL backup CSV.
// Dry-run by default. Never export the current suspect users table as the source.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc < 2 || !is_file($argv[1])) {
    fwrite(STDERR, "Usage: php import_verified_legacy_identities.php /secure/original.csv [--apply]\n"); exit(1);
}
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
$apply = in_array('--apply', $argv, true);
if (!Schema::hasTable('ignite_registration_legacy_identities') || !Schema::hasTable('ignite_registration_states')) {
    fwrite(STDERR, "Run the two additive migrations first.\n"); exit(1);
}
if (!config('app.key')) { fwrite(STDERR, "APP_KEY is missing.\n"); exit(1); }
$ba = fn($v) => preg_replace('/-001$/', '', strtoupper(trim((string)$v)));
$email = fn($v) => strtolower(trim((string)$v));
$name = fn($v) => mb_strtoupper(trim((string)$v), 'UTF-8');
$phone = function($v) {
    $v = trim((string)$v);
    return preg_match('/^(?:\+91|91)?([6-9][0-9]{9})$/D', $v, $m) ? '+91'.$m[1] : $v;
};
$h = fn($v) => hash_hmac('sha256', $v, (string) config('app.key'));
$sourceHash = hash_file('sha256', $argv[1]);
$fp = fopen($argv[1], 'r');
$header = fgetcsv($fp, 0, ',', '"', '');
if ($header === false) { fwrite(STDERR,"Empty CSV.\n"); exit(1); }
$header = array_map(fn($v) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$v))), $header);
if (count(array_unique($header)) !== count($header) || array_diff(['ba_id','email','full_name','phone'], $header)) {
    fwrite(STDERR, "Required CSV headers: ba_id,email,full_name,phone (optional user_id). Keep phone blank if originally missing.\n"); exit(1);
}
$source = []; $sourceBA = []; $sourceEmail = []; $sourcePhone = []; $sourceId = []; $line=1;
while (($values = fgetcsv($fp, 0, ',', '"', '')) !== false) {
    ++$line;
    if ($values === [null]) { continue; }
    if (count($values) !== count($header)) { fwrite(STDERR,"Malformed CSV row {$line}; abort.\n"); exit(1); }
    $r = array_combine($header, $values);
    $b=$ba($r['ba_id']); $e=$email($r['email']); $n=$name($r['full_name']); $p=$phone($r['phone']); $id=trim((string)($r['user_id']??''));
    $source[] = ['line'=>$line,'ba'=>$b,'email'=>$e,'name'=>$n,'phone'=>$p,'id'=>$id];
    if ($b!=='') { $sourceBA[$b]=($sourceBA[$b]??0)+1; }
    if ($e!=='') { $sourceEmail[$e]=($sourceEmail[$e]??0)+1; }
    if ($p!=='') { $sourcePhone[$p]=($sourcePhone[$p]??0)+1; }
    if ($id!=='') { $sourceId[$id]=($sourceId[$id]??0)+1; }
}
fclose($fp);
if (!$source) { fwrite(STDERR,"No source rows.\n"); exit(1); }
// Run while registration/admin identity writers are paused. Read only users; never rewrite them.
$liveBA=[]; $liveEmail=[]; $livePhone=[];
foreach(DB::table('users')->select('id','distributor_id','email','phone','full_name','is_registered','account_type')->orderBy('id')->cursor() as $u) {
    $b=$ba($u->distributor_id); $e=$email($u->email); $p=$phone($u->phone);
    if ($b!=='') { $liveBA[$b][]=$u; }
    if ($e!=='') { $liveEmail[$e]=($liveEmail[$e]??0)+1; }
    if ($p!=='') { $livePhone[$p]=($livePhone[$p]??0)+1; }
}
$existingById=[]; $existingByBA=[]; $existingByEmail=[];
foreach(DB::table('ignite_registration_legacy_identities')->cursor() as $r) {
    $existingById[$r->user_id]=$r; $existingByBA[$r->ba_id]=$r->user_id; $existingByEmail[$r->email_hash]=$r->user_id;
}
$knownIncidents = [1000233,1000227,1000228,1000229,1000230];
$counts=[]; $eligible=[]; $skip=function($reason,$r,$id=null)use(&$counts){$counts[$reason]=($counts[$reason]??0)+1; if(!in_array($reason,['already_registered','already_imported'])) {echo "REVIEW line={$r['line']} user_id=".($id??'unknown')." reason={$reason}\n";} };
foreach($source as $r) {
    $b=$r['ba']; $e=$r['email']; $n=$r['name']; $p=$r['phone']; $id=$r['id'];
    if (!preg_match('/^[A-Z0-9]{1,50}$/D',$b)||!filter_var($e,FILTER_VALIDATE_EMAIL)||$n===''||($id!==''&&!ctype_digit($id))) { $skip('invalid_source',$r);continue; }
    if (($sourceBA[$b]??0)!==1||($sourceEmail[$e]??0)!==1||($p!==''&&($sourcePhone[$p]??0)!==1)||($id!==''&&($sourceId[$id]??0)!==1)) { $skip('ambiguous_source',$r);continue; }
    if(count($liveBA[$b]??[])!==1){$skip('ambiguous_or_missing_live_ba',$r);continue;}
    $u=$liveBA[$b][0];
    if($id!==''&&(int)$id!==(int)$u->id){$skip('user_id_mismatch',$r,$u->id);continue;}
    if($u->is_registered){$skip('already_registered',$r,$u->id);continue;}
    if(in_array((int)$u->id,$knownIncidents,true)){$skip('known_incident_manual_review',$r,$u->id);continue;}
    if($u->account_type!=='distributor'||$email($u->email)!==$e||$name($u->full_name)!==$n||($p!==''&&$phone($u->phone)!==$p)){$skip('identity_mismatch',$r,$u->id);continue;}
    if(($liveEmail[$e]??0)!==1||($phone($u->phone)!==''&&($livePhone[$phone($u->phone)]??0)!==1)){$skip('live_contact_conflict',$r,$u->id);continue;}
    $record=['user_id'=>$u->id,'ba_id'=>$b,'email_hash'=>$h($e),'name_hash'=>$h($n),'phone_hash'=>$p===''?null:$h($p),'source_sha256'=>$sourceHash,'created_at'=>now(),'updated_at'=>now()];
    $old=$existingById[$u->id]??null;
    if($old){$same=$old->ba_id===$b&&$old->email_hash===$record['email_hash']&&$old->name_hash===$record['name_hash']&&$old->phone_hash===$record['phone_hash'];$skip($same?'already_imported':'different_existing_snapshot',$r,$u->id);continue;}
    if(isset($existingByBA[$b])||isset($existingByEmail[$record['email_hash']])){$skip('snapshot_conflict',$r,$u->id);continue;}
    $eligible[]=$record;
}
echo "Mode: ".($apply?'APPLY':'DRY RUN')."\nSource SHA256: {$sourceHash}\nEligible: ".count($eligible)."\n";
ksort($counts); foreach($counts as $reason=>$count){echo "{$reason}: {$count}\n";}
if($apply){
    // Atomic insert only. Any unique conflict rolls the import back; never overwrite an earlier trusted snapshot.
    DB::transaction(function()use($eligible){foreach(array_chunk($eligible,200) as $chunk){DB::table('ignite_registration_legacy_identities')->insert($chunk);}});
    echo "Imported ".count($eligible)." trusted identity mappings. No users were modified. OTP verification still required.\n";
}else{echo "No rows written. Review all exclusions before applying.\n";}
