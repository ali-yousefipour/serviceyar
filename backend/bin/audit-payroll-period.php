<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use ServiceYar\Database\Connection;
use ServiceYar\Domain\PayrollPeriodAudit;
if(PHP_SAPI!=='cli')exit(1);
try{
    $opt=getopt('', ['agency:','document:','from:','to:','reference:']);
    foreach(['agency','document','from','to','reference'] as $k)if(!is_string($opt[$k]??null))throw new InvalidArgumentException('All five explicit options are required');
    foreach(['agency','document'] as $k)if(!preg_match('/^[1-9][0-9]{0,9}$/D',$opt[$k]))throw new InvalidArgumentException('Invalid identity');
    foreach(['from','to'] as $k){
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$opt[$k]);
        if(!$d||$d->format('Y-m-d')!==$opt[$k])throw new InvalidArgumentException('Invalid period');
    }
    if($opt['from']>$opt['to'])throw new InvalidArgumentException('Invalid period order');
    $file=fopen($opt['reference'],'rb');if(!$file)throw new RuntimeException('Independent reference CSV unavailable');
    try{
        $header=fgetcsv($file,0,',','"','');
        if($header)$header[0]=preg_replace('/^\xEF\xBB\xBF/','',$header[0]);
        if($header!==PayrollPeriodAudit::COLUMNS)throw new InvalidArgumentException('Reference CSV header mismatch');
        $reference=[];
        while(($row=fgetcsv($file,0,',','"',''))!==false){
            if(count($row)!==count($header)||count($reference)>=100000)throw new InvalidArgumentException('Invalid reference row or size');
            $reference[]=array_combine($header,$row);
        }
    }finally{fclose($file);}
    $p=Connection::get();
    $p->exec('START TRANSACTION READ ONLY');
    try{
        $q=$p->prepare('SELECT id,agency_id,date_from,date_to,status,total_amount FROM payroll_documents WHERE id=? AND agency_id=? AND date_from=? AND date_to=?');
        $q->execute([$opt['document'],$opt['agency'],$opt['from'],$opt['to']]);$doc=$q->fetch(PDO::FETCH_ASSOC);
        if(!$doc)throw new RuntimeException('Exact agency, document and period not found');
        $q=$p->prepare('SELECT l.driver_id,l.earned,l.supervision_deduction,l.coordination_deduction,l.overhead_deduction,l.insurance_deduction,l.total_deductions,l.net_earned
            FROM payroll_document_lines l JOIN payroll_documents d ON d.id=l.document_id WHERE d.agency_id=? AND d.id=? ORDER BY l.driver_id');
        $q->execute([$opt['agency'],$opt['document']]);
        $result=PayrollPeriodAudit::compare($q->fetchAll(PDO::FETCH_ASSOC),$reference);
        $result['document']=$doc;
        $result['referenceSha256']=hash_file('sha256',$opt['reference']);
        $result['scope']='original_posted_payroll_only; historical adjustments and settlements excluded';
    }finally{$p->exec('ROLLBACK');}
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    exit($result['pass']?0:2);
}catch(Throwable $e){fwrite(STDERR,"Payroll audit blocked: ".$e->getMessage()."\n");exit(1);}
