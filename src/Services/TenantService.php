<?php
declare(strict_types=1);
namespace Ucc\Services;

use PDO;
use RuntimeException;
use Ucc\Core\Database;
use Ucc\Core\TenantContext;

final class TenantService {
 public static function current():array {
  $q=Database::connection()->prepare('SELECT id,name,slug,contact_name,contact_email,contact_phone,timezone,currency,status,created_at,updated_at FROM tenants WHERE id=? LIMIT 1');
  $q->execute([TenantContext::id()]);$tenant=$q->fetch(PDO::FETCH_ASSOC);
  if(!$tenant)throw new RuntimeException('Tuition centre not found');
  return $tenant;
 }
 public static function membershipsForUser(int $userId):array {
  $q=Database::connection()->prepare(
   "SELECT t.id AS tenant_id,t.name AS tenant_name,t.slug,t.timezone,t.currency,t.status AS tenant_status,
    m.id AS membership_id,m.role,m.is_default
    FROM tenant_memberships m JOIN tenants t ON t.id=m.tenant_id
    WHERE m.user_id=? AND m.status='active' AND t.status='active'
    ORDER BY m.is_default DESC,t.name ASC"
  );
  $q->execute([$userId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
  // Compatibility field for existing Flutter clients. Every active member has full access.
  foreach($rows as &$row)$row['permissions']=['*'];
  unset($row);return $rows;
 }

 public static function currentSubscription():?array {
  $q=Database::connection()->prepare(
   "SELECT sub.plan_code,p.name AS plan_name,sub.status,sub.billing_interval,sub.starts_at,
    sub.trial_ends_at,sub.current_period_starts_at,sub.current_period_ends_at,sub.cancelled_at,
    p.max_students,p.max_staff,p.feature_flags
    FROM tenant_subscriptions sub JOIN tenant_plans p ON p.plan_code=sub.plan_code
    WHERE sub.tenant_id=? LIMIT 1"
  );
  $q->execute([TenantContext::id()]);$row=$q->fetch(PDO::FETCH_ASSOC);
  if(!$row)return null;
  if(is_string($row['feature_flags']??null))$row['feature_flags']=json_decode($row['feature_flags'],true);
  return $row;
 }

 public static function members():array {
  $q=Database::connection()->prepare(
   "SELECT m.id AS membership_id,m.user_id,u.name,u.email,m.role,m.status,m.is_default,m.joined_at,m.created_at
    FROM tenant_memberships m JOIN users u ON u.id=m.user_id
    WHERE m.tenant_id=? ORDER BY FIELD(m.role,'owner','admin','manager','accountant','teacher','staff'),u.name"
  );
  $q->execute([TenantContext::id()]);return $q->fetchAll(PDO::FETCH_ASSOC);
 }

 public static function updateCurrent(array $data):array {
  $allowed=['name','contact_name','contact_email','contact_phone','timezone','currency'];
  $values=[];
  foreach($allowed as $field)if(array_key_exists($field,$data)){
   $value=is_string($data[$field])?trim($data[$field]):$data[$field];
   if($field==='name'&&$value==='')throw new RuntimeException('Tuition centre name is required');
   if($field==='contact_email'&&$value!==''&&!filter_var($value,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Invalid contact email');
   if($field==='currency'&&(!is_string($value)||!preg_match('/^[A-Z]{3}$/',$value)))throw new RuntimeException('Currency must be a 3-letter ISO code');
   if($field==='timezone'&&(!is_string($value)||!in_array($value,\DateTimeZone::listIdentifiers(),true)))throw new RuntimeException('Invalid timezone');
   $values[$field]=$value;
  }
  if(!$values)throw new RuntimeException('No supported tuition-centre fields were provided');
  $set=implode(',',array_map(static fn($f)=>$f.'=?',array_keys($values)));
  $q=Database::connection()->prepare('UPDATE tenants SET '.$set.' WHERE id=?');
  $params=array_values($values);$params[]=TenantContext::id();
  $q->execute($params);return self::current();
 }

 public static function appSetting(string $key):array {
  if(!in_array($key,['reminders','expenseCategories'],true))throw new RuntimeException('Unsupported application setting');
  $q=Database::connection()->prepare('SELECT setting_value FROM tenant_settings WHERE tenant_id=? AND setting_key=? LIMIT 1');
  $q->execute([TenantContext::id(),$key]);$raw=$q->fetchColumn();
  $value=$raw===false?null:json_decode((string)$raw,true);
  return ['value'=>is_array($value)?$value:null];
 }

 public static function saveAppSetting(string $key,array $value,int $userId):array {
  PlanLimitService::assertCanManageRecords(TenantContext::id());
  if(!in_array($key,['reminders','expenseCategories'],true))throw new RuntimeException('Unsupported application setting');
  $json=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  if($json===false)throw new RuntimeException('Application setting could not be encoded');
  Database::connection()->prepare(
   'INSERT INTO tenant_settings(tenant_id,setting_key,setting_value,updated_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_by=VALUES(updated_by)'
  )->execute([TenantContext::id(),$key,$json,$userId]);
  return ['value'=>$value];
 }
}
