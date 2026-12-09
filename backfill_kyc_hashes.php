<?php
// Run from the Laravel project directory, from CLI only. Dry run unless --apply.
if (PHP_SAPI !== 'cli') { exit(1); }
$apply = in_array('--apply', $argv, true);
$root = getcwd();
if (!is_file($root . '/artisan') || !is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run from the Laravel backend root.\n"); exit(1);
}
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\API\AuthController;
try {
    $c = app(AuthController::class);
    $methods = [];
    foreach (['readRegistrationKyc','registrationKycHash','compareRegistrationKycOwners','acquireRegistrationKycLock','releaseRegistrationKycLocks'] as $m) {
        $methods[$m] = new ReflectionMethod($c, $m);
        $methods[$m]->setAccessible(true);
    }
    $call = static fn ($m, ...$args) => $methods[$m]->invoke($c, ...$args);
    if (trim((string)config('app.key')) === '') { throw new RuntimeException('Missing key'); }
    $summary = [];
    foreach (['aadhaar','pan'] as $type) {
        $hashField = $type . '_hash'; $field = 'encrypted_' . $type;
        $legacy = $type === 'aadhaar' ? 'complete_aadhar_card' : 'complete_pan_card';
        $missing = static fn ($q) => $q->whereNull($hashField)->orWhereRaw('TRIM(`'.$hashField.'`) = ?', ['']);
        $rows = DB::table('distributor_profiles')->useWritePdo()->whereNotNull($field)->whereRaw('TRIM(`'.$field.'`) <> ?', [''])->where($missing)->select('id','user_id')->get();
        $counts = ['candidates'=>$rows->count(),'eligible'=>0,'updated'=>0,'duplicate_or_review'=>0,'orphan'=>0,'changed_or_existing'=>0,'failed'=>0];
        foreach ($rows as $candidate) {
            $locks = []; $status = 'failed';
            try {
                $methods['acquireRegistrationKycLock']->invokeArgs($c, ['user:'.$candidate->user_id, &$locks]);
                $p = DB::table('distributor_profiles')->useWritePdo()->where('id',$candidate->id)->first();
                $u = DB::table('users')->useWritePdo()->where('id',$candidate->user_id)->first();
                if (!$u) { $status = 'orphan'; }
                elseif (!$p || (int)$p->user_id !== (int)$u->id || trim((string)$p->{$hashField}) !== '' || trim((string)$p->{$field}) === '') { $status = 'changed_or_existing'; }
                else {
                    $value = $call('readRegistrationKyc',$type,$p->{$field});
                    $old = trim((string)($u->{$legacy} ?? ''));
                    if ($value === null || ($old !== '' && $call('readRegistrationKyc',$type,$old) !== $value)) { $status = 'duplicate_or_review'; }
                    else {
                        $methods['acquireRegistrationKycLock']->invokeArgs($c, [$type.':'.$value, &$locks]);
                        // Do not treat other unreadable identifiers as clear; keep controller policy.
                        $call('compareRegistrationKycOwners',$type,$value,(int)$p->user_id,true);
                        $hash = $call('registrationKycHash',$type,$value);
                        if (!$apply) { $status = 'eligible'; }
                        else {
                            $n = DB::table('distributor_profiles')->where('id',$p->id)->where('user_id',$p->user_id)
                                ->whereIn('user_id',DB::table('users')->select('id'))
                                ->whereRaw('BINARY `'.$field.'` = ?',[$p->{$field}])->where($missing)->update([$hashField=>$hash]);
                            $status = $n === 1 ? 'updated' : 'changed_or_existing';
                        }
                    }
                }
            } catch (\Illuminate\Validation\ValidationException $e) { $status = 'duplicate_or_review'; }
            catch (\Throwable $e) { $status = 'failed'; }
            finally { $call('releaseRegistrationKycLocks',$locks); }
            $counts[$status]++;
            if (!in_array($status,['eligible','updated'],true)) {
                echo json_encode(['type'=>$type,'user_id'=>$candidate->user_id,'profile_id'=>$candidate->id,'status'=>$status]), PHP_EOL;
            }
        }
        $summary[$type] = $counts;
    }
    echo json_encode(['mode'=>$apply?'apply':'dry-run','summary'=>$summary],JSON_PRETTY_PRINT),PHP_EOL;
} catch (\Throwable $e) {
    fwrite(STDERR,'Backfill could not start: '.get_class($e).PHP_EOL); exit(1);
}
