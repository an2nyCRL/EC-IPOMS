<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require __DIR__.'/Fixtures.php';

use Eclissi\Core\Problem;
use EclissiTests\Fixture;

$checks=[];$failed=0;
function orTest(string $name,callable $test):void {global $checks,$failed;try{$test();$checks[]=['name'=>$name,'pass'=>true];echo "PASS $name\n";}catch(Throwable $e){$failed++;$checks[]=['name'=>$name,'pass'=>false,'error'=>$e->getMessage()];echo "FAIL $name: {$e->getMessage()}\n";}}
function orEq(mixed $actual,mixed $expected):void {if($actual!==$expected)throw new RuntimeException(json_encode(['actual'=>$actual,'expected'=>$expected],JSON_THROW_ON_ERROR));}
function orTrue(bool $value,string $message):void {if(!$value)throw new RuntimeException($message);}
function orDeny(callable $test,string $code):void {try{$test();}catch(Problem $e){orEq($e->type,$code);return;}throw new RuntimeException('Expected '.$code);}
function orFixture():Fixture {
    $f=new Fixture();$a=$f->app;
    $a->audit->record($f->users['owner1'],'owner.invited','owner_invitation:42',['invitation_id'=>42,'invited_by'=>$f->users['owner1'],'reason'=>'Second owner will manage the evening shift']);
    $a->audit->record($f->users['owner2'],'owner.accepted','staff:'.$f->users['owner2'],['staff_id'=>$f->users['owner2'],'invitation_id'=>42,'invited_by'=>$f->users['owner1'],'from_role'=>'cashier','to_role'=>'owner']);
    $a->audit->record($f->users['owner1'],'staff.approve','staff:'.$f->users['cashier'],['role_id'=>2,'status'=>'active']);
    $a->audit->record($f->users['owner2'],'order.created','order:123',['total'=>60000]);
    $a->audit->record($f->users['lead'],'inventory.received','inventory:34',['quantity_q4'=>50000]);
    return $f;
}

orTest('Owner report distinguishes the inviter, accepting owner and affected staff identity',function(){
    $f=orFixture();$r=$f->app->reports->report($f->actor('owner1'),['type'=>'activity']);
    $rows=array_column($r['rows'],null,'action');
    orEq($rows['owner.invited']['action_label'],'Owner invitation sent');
    orEq((int)$rows['owner.invited']['actor_id'],$f->users['owner1']);
    orEq($rows['owner.invited']['actor_name'],'Owner1 Test');
    orEq($rows['owner.invited']['reason'],'Second owner will manage the evening shift');
    orEq((int)$rows['owner.accepted']['actor_id'],$f->users['owner2']);
    orTrue(str_contains($rows['owner.accepted']['details'],'Invited by staff ID: '.$f->users['owner1']),'The authorizing owner must be attributable.');
    orTrue(str_contains($rows['owner.accepted']['details'],'New role: Business Owner'),'Show a readable role.');
    orEq($rows['staff.approve']['action_label'],'Employee access approved');
});
orTest('Lead activity report excludes owner and staff access events but retains operational actions',function(){
    $f=orFixture();$r=$f->app->reports->report($f->actor('lead'),['type'=>'activity']);
    orEq(array_column($r['rows'],'action'),['order.created','inventory.received']);
    $filtered=$f->app->reports->report($f->actor('lead'),['type'=>'activity','employee_id'=>$f->users['owner2']]);
    orEq(array_column($filtered['rows'],'action'),['order.created']);
    orEq((int)$filtered['rows'][0]['actor_id'],$f->users['owner2']);
});
orTest('Owner report staff filter selects the executor, including acceptance by the recipient',function(){
    $f=orFixture();$r=$f->app->reports->report($f->actor('owner1'),['type'=>'activity','employee_id'=>$f->users['owner2']]);
    orEq(array_column($r['rows'],'action'),['owner.accepted','order.created']);
    orEq($r['employee_name'],'Owner2 Test');
});
orTest('Account secrets and arbitrary private payload fields never reach the report or saved snapshot',function(){
    $f=orFixture();$a=$f->app;
    $a->audit->record($f->users['owner1'],'owner.demoted','staff:'.$f->users['owner2'],['staff_id'=>$f->users['owner2'],'reason'=>'Owner stepped down','from_role'=>'owner','to_role'=>'lead','password'=>'PRIVATE-PASSWORD','token'=>'PRIVATE-TOKEN','email'=>'private-recipient@example.test','emergency_contact'=>'PRIVATE-CONTACT','payload'=>['secret'=>'PRIVATE-NESTED']]);
    $report=$a->reports->report($f->actor('owner1'),['type'=>'activity']);
    $snapshot=$a->db->one('SELECT snapshot_json FROM report_logs ORDER BY id DESC LIMIT 1')['snapshot_json'];
    foreach([json_encode($report,JSON_THROW_ON_ERROR),$snapshot]as $json){
        foreach(['PRIVATE-PASSWORD','PRIVATE-TOKEN','private-recipient@example.test','PRIVATE-CONTACT','PRIVATE-NESTED']as $secret)orTrue(!str_contains($json,$secret),'Private payload leaked into activity report.');
        orTrue(str_contains($json,'Previous role: Business Owner'),'The public access decision should remain useful.');
        orTrue(str_contains($json,'New role: Lead Operator'),'The replacement role should remain visible.');
    }
});
orTest('Deactivated and demoted owners remain attributable in historical activity and saved reports',function(){
    $f=orFixture();$a=$f->app;$id=$f->users['owner2'];
    $before=$a->reports->report($f->actor('owner1'),['type'=>'activity','employee_id'=>$id]);
    $stored=$a->db->one('SELECT id,snapshot_json FROM report_logs ORDER BY id DESC LIMIT 1');
    $a->db->update('staff',$id,['status'=>'inactive','is_owner'=>0,'role_id'=>3,'access_version'=>2]);
    $after=$a->reports->report($f->actor('owner1'),['type'=>'activity','employee_id'=>$id]);
    orEq($after['rows'],$before['rows']);
    orEq($after['employee_name'],'Owner2 Test');
    orEq($a->db->record('report_logs',(int)$stored['id'])['snapshot_json'],$stored['snapshot_json']);
    orEq((int)$a->db->one('SELECT COUNT(*) AS n FROM staff')['n'],6);
    $a->audit->verify();
});
orTest('Report generation does not modify owner identities, access versions, tokens or financial records',function(){
    $f=orFixture();$a=$f->app;$tables=['staff','account_links','authentication_sessions','payments','financial_entries'];
    $before=[];foreach($tables as $table)$before[$table]=$a->db->rows('SELECT * FROM '.$table);
    $a->reports->report($f->actor('owner1'),['type'=>'activity']);
    foreach($tables as $table)orEq($a->db->rows('SELECT * FROM '.$table),$before[$table]);
    orEq((int)$a->db->one('SELECT COUNT(*) AS n FROM report_logs')['n'],1);
    $a->audit->verify();
});
orTest('A stale owner session cannot read the expanded owner activity report after access is revoked',function(){
    $f=orFixture();$a=$f->app;$actor=$f->actor('owner2');
    $a->db->update('staff',$f->users['owner2'],['is_owner'=>0,'role_id'=>3,'access_version'=>2]);
    orDeny(fn()=>$a->reports->report($actor,['type'=>'activity']),'ACCESS_REVOKED');
    $current=$f->actor('owner2');
    orEq(array_column($a->reports->report($current,['type'=>'activity'])['rows'],'action'),['order.created','inventory.received']);
});
orTest('A legacy administrator role without owner authority cannot request owner activity',function(){
    $f=orFixture();orDeny(fn()=>$f->app->reports->report($f->actor('admin'),['type'=>'activity']),'FORBIDDEN');
});

$result=['suite'=>'v0.7.3 owner activity report boundaries','passed'=>count($checks)-$failed,'failed'=>$failed,'scope'=>'Native PHP and PDO SQLite with synthetic audit events; checks reporting authorization, attribution, redaction and snapshot retention.','checks'=>$checks];
file_put_contents(__DIR__.'/owner-report-v073-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($result,JSON_PRETTY_PRINT)."\n";exit($failed?1:0);
