<?php
declare(strict_types=1);
namespace ServiceYar\Monitoring;

use PDO;
use ServiceYar\Database\Connection;

/**
 * HTTP outcomes are not evidence of a committed financial mutation.
 * Row triggers write in the same DB transaction as the affected record.
 * Only verified identity is propagated; no request payload, query, token,
 * headers, arbitrary URL path, or exception text is persisted.
 */
final class AuditContext
{
    private static ?string $request=null;
    private static ?int $actor=null;
    private static ?int $impersonator=null;
    private static ?int $agency=null;
    private static ?PDO $pdo=null;
    private static string $module='other';
    private static string $operation='request';
    private static string $origin='api';
    private static ?int $entity=null;
    private static string $method='GET';
    private static ?string $code=null;
    private static int $started=0;
    private static bool $ignore=false;

    public static function begin(string $id,string $method,string $path):void
    {
        if(!preg_match('/^[a-f0-9]{16}$/D',$id))return;
        self::$request=$id;self::$method=$method;self::$started=hrtime(true);
        // Parse only explicitly recognized resource segments. Never persist
        // arbitrary route text (webhook paths can contain secrets).
        $parts=explode('/',trim($path,'/'));
        if(array_slice($parts,0,2)!==['api','v1']){self::$ignore=true;return;}
        $resource=$parts[2]??'';
        $modules=['students'=>'students','schools'=>'schools','drivers'=>'drivers','vehicles'=>'drivers','services'=>'services',
            'school-catalog'=>'schools','users'=>'users','admin'=>'users','auth'=>'users','monitoring'=>'monitoring',
            'reports'=>'reports','contracts'=>'finance','contract-documents'=>'finance','contract-templates'=>'finance',
            'invoices'=>'finance','payments'=>'finance','ledger'=>'finance','driver-payments'=>'finance','driver-work'=>'finance',
            'cheques'=>'finance','student-discounts'=>'finance','payroll'=>'finance','accounting'=>'finance','installments'=>'finance',
            'operations'=>'operations','messages'=>'messages','parent-reports'=>'messages','portal'=>'portal','settings'=>'settings'];
        self::$module=$modules[$resource]??'other';
        if($resource==='operations')self::$module=match($parts[3]??''){'messages'=>'messages','fees'=>'finance','import'=>'students',default=>'operations'};
        if(in_array($resource,['health','public'],true)||($resource==='auth'&&in_array($parts[3]??'',['status','me','methods'],true))){self::$ignore=true;return;}
        $verb=match($method){'POST'=>'submit','PUT','PATCH'=>'update','DELETE'=>'delete','GET'=>'read',default=>'request'};
        $allowed=['login','logout','verify','recover','reset','password','restore','permanent-delete','bulk','bulk-status','bulk-assign','bulk-fees','import','export','download','approve','cancel','terminate','refund','reverse','apply','preview','archive','impersonation','start','stop','settle','send','retry','issue','process-due','revoke','distance-change-batch'];
        foreach(array_slice($parts,3) as $part){
            if(in_array($part,$allowed,true))$verb=$part;
            if(self::$entity===null&&preg_match('/^[1-9][0-9]{0,17}$/D',$part)&&isset($modules[$resource]))self::$entity=(int)$part;
        }
        if($resource==='reports'&&($verb==='download'||str_ends_with($path,'.xlsx')||str_ends_with($path,'.pdf')))$verb='export';
        if($resource==='operations'&&$method==='POST'&&in_array($parts[3]??'',['fees','messages'],true))$verb='bulk';
        if(in_array($verb,['bulk','bulk-status','bulk-assign','bulk-fees','distance-change-batch'],true)||in_array('distance-change-batch',$parts,true))self::$origin='bulk';
        elseif(in_array($verb,['import','export'],true)||in_array('import',$parts,true))self::$origin=in_array('import',$parts,true)?'import':$verb;
        self::$operation=$verb;
        register_shutdown_function([self::class,'finish']);
    }
    public static function attach(PDO $p):void
    {
        self::$pdo=$p;
        if(self::$request!==null)self::sync();
    }
    private static function sync():void
    {
        if(!self::$pdo||self::$request===null)return;
        $q=self::$pdo->prepare('SET @sy_audit_actor=?,@sy_audit_impersonator=?,@sy_audit_request=?,@sy_audit_origin=?,@sy_audit_agency=?');
        $q->execute([self::$actor,self::$impersonator,self::$request,self::$origin,self::$agency]);
    }
    public static function actor(int $id,?int $impersonator=null):void
    {
        if(self::$request===null||$id<1)return;
        self::$actor=$id;self::$impersonator=$impersonator&&$impersonator>0?$impersonator:null;self::sync();
    }
    public static function agency(int $id):void
    {
        if(self::$request!==null&&$id>0){self::$agency=$id;self::sync();}
    }
    public static function response(array $payload,int $status):void
    {
        if(self::$request===null)return;
        $code=$payload['error']['code']??null;
        self::$code=is_string($code)&&preg_match('/^[A-Z][A-Z0-9_]{0,79}$/D',$code)?$code:null;
    }
    public static function finish():void
    {
        if(self::$ignore||self::$request===null||!self::$pdo)return;
        $status=http_response_code();if(!is_int($status)||$status<100||$status>599)$status=500;
        $fatal=error_get_last();
        if($fatal&&in_array($fatal['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR],true)){$status=500;self::$code='FATAL_REQUEST';}
        if($status<400&&in_array(self::$method,['GET','HEAD','OPTIONS'],true)&&self::$operation!=='export')return;
        if($status<400&&self::$operation==='preview')return;
        try{
            // Never commit, rollback or claim success for an unfinished domain transaction.
            if(self::$pdo->inTransaction()){error_log('[ServiceYar][audit]['.self::$request.'] request ended with an open transaction');return;}
            $elapsed=(int)min(4294967295,max(0,intdiv(hrtime(true)-self::$started,1000000)));
            self::$pdo->prepare('INSERT INTO supervision_request_events(agency_id,actor_id,impersonator_id,correlation_id,module,operation,origin,entity_id,http_status,result_code,duration_ms) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([self::$agency,self::$actor,self::$impersonator,self::$request,self::$module,self::$operation,self::$origin,self::$entity,$status,self::$code,$elapsed]);
        }catch(\PDOException $e){
            // Older schema: ordinary operations remain compatible. Other
            // logging failures produce a safe diagnostic, never raw DB text.
            if((int)($e->errorInfo[1]??0)!==1146)error_log('[ServiceYar][audit]['.self::$request.'] request evidence unavailable');
        }catch(\Throwable){error_log('[ServiceYar][audit]['.self::$request.'] request evidence unavailable');}
    }
}
