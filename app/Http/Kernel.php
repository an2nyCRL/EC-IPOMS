<?php
declare(strict_types=1);
namespace Eclissi\Http;
use Eclissi\Application;
use Eclissi\Core\{Config,Database,PdoDriver,Clock,Crypto,Input,Problem};
use Eclissi\Security\{Gate,TerminalAccess,DemoOwner};
/** The HTTP boundary alone reads the PHP session. Client role/user fields are never trusted. */
final class Kernel {
    private array $input=[];
    private string $context;
    private string $ip;
    public function __construct(private Application $app) {
    }
    public static function build():self {
        $root=dirname(__DIR__,2);
        $cfg=Config::load(getenv('ECIPOMS_CONFIG')?:$root.'/.env');
        Problem::require(in_array($cfg->get('APP_ENV'),['development','production'],true),'DEPLOYMENT','Set APP_ENV explicitly to development or production.',503);
        foreach(['TOKEN_PEPPER','ENCRYPTION_KEY','AUDIT_KEY','OUTBOX_PUBLIC_KEY']as $k)$cfg->key($k);
        if($cfg->production()) {
            Problem::require(str_starts_with($cfg->get('APP_ORIGIN'),'https://'),'DEPLOYMENT','HTTPS is required.',503);
            Problem::require(is_file($root.'/vendor/autoload.php')&&is_file($root.'/composer.lock'),'DEPLOYMENT','Dependencies must be installed and locked.',503);
            // Live service is disabled until a reviewed deployment completes the installation checklist.
            Problem::require($cfg->get('PRODUCTION_RELEASE_ENABLED')==='1','DEPLOYMENT','Production release approval is not enabled.',503);
        }
        $a=new Application($cfg,new Database(new PdoDriver($cfg)));
        $state=$a->db->one('SELECT * FROM system_state WHERE id=1');
        Problem::require($state!==null&&hash_equals($state['epoch'],$cfg->get('DEPLOYMENT_EPOCH')),'DEPLOYMENT','Database and deployment epoch do not match.',503);
        return new self($a);
    }
    private function beginSession():void {
        $origin=$this->app->config->get('APP_ORIGIN','http://localhost:8080');
        $secure=str_starts_with($origin,'https://');
        if($this->app->config->production()||$this->app->config->get('REQUIRE_HTTPS')==='1') {
            $host=(string)parse_url($origin,PHP_URL_HOST);
            $port=parse_url($origin,PHP_URL_PORT);
            $expected=$host.($port?':'.$port:'');
            Problem::require(strtolower($_SERVER['HTTP_HOST']??'')===strtolower($expected),'ORIGIN','Incorrect application host.',403);
            // Trust TLS termination only when the reverse proxy address is explicitly configured.
            $https=($_SERVER['HTTPS']??'')==='on';
            if(!$https){
                $trusted=array_filter(array_map('trim',explode(',',$this->app->config->get('TRUSTED_PROXY_IPS'))));
                $https=in_array($_SERVER['REMOTE_ADDR']??'',$trusted,true)&&($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https';
            }
            Problem::require($https,'HTTPS','Use the configured HTTPS application.',403);
        }
        if(session_status()!==PHP_SESSION_ACTIVE){
            ini_set('session.use_strict_mode','1');
            ini_set('session.use_only_cookies','1');
            ini_set('session.use_trans_sid','0');
            ini_set('session.cookie_httponly','1');
            $dir=dirname(__DIR__,2).'/storage/sessions';
            if(!is_dir($dir))mkdir($dir,0700,true);
            session_save_path($dir);
            session_name($secure?'__Host-ecipoms':'ecipoms_local');
            session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Strict']);
            session_start();
        }
        $_SESSION['context']??=Crypto::token();
        $_SESSION['csrf']??=Crypto::token();
        $this->context=$_SESSION['context'];
        $this->ip=self::clientAddress($this->app->config,$_SERVER);
    }
    /** A proxy must overwrite the dedicated header; arbitrary forwarding chains are ignored. */
    public static function clientAddress(Config $cfg,array $server):string {
        $remote=(string)($server['REMOTE_ADDR']??'unknown');
        $trusted=array_filter(array_map('trim',explode(',',$cfg->get('TRUSTED_PROXY_IPS'))));
        $forwarded=(string)($server['HTTP_X_ECIPOMS_CLIENT_IP']??'');
        if(in_array($remote,$trusted,true)&&filter_var($forwarded,FILTER_VALIDATE_IP)!==false)return $forwarded;
        return $remote;
    }
    public function handle():void {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'");
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        try {
            $this->beginSession();
            $path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';
            $method=$_SERVER['REQUEST_METHOD']??'GET';
            if(!str_starts_with($path,'/api/')) {
                Problem::require($method==='GET','METHOD','Method not permitted.',405);
                Problem::require(!in_array($path,['/control','/control/'],true),'NOT_FOUND','POS Controls has been removed. Open the POS address after starting the server on the hosting laptop.',404);
                require dirname(__DIR__,2).'/views/shell.php';
                return;
            }
            Problem::require(in_array($method,['GET','POST'],true),'METHOD','Method not permitted.',405);
            if($method==='POST') {
                Problem::require(str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json'),'CONTENT_TYPE','Send JSON.',415);
                $maxBody=in_array($path,['/api/inventory/receive','/api/inventory/purchase-orders/receive','/api/payment-qr'],true)?4194304:131072;
                Problem::require((int)($_SERVER['CONTENT_LENGTH']??0)<=$maxBody,'BODY_SIZE','Request is too large.',413);
                $origin=$_SERVER['HTTP_ORIGIN']??'';
                Problem::require($origin===$this->app->config->get('APP_ORIGIN'),'ORIGIN','Request origin does not match this application.',403);
                Problem::require(isset($_SERVER['HTTP_X_CSRF_TOKEN'])&&hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']),'CSRF','Refresh the page before submitting.',403);
                $raw=file_get_contents('php://input',false,null,0,$maxBody+1);
                Problem::require(strlen($raw?:'')<=$maxBody,'BODY_SIZE','Request is too large.',413);
                $this->input=json_decode($raw?:'{}',true,64,JSON_THROW_ON_ERROR);
                Problem::require(is_array($this->input),'JSON','Use a JSON object.');
            }
            // Host startup belongs to the laptop. Historical control state is not an admission latch.
            $result=$this->dispatch($method,$path);
            if(is_array($result)&&isset($result['bytes'],$result['content_type'],$result['filename'])){
                header('Content-Type: '.$result['content_type']);
                header('Content-Disposition: '.(!empty($result['inline'])?'inline':'attachment').'; filename="'.preg_replace('/[^A-Za-z0-9._-]/','_',$result['filename']).'"');
                header('Content-Length: '.strlen($result['bytes']));
                echo $result['bytes'];return;
            }
            if(is_array($result)&&isset($result['terminal_token'])) {
                $this->terminalCookie($result['terminal_token']);
                unset($result['terminal_token']);
            }
            if(is_array($result)&&isset($result['session_token'])) {
                session_regenerate_id(true);
                $_SESSION['login_token']=$result['session_token'];
                $_SESSION['csrf']=Crypto::token();
                unset($result['session_token']);
                $result['csrf']=$_SESSION['csrf'];
            }
            if(is_array($result)&&($result['logout']??false)){
                $this->clearLogin();
                $result['csrf']=$_SESSION['csrf'];
            }
            $this->json(['ok'=>true,'data'=>$result]);
        }
        catch(Problem $e){
            $this->json(['ok'=>false,'error'=>['code'=>$e->type,'message'=>$e->getMessage(),'details'=>$e->details]],$e->status);
        }
        catch(\JsonException){
            $this->json(['ok'=>false,'error'=>['code'=>'JSON','message'=>'The request is not valid JSON.']],400);
        }
        catch(\Throwable $e){
            $ref=bin2hex(random_bytes(8));
            $sqlState=$e instanceof \PDOException?(string)$e->getCode():'';
            // Error details remain private; no request bodies, codes or credentials are logged.
            error_log('EC-IPOMS '.$ref.' '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());
            $conflict=in_array($sqlState,['23000','40001'],true);
            $this->json(['ok'=>false,'error'=>['code'=>$conflict?'CONFLICT':'UNAVAILABLE','message'=>$conflict?'The record changed or conflicts with an existing record. Refresh before retrying.':'The operation could not be completed. Check saved state before retrying. Reference '.$ref]],$conflict?409:503);
        }
    }
    private function json(mixed $r,int $status=200):void {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    }
    private function actor(array $scopes=['normal'],bool $poll=false):array{
        return $this->app->identity->current($_SESSION['login_token']??'',$this->context,$poll,$scopes,$this->deviceToken());
    }
    private function deviceToken():string {
        $secure=str_starts_with($this->app->config->get('APP_ORIGIN'),'https://');
        return $_COOKIE[$secure?'__Host-ecipoms_terminal':'ecipoms_terminal_local']??'';
    }
    private function terminalCookie(string $token):void {
        $secure=str_starts_with($this->app->config->get('APP_ORIGIN'),'https://');
        $name=$secure?'__Host-ecipoms_terminal':'ecipoms_terminal_local';
        setcookie($name,$token,['expires'=>time()+TerminalAccess::DEVICE_SECONDS,'path'=>'/',
            'secure'=>$secure,'httponly'=>true,'samesite'=>'Strict']);
        $_COOKIE[$name]=$token;
    }
    private function clearLogin():void {
        unset($_SESSION['login_token']);
        session_regenerate_id(true);
        $_SESSION['context']=Crypto::token();
        $_SESSION['csrf']=Crypto::token();
    }
    private function dispatch(string $method,string $path):mixed {
        $a=$this->app;
        $d=$this->input;
        $key=$method.' '.$path;
        if($key==='GET /api/state') {
            $user=null;$u=null;
            $scope=null;
            try{
                $u=$this->actor(['normal','pos','preauth','onboarding','factor_enrollment','assisted_enrollment'],true);
                $user=Gate::publicUser($u);
                $scope=$u['scope'];
            }
            catch(Problem){
            }
            return ['terminal'=>$a->terminals->status($this->deviceToken()),'session'=>$u?['idle_until'=>$u['session_idle_until'],'expires_at'=>$u['session_expires_at']]:null,'csrf'=>$_SESSION['csrf'],'user'=>$user,'scope'=>$scope,'environment'=>$a->config->get('APP_ENV'),'billing_mode'=>$a->billing->profile()['mode'],'document_kind'=>$a->billing->profile()['document_kind']??'invoice','business_name'=>$a->billing->profile()['business_name'],'server_time'=>$a->clock->now(),'owner_setup'=>(bool)!$a->db->one('SELECT bootstrap_complete FROM system_state WHERE id=1')['bootstrap_complete'],'demo_owner_showcase'=>DemoOwner::enabled($a->config),'demo_owner_simulation'=>$u?DemoOwner::account($a->config,$u):false];
        }
        if($key==='GET /api/terminal/staff')return $a->terminals->employees($this->deviceToken());
        if($key==='POST /api/terminal/unlock'){
            $previous=null;try{$previous=$this->actor(['normal','pos','preauth']);}catch(Problem){}
            return $a->terminals->unlock($this->deviceToken(),$d,$this->context,$this->ip,$previous);
        }
        if($key==='POST /api/auth/login'){
            // Full login never silently keeps a prior operator or administrator session.
            $r=$a->login($d,$this->context,$this->ip);
            try{$a->identity->logout($this->actor(['normal','pos','preauth']));}catch(Problem){}
            return $r;
        }
        if($key==='POST /api/auth/mfa')return $a->identity->finishLogin($this->actor(['preauth']),$d,$this->context);
        if($key==='POST /api/auth/reauth')return $a->identity->reauthenticate($this->actor(),$d,$this->context,'reauth',$this->ip);
        if($key==='POST /api/auth/logout'){
            try{
                $u=$this->actor(['normal','pos','preauth','onboarding','factor_enrollment','assisted_enrollment']);
                $a->identity->logout($u);
            }
            catch(Problem){
            }
            $this->clearLogin();
            return ['message'=>'Signed out.','csrf'=>$_SESSION['csrf']];
        }
        if(in_array($key,['POST /api/auth/enrollment-resume-request','POST /api/auth/enrollment-resume','POST /api/auth/verify-email','POST /api/auth/register-password','POST /api/auth/reset-complete','POST /api/auth/assisted-request','POST /api/auth/assisted-complete'],true))throw new Problem('LINK_REQUIRED','Use the new registration or password recovery email link.',410);
        if($key==='POST /api/auth/enrollment-resume-request')return $a->identity->requestEnrollmentResume($d,$this->context,$this->ip);
        if($key==='POST /api/auth/enrollment-resume')return $a->identity->resumeEnrollment($d,$this->context);
        if($key==='GET /api/auth/options')return $a->onboarding->options();
        if($key==='POST /api/auth/register')return $a->onboarding->register($d,$this->context,$this->ip);
        if($key==='POST /api/auth/link-info')return $a->onboarding->linkInfo($d,$this->ip);
        if($key==='POST /api/auth/link-complete')return $a->onboarding->complete($d,$this->context,$this->ip);
        if($key==='POST /api/auth/verify-email')return $a->mail->verify((string)($d['challenge_id']??''),(string)($d['code']??''),$this->context,$this->ip);
        if($key==='POST /api/auth/register-password')return $a->identity->finishRegistration($d,$this->context);
        if($key==='POST /api/auth/reset-request')return $a->onboarding->requestReset($d,$this->ip);
        if($key==='POST /api/auth/reset-complete')return $a->identity->completeReset($d,$this->context);
        if($key==='POST /api/auth/assisted-request')return $a->recovery->requestAssisted($d,$this->context,$this->ip);
        if($key==='POST /api/auth/assisted-complete')return $a->recovery->completeAssisted($d,$this->context);
        if($key==='POST /api/auth/totp-start')return $a->factors->beginTotp($this->actor(['onboarding','factor_enrollment','assisted_enrollment']));
        if($key==='POST /api/auth/totp-confirm')return $a->factors->confirmTotp($this->actor(['onboarding','factor_enrollment','assisted_enrollment']),Input::id($d['authenticator_id']??0),(string)($d['code']??''));
        if($key==='POST /api/auth/enroll-complete'){
            $u=$this->actor(['onboarding','factor_enrollment','assisted_enrollment']);
            return $u['scope']==='onboarding'?$a->identity->finishEnrollment($u):$a->recovery->finishFactorEnrollment($u);
        }
        if($key==='POST /api/auth/webauthn-options') {
            $kind=Input::choice($d['kind']??'get',['get','create']);
            $purpose=Input::text($d['purpose']??'login',100);
            if($kind==='create'){
                $u=$this->actor(['onboarding','factor_enrollment','assisted_enrollment']);
                $purpose='enroll';
            }
            elseif(isset($d['reset_proof'])){
                $g=$a->mail->grant((string)$d['reset_proof'],'password_reset',$this->context);
                $u=$a->gate->user((int)$g['staff_id']);
                $purpose='password_reset';
            }
            else {
                $u=$this->actor(['normal','preauth','onboarding']);
                if($u['scope']==='preauth')$purpose='login';
                if($u['scope']==='onboarding') {
                    Problem::require((int)$u['is_owner']===1,'FACTOR','Finish enrollment first.',403);
                    $purpose='bootstrap:'.$a->owners->manifest()['hash'];
                }
            }
            return $a->factors->webOptions($u,$this->context,$kind,$purpose);
        }
        if($key==='POST /api/auth/webauthn-register'){
            $u=$this->actor(['onboarding','factor_enrollment','assisted_enrollment']);
            $a->factors->confirmWeb($u,$this->context,(string)($d['challenge_id']??''),$d['credential']??[],Input::text($d['label']??'Hardware key',100));
            return ['message'=>'Hardware credential enrolled.'];
        }
        if($key==='GET /api/auth/bootstrap-manifest') {
            $u=$this->actor(['onboarding']);
            Problem::require((int)$u['is_owner']===1,'FORBIDDEN','Owner onboarding required.',403);
            return $a->owners->manifest();
        }
        if($key==='POST /api/auth/bootstrap-consent')return $a->owners->consent($this->actor(['onboarding']),$d,$this->context);
        if($key==='POST /api/receipt/pdf') {
            Problem::require($a->rate->take('receipt-pdf:'.$this->ip,20,300),'THROTTLED','Try again later.',429);
            return $a->pos->pdf(null,0,(string)($d['token']??''));
        }
        if($key==='POST /api/receipt/token') {
            Problem::require($a->rate->take('receipt:'.$this->ip,60,300),'THROTTLED','Try again later.',429);
            return $a->pos->copy(null,0,(string)($d['token']??''));
        }
        $u=$this->actor(['normal','pos'],$method==='GET'&&($_GET['poll']??'')==='1');
        if($a->config->production())Problem::require((int)$a->db->one('SELECT bootstrap_complete FROM system_state WHERE id=1')['bootstrap_complete']===1,'OWNER_SETUP','Complete the business owner setup before operating.',503);
        Problem::require($u['scope']!=='pos'||in_array($key,TerminalAccess::ROUTES,true),'BACKOFFICE_REQUIRED','Use account sign-in for this operation.',403);
        if(in_array($key,['POST /api/account/pin-request','POST /api/account/pin-complete','POST /api/account/password-request','POST /api/account/password-complete','POST /api/account/email-request','POST /api/account/email-complete','POST /api/users/invite','POST /api/users/review'],true))throw new Problem('WORKFLOW_UPDATED','Use Staff access, My account or password recovery for this action.',410);
        return match($key) {
            'GET /api/account/profile'=>$a->onboarding->profile($u),
            'POST /api/account/profile'=>$a->onboarding->updateProfile($u,$d),
            'POST /api/account/password'=>$a->onboarding->changePassword($u,$d,$this->ip),
            'POST /api/account/email'=>$a->onboarding->requestEmailChange($u,$d,$this->ip),
            'GET /api/staff/access'=>$a->onboarding->staff($u),
            'POST /api/staff/access'=>$a->onboarding->reviewStaff($u,$d),
            'GET /api/owners'=>$a->ownerAccess->list($u),
            'POST /api/owners/invite'=>$a->ownerAccess->invite($u,$d,$this->ip),
            'POST /api/owners/invitations/revoke'=>$a->ownerAccess->revokeInvitation($u,$d),
            'POST /api/owners/access'=>$a->ownerAccess->access($u,$d),
            'GET /api/service/tables'=>$a->tableService->list($u),
            'POST /api/service/tables/close'=>$a->tableService->close($u,$d),
            'GET /api/service/kitchen'=>$a->tableService->kitchen($u),
            'POST /api/service/kitchen/status'=>$a->tableService->kitchenStatus($u,$d),
            'POST /api/orders/service'=>$a->tableService->savePlan($u,$d),
            'GET /api/payment-qr'=>$a->paymentQr->view($u),
            'POST /api/payment-qr'=>$a->paymentQr->save($u,$d),
            'GET /api/reports/options'=>$a->reports->options($u),
            'GET /api/inventory/purchase-orders'=>$a->purchasing->list($u,$_GET),
            'POST /api/inventory/purchase-orders/save'=>$a->purchasing->save($u,$d),
            'POST /api/inventory/purchase-orders/transition'=>$a->purchasing->transition($u,$d),
            'POST /api/inventory/purchase-orders/receive'=>$a->purchasing->receive($u,$d),
            'POST /api/inventory/lots/save'=>$a->inventory->saveLot($u,$d),
            'POST /api/inventory/count/apply'=>$a->inventory->applyCount($u,$d),
            'GET /api/terminals'=>$a->terminals->list($u),
            'GET /api/deployment/access'=>$this->deploymentAccess($u),
            'POST /api/terminals/enroll'=>$a->terminals->enroll($u,$d,$this->deviceToken()),
            'POST /api/terminals/revoke'=>$a->terminals->revoke($u,$d),
            'GET /api/account/pin'=>$a->terminals->pinState($u),
            'POST /api/account/pin'=>$a->terminals->setPin($u,$d,$this->ip),
            'POST /api/account/pin-request'=>$a->terminals->requestPin($u,$d,$this->context,$this->ip),
            'POST /api/account/pin-complete'=>$a->terminals->completePin($u,$d,$this->context),
            'POST /api/auth/activity'=>['ok'=>true],
            'GET /api/dashboard'=>$a->reports->dashboard($u),
            'GET /api/menu'=>$a->catalog->menu($u),
            'POST /api/catalog/menu-save'=>$a->catalog->saveMenu($u,$d),
            'POST /api/catalog/availability'=>$a->catalog->setAvailability($u,$d),
            'POST /api/catalog/recipe'=>$a->catalog->saveRecipe($u,$d),
            'POST /api/catalog/flavor-recipe'=>$a->catalog->saveFlavorRecipe($u,$d),
            'POST /api/catalog/portion-save'=>$a->catalog->savePortion($u,$d),
            'GET /api/catalog/import-preview'=>$a->catalog->importPreview($u,$_GET),
            'POST /api/catalog/import'=>$a->catalog->importApply($u,$d),
            'GET /api/defense/menu-preview'=>$a->defense->preview($u,$_GET),
            'POST /api/defense/menu-apply'=>$a->defense->apply($u,$d),
            'POST /api/catalog/category'=>$a->catalog->category($u,$d),
            'POST /api/catalog/portion'=>$a->catalog->savePortionApproved($u,$d),
            'GET /api/billing/settings'=>$a->billingSettings->view($u),
            'POST /api/billing/summary-settings'=>$a->billingSettings->saveCustomerSummary($u,$d),
            'POST /api/billing/settings'=>$a->billingSettings->save($u,$d),
            'POST /api/billing/settings/defense'=>$a->billingSettings->loadDefense($u,$d),
            'GET /api/billing/verification-guide'=>$a->billingSettings->verificationGuide($u),
            'GET /api/flavors'=>$a->catalog->flavors($u),
            'GET /api/orders'=>$a->pos->history($u,$_GET),
            'GET /api/order'=>$a->pos->detail($u,Input::id($_GET['id']??0)),
            'POST /api/orders'=>$a->pos->create($u,$d),
            'POST /api/orders/status'=>$a->pos->submissionStatus($u,$d),
            'POST /api/payments/status'=>$a->pos->submissionStatus($u,$d,true),
            'GET /api/penalty'=>$a->penalties->detail($u,Input::id($_GET['id']??0)),
            'POST /api/orders/edit'=>$a->pos->edit($u,$d),
            'POST /api/orders/refresh-totals'=>$a->pos->repricePending($u,$d),
            'POST /api/orders/cancel'=>$a->pos->edit($u,$d,true),
            'POST /api/orders/discount'=>$a->pos->discount($u,$d),
            'POST /api/orders/discount-review'=>$a->pos->requestDiscountReview($u,$d),
            'GET /api/orders/discount-review'=>$a->pos->discountReviewDetail($u,Input::id($_GET['id']??0)),
            'POST /api/orders/discount-review/execute'=>$a->pos->executeDiscountReview($u,$d),
            'POST /api/orders/buyer'=>$a->pos->setBuyer($u,$d),
            'POST /api/payments'=>$this->payment($u,$d),
            'POST /api/payments/edit'=>$a->pos->paymentEdit($u,$d),
            'POST /api/invoices'=>$a->pos->invoice($u,Input::id($d['payment_id']??0)),
            'GET /api/invoice'=>$a->pos->copy($u,Input::id($_GET['id']??0)),
            'GET /api/invoice/pdf'=>$a->pos->pdf($u,Input::id($_GET['id']??0)),
            'POST /api/invoices/qr'=>$a->pos->reissueQr($u,Input::id($d['id']??0)),
            'POST /api/invoices/qr-render'=>$this->qr($u,$d),
            'GET /api/sessions'=>$a->sessions->list($u,$_GET),
            'POST /api/sessions/diners'=>$a->sessions->saveDiners($u,$d),
            'POST /api/sessions/diner-handoff'=>$a->sessions->handoffDiners($u,$d),
            'POST /api/sessions/diner-name'=>$a->sessions->renameDiner($u,$d),
            'POST /api/sessions/diner-end'=>$a->sessions->endDiner($u,$d),
            'GET /api/refills'=>$a->sessions->refills($u,empty($_GET['session_id'])?0:Input::id($_GET['session_id']),$_GET),
            'POST /api/initial/flavors'=>$a->sessions->setInitialFlavors($u,$d),
            'POST /api/initial/status'=>$a->sessions->updateInitial($u,$d),
            'POST /api/refills'=>$a->sessions->logRefill($u,$d),
            'POST /api/refills/status'=>$a->sessions->updateRefill($u,$d),
            'POST /api/sessions/end'=>$a->sessions->end($u,$d),
            'POST /api/sessions/release'=>$a->sessions->release($u,$d),
            'GET /api/penalties'=>$a->penalties->list($u,$_GET),
            'GET /api/penalties/candidates'=>$a->penalties->candidates($u,$_GET),
            'POST /api/penalties'=>$a->penalties->assess($u,$d),
            'POST /api/penalties/void'=>$a->penalties->void($u,$d),
            'GET /api/inventory'=>$a->inventory->list($u,$_GET),
            'GET /api/inventory/receipt-image'=>(function()use($a,$u){$r=$a->inventory->receiptImage($u,Input::id($_GET['id']??0));return ['bytes'=>$r['bytes'],'content_type'=>$r['mime_type'],'filename'=>$r['file_name'],'inline'=>true];})(),
            'GET /api/inventory/reconcile'=>$a->inventory->reconcile($u),
            'POST /api/inventory'=>$a->inventory->create($u,$d),
            'POST /api/inventory/edit'=>$a->inventory->update($u,$d),
            'POST /api/inventory/receive'=>$a->inventory->receive($u,$d),
            'POST /api/inventory/use'=>$a->inventory->useStock($u,$d),
            'POST /api/inventory/count'=>$a->inventory->count($u,$d),
            'POST /api/inventory/adjust'=>$a->inventory->adjust($u,$d),
            'POST /api/categories'=>$a->inventory->category($u,$d),
            'POST /api/suppliers'=>$a->inventory->supplier($u,$d),
            'POST /api/catalog'=>$a->catalog->saveApproved($u,$d),
            'POST /api/flavors'=>$a->catalog->flavor($u,$d),
            'POST /api/tables'=>$a->catalog->table($u,$d),
            'GET /api/adjustments'=>$a->finance->list($u,$_GET),
            'POST /api/adjustments'=>$a->finance->reserve($u,$d),
            'POST /api/adjustments/status'=>$a->finance->transition($u,$d),
            'GET /api/days'=>$a->reports->days($u,$_GET),
            'POST /api/days/open'=>$a->reports->open($u,$d),
            'GET /api/days/preview'=>$a->reports->previewClose($u,Input::id($_GET['id']??0)),
            'POST /api/days/close'=>$a->reports->close($u,$d),
            'POST /api/reports'=>$a->reports->report($u,$d),
            'GET /api/approvals'=>$a->governance->list($u,$_GET),
            'POST /api/approvals'=>$a->governance->propose($u,$d),
            'POST /api/approvals/decide'=>$a->governance->decide($u,Input::id($d['id']??0),(string)($d['decision']??''),$d['factor']??[],$this->context),
            'POST /api/governance/execute'=>$a->governance->executeAccount($u,Input::id($d['approval_id']??0)),
            'GET /api/users'=>$a->identity->users($u),
            'POST /api/users/invite'=>$a->identity->invite($u,$d),
            'POST /api/users/review'=>$a->identity->approveRegistration($u,$d),
            'POST /api/users/quarantine'=>$a->governance->quarantine($u,$d),
            'POST /api/users/clear-quarantine'=>$a->recovery->clearQuarantine($u,$d),
            'POST /api/recovery/dispute'=>$a->recovery->dispute($u,$d),
            'GET /api/security'=>$a->governance->securityOverview($u,$_GET),
            'GET /api/custody/candidate'=>$a->governance->custodyCandidate($u,Input::id($_GET['id']??0)),
            'GET /api/account/sessions'=>$a->identity->sessions($u,$_GET),
            'GET /api/account'=>['user'=>Gate::publicUser($u),'sessions'=>$a->identity->sessions($u,$_GET),'factors'=>$a->factors->list($u)],
            'POST /api/account/revoke-session'=>$this->revokeSession($u,$d),
            'POST /api/account/password-request'=>$a->identity->requestPasswordChange($u,$d,$this->context,$this->ip),
            'POST /api/account/password-complete'=>$a->identity->completePasswordChange($u,$d,$this->context),
            'POST /api/account/email-request'=>$a->identity->requestEmailChange($u,$d,$this->context,$this->ip),
            'POST /api/account/email-complete'=>$a->identity->completeEmailChange($u,$d,$this->context),
            'POST /api/account/factor-request'=>$a->recovery->startFactorChange($u,$d,$this->context,$this->ip),
            'POST /api/account/factor-enroll'=>$a->recovery->factorEnrollment($u,$d,$this->context),
            'POST /api/account/key-revoke'=>$a->recovery->revokeOwnerKey($u,$d,$this->context), default=>throw new Problem('NOT_FOUND','This operation does not exist.',404)
        }
        ;
    }
    private function revokeSession(array $u,array $d):array {
        $this->app->identity->revokeSession($u,Input::id($d['id']??0));
        return ['message'=>'Session revoked.'];
    }
    private function qr(array $u,array $d):array {
        $this->app->gate->check($u,['cashier','lead','administrator','owner'],false,false,true);
        $token=Input::key($d['token']??'');
        $this->app->pos->copy(null,0,$token);
        Problem::require(class_exists(\Endroid\QrCode\QrCode::class),'DEPENDENCY','Install the QR library.',503);
        $url=$this->app->config->get('APP_ORIGIN').'/receipt#receipt/'.$token;
        $qr=new \Endroid\QrCode\QrCode(data:$url,size:300,margin:12);
        $out=(new \Endroid\QrCode\Writer\SvgWriter())->write($qr);
        return ['data_uri'=>$out->getDataUri()];
    }
    private function payment(array $u,array $d):array {
        $r=$this->app->pos->pay($u,$d);
        // A failed invoice never rolls back a committed payment or invites another charge.
        try{
            $r['invoice']=$this->app->pos->invoice($u,(int)$r['payment_id']);
        }
        catch(\Throwable){
            $r['invoice']=null;
            $r['invoice_error']='Payment saved. Retry invoice generation only.';
        }
        $p=$this->app->db->record('payments',(int)$r['payment_id']);
        if($p['order_id']!==null){
            $s=$this->app->db->one('SELECT s.id,r.roster_required,r.registered_at FROM dining_sessions s LEFT JOIN dining_rosters r ON r.session_id=s.id WHERE s.order_id=?',[$p['order_id']]);
            if($s)$r['dining_session']=['session_id'=>(int)$s['id'],'roster_required'=>(bool)$s['roster_required'],'roster_registered'=>$s['registered_at']!==null];
        }
        return $r;
    }
    private function deploymentAccess(array $u):array {
        $this->app->gate->owner($u);
        $url=$this->app->config->get('APP_ORIGIN');$host=parse_url($url,PHP_URL_HOST);
        $lan=$this->app->config->get('LAN_ENABLED')==='1';$remote=$this->app->config->get('REMOTE_ENABLED')==='1';$qr=null;
        if($lan&&class_exists(\Endroid\QrCode\QrCode::class))$qr=(new \Endroid\QrCode\Writer\SvgWriter())->write(new \Endroid\QrCode\QrCode(data:$url,size:300,margin:12))->getDataUri();
        return ['url'=>$url,'host'=>$host,'lan_configured'=>$lan,'remote_configured'=>$remote,'https'=>str_starts_with($url,'https://'),'qr_data_uri'=>$qr,'device_access_tested'=>false,
            'steps'=>$remote?['Keep the host computer, Docker, internet connection and remote tunnel running.','Open this exact HTTPS address from any internet-connected supported browser. Use your individual EC-IPOMS account.','The public endpoint provides its HTTPS certificate. Enroll each browser through POS terminals if you want personal PIN access.','Use the browser menu to add Eclissi POS to the home screen. All devices use this one installation and database.']:['Keep the server and Docker running on the same café network.','Install the business-controlled HTTPS root certificate on the authorized device.','Open this exact address or scan the QR, then enroll the browser through POS terminals.','Use the browser menu to add Eclissi POS to the home screen. This is a shortcut; sales still require the server.'],
            'startup'=>'Before opening the café, turn on the hosting laptop, connect it to the café network, start Docker, and run the saved installation start script. Keep the laptop awake while tablets or phones use the POS. The tablet is a browser client and cannot start a powered-off laptop. Finish checkout, release groups and close the business day before stopping the server from the laptop.'];
    }
}
