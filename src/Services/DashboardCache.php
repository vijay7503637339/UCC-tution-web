<?php
declare(strict_types=1);
namespace Ucc\Services;

use Throwable;
use Ucc\Core\Database;
use Ucc\Core\TenantContext;

/** Short-lived per-tenant dashboard cache; cache failures never break reports. */
final class DashboardCache {
 private const TTL_SECONDS=30;

 public static function remember(string $month,array $filters,callable $loader):array {
  $tenantId=TenantContext::id();
  ksort($filters);
  $cacheKey=hash('sha256',json_encode(
   ['month'=>$month,'filters'=>$filters],
   JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE
  )?:$month);

  try{
   $query=Database::connection()->prepare(
    'SELECT payload_json FROM tenant_dashboard_cache WHERE tenant_id=? AND cache_key=? AND expires_at>UTC_TIMESTAMP() LIMIT 1'
   );
   $query->execute([$tenantId,$cacheKey]);
   $payload=$query->fetchColumn();
   if(is_string($payload)&&$payload!==''){
    $decoded=json_decode($payload,true);
    if(is_array($decoded))return $decoded;
   }
  }catch(Throwable){
   // The additive migration may not be deployed yet; use live queries instead.
  }

  $value=$loader();
  if(!is_array($value))return [];
  try{
   $encoded=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
   if(is_string($encoded)){
    Database::connection()->prepare(
     'INSERT INTO tenant_dashboard_cache(tenant_id,cache_key,payload_json,expires_at) VALUES(?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL '.self::TTL_SECONDS.' SECOND)) ON DUPLICATE KEY UPDATE payload_json=VALUES(payload_json),expires_at=VALUES(expires_at)'
    )->execute([$tenantId,$cacheKey,$encoded]);
   }
  }catch(Throwable){
   // The successfully computed report is still returned when cache storage fails.
  }
  return $value;
 }

 public static function invalidate(?int $tenantId=null):void {
  try{
   Database::connection()->prepare('DELETE FROM tenant_dashboard_cache WHERE tenant_id=?')
    ->execute([$tenantId??TenantContext::id()]);
  }catch(Throwable){
   // Cache table may not exist during a staged deployment.
  }
 }
}
