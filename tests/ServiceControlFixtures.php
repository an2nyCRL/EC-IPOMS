<?php
declare(strict_types=1);
namespace EclissiTests;
use Eclissi\Core\{Config,Crypto};
use Eclissi\Modules\ServiceControl;
use Eclissi\Tools\{AppContainerControl,ServiceControlWorker};

/** Test adapter only. Production CLI constructs DockerAppControl directly. */
final class FakeAppContainer implements AppContainerControl {
    public string $id;public string $state='running';public bool $healthy=true;public bool $becomesHealthy=true;public array $calls=[];public ?\Throwable $inspectionFailure=null;public ?\Throwable $operationFailure=null;public ?\Closure $duringLookup=null;
    public function __construct(){$this->id=str_repeat('a',64);}
    public function inspectApp():array{if($this->inspectionFailure)throw $this->inspectionFailure;return ['id'=>$this->id,'state'=>$this->state,'healthy'=>$this->healthy];}
    public function operate(string $action,string $containerId,?callable $beforePost=null):void{
        if($this->duringLookup)($this->duringLookup)();if($beforePost)$beforePost();
        $this->calls[]=[$action,$containerId];if($this->operationFailure)throw $this->operationFailure;
        $this->state=$action==='stop'?'stopped':'running';$this->healthy=$action!=='stop'&&$this->becomesHealthy;
    }
}
final class ControlFixture {
    public Fixture $f;public Config $config;public ServiceControl $service;public FakeAppContainer $docker;public ServiceControlWorker $worker;public array $actor;
    public function __construct(bool $enabled=true){
        $this->f=new Fixture();$a=$this->f->app;
        $this->config=new Config([...$a->config->all(),'SERVICE_CONTROL_ENABLED'=>$enabled?'1':'0','SERVICE_CONTROL_PROJECT'=>'ecipoms-fixture']);
        $this->service=new ServiceControl($a->db,$this->config,$this->f->clock,$a->gate,$a->audit);$this->docker=new FakeAppContainer();
        $this->worker=new ServiceControlWorker($a->db,$this->config,$this->f->clock,$this->docker,0);$this->actor=$this->session('lead');
    }
    public function session(string $name,string $scope='normal'):array{
        $a=$this->f->app;$clock=$this->f->clock;$u=$this->f->actor($name);
        $id=$a->db->insert('authentication_sessions',['token_hash'=>hash('sha256',Crypto::token()),'staff_id'=>$u['id'],'scope'=>$scope,'access_version'=>$u['access_version'],'epoch'=>$a->config->get('DEPLOYMENT_EPOCH'),'context_hash'=>hash('sha256','control-fixture'),'issued_at'=>$clock->now(),'last_activity'=>$clock->now(),'expires_at'=>$clock->after(3600),'factor_at'=>$scope==='normal'?$clock->now():null]);
        if($scope==='pos'){
            if(!$a->db->one('SELECT id FROM pos_credentials WHERE id=?',[$u['id']]))$a->db->insert('pos_credentials',['id'=>$u['id'],'pin_hash'=>'synthetic-verifier-unused','updated_at'=>$clock->now()]);
            $terminal=$a->db->insert('pos_terminals',['token_hash'=>hash('sha256',Crypto::token()),'label'=>'Synthetic control terminal','enrolled_by'=>$this->f->users['owner1'],'epoch'=>$a->config->get('DEPLOYMENT_EPOCH'),'created_at'=>$clock->now(),'expires_at'=>$clock->after(86400)]);
            $a->db->insert('pos_sessions',['id'=>$id,'terminal_id'=>$terminal,'pin_version'=>1]);
        }
        return [...$u,'auth_session_id'=>$id,'scope'=>$scope];
    }
    public function ready():array{return $this->worker->tick();}
    public function command(string $action='stop',?string $key=null):array{return $this->service->command($this->actor,['action'=>$action,'request_key'=>$key??Crypto::token(),'version'=>$this->service->status($this->actor)['version'],'confirmed'=>true]);}
    /** Guard fixtures deliberately isolate each unfinished-work predicate. */
    public function blocker(string $code):int{
        $a=$this->f->app;$db=$a->db;$clock=$this->f->clock;$open=$code==='OPEN_DAY';
        $day=$db->insert('business_days',['business_date'=>'2026-10-19','status'=>$open?'open':'closed','active_slot'=>$open?1:null,'opened_by'=>$this->actor['id'],'opening_float'=>0,'opened_at'=>$clock->now()]);
        if($open)return $day;
        $order=$db->insert('customer_orders',['cashier_id'=>$this->actor['id'],'business_day_id'=>$day,'status'=>$code==='PENDING_ORDERS'?'pending':'paid','subtotal'=>100,'total_amount'=>100,'tax_json'=>'{}','billing_profile'=>'{}','billing_version'=>'synthetic','submission_key'=>Crypto::token(),'submission_hash'=>hash('sha256','fixture'),'created_at'=>$clock->now()]);
        if($code==='PENDING_ORDERS')return $order;
        $table=$db->insert('dining_tables',['table_number'=>99]);
        $session=$db->insert('dining_sessions',['order_id'=>$order,'table_id'=>$table,'participants'=>1,'released_at'=>$code==='DINING_GROUPS'?null:$clock->now()]);
        if($code==='DINING_GROUPS')return $session;
        if($code==='INITIAL_KITCHEN')return $db->insert('initial_batches',['session_id'=>$session,'expected_pieces'=>6,'recorded_by'=>$this->actor['id']]);
        return $db->insert('refill_requests',['session_id'=>$session,'staff_id'=>$this->actor['id'],'refill_number'=>1,'submission_key'=>Crypto::token(),'submission_hash'=>hash('sha256','fixture'),'created_at'=>$clock->now()]);
    }
}
