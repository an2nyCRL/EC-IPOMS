<?php
declare(strict_types=1);
namespace Eclissi\Security;
interface FactorProvider {
    public function totpSecret():string;
    public function totpUri(string $secret,string $email):string;
    public function totpStep(string $secret,string $code,int $timestamp,int $lastStep):?int;
    public function creationOptions(array $staff,array $sources):array;
    public function requestOptions(array $staff,array $sources):array;
    /** Returns serialized, cryptographically verified credential source and public metadata. */
    public function verifyCreation(array $staff,array $options,array $credential):array;
    public function verifyAssertion(array $staff,array $options,array $credential,string $source):string;
}
