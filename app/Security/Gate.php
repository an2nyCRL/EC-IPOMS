<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Database,Clock,Config,Problem};
/** Stored roles remain authoritative; owner authority always requires is_owner. */
final class Gate {
    public const ROLES=['owner','lead','cashier','kitchen','inventory','inventory_viewer'];
    public const LABELS=['owner'=>'Business Owner','lead'=>'Lead Operator','cashier'=>'Cashier','kitchen'=>'Kitchen Staff','inventory'=>'Inventory Staff','inventory_viewer'=>'Inventory Viewer','unassigned'=>'Unassigned'];
    public function __construct(private Database $db,private Clock $clock,private Config $cfg) {}
    public function user(int $id,bool $lock=false):array {
        $u=$this->db->record('staff',$id,$lock);
        $legacy=$this->db->record('roles',(int)$u['role_id']);
        $u['legacy_role']=$legacy['code'];
        $u['role']=(int)$u['is_owner']===1?'owner':(in_array($legacy['code'],self::ROLES,true)&&$legacy['code']!=='owner'?$legacy['code']:'unassigned');
        $u['profile_label']=self::LABELS[$u['role']];
        return $u;
    }
    public function check(array $actor,array $roles,bool $fresh=false,bool $lock=false,bool $operational=false):array {
        $scope=$actor['scope']??'normal';
        Problem::require(in_array($scope,['normal','pos'],true),'LOGIN_REQUIRED','Complete the current verification before using business operations.',401);
        $pos=$scope==='pos';
        Problem::require(!$pos||$operational,'BACKOFFICE_REQUIRED','Use full account sign-in for this operation. A terminal PIN cannot authorize it.',403);
        $u=$this->user((int)$actor['id'],$lock);
        ClassroomAccess::check($this->cfg,$this->db,$u);
        Problem::require($u['status']==='active'&&$u['email_verified_at']!==null&&$u['security_ready_at']!==null&&($u['quarantine_until']===null||$this->clock->expired($u['quarantine_until'])),'ACCESS_REVOKED','Sign in again or contact a business owner.',403);
        Problem::require((int)$u['access_version']===(int)$actor['access_version'],'ACCESS_REVOKED','Your access changed. Sign in again.',401);
        // Legacy administrator means owner authority, never any staff record with role_id=1.
        $allowed=array_unique(array_map(static fn($r)=>$r==='administrator'?'owner':$r,$roles));
        $ok=in_array($u['role'],$allowed,true)||($operational&&$u['role']==='owner');
        Problem::require($ok,'FORBIDDEN','This operation is not permitted for your profile.',403);
        if($pos){
            $r=$this->db->one("SELECT a.id FROM authentication_sessions a JOIN pos_sessions s ON s.id=a.id JOIN pos_terminals t ON t.id=s.terminal_id JOIN pos_credentials p ON p.id=a.staff_id WHERE a.id=? AND a.staff_id=? AND a.scope='pos' AND a.revoked_at IS NULL AND a.expires_at>? AND a.last_activity>? AND p.enabled=1 AND p.pin_version=s.pin_version AND t.revoked_at IS NULL AND t.expires_at>? AND t.epoch=(SELECT epoch FROM system_state WHERE id=1)",[$actor['auth_session_id']??0,$u['id'],$this->clock->now(),gmdate('Y-m-d H:i:s',$this->clock->timestamp()-120),$this->clock->now()]);
            Problem::require($r&&(int)$u['is_owner']===0,'ACCESS_REVOKED','Unlock the enrolled terminal again.',401);
        }
        // The existing session freshness column is now established by password sign-in
        // or password reauthentication; optional stored factors remain unchanged.
        if($fresh&&!$operational)Problem::require(isset($actor['factor_at'])&&strtotime($actor['factor_at'].' UTC')>$this->clock->timestamp()-300,'REAUTH_REQUIRED','Confirm your password to continue.',428);
        return [...$actor,...$u,'factor_at'=>$actor['factor_at']??null];
    }
    public function owner(array $actor,bool $fresh=true,bool $lock=false):array {
        return $this->check($actor,['owner'],$fresh,$lock);
    }
    public static function capabilities(string $role):array {
        return match($role){
            'owner'=>['dashboard','orders','payments','sessions','kitchen','inventory.read','inventory.write','reports','closing','catalog','staff','settings','account'],
            'lead'=>['dashboard','orders','payments','sessions','kitchen','inventory.read','inventory.write','reports','closing','catalog','account'],
            'cashier'=>['dashboard','orders','payments','sessions','account'],
            'kitchen'=>['dashboard','kitchen','account'],
            'inventory'=>['dashboard','inventory.read','inventory.write','reports','account'],
            'inventory_viewer'=>['dashboard','inventory.read','reports','account'],
            default=>[]
        };
    }
    public static function publicUser(array $u):array {
        $r=array_intersect_key($u,array_flip(['id','full_name','username','email','role_id','is_owner','status','record_version','access_version','security_ready_at','factor_at']));
        foreach(['id','role_id','is_owner','record_version','access_version'] as $key)if(isset($r[$key]))$r[$key]=(int)$r[$key];
        $role=(int)($u['is_owner']??0)===1?'owner':($u['role']??match((int)($u['role_id']??0)){2=>'cashier',3=>'lead',4=>'kitchen',5=>'inventory',6=>'inventory_viewer',default=>'unassigned'});
        $r['role']=in_array($role,self::ROLES,true)?$role:'unassigned';
        $r['profile_label']=self::LABELS[$r['role']];
        $r['capabilities']=self::capabilities($r['role']);
        return $r;
    }
}
