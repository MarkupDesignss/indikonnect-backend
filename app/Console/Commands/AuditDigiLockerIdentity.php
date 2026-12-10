<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Services\Identity\VerifiedKyc;

final class AuditDigiLockerIdentity extends Command
{
    protected $signature='kyc:audit-identities';
    protected $description='Read-only audit of historical PAN, Aadhaar and bank conflicts; never print identity values.';
    public function handle(): int {
        if(strlen((string)config('digilocker.fingerprint_key'))<43){$this->error('Configure a stable fingerprint key first.');return self::FAILURE;}
        $owners=[];$unreadable=[];$conflicts=[];$perOwner=[];
        $record=function($id,$kind,$raw,$ifsc=null)use(&$owners,&$unreadable,&$perOwner){
            if($raw===null||trim((string)$raw)==='')return;
            $v=VerifiedKyc::readStored($raw);
            $v=is_string($v)?strtoupper(trim($v)):'';
            $valid=match($kind){'pan'=>preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/D',$v),'aadhaar'=>preg_match('/^[0-9]{12}$/D',$v),'bank'=>preg_match('/^[0-9]{6,34}$/D',$v)&&preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/D',strtoupper(trim((string)$ifsc))),default=>false};
            if(!$valid){$unreadable[$kind][$id]=true;return;}
            if($kind==='bank')$v=VerifiedKyc::bankKey((string)$ifsc,$v);
            $hash=VerifiedKyc::fingerprint('audit-'.$kind,$v);
            $owners[$kind][$hash][$id]=true;$perOwner[$kind][$id][$hash]=true;
        };
        foreach(DB::table('users')->useWritePdo()->select('id','complete_pan_card','complete_aadhar_card')->lazyById(250) as $u){$record($u->id,'pan',$u->complete_pan_card);$record($u->id,'aadhaar',$u->complete_aadhar_card);}
        foreach(DB::table('distributor_profiles')->useWritePdo()->select('id','user_id','encrypted_pan','encrypted_aadhaar','encrypted_bank_account','complete_bank_account','bank_ifsc')->lazyById(250) as $p){$record($p->user_id,'pan',$p->encrypted_pan);$record($p->user_id,'aadhaar',$p->encrypted_aadhaar);$record($p->user_id,'bank',$p->encrypted_bank_account,$p->bank_ifsc);$record($p->user_id,'bank',$p->complete_bank_account,$p->bank_ifsc);}
        $bad=false;
        foreach(['pan','aadhaar','bank'] as $kind){
            $multi=array_filter($owners[$kind]??[],fn($v)=>count($v)>1);$multiOwn=array_filter($perOwner[$kind]??[],fn($v)=>count($v)>1);$unknown=$unreadable[$kind]??[];
            $this->line(sprintf('%s: duplicate groups=%d; multiple values on one owner=%d; unreadable owners=%d',$kind,count($multi),count($multiOwn),count($unknown)));
            foreach($multi as $ids)$this->line('  Duplicate owner IDs: '.implode(',',array_keys($ids)));
            foreach(array_keys($multiOwn) as $id)$this->line('  Conflicting owner ID: '.$id);
            foreach(array_keys($unknown) as $id)$this->line('  Unreadable owner ID: '.$id);
            $bad=$bad||$multi||$multiOwn||$unknown;
        }
        $this->warn('Read-only audit is not proof of historical ownership or masked Aadhaar uniqueness. Review trusted source and provider records before rollout.');
        return $bad?self::FAILURE:self::SUCCESS;
    }
}
