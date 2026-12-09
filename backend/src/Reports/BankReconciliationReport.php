<?php
declare(strict_types=1);
namespace ServiceYar\Reports;

use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Auth\AuthException;
use ServiceYar\Domain\Math\DecimalSum;
use ServiceYar\Domain\ReportAccountClasses;
use ServiceYar\Domain\OperationsService;

/** Compare user-supplied statement evidence with approved journal lines.
 * No bank feed, verification of authenticity, posting or reconciliation write. */
final class BankReconciliationReport
{
    public const COLUMNS=['match_status'=>'نتیجه تطبیق','source'=>'منبع','entry_date'=>'تاریخ','reference'=>'مرجع','inflow'=>'ورودی','outflow'=>'خروجی','document_id'=>'شناسه سند حسابداری','statement_row'=>'ردیف صورتحساب'];
    private static function invalid(string $message):never
    {throw new AuthException(422,$message,'INVALID_BANK_STATEMENT');}

    private static function amount(mixed $value,bool $signed=false):string
    {
        if(!is_string($value)&&!is_int($value))self::invalid('مبلغ صورتحساب باید عدد دقیق باشد.');
        $value=(string)$value;
        if(!preg_match($signed?'/^-?\d{1,16}(?:\.\d{1,2})?$/D':'/^\d{1,16}(?:\.\d{1,2})?$/D',$value))
            self::invalid('مبلغ صورتحساب معتبر نیست.');
        return DecimalSum::add($value,'0.00');
    }
    private static function reference(mixed $value):string
    {
        if(!is_string($value)||strlen($value)>400)self::invalid('مرجع تراکنش معتبر نیست.');
        return trim(strtr($value,array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩',-1,PREG_SPLIT_NO_EMPTY),array_merge(range(0,9),range(0,9)))));
    }
    private static function key(array $row):?string
    {
        return $row['reference']===''?null:json_encode([$row['entry_date'],$row['reference'],$row['inflow'],$row['outflow']],JSON_THROW_ON_ERROR);
    }

    public static function compare(int $uid,int $aid,array $body):array
    {
        Authorization::requireAgencyAccess($uid,$aid);Authorization::requirePermission($uid,'reports.view');Authorization::requirePermission($uid,'finance.view');
        $account=filter_var($body['accountId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $from=$body['from']??null;$to=$body['to']??null;$reference=$body['evidenceReference']??null;$entries=$body['entries']??null;
        if(!$account||!is_string($from)||!is_string($to)||!OperationsService::validDate($from)||!OperationsService::validDate($to)||$from>$to
            ||!is_string($reference)||mb_strlen(trim($reference))<5||mb_strlen($reference)>200||!is_array($entries)||!array_is_list($entries)||count($entries)>10000)
            self::invalid('حساب، بازه، مرجع مستند و حداکثر ۱۰۰۰۰ ردیف معتبر لازم است.');
        $accounts=ReportAccountClasses::get($uid,$aid);$chosen=null;
        foreach($accounts as $a)if((int)$a['id']===$account&&$a['classification']==='cash_asset')$chosen=$a;
        if(!$chosen)self::invalid('حساب نقد یا بانک طبقه‌بندی‌شده همین شرکت را انتخاب کنید.');
        $opening=self::amount($body['opening']??null,true);$closing=self::amount($body['closing']??null,true);
        $bank=[];$bankTotal=$opening;
        foreach($entries as $i=>$entry){
            if(!is_array($entry)||!is_string($entry['date']??null)||!OperationsService::validDate($entry['date'])||$entry['date']<$from||$entry['date']>$to)
                self::invalid('تاریخ ردیف صورتحساب خارج از بازه یا نامعتبر است.');
            $in=self::amount($entry['inflow']??null);$out=self::amount($entry['outflow']??null);
            if(($in==='0.00')===($out==='0.00'))self::invalid('هر ردیف باید فقط ورودی یا خروجی مثبت داشته باشد.');
            $bank[]=['entry_date'=>$entry['date'],'reference'=>self::reference($entry['reference']??''),'inflow'=>$in,'outflow'=>$out,'statement_row'=>$i+1];
            $bankTotal=DecimalSum::subtract(DecimalSum::add($bankTotal,$in),$out);
        }
        if(DecimalSum::subtract($bankTotal,$closing)!=='0.00')self::invalid('مانده پایان اعلام‌شده با گردش و مانده اول صورتحساب تطابق ندارد.');
        return ReportEngine::snapshot(static function(PDO $p)use($aid,$account,$from,$to,$reference,$chosen,$opening,$closing,$bank){
            $base=" FROM accounting_document_lines l JOIN accounting_documents d ON d.id=l.document_id AND d.agency_id=:agency AND d.status='approved' WHERE l.account_id=:account";
            $params=['agency'=>$aid,'account'=>$account];
            $q=$p->prepare('SELECT COALESCE(SUM(l.debit-l.credit),0)'.$base.' AND d.document_date<:before');
            $q->execute($params+['before'=>$from]);$bookOpening=(string)$q->fetchColumn();
            $q=$p->prepare("SELECT l.id,d.id document_id,d.document_date entry_date,COALESCE(l.tracking_no,'') reference,l.debit inflow,l.credit outflow".$base.' AND d.document_date BETWEEN :from AND :to ORDER BY d.document_date,d.id,l.id LIMIT 20001');
            $q->execute($params+['from'=>$from,'to'=>$to]);$book=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($book)>20000)self::invalid('بازه دفتر بانکی بیش از ۲۰۰۰۰ ردیف دارد؛ بازه کوتاه‌تری انتخاب کنید.');
            $bookClosing=$bookOpening;$bankKeys=[];$bookKeys=[];
            foreach($bank as $i=>$row){$key=self::key($row);if($key!==null)$bankKeys[$key][]=$i;}
            foreach($book as $i=>&$row){
                $row['reference']=self::reference($row['reference']);$row['inflow']=self::amount($row['inflow']);$row['outflow']=self::amount($row['outflow']);
                $bookClosing=DecimalSum::subtract(DecimalSum::add($bookClosing,$row['inflow']),$row['outflow']);
                $key=self::key($row);if($key!==null)$bookKeys[$key][]=$i;
            }unset($row);
            $items=[];$used=[];$matched=0;
            foreach($bank as $row){
                $key=self::key($row);$candidates=$key===null?[]:($bookKeys[$key]??[]);
                if($key!==null&&count($bankKeys[$key])===1&&count($candidates)===1){
                    $index=$candidates[0];$used[$index]=true;$matched++;
                    $items[]=['match_status'=>'matched','source'=>'both','document_id'=>$book[$index]['document_id']]+$row;
                }else $items[]=['match_status'=>$candidates?'ambiguous':'bank_only','source'=>'bank','document_id'=>null]+$row;
            }
            foreach($book as $i=>$row)if(!isset($used[$i])){
                $key=self::key($row);$ambiguous=$key!==null&&!empty($bankKeys[$key]);
                $items[]=['match_status'=>$ambiguous?'ambiguous':'book_only','source'=>'journal','statement_row'=>null]+$row;
            }
            $totals=['bank_opening'=>$opening,'bank_closing'=>$closing,'book_opening'=>$bookOpening,'book_closing'=>$bookClosing,
                'opening_difference'=>DecimalSum::subtract($opening,$bookOpening),'closing_difference'=>DecimalSum::subtract($closing,$bookClosing)];
            $note='صورتحساب ارائه‌شده توسط کاربر؛ اصالت آن توسط سامانه تأیید نشده است. تطبیق فقط با مرجع، تاریخ، جهت و مبلغ دقیق و یکتا. هیچ سندی تغییر نکرده است. مرجع: '.trim($reference).' | حساب: '.$chosen['code'].' | بازه: '.$from.' تا '.$to;
            $result=['items'=>$items,'totals'=>$totals,'matched'=>$matched,'unmatched'=>count($items)-$matched,'note'=>$note,'columns'=>self::COLUMNS];
            $result['version']=hash('sha256',json_encode([$aid,$account,$result],JSON_THROW_ON_ERROR));
            return $result;
        });
    }

    public static function download(int $uid,int $aid,array $body):never
    {
        $data=self::compare($uid,$aid,$body);
        if(!is_string($body['version']??null)||!hash_equals($data['version'],$body['version']))
            throw new AuthException(409,'داده تطبیق تغییر کرده است؛ دوباره پیش‌نمایش بگیرید.','REPORT_PREVIEW_STALE');
        $file=ReportOutput::build('xlsx',self::COLUMNS,$data['items'],count($data['items']),['inflow','outflow'],$data['totals'],$data['note']);
        ReportOutput::download($file,'bank-reconciliation.xlsx','xlsx');
    }
}
