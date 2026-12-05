<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Config,Problem};
use OTPHP\TOTP;
use Webauthn\{PublicKeyCredential,PublicKeyCredentialSource,PublicKeyCredentialCreationOptions,PublicKeyCredentialRequestOptions,PublicKeyCredentialRpEntity,PublicKeyCredentialUserEntity,AuthenticatorSelectionCriteria,AuthenticatorAttestationResponse,AuthenticatorAssertionResponse,AuthenticatorAttestationResponseValidator,AuthenticatorAssertionResponseValidator};
use Webauthn\AttestationStatement\{AttestationStatementSupportManager,NoneAttestationStatementSupport,FidoU2FAttestationStatementSupport,PackedAttestationStatementSupport};
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
/** No custom WebAuthn signatures or fallback verifiers. Unavailable dependencies fail closed. */
final class LibraryFactors implements FactorProvider {
    public function __construct(private Config $cfg){
    }
    public function totpSecret():string {
        Problem::require(class_exists(TOTP::class),'DEPENDENCY','Install Composer dependencies before enrolling factors.',503);
        return TOTP::generate()->getSecret();
    }
    public function totpUri(string $s,string $email):string{
        return TOTP::createFromSecret($s)->withLabel($email)->withIssuer('EC-IPOMS')->getProvisioningUri();
    }
    public function totpStep(string $s,string $code,int $timestamp,int $lastStep):?int{
        Problem::require(class_exists(TOTP::class),'DEPENDENCY','OTPHP is not installed.',503);
        if(!preg_match('/^[0-9]{6}$/D',$code))return null;
        $otp=TOTP::createFromSecret($s);
        $base=intdiv($timestamp,30);
        for($step=$base-1;$step<=$base+1;$step++)if($step>$lastStep&&hash_equals($otp->at($step*30),$code))return $step;
        return null;
    }
    private function support():AttestationStatementSupportManager {
        $s=AttestationStatementSupportManager::create();
        $s->add(NoneAttestationStatementSupport::create());
        $s->add(FidoU2FAttestationStatementSupport::create());
        $a=\Cose\Algorithm\Manager::create();
        $a->add(\Cose\Algorithm\Signature\ECDSA\ES256::create());
        $a->add(\Cose\Algorithm\Signature\RSA\RS256::create());
        $s->add(PackedAttestationStatementSupport::create($a));
        return $s;
    }
    private function serializer():mixed{
        Problem::require(class_exists(WebauthnSerializerFactory::class),'DEPENDENCY','Install WebAuthn Composer dependencies.',503);
        $support=$this->support();
        return (new WebauthnSerializerFactory($support))->create();
    }
    private function source(string $json):PublicKeyCredentialSource{
        return $this->serializer()->deserialize($json,PublicKeyCredentialSource::class,'json');
    }
    private function encode(mixed $o):array{
        return json_decode($this->serializer()->serialize($o,'json',['skip_null_values'=>true]),true,512,JSON_THROW_ON_ERROR);
    }
    public function creationOptions(array $u,array $sources):array{
        $exclude=array_map(fn($s)=>$this->source($s)->getPublicKeyCredentialDescriptor(),$sources);
        $options=PublicKeyCredentialCreationOptions::create( PublicKeyCredentialRpEntity::create('EC-IPOMS',$this->cfg->get('WEBAUTHN_RP_ID')), PublicKeyCredentialUserEntity::create($u['email'],'ecipoms:'.$u['id'],$u['full_name']), random_bytes(32), excludeCredentials:$exclude, authenticatorSelection:AuthenticatorSelectionCriteria::create(authenticatorAttachment:'cross-platform',userVerification:'required',residentKey:'discouraged'), attestation:'direct',timeout:300000 );
        return $this->encode($options);
    }
    public function requestOptions(array $u,array $sources):array{
        $allowed=array_map(fn($s)=>$this->source($s)->getPublicKeyCredentialDescriptor(),$sources);
        Problem::require(count($allowed)>0,'FACTOR','No registered hardware key is available.',403);
        return $this->encode(PublicKeyCredentialRequestOptions::create(random_bytes(32),rpId:$this->cfg->get('WEBAUTHN_RP_ID'),allowCredentials:$allowed,userVerification:'required',timeout:300000));
    }
    private function client(array $c,string $type):void{
        $raw=$c['response']['clientDataJSON']??'';
        $json=base64_decode(strtr($raw,'-_','+/'),true);
        $d=json_decode($json?:'',true);
        Problem::require(is_array($d)&&($d['origin']??null)===$this->cfg->get('APP_ORIGIN')&&($d['type']??null)===$type&&!($d['crossOrigin']??false),'FACTOR','Incorrect authenticator origin or ceremony.',403);
    }
    public function verifyCreation(array $u,array $options,array $credential):array{
        $this->client($credential,'webauthn.create');
        $serializer=$this->serializer();
        $c=$serializer->deserialize(json_encode($credential,JSON_THROW_ON_ERROR),PublicKeyCredential::class,'json');
        Problem::require($c->response instanceof AuthenticatorAttestationResponse,'FACTOR','Incorrect authenticator response.',403);
        $o=$serializer->deserialize(json_encode($options,JSON_THROW_ON_ERROR),PublicKeyCredentialCreationOptions::class,'json');
        $factory=new CeremonyStepManagerFactory();
        $factory->setAttestationStatementSupportManager($this->support());
        $validator=AuthenticatorAttestationResponseValidator::create($factory->creationCeremony());
        $source=$validator->check($c->response,$o,(string)parse_url($this->cfg->get('APP_ORIGIN'),PHP_URL_HOST));
        $aaguid=(string)$source->aaguid;
        // All hardware credentials eligible for later custody must meet this policy.
        {
            $allowed=array_filter(array_map('trim',explode(',',$this->cfg->get('OWNER_AAGUIDS'))));
            Problem::require($aaguid!=='00000000-0000-0000-0000-000000000000'&&in_array($aaguid,$allowed,true),'HARDWARE_REVIEW','The key model is not in the independently reviewed owner allow-list.',403);
            // Both cryptographic verification and separate witnessed hardware evidence are required.
            $authData=$c->response->attestationObject->authData;
            Problem::require(!$authData->isBackupEligible()&&!$authData->isBackedUp(),'HARDWARE_REVIEW','Owner credentials must not be backup-eligible/synchronized passkeys.',403);
        }
        return ['source_json'=>$serializer->serialize($source,'json'),'credential_hash'=>hash('sha256',$c->rawId),'aaguid'=>$aaguid,'hardware_eligible'=>1];
    }
    public function verifyAssertion(array $u,array $options,array $credential,string $json):string{
        $this->client($credential,'webauthn.get');
        $serializer=$this->serializer();
        $c=$serializer->deserialize(json_encode($credential,JSON_THROW_ON_ERROR),PublicKeyCredential::class,'json');
        Problem::require($c->response instanceof AuthenticatorAssertionResponse,'FACTOR','Incorrect authenticator response.',403);
        $o=$serializer->deserialize(json_encode($options,JSON_THROW_ON_ERROR),PublicKeyCredentialRequestOptions::class,'json');
        $source=$this->source($json);
        Problem::require(hash_equals($source->publicKeyCredentialId,$c->rawId),'FACTOR','Credential does not belong to the account.',403);
        $v=AuthenticatorAssertionResponseValidator::create((new CeremonyStepManagerFactory())->requestCeremony());
        $updated=$v->check($source,$c->response,$o,(string)parse_url($this->cfg->get('APP_ORIGIN'),PHP_URL_HOST),'ecipoms:'.$u['id']);
        return $serializer->serialize($updated,'json');
    }
}
