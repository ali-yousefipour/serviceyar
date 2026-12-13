<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use ServiceYar\Auth\AuthException;

/** Stage the complete export on disk, verify the record count, and only then
 * send headers. Disk/ZIP failures cannot appear as a successful partial file. */
final class ReportOutput
{
    private static function fail(string $message='ساخت فایل گزارش ناموفق بود.'):never
    {throw new AuthException(500,$message,'REPORT_EXPORT_FAILED');}

    private static function temp():string
    {
        $path=tempnam(sys_get_temp_dir(),'sy-report-');
        if($path===false)self::fail();
        return $path;
    }
    private static function write($stream,string $value):void
    {
        $length=strlen($value);
        for($offset=0;$offset<$length;){
            $n=fwrite($stream,substr($value,$offset));
            if($n===false||$n===0)self::fail();
            $offset+=$n;
        }
    }
    private static function esc(mixed $value):string
    {
        $value=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',(string)($value??''))??'';
        return htmlspecialchars($value,ENT_QUOTES|ENT_XML1|ENT_SUBSTITUTE,'UTF-8');
    }
    /** Localize human-readable output only; machine-readable CSV and numeric XLSX remain exact. */
    private static function faDigits(mixed $value):string
    {
        return strtr((string)($value??''), ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹','٠'=>'۰','١'=>'۱','٢'=>'۲','٣'=>'۳','٤'=>'۴','٥'=>'۵','٦'=>'۶','٧'=>'۷','٨'=>'۸','٩'=>'۹']);
    }
    private static function iranPlateText(mixed $value):string
    {
        $text=(string)($value??'');
        $ascii=strtr($text,['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
        $compact=preg_replace('/(?:ایران|IRAN|[\s\x{200c}\x{200f}\/_ـ-]+)/iu','',$ascii)??'';
        if(!preg_match('/^(\d{2})([آ-یA-Za-z])(\d{3})(\d{2})$/u',$compact,$m)
            &&!preg_match('/^(\d{2})(\d{3})([آ-یA-Za-z])(\d{2})$/u',$compact,$old))
            return self::faDigits($text);
        if(isset($old[0]))$m=[$old[0],$old[1],$old[3],$old[2],$old[4]];
        return self::faDigits($m[1].' '.$m[2].' '.$m[3].' ـ ایران '.$m[4]);
    }
    private static function label(int $n):string
    {
        $s='';while($n){$n--; $s=chr(65+$n%26).$s;$n=intdiv($n,26);}
        return $s;
    }
    private static function localized(mixed $value,string $field,bool $money):string
    {
        if($value===null)return '';
        if($money)return self::decimal($value);
        if($field==='has_contract')return (string)$value==='1'?'دارای قرارداد':'فاقد قرارداد';
        if(in_array($field,['national_code','guardian_national_code','mobile','emergency_phone','phone','bank_account','reference_no','serial_no','iban'],true))return (string)$value;
        return (string)ExcelLocalization::value($value,$field,false);
    }
    private static function decimal(mixed $value):string
    {
        // PDO DECIMAL is a string. Never cast financial values to float.
        if(!is_string($value)&&!is_int($value))throw new \UnexpectedValueException('Non-exact report amount');
        $s=(string)$value;
        if(!preg_match('/^-?\d+(?:\.\d+)?$/D',$s))throw new \UnexpectedValueException('Invalid report amount');
        return $s;
    }
    private static function cell(string $ref,string $value,bool $number=false,bool $header=false):string
    {
        // Excel numbers have 15 significant decimal digits. Preserve
        // larger exact values as text rather than silently round them.
        if($number&&$value!==''&&strlen(ltrim(str_replace('.','',ltrim($value,'-')),'0'))<=15)
            return '<c r="'.$ref.'" s="2"><v>'.self::esc($value).'</v></c>';
        return '<c r="'.$ref.'"'.($header?' s="1"':'').' t="inlineStr"><is><t xml:space="preserve">'.self::esc($value).'</t></is></c>';
    }
    private static function csv($stream,array $cells):void
    {
        if(fputcsv($stream,$cells,',','"','')===false)self::fail();
    }
    private static function safeCsv(string $value):string
    {
        // Spreadsheet formula injection. Numeric money is handled separately.
        return preg_match('/^[\s\x00-\x20]*[=+\-@]/u',$value)?"'".$value:$value;
    }

    /** @param array<string,string> $columns
     * @param iterable<array> $rows
     * @param list<string> $money */
    public static function build(string $format,array $columns,iterable $rows,int $expected,array $money=[],array $totals=[],?string $note=null):string
    {
        if(!$columns||$expected<0||!in_array($format,['xlsx','csv','html'],true))throw new \InvalidArgumentException('Invalid report output');
        // One Excel worksheet has 1,048,576 rows including its header.
        // Fail explicitly instead of dropping rows beyond Excel's format limit.
        if($format==='xlsx'&&$expected>1048575)
            throw new AuthException(422,'تعداد ردیف از ظرفیت اکسل بیشتر است؛ خروجی CSV را انتخاب کنید.','EXCEL_ROW_LIMIT');
        $file=self::temp();$sheet=null;$stream=null;$zip=null;$complete=false;
        try{
            $target=$file;
            if($format==='xlsx'){
                if(!class_exists(\ZipArchive::class))self::fail('امکان ساخت اکسل روی سرور فعال نیست.');
                $sheet=self::temp();$target=$sheet;
            }
            $stream=fopen($target,'wb');
            if(!$stream)self::fail();
            $labels=array_map([ExcelLocalization::class,'header'],array_values($columns));
            if($format==='xlsx'){
                self::write($stream,'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0" rightToLeft="1"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="19"/><sheetData><row r="1">');
                foreach($labels as $i=>$label)self::write($stream,self::cell(self::label($i+1).'1',$label,false,true));
                self::write($stream,'</row>');
            }elseif($format==='csv'){
                self::write($stream,"\xEF\xBB\xBF");self::csv($stream,$labels);
            }else{
                self::write($stream,'<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>گزارش سرویس‌یار</title><style>body{font-family:Tahoma,sans-serif;padding:16px;color:#17283b}table{width:100%;border-collapse:collapse;font-size:12px}th,td{border:1px solid #d5dbe2;padding:6px;overflow-wrap:anywhere}th{background:#e5edf5}thead{display:table-header-group}tr{break-inside:avoid}@page{size:A4 landscape;margin:12mm}@media print{body{padding:0}.print-hint{display:none}}</style><h1>گزارش سرویس‌یار</h1><p class="print-hint">برای چاپ یا ذخیره PDF از Ctrl+P و گزینه Save as PDF استفاده کنید.</p><p>تعداد رکوردها: '.self::esc(self::faDigits($expected)).'</p>');
                if($note!==null)self::write($stream,'<p>'.self::esc(self::faDigits($note)).'</p>');
                if($totals){self::write($stream,'<p>جمع کل: ');foreach($totals as $k=>$v)self::write($stream,self::esc(self::totalLabel($k,$columns)).' = '.self::esc(self::faDigits($v===null?'نامشخص':self::decimal($v))).' · ');self::write($stream,'</p>');}
                self::write($stream,'<table><thead><tr>');
                foreach($labels as $label)self::write($stream,'<th>'.self::esc(self::faDigits($label)).'</th>');
                self::write($stream,'</tr></thead><tbody>');
            }
            $count=0;
            foreach($rows as $row){
                if(++$count>$expected)self::fail('تعداد ردیف‌های فایل با گزارش تطابق ندارد.');
                $cells=[];$i=0;
                foreach($columns as $field=>$label){
                    $value=self::localized($row[$field]??null,$field,in_array($field,$money,true));
                    $number=in_array($field,$money,true);
                    if($format==='xlsx')$cells[]=self::cell(self::label(++$i).($count+1),$value,$number);
                    elseif($format==='csv')$cells[]=$number?$value:self::safeCsv($value);
                    else $cells[]='<td>'.self::esc(in_array($field,['plate','current_plate','requested_plate','old_plate','new_plate','vehicle_plate'],true)?self::iranPlateText($value):self::faDigits($value)).'</td>';
                }
                if($format==='xlsx')self::write($stream,'<row r="'.($count+1).'">'.implode('',$cells).'</row>');
                elseif($format==='csv')self::csv($stream,$cells);
                else self::write($stream,'<tr>'.implode('',$cells).'</tr>');
            }
            if($count!==$expected)self::fail('تعداد ردیف‌های فایل با گزارش تطابق ندارد.');
            if($format==='xlsx')self::write($stream,'</sheetData><autoFilter ref="A1:'.self::label(count($columns)).($count+1).'"/></worksheet>');
            elseif($format==='html')self::write($stream,'</tbody></table></html>');
            if(!fflush($stream))self::fail();fclose($stream);$stream=null;
            if($format==='xlsx'){
                $zip=new \ZipArchive();
                if($zip->open($file,\ZipArchive::CREATE|\ZipArchive::OVERWRITE)!==true)self::fail();
                $parts=self::parts($count,$columns,$totals,$note);
                foreach($parts as $name=>$data)if(!$zip->addFromString($name,$data))self::fail();
                if(!$zip->addFile($sheet,'xl/worksheets/sheet1.xml'))self::fail();
                if(!$zip->close())self::fail();$zip=null;
            }
            clearstatcache(true,$file);
            if(!is_file($file)||filesize($file)===0)self::fail();
            $complete=true;return $file;
        }finally{
            if(is_resource($stream))fclose($stream);
            if($zip instanceof \ZipArchive)@$zip->close();
            if($sheet!==null)@unlink($sheet);
            if(!$complete)@unlink($file);
        }
    }

    private static function totalLabel(string $key,array $columns):string
    {
        return $columns[$key]??(['receipts'=>'جمع دریافت','payments'=>'جمع پرداخت','balance'=>'مانده خالص'][$key]??$key);
    }

    private static function parts(int $count,array $columns,array $totals,?string $note):array
    {
        $ns='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rels='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg='http://schemas.openxmlformats.org/package/2006/relationships';
        $header='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $summary=$header.'<worksheet xmlns="'.$ns.'"><sheetViews><sheetView workbookViewId="0" rightToLeft="1"/></sheetViews><sheetData><row r="1">'.self::cell('A1','تعداد رکوردها',false,true).self::cell('B1',(string)$count,true).'</row>';
        $i=1;
        if($note!==null){$i++;$summary.='<row r="'.$i.'">'.self::cell('A'.$i,'مبنای گزارش').self::cell('B'.$i,$note).'</row>';}
        foreach($totals as $key=>$value){
            $i++;$summary.='<row r="'.$i.'">'.self::cell('A'.$i,self::totalLabel($key,$columns)).self::cell('B'.$i,$value===null?'نامشخص':self::decimal($value),$value!==null).'</row>';
        }
        $summary.='</sheetData></worksheet>';
        return [
            '[Content_Types].xml'=>$header.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels'=>$header.'<Relationships xmlns="'.$pkg.'"><Relationship Id="rId1" Type="'.$rels.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml'=>$header.'<workbook xmlns="'.$ns.'" xmlns:r="'.$rels.'"><sheets><sheet name="گزارش" sheetId="1" r:id="rId1"/><sheet name="خلاصه" sheetId="2" r:id="rId2"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels'=>$header.'<Relationships xmlns="'.$pkg.'"><Relationship Id="rId1" Type="'.$rels.'/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="'.$rels.'/worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="'.$rels.'/styles" Target="styles.xml"/></Relationships>',
            'xl/worksheets/sheet2.xml'=>$summary,
            'xl/styles.xml'=>$header.'<styleSheet xmlns="'.$ns.'"><fonts count="2"><font><sz val="11"/><name val="Vazirmatn"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Vazirmatn"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF123B53"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>'
        ];
    }

    /** Add bounded, trusted report sheets to a staged XLSX before sending headers. */
    public static function appendSheets(string $file,array $sheets):void
    {
        $zip=new \ZipArchive();
        if($zip->open($file)!==true)self::fail();
        try{
            $workbook=$zip->getFromName('xl/workbook.xml');$rels=$zip->getFromName('xl/_rels/workbook.xml.rels');$types=$zip->getFromName('[Content_Types].xml');
            if($workbook===false||$rels===false||$types===false)self::fail();
            $ns='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $relationship='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            $i=2;
            foreach($sheets as $sheet){
                $i++;$rid=$i+1;$name=$sheet['name'];$cols=$sheet['columns'];$rows=$sheet['rows'];$money=$sheet['money']??[];
                if(!$cols||mb_strlen($name)>31||count($rows)>1048575||preg_match('~[\\\\/:?*\[\]]~u',$name))self::fail();
                $xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="'.$ns.'"><sheetViews><sheetView workbookViewId="0" rightToLeft="1"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData><row r="1">';
                $n=0;foreach($cols as $label)$xml.=self::cell(self::label(++$n).'1',ExcelLocalization::header($label),false,true);
                $xml.='</row>';$r=1;
                foreach($rows as $row){$r++;$n=0;$xml.='<row r="'.$r.'">';foreach($cols as $field=>$label){$number=in_array($field,$money,true);$xml.=self::cell(self::label(++$n).$r,self::localized($row[$field]??null,$field,$number),$number);}$xml.='</row>';}
                $xml.='</sheetData></worksheet>';
                if(!$zip->addFromString("xl/worksheets/sheet$i.xml",$xml))self::fail();
                $workbook=str_replace('</sheets>','<sheet name="'.self::esc($name).'" sheetId="'.$i.'" r:id="rId'.$rid.'"/></sheets>',$workbook);
                $rels=str_replace('</Relationships>','<Relationship Id="rId'.$rid.'" Type="'.$relationship.'/worksheet" Target="worksheets/sheet'.$i.'.xml"/></Relationships>',$rels);
                $types=str_replace('</Types>','<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',$types);
            }
            foreach(['xl/workbook.xml'=>$workbook,'xl/_rels/workbook.xml.rels'=>$rels,'[Content_Types].xml'=>$types] as $name=>$xml)if(!$zip->addFromString($name,$xml))self::fail();
            if(!$zip->close())self::fail();
        }catch(\Throwable $e){@$zip->close();throw $e;}
    }

    public static function download(string $file,string $filename,string $format):never
    {
        try{
            while(ob_get_level()>0)ob_end_clean();
            header('Content-Type: '.match($format){'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','csv'=>'text/csv; charset=utf-8','html'=>'text/html; charset=utf-8'});
            header('Content-Disposition: '.($format==='html'?'inline':'attachment').'; filename="'.preg_replace('/[^a-zA-Z0-9._-]/','-',$filename).'"');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            if($format==='html')header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");
            readfile($file);
        }finally{@unlink($file);}
        exit;
    }
}
