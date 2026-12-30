<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';

$raw=$argv[1]??'25';
if(!preg_match('/^[0-9]{1,3}$/D',$raw)){fwrite(STDERR,"limit must be an integer from 1 to 100.\n");exit(2);}
$result=\ServiceYar\Domain\MobilePushQueue::process((int)$raw);
echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
