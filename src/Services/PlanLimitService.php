<?php
declare(strict_types=1);
namespace Ucc\Services;

use RuntimeException;
use Ucc\Core\Database;
use Ucc\Core\TenantContext;

final class PlanLimitService {
 public static function assertCanManageRecords(?int $tenantId=null):void {
  $tenantId??=TenantContext::id();
  $q=Database::connection()->prepare('SELECT status,current_period_ends_at,trial_ends_at,grace_ends_at FROM tenant_subscriptions WHERE tenant_id=? LIMIT 1');
  $q->execute([$tenantId]);$sub=$q->fetch(\PDO::FETCH_ASSOC);
  if(!$sub)throw new RuntimeException('This tuition centre has no subscription record. Contact support to restore account access.');
  self::assertSubscriptionCanProvision($sub);
 }

 public static function canManageRecords(?int $tenantId=null):bool {
  try {
   self::assertCanManageRecords($tenantId);
   return true;
  }catch(RuntimeException){
   return false;
  }
 }

 public static function assertCanCreateStudent(?int $tenantId=null):void {
  $tenantId??=TenantContext::id();
  self::assertCanManageRecords($tenantId);
  $q=Database::connection()->prepare("SELECT p.max_students,s.status,s.current_period_ends_at,s.trial_ends_at,s.grace_ends_at FROM tenant_subscriptions s JOIN tenant_plans p ON p.plan_code=s.plan_code WHERE s.tenant_id=? LIMIT 1");
  $q->execute([$tenantId]);$sub=$q->fetch(\PDO::FETCH_ASSOC);
  if(!$sub)throw new RuntimeException('This tuition centre has no subscription plan configured.');
  self::assertSubscriptionCanProvision($sub);
  if($sub['max_students']!==null){
   $c=Database::connection()->prepare("SELECT
    (SELECT COUNT(*) FROM student_children c JOIN students s ON s.id=c.family_id AND s.tenant_id=c.tenant_id WHERE c.tenant_id=? AND c.is_active=1 AND s.status='active')
    +
    (SELECT COUNT(*) FROM students s WHERE s.tenant_id=? AND s.status='active' AND NOT EXISTS(SELECT 1 FROM student_children c WHERE c.tenant_id=s.tenant_id AND c.family_id=s.id))");
   $c->execute([$tenantId,$tenantId]);
   if((int)$c->fetchColumn()>=(int)$sub['max_students'])throw new RuntimeException('Your current plan student limit has been reached.');
  }
 }

 private static function utcTimestamp(mixed $value):?int {
  if($value===null||$value==='')return null;
  try{return (new \DateTimeImmutable((string)$value,new \DateTimeZone('UTC')))->getTimestamp();}
  catch(\Throwable){return null;}
 }

 public static function assertSubscriptionCanProvision(array $sub):void {
  $now=time();
  $status=(string)($sub['status']??'');
  $period=self::utcTimestamp($sub['current_period_ends_at']??null);
  $trial=self::utcTimestamp($sub['trial_ends_at']??null);
  $grace=self::utcTimestamp($sub['grace_ends_at']??null);

  if(in_array($status,['expired','suspended'],true))throw new RuntimeException('Subscription is not active. Renew the plan to continue.');
  if($status==='cancelled'&&($period===null||$period<$now))throw new RuntimeException('Subscription has ended. Renew the plan to continue.');
  if($status==='trial'&&$trial!==null&&$trial<$now)throw new RuntimeException('Your trial has expired. Choose a paid plan to continue.');
  if($status==='past_due'&&($grace===null||$grace<$now))throw new RuntimeException('Payment is overdue and the grace period has ended. Renew the plan to continue.');
  if($period!==null&&$period<$now&&!in_array($status,['trial','past_due','cancelled'],true))throw new RuntimeException('Subscription period has expired. Renew the plan to continue.');
  if(!in_array($status,['trial','active','past_due','cancelled'],true))throw new RuntimeException('Subscription is not active. Renew the plan to continue.');
 }
}
