<?php
declare(strict_types=1);
namespace Eclissi\Modules;

use Eclissi\Core\Problem;

/** Rules for new wing selections. Historical batches and accepted requests are not rewritten. */
final class UnliPortions {
    public const PIECES_PER_FLAVOR = 3;
    public const FLAVORS_PER_DINER = 2;
    public const PIECES_PER_DINER = self::PIECES_PER_FLAVOR * self::FLAVORS_PER_DINER;

    public static function initial(array $flavors,int $expected,string $totalCode='FLAVOR_PIECES'):void {
        Problem::require($expected>0&&$expected%self::PIECES_PER_DINER===0
            &&array_sum(array_column($flavors,'pieces'))===$expected,$totalCode,
            'Choose two flavors per diner, with 3 pieces of each flavor ('.$expected.' pieces in total).');
        self::flavors($flavors,intdiv($expected,self::PIECES_PER_DINER));
    }

    public static function refill(array $flavors,int $diners):void {
        $total=array_sum(array_column($flavors,'pieces'));
        Problem::require($diners>0&&$total>0&&$total<=$diners*self::PIECES_PER_DINER,'REFILL_PORTION_LIMIT',
            'Choose up to two 3-piece flavor portions per selected diner for this refill.');
        self::flavors($flavors,$diners);
    }

    private static function flavors(array $flavors,int $diners):void {
        foreach($flavors as $flavor){
            $pieces=(int)$flavor['pieces'];
            Problem::require($pieces>0&&$pieces%self::PIECES_PER_FLAVOR===0,'FLAVOR_PORTIONS',
                'Each flavor is served in portions of 3 pieces. Choose the number of diners receiving that flavor.');
            Problem::require($pieces<=$diners*self::PIECES_PER_FLAVOR,'FLAVOR_DINER_LIMIT',
                'Each diner can receive 3 pieces of a flavor in this serving. Choose a different flavor for the second portion.');
        }
    }
}
