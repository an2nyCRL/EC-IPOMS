<?php
declare(strict_types=1);
namespace Eclissi;
use Eclissi\Core\{Config,Database,Clock,Crypto,Audit};
use Eclissi\Security\{Gate,RateLimiter,FactorProvider,LibraryFactors,Factors,MailProofs,Identity,Governance,Recovery,BootstrapOwners,TerminalAccess,Onboarding,OwnerAccess};
use Eclissi\Modules\{Inventory,Catalog,Billing,BillingSettings,DefenseSetup,Pos,Sessions,Penalties,Finance,Reports,TableService,PaymentQr,InventoryPurchasing};
use Eclissi\Tools\ClassroomInventory;
/** Explicit constructor wiring, no service locator or framework dependency. */
final class Application {
    public readonly Crypto $crypto;
    public readonly Audit $audit;
    public readonly Gate $gate;
    public readonly RateLimiter $rate;
    public readonly MailProofs $mail;
    public readonly Factors $factors;
    public readonly Identity $identity;
    public readonly TerminalAccess $terminals;
    public readonly Governance $governance;
    public readonly BootstrapOwners $owners;
    public readonly Recovery $recovery;
    public readonly Inventory $inventory;
    public readonly Catalog $catalog;
    public readonly Billing $billing;
    public readonly BillingSettings $billingSettings;
    public readonly DefenseSetup $defense;
    public readonly Pos $pos;
    public readonly Sessions $sessions;
    public readonly Penalties $penalties;
    public readonly Finance $finance;
    public readonly Reports $reports;
    public readonly Onboarding $onboarding;
    public readonly OwnerAccess $ownerAccess;
    public readonly TableService $tableService;
    public readonly PaymentQr $paymentQr;
    public readonly InventoryPurchasing $purchasing;
    public function __construct(public readonly Config $config, public readonly Database $db, public readonly Clock $clock=new Clock(), ?FactorProvider $provider=null) {
        $this->crypto=new Crypto($config);
        $this->audit=new Audit($db,$config,$clock);
        $this->gate=new Gate($db,$clock,$config);
        $this->rate=new RateLimiter($db,$this->crypto,$clock);
        $this->mail=new MailProofs($db,$config,$this->crypto,$clock,$this->rate);
        $this->factors=new Factors($db,$config,$this->crypto,$clock,$this->rate,$provider??new LibraryFactors($config),$this->audit);
        $this->identity=new Identity($db,$config,$this->crypto,$clock,$this->gate,$this->rate,$this->mail,$this->factors,$this->audit);
        $this->ownerAccess=new OwnerAccess($db,$config,$this->crypto,$clock,$this->gate,$this->rate,$this->mail,$this->identity,$this->audit);
        $this->onboarding=new Onboarding($db,$config,$this->crypto,$clock,$this->gate,$this->rate,$this->mail,$this->identity,$this->audit,$this->ownerAccess);
        $this->tableService=new TableService($db,$clock,$this->gate,$this->audit);
        $this->paymentQr=new PaymentQr($db,$clock,$this->gate,$this->audit);
        $this->terminals=new TerminalAccess($db,$config,$this->crypto,$clock,$this->gate,$this->rate,$this->mail,$this->identity,$this->audit);
        $this->governance=new Governance($db,$clock,$this->gate,$this->factors,$this->mail,$this->identity,$this->audit);
        $this->owners=new BootstrapOwners($db,$config,$clock,$this->factors,$this->identity,$this->mail,$this->audit);
        $this->recovery=new Recovery($db,$config,$clock,$this->crypto,$this->gate,$this->rate,$this->mail,$this->factors,$this->identity,$this->audit);
        $this->inventory=new Inventory($db,$clock,$this->gate,$this->governance,$this->audit);
        $this->purchasing=new InventoryPurchasing($db,$clock,$this->gate,$this->audit,$this->inventory);
        $this->catalog=new Catalog($db,$clock,$this->gate,$this->governance,$this->audit);
        $this->billing=new Billing($config,$db);
        $this->billingSettings=new BillingSettings($db,$config,$clock,$this->gate,$this->audit);
        $this->defense=new DefenseSetup($db,$config,$clock,$this->gate,$this->audit,$this->inventory,$this->billing);
        $this->pos=new Pos($db,$config,$clock,$this->crypto,$this->gate,$this->governance,$this->inventory,$this->billing,$this->audit);
        $this->sessions=new Sessions($db,$clock,$this->gate,$this->inventory,$this->pos,$this->audit);
        $this->penalties=new Penalties($db,$config,$clock,$this->gate,$this->governance,$this->audit);
        $this->finance=new Finance($db,$clock,$this->gate,$this->governance,$this->pos,$this->audit);
        $this->reports=new Reports($db,$clock,$this->gate,$this->governance,$this->audit);
    }
    /** Authentication commits before optional demo data is prepared in its own transaction. */
    public function login(array $data,string $context,string $ip):array {
        $result=$this->identity->login($data,$context,$ip);
        if(($result['user']['role']??'')==='owner'){
            try{ClassroomInventory::afterOwnerLogin($this,$result['user']);}
            catch(\Throwable $error){
                // Retain the successful account/session even when optional classroom setup fails.
                // Error output is deliberately a fixed message, without SQL, profile data or tokens.
                error_log('Classroom inventory preparation deferred after successful owner sign-in.');
                $result['classroom_inventory']=['status'=>'pending','message'=>'Signed in. Classroom inventory could not be prepared. Sign out and sign in again to retry.'];
            }
        }
        return $result;
    }
}
