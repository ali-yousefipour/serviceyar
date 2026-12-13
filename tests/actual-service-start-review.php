<?php
declare(strict_types=1);
require __DIR__.'/../backend/src/bootstrap.php';
use ServiceYar\Domain\ActualServiceStartReview as Review;

function checkReview(bool $condition,string $message):void{
    if(!$condition)throw new RuntimeException($message);
}
checkReview(Review::intersection('2026-10-23',null,'2026-09-23','2026-10-22')===null,'Adjacent assignments must not overlap');
$one=Review::intersection('2026-10-22',null,'2026-09-23','2026-10-22');
checkReview($one===['from'=>'2026-10-22','to'=>'2026-10-22','days'=>1,'unknown'=>false],'Shared inclusive boundary must block');
checkReview(Review::intersection('2026-10-23','2026-11-21','2026-11-22',null)===null,'Ended periods must not collide with later assignments');
checkReview(Review::intersection('2026-10-23','2026-11-21','2026-11-01',null)['days']===21,'Closed/open overlap must be bounded by actual end');
checkReview(Review::intersection('2026-10-23',null,'2026-11-01',null)['days']===null,'Open overlap has no invented end');
checkReview(Review::intersection('2026-10-23',null,null,null)['unknown']===true,'Undocumented prior membership must not be ignored');
checkReview(Review::serviceDays('2026-10-23',null,'2026-10-23','2026-11-21')===30,'Full Aban interval');
checkReview(Review::serviceDays('2026-11-01',null,'2026-10-23','2026-11-21')===21,'Later actual start');
checkReview(Review::serviceDays('2026-10-23','2026-10-31','2026-10-23','2026-11-21')===9,'Ended period stays closed');
checkReview(Review::serviceDays('2026-11-22',null,'2026-10-23','2026-11-21')===0,'No service before actual start');
checkReview(Review::serviceDays(null,null,'2026-10-23','2026-11-21')===null,'Unknown baseline never zero-filled');
$calendar=\ServiceYar\Domain\ContractBilling::class;
checkReview($calendar::accountingMonth('2026-10-23')===['from'=>'2026-10-23','to'=>'2026-11-21'],'Aban begins on the canonical date');
checkReview($calendar::accountingMonth('2026-11-21')===['from'=>'2026-10-23','to'=>'2026-11-21'],'End of Aban is inclusive');
checkReview($calendar::accountingMonth('2026-11-22')===['from'=>'2026-11-22','to'=>'2026-12-21'],'Next Persian month starts without overlap');
$finalized=\ServiceYar\Domain\FinalizedPayrollDistanceAdjustment::class;
$earlier=$finalized::startAmounts('2026-10-23','2026-11-21','2026-11-01','2026-10-23',1000000);
checkReview($earlier['before']===700000&&$earlier['after']===1000000&&$earlier['days']===21,'Approved member earlier date exact gross');
$later=$finalized::startAmounts('2026-10-23','2026-11-21','2026-10-23','2026-11-01',1000000);
checkReview($later['before']===1000000&&$later['after']===700000&&$later['days']===30,'Approved member later date exact gross');
checkReview(Review::nonOverlappingCandidate('2026-10-22',null,[['effective_from'=>'2026-09-23','effective_to'=>'2026-10-22']],'2026-12-13')==='2026-10-23','Explicit adjacent date suggestion');
checkReview(Review::nonOverlappingCandidate('2026-10-22',null,[['effective_from'=>'2026-09-23','effective_to'=>null]],'2026-12-13')===null,'Open overlap cannot be resolved by guessed date');
checkReview(Review::nonOverlappingCandidate('2026-10-22','2026-10-24',[['effective_from'=>'2026-09-23','effective_to'=>'2026-10-24']],'2026-12-13')===null,'Never suggest start after immutable end');
$bounded=$finalized::startAmounts('2026-10-23','2026-11-21','2026-10-25','2026-10-24',3000000,'2026-11-06');
checkReview($bounded['before']===1300000&&$bounded['after']===1400000&&$bounded['days']===13,'Closed end is retained in exact entitlement');
echo "Actual service start intervals, Persian month boundaries, overlap guidance and exact finalized member amounts passed (20 assertions).\n";
