<?php
declare(strict_types=1);
use ServiceYar\Reports\ExcelLocalization;

/** Check the staged artifact against the preview projection, not just row count.
 * Do not emit fixture values or personal information on failure. */
function acceptanceCsv(string $file,array $columns,array $money,iterable $expected,int $count,string $key):void
{
    $stream=fopen($file,'rb');
    if($stream===false)throw new RuntimeException('Cannot open staged CSV: '.$key);
    try{
        $header=fgetcsv($stream,0,',','"','');
        if($header===false)throw new RuntimeException('Missing CSV header: '.$key);
        $header[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$header[0]);
        if($header!==array_map([ExcelLocalization::class,'header'],array_values($columns)))throw new RuntimeException('CSV header/order mismatch: '.$key);
        $n=0;
        foreach($expected as $row){
            $values=[];
            foreach($columns as $field=>$label){
                if(!array_key_exists($field,$row))throw new RuntimeException('Missing projected field: '.$key.'/'.$field);
                $v=$row[$field];
                if($v===null)$value='';
                elseif(in_array($field,$money,true))$value=(string)$v;
                elseif($field==='has_contract')$value=(string)$v==='1'?'دارای قرارداد':'فاقد قرارداد';
                elseif(in_array($field,['national_code','guardian_national_code','mobile','emergency_phone','phone','bank_account','reference_no','serial_no','iban'],true))$value=(string)$v;
                else $value=(string)ExcelLocalization::value($v,$field,false);
                if(!in_array($field,$money,true)&&preg_match('/^[\s\x00-\x20]*[=+\-@]/u',$value))$value="'".$value;
                $values[]=$value;
            }
            $actual=fgetcsv($stream,0,',','"','');
            if($actual===false||array_map(static fn($v)=>(string)$v,$actual)!==$values)throw new RuntimeException('CSV content mismatch: '.$key.' row '.($n+1));
            $n++;
        }
        if($n!==$count||fgetcsv($stream,0,',','"','')!==false)throw new RuntimeException('CSV complete row count mismatch: '.$key);
    }finally{fclose($stream);@unlink($file);}
}
function acceptanceRows(iterable $rows,array $preview,string $key):\Generator
{
    $n=0;$seen=0;$offset=($preview['pagination']['page']-1)*$preview['pagination']['limit'];
    foreach($rows as $row){
        unset($row['__report_id']);
        if($n>=$offset&&$n<$offset+$preview['pagination']['limit']){
            if(!isset($preview['items'][$seen])||$preview['items'][$seen]!==$row)throw new RuntimeException('Preview content/order mismatch: '.$key.' row '.($n+1));
            $seen++;
        }
        $n++;yield $row;
    }
    if($n!==$preview['pagination']['total']||$seen!==count($preview['items']))throw new RuntimeException('Preview pagination mismatch: '.$key);
}
