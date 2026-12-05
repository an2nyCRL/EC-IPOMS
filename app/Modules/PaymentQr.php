<?php
declare(strict_types=1);
namespace Eclissi\Modules;
use Eclissi\Core\{Database,Clock,Input,Problem,Audit};
use Eclissi\Security\Gate;

/** Displays the owner's supplied image, with an authenticated override and persistent removal. */
final class PaymentQr {
    public function __construct(private Database $db,private Clock $clock,private Gate $gate,private Audit $audit) {}
    private function bundled():?array {
        // v0.7.0 removed the settings row. Preserve that recorded owner decision on upgrade.
        $last=$this->db->one("SELECT action FROM audit_events WHERE target='payment_settings:1' AND action IN ('payment_qr.updated','payment_qr.removed') ORDER BY id DESC LIMIT 1");
        if(($last['action']??'')==='payment_qr.removed')return null;
        $file=dirname(__DIR__,2).'/config/payment-qr/eclissi-receive-money.webp';
        if(!is_file($file))return null;
        $image=StockReceiptImages::validate(['name'=>'eclissi-receive-money.webp','data_url'=>'data:image/webp;base64,'.base64_encode((string)file_get_contents($file))]);
        // Masked recipient label read from the user-supplied QR payload; never infer its full name.
        return ['recipient_name'=>'AN****Y CA*L C.','image_mime'=>$image['mime_type'],'image_base64'=>$image['content_base64'],'sha256'=>$image['sha256'],'record_version'=>0,'updated_at'=>null];
    }
    public function view(array $actor):array {
        $this->gate->check($actor,['owner','lead','cashier'],false,false,true);
        $r=$this->db->one('SELECT * FROM payment_qr_settings WHERE id=1');
        $source=$r?'saved':'bundled';
        $r??=$this->bundled();
        $configured=$r!==null&&$r['image_base64']!=='';
        return ['configured'=>$configured,'recipient_name'=>$r['recipient_name']??'','image_data_url'=>$configured?'data:'.$r['image_mime'].';base64,'.$r['image_base64']:null,'version'=>(int)($r['record_version']??0),'updated_at'=>$r['updated_at']??null,'source'=>$configured?$source:null];
    }
    public function save(array $actor,array $d):array {
        $this->gate->owner($actor,true);
        Input::exactKeys($d,['recipient_name','image','version','remove']);
        $remove=($d['remove']??false)===true;
        $name=$remove?'':Input::text($d['recipient_name']??'',120);
        try{$image=StockReceiptImages::validate($d['image']??null);}
        catch(Problem $e){throw new Problem($e->type,str_replace(['supplier receipt photo','supplier receipt','receipt photo'],['GCash QR image','GCash QR image','QR image'],$e->getMessage()),$e->status);}
        return $this->db->transaction(function()use($actor,$d,$remove,$name,$image){
            $this->gate->owner($actor,true,true);$this->db->lock('SELECT id FROM system_state WHERE id=1');
            $old=$this->db->lock('SELECT * FROM payment_qr_settings WHERE id=1');
            Problem::require((int)($old['record_version']??0)===Input::integer($d['version']??0,0),'STALE_RECORD','The payment QR changed. Reload its settings before saving again.',409);
            $version=(int)($old['record_version']??0)+1;
            if($remove){
                // Keep a versioned tombstone so a removed QR cannot return from the bundled default.
                $row=['recipient_name'=>'','image_mime'=>'','image_base64'=>'','sha256'=>'','updated_by'=>$actor['id'],'updated_at'=>$this->clock->now(),'record_version'=>$version];
                if($old)$this->db->update('payment_qr_settings',1,$row);else $this->db->insert('payment_qr_settings',['id'=>1,...$row]);
                $this->audit->record((int)$actor['id'],'payment_qr.removed','payment_settings:1');return ['message'=>'GCash QR removed from checkout.'];
            }
            $current=$old??$this->bundled();
            Problem::require($image!==null||($current!==null&&$current['image_base64']!==''),'QR_REQUIRED','Upload the café owner’s actual GCash Receive Money QR image.');
            $row=['recipient_name'=>$name,'image_mime'=>$image['mime_type']??$current['image_mime'],'image_base64'=>$image['content_base64']??$current['image_base64'],'sha256'=>$image['sha256']??$current['sha256'],'updated_by'=>$actor['id'],'updated_at'=>$this->clock->now(),'record_version'=>$version];
            if($old)$this->db->update('payment_qr_settings',1,$row);else $this->db->insert('payment_qr_settings',['id'=>1,...$row]);
            $this->audit->record((int)$actor['id'],'payment_qr.updated','payment_settings:1',['image_sha256'=>$row['sha256']]);
            return ['message'=>'GCash payment QR saved. Confirm the recipient when testing it.'];
        });
    }
}
