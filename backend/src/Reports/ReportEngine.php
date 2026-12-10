<?php
declare(strict_types=1);
namespace ServiceYar\Reports;
use PDO;
use ServiceYar\Auth\AuthException;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\DomainService;
use ServiceYar\Domain\OperationsService;

/** Trusted SQL expressions, bound filters and consistent read snapshot. */
final class ReportEngine
{
    private static function invalid(string $message='فیلتر یا ستون گزارش معتبر نیست.'):never
    {throw new AuthException(422,$message,'INVALID_REPORT_QUERY');}

    public static function plan(int $uid,int $aid,string $key,array $filter):array
    {
        $d=ReportRegistry::authorize($uid,$aid,$key);
        if(array_key_exists('customGroup',$filter)||array_key_exists('customMeasure',$filter))return self::groupPlan($uid,$aid,$key,$d,$filter);
        if(!empty($d['supervisionSource']))return SupervisionReport::plan($uid,$aid,$key,$d,$filter);
        if(!empty($d['schoolOperations']))return SchoolOperationsReport::plan($uid,$aid,$key,$d,$filter);
        if(!empty($d['fleetSource']))return FleetReportSource::plan($aid,$key,$d,$filter,$uid);
        if(!empty($d['studentSource']))return StudentReportSource::plan($aid,$key,$d,$filter);
        if(!empty($d['financialAudit']))return FinancialAuditReport::plan($uid,$aid,$key,$d,$filter);
        if(!empty($d['financialSource']))return FinancialReportSource::plan($uid,$aid,$key,$d,$filter);
        $raw=$filter['columns']??implode(',',$d['default']);
        if(!is_string($raw))self::invalid();
        $keys=explode(',',$raw);
        if(!$keys||count(array_unique($keys))!==count($keys)||array_diff($keys,array_keys($d['columns'])))self::invalid();
        $columns=[];
        foreach($keys as $k)$columns[$k]=$d['columns'][$k];
        $sort=$filter['sortBy']??'id';$dir=$filter['sortDir']??'desc';
        if(!is_string($sort)||!isset($d['columns'][$sort])||!is_string($dir)||!in_array(strtolower($dir),['asc','desc'],true))self::invalid();
        $table=$d['table'];$q=[];$extra=[];$params=[];
        foreach($d['filters'] as $name){
            $v=$filter[$name]??'';
            if($v==='')continue;
            if(!is_scalar($v)||mb_strlen((string)$v)>200)self::invalid();
            $q[$name]=(string)$v;
        }
        foreach($filter as $name=>$v){
            if($v!==''&&!in_array($name,['resource','agencyId','agency_id','format','columns','sortBy','sortDir','page','limit','exportMode','selectedIds','summaryVersion'],true)&&!in_array($name,$d['filters'],true))self::invalid('فیلتر برای این گزارش مجاز نیست.');
        }
        foreach(['schoolId','driverId','serviceId','packId','invoiceId'] as $name)
            if(isset($q[$name])&&(!ctype_digit($q[$name])||(int)$q[$name]<1))self::invalid();
        if(isset($q['active'])&&!in_array($q['active'],['0','1'],true))self::invalid();
        foreach(['dateFrom','dateTo'] as $name)if(isset($q[$name])&&!OperationsService::validDate($q[$name]))self::invalid();
        if(isset($q['dateFrom'],$q['dateTo'])&&$q['dateFrom']>$q['dateTo'])self::invalid();
        foreach(['amountMin','amountMax'] as $name)
            if(isset($q[$name])&&!preg_match('/^\d{1,15}(?:\.\d{1,2})?$/D',$q[$name]))self::invalid();
        if(isset($q['amountMin'],$q['amountMax'])){
            $canonical=static function(string $value):string{
                $parts=explode('.',$value,2);
                return str_pad($parts[0],15,'0',STR_PAD_LEFT).str_pad($parts[1]??'',2,'0');
            };
            if(strcmp($canonical($q['amountMin']),$canonical($q['amountMax']))>0)self::invalid();
        }
        if($key==='students'){
            if(isset($q['shift'])){if(!in_array($q['shift'],['morning','afternoon','both'],true))self::invalid();$extra[]='students.shift=:report_shift';$params['report_shift']=$q['shift'];}
            $conditions=[];
            foreach(['driverId'=>'driver_id','serviceId'=>'id'] as $name=>$column)if(isset($q[$name])){
                $conditions[]="sv.$column=:student_$name";$params['student_'.$name]=$q[$name];unset($q[$name]);
            }
            if($conditions)$extra[]="EXISTS(SELECT 1 FROM service_students ss JOIN services sv ON sv.id=ss.service_id AND sv.agency_id=students.agency_id
                WHERE ss.student_id=students.id AND ".implode(' AND ',$conditions).")";
            foreach(['serviceAssignmentState'=>[StudentReportSource::currentAssignmentSql(),['assigned','unassigned','inactive_service','overlap']],
                'studentValidity'=>[StudentReportSource::currentContractSql(),['valid','invalid','missing','unverified']],
                'studentInvoiceState'=>[StudentReportSource::currentInvoiceSql(),['valid','invalid','missing','unverified']]] as $name=>[$expression,$allowed]){
                if(isset($q[$name])){if(!in_array($q[$name],$allowed,true))self::invalid();$extra[]="$expression=:report_$name";$params['report_'.$name]=$q[$name];}
            }
        }
        if($key==='payments'){
            foreach(['method'=>'method','invoiceId'=>'invoice_id'] as $filterKey=>$column){
                if(isset($q[$filterKey])){$extra[]="$table.$column=:report_$filterKey";$params['report_'.$filterKey]=$q[$filterKey];}
            }
        }
        if(!in_array($key,['ledger','invoices','driver-work'],true)){
            if(isset($q['dateFrom'])){$extra[]="$table.{$d['date']}>=:report_from";$params['report_from']=$q['dateFrom'];}
            if(isset($q['dateTo'])){$extra[]="$table.{$d['date']}<DATE_ADD(:report_to,INTERVAL 1 DAY)";$params['report_to']=$q['dateTo'];}
        }
        if(!in_array($key,['ledger','invoices'],true)&&isset($d['columns']['amount'])){
            foreach(['amountMin'=>'>=','amountMax'=>'<='] as $name=>$op)
                if(isset($q[$name])){$extra[]="$table.amount $op :report_$name";$params['report_'.$name]=$q[$name];}
        }
        if($key==='driver-work'&&isset($q['serviceId'])){$extra[]="$table.service_id=:report_service";$params['report_service']=(int)$q['serviceId'];}
        if($key==='cheques'){
            $where="$table.agency_id=:agency";$base=['agency'=>$aid];
            if(isset($q['status'])){$extra[]="$table.status=:report_status";$params['report_status']=$q['status'];}
            if(isset($q['search'])){
                $terms=[];foreach(['serial_no','bank_name','received_from','description'] as $i=>$field){
                    $terms[]="$table.$field LIKE :report_search$i ESCAPE '!'";
                    $params['report_search'.$i]='%'.strtr($q['search'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
                }
                $extra[]='('.implode(' OR ',$terms).')';
            }
        }else{
            $source=DomainService::list($uid,$aid,$key,$q,true);
            $where=$source['where'];$base=$source['params'];
        }
        $mode=$filter['exportMode']??'filtered';
        if(!in_array($mode,['filtered','selected'],true))self::invalid();
        if($mode==='selected'){
            $ids=$filter['selectedIds']??'';
            if(!is_string($ids)||strlen($ids)>12000||!preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D',$ids))self::invalid();
            $marks=[];foreach(array_unique(explode(',',$ids)) as $i=>$id){$name='selected_'.$i;$marks[]=':'.$name;$params[$name]=$id;}
            $extra[]="$table.id IN (".implode(',',$marks).')';
        }
        if($extra)$where.=' AND '.implode(' AND ',$extra);
        $expressions=[$table.'.id AS __report_id'];$labels=[];$money=[];
        foreach($columns as $name=>$col){
            $expressions[] = self::expression($name,$col).' AS '.$name;
            $labels[$name]=$col['label'];if($col['money'])$money[]=$name;
        }
        $from=" FROM $table WHERE $where";
        $order=self::expression($sort,$d['columns'][$sort]).' '.strtoupper($dir).($sort==='id'?'':", $table.id DESC");
        $aggregates=['COUNT(*) AS total'];
        foreach($money as $name){
            // Gross and net driver-work inputs are not additive.
            if($key==='driver-work'||$key==='ledger')continue;
            $aggregates[]='COALESCE(SUM('.self::expression($name,$columns[$name]).'),0) AS '.$name;
        }
        if($key==='ledger'){
            $aggregates[]="COALESCE(SUM(CASE WHEN direction='receipt' THEN amount ELSE 0 END),0) AS receipts";
            $aggregates[]="COALESCE(SUM(CASE WHEN direction='payment' THEN amount ELSE 0 END),0) AS payments";
            $aggregates[]="COALESCE(SUM(CASE WHEN direction='receipt' THEN amount WHEN direction='payment' THEN -amount ELSE 0 END),0) AS balance";
        }
        return ['sql'=>'SELECT '.implode(',',$expressions).$from.' ORDER BY '.$order,
            'summarySql'=>'SELECT '.implode(',',$aggregates).$from,'params'=>$base+$params,'columns'=>$labels,
            'money'=>$money,'key'=>$key,'title'=>$d['title']];
    }

    /** Group only vetted one-row-per-source reports; never accept client SQL. */
    private static function groupPlan(int $uid,int $aid,string $key,array $d,array $filter):array
    {
        $allowed=ReportRegistry::customFields($key,$d);$group=$filter['customGroup']??null;$measure=$filter['customMeasure']??'count';
        if(!is_string($group)||!in_array($group,$allowed['groups'],true)||!is_string($measure)||($measure!=='count'&&!in_array($measure,$allowed['sums'],true)))self::invalid();
        if(isset($filter['columns'])||isset($filter['selectedIds'])||isset($filter['exportMode']))self::invalid('گزارش گروهی از انتخاب ردیف یا ستون آزاد پشتیبانی نمی‌کند.');
        $sort=$filter['sortBy']??'record_count';$dir=$filter['sortDir']??'desc';
        $sorts=['group_value','record_count'];if($measure!=='count')$sorts[]='measure_sum';
        if(!is_string($sort)||!in_array($sort,$sorts,true)||!is_string($dir)||!in_array(strtolower($dir),['asc','desc'],true))self::invalid();
        unset($filter['customGroup'],$filter['customMeasure'],$filter['sortBy'],$filter['sortDir']);
        $filter['columns']=$group.($measure==='count'?'':','.$measure);
        $filter['sortBy']='id';$filter['sortDir']='asc';
        $base=self::plan($uid,$aid,$key,$filter);
        if(isset($base['rowSql'])||isset($base['rowTransform']))throw new \LogicException('Unsupported derived aggregation source');
        $from=' FROM ('.$base['sql'].') source_rows';
        $select="source_rows.$group AS group_value,COUNT(*) AS record_count";
        $columns=['group_value'=>$d['columns'][$group]['label'],'record_count'=>'تعداد رکورد'];$money=[];
        if($measure!=='count'){
            $select.=",SUM(source_rows.$measure) AS measure_sum,COUNT(source_rows.$measure) AS measured_count";
            $columns['measure_sum']='جمع '.$d['columns'][$measure]['label'];$columns['measured_count']='رکورد دارای مقدار';$money[]='measure_sum';
        }
        $grouped='SELECT '.$select.$from." GROUP BY source_rows.$group";
        $summary='SELECT COUNT(*) AS total,COALESCE(SUM(record_count),0) AS record_count'.($money?',SUM(measure_sum) AS measure_sum,COALESCE(SUM(measured_count),0) AS measured_count':'').' FROM ('.$grouped.') grouped';
        return ['sql'=>'SELECT group_value AS __report_id,grouped.* FROM ('.$grouped.') grouped ORDER BY '.$sort.' '.strtoupper($dir).',group_value ASC',
            'summarySql'=>$summary,'params'=>$base['params'],'columns'=>$columns,'money'=>$money,'key'=>$key,'title'=>$d['title'],
            'note'=>'گروه‌بندی رکوردهای منبع مجاز در محدوده شرکت و فیلترهای انتخاب‌شده؛ گروه خالی جداگانه حفظ می‌شود. جمع مبالغ، جمع مبلغ اولیه ثبت‌شده است نه درآمد خالص یا مانده. تعداد رکورد با تعداد گروه متفاوت است.'];
    }

    private static function expression(string $name,array $column):string
    {
        if($column['sql']!=='')return $column['sql'];
        return match($name){
            'annual_fee'=>DomainService::studentAnnualFeeSql(),
            'contract_amount'=>DomainService::studentContractAmountSql(),
            'invoice_total'=>DomainService::studentInvoiceTotalSql(),
            'paid_total'=>DomainService::studentPaidTotalSql(),
            'outstanding_fee'=>'GREATEST(0,ROUND(('.DomainService::studentInvoiceTotalSql().')-('.DomainService::studentPaidTotalSql().'),2))',
            'student_credit'=>'GREATEST(0,ROUND(('.DomainService::studentPaidTotalSql().')-('.DomainService::studentInvoiceTotalSql().'),2))',
            default=>throw new \LogicException('Unregistered report expression')
        };
    }

    public static function snapshot(callable $fn):mixed
    {
        $pdo=Connection::get();$owns=!$pdo->inTransaction();
        if($owns){$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$pdo->beginTransaction();}
        try{$result=$fn($pdo);if($owns)$pdo->commit();return $result;}
        catch(\Throwable $e){if($owns&&$pdo->inTransaction())$pdo->rollBack();throw $e;}
    }

    public static function summary(PDO $pdo,array $plan):array
    {
        $q=$pdo->prepare($plan['summarySql']);$q->execute($plan['params']);
        $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        $count=(int)$row['total'];unset($row['total']);
        return ['total'=>$count,'totals'=>array_map(static fn($value)=>$value===null?null:(string)$value,$row)];
    }

    public static function rows(PDO $pdo,array $plan):\Generator
    {
        // PDO MySQL uses a buffered result by default. Restore the normal
        // connection behavior even when the writer fails.
        // A report may resolve a bounded derived control inside this same
        // read snapshot, before opening the unbuffered result stream.
        $sql=isset($plan['rowSql'])?($plan['rowSql'])($pdo,$plan['sql']):$plan['sql'];
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);$q=null;
        try{
            $q=$pdo->prepare($sql);$q->execute($plan['params']);
            while($row=$q->fetch(PDO::FETCH_ASSOC))yield isset($plan['rowTransform'])?($plan['rowTransform'])($row):$row;
        }finally{
            if($q)$q->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
        }
    }

    /** Hash exact ordered row identity and projected values, not just totals.
     * Length framing prevents ambiguity between adjacent records. */
    private static function versionContext(array $plan,array $summary):\HashContext
    {
        $ctx=hash_init('sha256');
        self::hashRecord($ctx,[$plan['sql'],$plan['params'],$summary]);
        return $ctx;
    }

    private static function hashRecord(\HashContext $ctx,array $record):void
    {
        $bytes=json_encode($record,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        hash_update($ctx,strlen($bytes).':'.$bytes);
    }

    private static function verifiedVersion(mixed $expected,string $actual):void
    {
        if($expected!==null&&(!is_string($expected)||!hash_equals($actual,$expected)))
            throw new AuthException(409,'اطلاعات گزارش تغییر کرده است؛ پیش‌نمایش را دوباره دریافت کنید.','REPORT_PREVIEW_STALE');
    }

    private static function fingerprintRows(PDO $pdo,array $plan,\HashContext $ctx):\Generator
    {
        foreach(self::rows($pdo,$plan) as $row){
            self::hashRecord($ctx,$row);
            unset($row['__report_id']);
            yield $row;
        }
    }

    public static function preview(int $uid,int $aid,string $key,array $filter):array
    {
        $page=filter_var($filter['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
        $limit=filter_var($filter['limit']??50,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>200]]);
        if(!$page||!$limit)self::invalid();
        $expected=$filter['summaryVersion']??null;
        return self::snapshot(static function(PDO $pdo)use($uid,$aid,$key,$filter,$page,$limit,$expected){
            $plan=self::plan($uid,$aid,$key,$filter);
            $summary=self::summary($pdo,$plan);$offset=($page-1)*$limit;
            $ctx=self::versionContext($plan,$summary);$items=[];$count=0;
            // One unbuffered pass hashes the whole result and retains only
            // the requested page. A later page must use the same version.
            foreach(self::fingerprintRows($pdo,$plan,$ctx) as $row){
                if($count>=$offset&&$count<$offset+$limit)$items[]=$row;
                $count++;
            }
            if($count!==$summary['total'])throw new \RuntimeException('Report snapshot row count mismatch');
            $version=hash_final($ctx);self::verifiedVersion($expected,$version);
            return ['items'=>$items,'columns'=>$plan['columns'],
                'pagination'=>['page'=>$page,'limit'=>$limit,'total'=>$summary['total'],'pages'=>(int)ceil($summary['total']/$limit)],
                'totals'=>$summary['totals'],'summaryVersion'=>$version,'note'=>$plan['note']??null];
        });
    }

    /** Capture exactly the confirmed preview, with bounded archive size.
     * The caller persists only an immutable report snapshot, not journal rows. */
    public static function capture(int $uid,int $aid,string $key,array $filter,string $expected):array
    {
        unset($filter['page'],$filter['limit'],$filter['summaryVersion'],$filter['format']);
        return self::snapshot(static function(PDO $pdo)use($uid,$aid,$key,$filter,$expected){
            $plan=self::plan($uid,$aid,$key,$filter);$summary=self::summary($pdo,$plan);
            if($summary['total']>20000)throw new AuthException(422,'حداکثر ۲۰۰۰۰ ردیف قابل بایگانی است؛ خروجی کامل فایل همچنان در دسترس است.','REPORT_ARCHIVE_LIMIT');
            $ctx=self::versionContext($plan,$summary);$items=[];$bytes=0;
            foreach(self::fingerprintRows($pdo,$plan,$ctx) as $row){
                $bytes+=strlen(json_encode($row,JSON_THROW_ON_ERROR));
                if($bytes>7500000)throw new AuthException(422,'حجم بایگانی بیش از حد مجاز است.','REPORT_ARCHIVE_LIMIT');
                $items[]=$row;
            }
            if(count($items)!==$summary['total'])throw new \RuntimeException('Report snapshot row count mismatch');
            self::verifiedVersion($expected,hash_final($ctx));
            return ['resource'=>$key,'filter'=>$filter,'columns'=>$plan['columns'],'money'=>$plan['money'],
                'items'=>$items,'totals'=>$summary['totals'],'note'=>$plan['note']??''];
        });
    }

    /** Stage and verify a complete export before HTTP headers; usable by regression tests. */
    public static function stageExport(int $uid,int $aid,string $key,array $filter):array
    {
        $format=$filter['format']??'xlsx';
        if(!is_string($format)||!in_array($format,['xlsx','csv','html'],true))self::invalid();
        $expected=$filter['summaryVersion']??null;
        $file=self::snapshot(static function(PDO $pdo)use($uid,$aid,$key,$filter,$format,$expected){
            $plan=self::plan($uid,$aid,$key,$filter);
            $summary=self::summary($pdo,$plan);
            $ctx=self::versionContext($plan,$summary);
            $file=ReportOutput::build($format,$plan['columns'],self::fingerprintRows($pdo,$plan,$ctx),
                $summary['total'],$plan['money'],$summary['totals'],$plan['note']??null);
            try{self::verifiedVersion($expected,hash_final($ctx));}
            catch(\Throwable $e){@unlink($file);throw $e;}
            return $file;
        });
        return ['file'=>$file,'format'=>$format];
    }
    public static function export(int $uid,int $aid,string $key,array $filter):never
    {
        $staged=self::stageExport($uid,$aid,$key,$filter);
        ReportOutput::download($staged['file'],$key.'-report.'.$staged['format'],$staged['format']);
    }
}
