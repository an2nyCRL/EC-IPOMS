<?php
declare(strict_types=1);
/** Internal helper: create synthetic v0.5.1 data through the supplied original source. */
if(PHP_SAPI!=='cli')exit(1);
$input=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
$baseline=$input['baseline']??'';
if(!is_file($baseline.'/VERSION')||trim(file_get_contents($baseline.'/VERSION'))!=='0.5.1')throw new RuntimeException('The supplied original v0.5.1 source is required.');
if(!preg_match('/^mysql:host=127\.0\.0\.1;port=[0-9]{4,5};dbname=ec_ipoms_test_[a-f0-9]+;charset=utf8mb4$/D',$input['config']['DB_DSN']??''))throw new RuntimeException('Only an isolated test schema is allowed.');
require $baseline.'/bootstrap.php';
require $baseline.'/tests/Fixtures.php';
use Eclissi\Application;
use Eclissi\Core\{Config,Database,PdoDriver,Migrator,Crypto};
use EclissiTests\{TestClock,TestFactors};
$cfg=new Config($input['config']);$clock=new TestClock();$clock->time=(int)$input['time'];$db=new Database(new PdoDriver($cfg));
Migrator::migrate($db,$cfg);$a=new Application($cfg,$db,$clock,new TestFactors());
$users=[];$hash=$a->crypto->password('Synthetic upgrade passphrase 456!');
foreach([['owner1',1,1],['owner2',1,1],['cashier',2,0],['lead',3,0],['kitchen',4,0],['admin',1,0]]as [$name,$role,$owner]){
 $id=$db->insert('staff',['full_name'=>ucfirst($name).' Upgrade Test','username'=>$name,'email'=>$name.'@example.test','email_key'=>$name.'@example.test','password_hash'=>$hash,'role_id'=>$role,'is_owner'=>$owner,'status'=>'active','email_verified_at'=>$clock->now(),'security_ready_at'=>$clock->now(),'created_at'=>$clock->now(),'updated_at'=>$clock->now()]);$users[$name]=$id;
 if(!$owner)$db->insert('authenticators',['staff_id'=>$id,'kind'=>'totp','label'=>'Synthetic legacy factor','secret_ciphertext'=>$a->crypto->encrypt('JBSWY3DPEHPK3PXP','totp:'.$id),'status'=>'verified','created_at'=>$clock->now(),'verified_at'=>$clock->now()]);
 else for($i=0;$i<2;$i++)$db->insert('authenticators',['staff_id'=>$id,'kind'=>'webauthn','label'=>'Synthetic hardware fixture '.$i,'credential_hash'=>hash('sha256',$name.':'.$i),'source_json'=>'{}','status'=>'verified','aaguid'=>'test-only','hardware_eligible'=>1,'created_at'=>$clock->now(),'verified_at'=>$clock->now()]);
}
$actor=fn($name)=>[...$a->gate->user($users[$name]),'factor_at'=>$clock->now()];
$pair=sodium_crypto_box_keypair_from_secretkey_and_publickey(base64_decode($input['worker_private']),$cfg->key('OUTBOX_PUBLIC_KEY'));
foreach(['cashier','lead','kitchen']as $name){
 $u=$actor($name);$ctx='legacy-pin-'.$name;$r=$a->terminals->requestPin($u,['current_password'=>'Synthetic upgrade passphrase 456!'],$ctx,'127.0.0.1');
 $job=$db->one('SELECT * FROM email_outbox WHERE challenge_id=?',[$r['challenge_id']]);$code=json_decode(sodium_crypto_box_seal_open(base64_decode($job['ciphertext']),$pair),true)['details']['code'];
 $g=$a->mail->verify($r['challenge_id'],$code,$ctx,'127.0.0.1');$a->terminals->completePin($u,['proof'=>$g['proof'],'pin'=>'482915','confirmation'=>'482915'],$ctx);
}
$a->billingSettings->save($actor('owner1'),['version'=>0,'mode'=>'demo','business_name'=>'Synthetic preserved v0.5 cafe','business_address'=>'Isolated baseline only','vat_registered'=>true,'invoice_prefix'=>'UPGRADE-TEST','series_start'=>1,'series_end'=>10000,'invoice_padding'=>6]);
$day=$a->reports->open($actor('cashier'),['opening_float'=>'100.00']);
$category=$a->inventory->category($actor('owner1'),['name'=>'Synthetic pantry']);
$item=$a->inventory->create($actor('owner1'),['category_id'=>$category['id'],'name'=>'Synthetic wings','unit'=>'piece','reorder_level'=>'5.0000']);
$a->inventory->receive($actor('owner1'),['inventory_id'=>$item['id'],'quantity'=>'100.0000','reference'=>'LEGACY-TEST-RECEIPT','submission_key'=>Crypto::token()]);
$menu=$db->insert('menu_items',['name'=>'Synthetic regular meal','category'=>'Meals','price'=>1000,'is_unli'=>0,'stock_tracked'=>1]);
$db->insert('stock_mappings',['menu_item_id'=>$menu,'inventory_id'=>$item['id'],'quantity_per_unit'=>10000]);
$discount=$db->insert('discounts',['name'=>'Synthetic senior discount','kind'=>'senior','value'=>2000,'requires_validation'=>1]);
$order=$a->pos->create($actor('cashier'),['items'=>[['menu_item_id'=>$menu,'quantity'=>2]],'submission_key'=>Crypto::token()]);
$line=$db->one('SELECT id FROM order_items WHERE order_id=?',[$order['id']]);
$a->pos->discount($actor('cashier'),['order_id'=>$order['id'],'version'=>1,'discount_id'=>$discount,'allocations'=>[['order_item_id'=>$line['id'],'quantity'=>'1.0000']],'proof'=>['checklist_version'=>2,'holder_matches_document'=>true,'document_details_checked'=>true,'signature_collected'=>true,'cardholder_name'=>'Synthetic Test Person','id_number'=>'TEST-SENIOR-ID','beneficiary_type'=>'senior','issuing_office'=>'Synthetic test issuer','physically_verified'=>true]]);
$a->pos->setBuyer($actor('cashier'),['order_id'=>$order['id'],'version'=>2,'buyer'=>['name'=>'Synthetic preserved buyer','address'=>'Synthetic baseline address']]);
$pay=$a->pos->pay($actor('cashier'),['id'=>$order['id'],'version'=>3,'target'=>'order','amount'=>'20.00','method'=>'cash','submission_key'=>Crypto::token()]);
$invoice=$a->pos->invoice($actor('cashier'),$pay['payment_id']);
$flavor=$a->catalog->flavor($actor('owner1'),['name'=>'Synthetic garlic','spice_level'=>0]);
$db->insert('stock_mappings',['flavor_id'=>$flavor['id'],'inventory_id'=>$item['id'],'quantity_per_unit'=>10000]);
$unli=$db->insert('menu_items',['name'=>'Synthetic Unli Wings','category'=>'Unli Wings','price'=>39900,'is_unli'=>1]);
$table=$a->catalog->table($actor('owner1'),['table_number'=>1]);
$unliOrder=$a->pos->create($actor('cashier'),['items'=>[['menu_item_id'=>$unli,'quantity'=>1]],'submission_key'=>Crypto::token()]);
$unliPay=$a->pos->pay($actor('cashier'),['id'=>$unliOrder['id'],'version'=>1,'target'=>'order','amount'=>'400.00','method'=>'cash','table_id'=>$table['id'],'submission_key'=>Crypto::token()]);
$a->pos->invoice($actor('cashier'),$unliPay['payment_id']);
$session=$db->one('SELECT id FROM dining_sessions WHERE order_id=?',[$unliOrder['id']]);
$batch=$db->one('SELECT id,record_version FROM initial_batches WHERE session_id=?',[$session['id']]);
$a->sessions->setInitialFlavors($actor('cashier'),['batch_id'=>$batch['id'],'version'=>$batch['record_version'],'flavors'=>[['flavor_id'=>$flavor['id'],'pieces'=>6]]]);
$sid=(int)$session['id'];$entitlement=$db->one('SELECT id FROM session_entitlements WHERE session_id=?',[$sid]);
$saved=$db->record('dining_sessions',$sid);
$a->sessions->saveDiners($actor('lead'),['session_id'=>$sid,'version'=>$saved['record_version'],'diners'=>[['entitlement_id'=>(int)$entitlement['id'],'display_name'=>'Synthetic preserved diner']]]);
foreach(['in_progress','ready','served']as $status){$b=$db->record('initial_batches',(int)$batch['id']);$a->sessions->updateInitial($actor('lead'),['id'=>$b['id'],'version'=>$b['record_version'],'status'=>$status,'handoff_confirmed'=>true]);}
$diner=$db->one('SELECT id FROM dining_diners WHERE session_id=?',[$sid]);
$refill=$a->sessions->logRefill($actor('lead'),['session_id'=>$sid,'diner_ids'=>[(int)$diner['id']],'flavors'=>[['flavor_id'=>$flavor['id'],'pieces'=>2]],'submission_key'=>Crypto::token()]);
foreach(['in_progress','completed']as $status){$r=$db->record('refill_requests',(int)$refill['id']);$a->sessions->updateRefill($actor('lead'),['id'=>$r['id'],'version'=>$r['record_version'],'status'=>$status]);}
$physical=$db->record('inventory_items',$item['id']);
$a->inventory->count($actor('lead'),['inventory_id'=>$item['id'],'version'=>$physical['record_version'],'counted_quantity'=>\Eclissi\Core\Decimal::format((int)$physical['current_stock'],4),'notes'=>'Synthetic v0.5 physical count','submission_key'=>Crypto::token()]);
$pending=$a->governance->propose($actor('cashier'),['action'=>'order.cancel','target_id'=>999,'target_version'=>1,'payload'=>['confirm'=>true],'reason'=>'Synthetic pending approval across upgrade']);
$db->transaction(fn()=>$a->identity->createInvitation('legacy-invite@example.test',2,false,$users['owner1']));
$context='legacy-owner-session';$login=$a->identity->login(['username'=>'owner1','password'=>'Synthetic upgrade passphrase 456!'],$context,'127.0.0.1');
$owner=$a->identity->current($login['session_token'],$context,false,['preauth']);$challenge=$a->factors->webOptions($owner,$context,'get','login');
$login=$a->identity->finishLogin($owner,['challenge_id'=>$challenge['challenge_id'],'credential'=>['rawId'=>rtrim(strtr(base64_encode('owner1:0'),'+/','-_'),'='),'test_verified'=>true]],$context);
$owner=$a->identity->current($login['session_token'],$context);$terminal=$a->terminals->enroll($owner,['label'=>'Synthetic existing terminal','confirm'=>true]);
$oldPin=$a->terminals->unlock($terminal['terminal_token'],['staff_id'=>$users['lead'],'pin'=>'482915'],'legacy-pos-session','127.0.0.1');
$oldNormal=$a->identity->login(['username'=>'cashier','password'=>'Synthetic upgrade passphrase 456!'],'legacy-password-session','127.0.0.1');
$a->audit->verify();
echo json_encode(['users'=>$users,'day_id'=>$day['id'],'inventory_id'=>$item['id'],'menu_id'=>$menu,'invoice_id'=>$invoice['invoice_id'],'payment_id'=>$pay['payment_id'],'session_id'=>(int)$session['id'],'batch_id'=>(int)$batch['id'],'flavor_id'=>$flavor['id'],'table_id'=>$table['id'],'pending_approval_id'=>$pending['id'],'terminal_token'=>$terminal['terminal_token'],'old_pos_token'=>$oldPin['session_token'],'old_normal_token'=>$oldNormal['session_token'],'baseline_version'=>'0.5.1'],JSON_THROW_ON_ERROR);
