<?php
declare(strict_types=1);
namespace Eclissi\Core;
final class Audit {
    public function __construct(private Database $db,private Config $cfg,private Clock $clock){
    }
    /** Caller supplies a sanitized allow-listed payload, never raw HTTP input. */
    public function record(?int $actor,string $action,string $target,array $data=[]):void{
        $this->db->transaction(function()use($actor,$action,$target,$data){
            $head=$this->db->lock('SELECT * FROM system_state WHERE id=1');
            if(!$head)throw new Problem('AUDIT_UNAVAILABLE','Audit storage unavailable. No change was saved.',503);
            $seq=(int)$head['audit_sequence']+1;
            $at=$this->clock->now();
            $payload=Crypto::canonical($data);
            $h=hash_hmac('sha256',Crypto::canonical([$seq,$actor,$action,$target,$payload,$head['audit_hash'],$at]),$this->cfg->key('AUDIT_KEY'));
            $this->db->insert('audit_events',['id'=>$seq,'actor_id'=>$actor,'action'=>$action,'target'=>$target,'payload'=>$payload,'previous_hash'=>$head['audit_hash'],'event_hash'=>$h,'created_at'=>$at]);
            $this->db->update('system_state',1,['audit_hash'=>$h,'audit_sequence'=>$seq]);
        });
    }
    public function verify():array{
        $prev=str_repeat('0',64);
        $n=0;
        foreach($this->db->rows('SELECT * FROM audit_events ORDER BY id') as $r){
            $n++;
            $h=hash_hmac('sha256',Crypto::canonical([(int)$r['id'],$r['actor_id']===null?null:(int)$r['actor_id'],$r['action'],$r['target'],$r['payload'],$prev,$r['created_at']]),$this->cfg->key('AUDIT_KEY'));
            Problem::require($n===(int)$r['id']&&hash_equals($prev,$r['previous_hash'])&&hash_equals($h,$r['event_hash']),'AUDIT_TAMPER','Audit integrity check failed.',503);
            $prev=$h;
        }
        $head=$this->db->one('SELECT * FROM system_state WHERE id=1');
        Problem::require((int)$head['audit_sequence']===$n&&hash_equals($prev,$head['audit_hash']),'AUDIT_TAMPER','Audit head mismatch.',503);
        return ['events'=>$n,'head'=>$prev];
    }
}
