<?php
declare(strict_types=1);

namespace ServiceYar\Domain;

/** Short-lived, owner-scoped progress snapshots for long Sepand imports. */
final class SepandImportProgress
{
 private static function path(string $id): ?string
 {
  if(!preg_match('/^[a-f0-9-]{36}$/D',$id))return null;
  return rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'serviceyar-sepand-progress'.DIRECTORY_SEPARATOR.$id.'.json';
 }

 public static function write(int $userId,string $id,array $state): void
 {
  $path=self::path($id);if($path===null||$userId<1)return;
  try{
   $dir=dirname($path);if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))return;
   if(($state['phase']??'')==='شروع ایمپورت')foreach(glob($dir.DIRECTORY_SEPARATOR.'*.json')?:[] as $old)if(@filemtime($old)<time()-3600)@unlink($old);
   $payload=['userId'=>$userId,'updatedAt'=>time(),'phase'=>(string)($state['phase']??'در حال پردازش'),'percent'=>max(0,min(99,(int)($state['percent']??0))),
    'total'=>max(0,(int)($state['total']??0)),'processed'=>max(0,(int)($state['processed']??0)),'imported'=>max(0,(int)($state['imported']??0)),
    'remaining'=>max(0,(int)($state['remaining']??0)),'committed'=>false];
   $tmp=$path.'.'.bin2hex(random_bytes(5)).'.tmp';
   if(file_put_contents($tmp,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),LOCK_EX)!==false){@chmod($tmp,0600);@rename($tmp,$path);}
   @unlink($tmp);
  }catch(\Throwable){/* Progress is best-effort and must never fail the import. */}
 }

 public static function read(int $userId,string $id): ?array
 {
  $path=self::path($id);if($path===null||!is_file($path))return null;
  $raw=@file_get_contents($path);if(!is_string($raw)||$raw==='')return null;
  try{$data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}catch(\Throwable){return null;}
  if(!is_array($data)||(int)($data['userId']??0)!==$userId||time()-(int)($data['updatedAt']??0)>1800)return null;
  unset($data['userId'],$data['updatedAt']);return $data;
 }
}
