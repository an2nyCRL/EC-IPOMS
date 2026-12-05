<?php
declare(strict_types=1);
namespace Eclissi\Security;
use Eclissi\Core\{Crypto,Problem};

/** One password policy and one field-error format for every email-link enrollment. */
final class AccountPassword {
    public static function hash(Crypto $crypto,array $data):string {
        $password=$data['password']??null;$confirmation=$data['confirmation']??null;$errors=[];
        if(!is_string($password)||Crypto::blankPassword($password))$errors['password']='Enter a password.';
        elseif(!Crypto::validNewPassword($password))$errors['password']='Use '.Crypto::PASSWORD_MIN_LENGTH.'–'.Crypto::PASSWORD_MAX_LENGTH.' characters. Spaces are allowed.';
        if(!is_string($confirmation)||Crypto::blankPassword($confirmation))$errors['confirmation']='Confirm your password.';
        elseif(is_string($password)&&!hash_equals(Crypto::normalizePassword($password),Crypto::normalizePassword($confirmation)))$errors['confirmation']='The passwords do not match.';
        if($errors)throw new Problem('VALIDATION','Complete the highlighted fields.',422,['fields'=>$errors]);
        try{return $crypto->password($password);}
        catch(Problem $e){if($e->type==='PASSWORD_POLICY'&&$e->status===422)throw new Problem('VALIDATION','Choose a different password.',422,['fields'=>['password'=>$e->getMessage()]]);throw $e;}
    }
}
