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
echo "Actual service start interval and overlap review passed (11 assertions).\n";
