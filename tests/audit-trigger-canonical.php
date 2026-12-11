<?php
declare(strict_types=1);
require dirname(__DIR__).'/backend/src/Monitoring/AuditTriggerPolicy.php';
use ServiceYar\Monitoring\AuditTriggerPolicy as P;
function canonicalCheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
canonicalCheck(P::canonicalBody("INSERT INTO t(a)\r\n SELECT 'a  b';\r\n")===P::canonicalBody("INSERT INTO t(a)\n SELECT 'a  b'"),'Normalize CRLF outside quotes and one terminal delimiter');
foreach(["'a\r\nb'",'"a'."\r\n".'b"','`a'."\r\n".'b`',"'a''x\r\nb'","'a\\'x\r\nb'"] as $literal){
    canonicalCheck(P::canonicalBody('SELECT '.$literal)!==P::canonicalBody('SELECT '.str_replace("\r\n","\n",$literal)),'Preserve quoted bytes including escaped and doubled quotes');
}
foreach(["/* 'a\r\nb' */ SELECT 1","-- 'a\r\nSELECT 1","# 'a\r\nSELECT 1"] as $comment){
    canonicalCheck(P::canonicalBody($comment)!==P::canonicalBody(str_replace("\r\n","\n",$comment)),'Preserve comments without interpreting quotes');
}
canonicalCheck(P::canonicalBody("SELECT 'a  b'")!==P::canonicalBody("SELECT 'a b'"),'Never collapse literal whitespace');
canonicalCheck(P::canonicalBody('SELECT  1')!==P::canonicalBody('SELECT 1'),'No general whitespace normalization');
canonicalCheck(P::canonicalBody('SELECT 1;;')!==P::canonicalBody('SELECT 1;'),'Remove only one terminal delimiter');
canonicalCheck(P::canonicalBody("SELECT 'x'\r\n WHERE 1")!==P::canonicalBody("SELECT 'x'\n WHERE 0"),'Different SQL logic remains different');
echo "Audit trigger canonicalization: outside-quote CRLF, exact literals, identifiers, comments and logic PASS\n";
