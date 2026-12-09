<?php
declare(strict_types=1);
namespace ServiceYar\Reports;
use PDO;
use ServiceYar\Auth\Authorization;
use ServiceYar\Database\Connection;
use ServiceYar\Domain\DomainService;
final class ReportService {
 /** Legacy ledger endpoints retain their original fields and filters. */
 public static function ledgerPlan(int $uid,int $aid,array $filter):array {
  Authorization::requirePermission($uid,'reports.view');
  Authorization::requirePermission($uid,'finance.view');
  Authorization::requireAgencyAccess($uid,$aid);
  $plan=DomainService::list($uid,$aid,'ledger',$filter,true);
  $from=' FROM ledger_entries WHERE '.$plan['where'];
  return ['sql'=>'SELECT '.$plan['select'].$from.' ORDER BY '.$plan['ordering'],
   'summarySql'=>"SELECT COUNT(*) AS total,
    COALESCE(SUM(CASE WHEN direction='receipt' THEN amount ELSE 0 END),0) AS receipts,
    COALESCE(SUM(CASE WHEN direction='payment' THEN amount ELSE 0 END),0) AS payments,
    COALESCE(SUM(CASE WHEN direction='receipt' THEN amount WHEN direction='payment' THEN -amount ELSE 0 END),0) AS balance".$from,
   'params'=>$plan['params']];
 }
 public static function ledger(int $uid,int $aid,array $filter,bool $all=false):array {
  $plan=self::ledgerPlan($uid,$aid,$filter);
  $limit=min(max((int)($filter['limit']??50),1),200);
  $page=$all?1:min(max((int)($filter['page']??1),1),1000000);
  return ReportEngine::snapshot(static function(PDO $pdo)use($plan,$all,$limit,$page){
   $summary=ReportEngine::summary($pdo,$plan);$total=$summary['total'];
   $sql=$plan['sql'];
   if(!$all)$sql.=' LIMIT '.$limit.' OFFSET '.(($page-1)*$limit);
   $q=$pdo->prepare($sql);$q->execute($plan['params']);$items=$q->fetchAll(PDO::FETCH_ASSOC);
   return ['items'=>$items,'pagination'=>['page'=>$page,'limit'=>$limit,'total'=>$total,
    'pages'=>$all?1:(int)ceil($total/$limit)],'totals'=>$summary['totals']];
  });
 }
 public static function summary(int $uid,int $aid):array {
  Authorization::requirePermission($uid,'reports.view');Authorization::requireAgencyAccess($uid,$aid);
  $permissions=Authorization::permissions($uid);$p=Connection::get();$out=[];
  foreach(['schools','students','drivers','services'] as $t){
   if(!in_array($t.'.view',$permissions,true)){$out[$t]=null;continue;}
   $q=$p->prepare("SELECT COUNT(*) FROM $t WHERE agency_id=:a AND is_active=1");$q->execute(['a'=>$aid]);$out[$t]=(int)$q->fetchColumn();
  }
  $out['driverWork30d']=null;$out['openInvoicesAmount']=null;
  if(in_array('finance.view',$permissions,true)){
   $q=$p->prepare('SELECT COUNT(*) FROM driver_work WHERE agency_id=:a AND work_date>=DATE_SUB(CURDATE(),INTERVAL 30 DAY)');$q->execute(['a'=>$aid]);$out['driverWork30d']=(int)$q->fetchColumn();
   $q=$p->prepare("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE agency_id=:a AND status IN ('open','overdue')");$q->execute(['a'=>$aid]);$out['openInvoicesAmount']=(string)$q->fetchColumn();
  }
  return $out;
 }
}
