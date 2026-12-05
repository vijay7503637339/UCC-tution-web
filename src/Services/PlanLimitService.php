<?php
declare(strict_types=1);
namespace Ucc\Services;

use RuntimeException;
use Ucc\Core\Database;
use Ucc\Core\TenantContext;

final class PlanLimitService {
 public static function assertCanCreateStudent(?int $tenantId=null):void {
  $tenantId??=TenantContext::id();
  $q=Database::connection()->prepare("SELECT p.max_students,s.status,s.current_period_ends_at,s.trial_ends_at FROM tenant_subscriptions s JOIN tenant_plans p ON p.plan_code=s.plan_code WHERE s.tenant_id=? LIMIT 1");
  $q->execute([$tenantId]);$sub=$q->fetch(\PDO::FETCH_ASSOC);
  if(!$sub)return;
  $now=time();$period=$sub['current_period_ends_at']?strtotime((string)$sub['current_period_ends_at']):null;
  $trial=$sub['trial_ends_at']?strtotime((string)$sub['trial_ends_at']):null;
  if(in_array($sub['status'],['expired','cancelled','suspended'],true)||($period!==null&&$period<$now&&$sub['status']!=='trial')||($trial!==null&&$trial<$now&&$sub['status']==='trial'))throw new RuntimeException('Subscription is not active. Renew the plan to add students.');
  if($sub['max_students']!==null){
   $c=Database::connection()->prepare("SELECT COUNT(*) FROM students WHERE tenant_id=? AND status='active'");
   $c->execute([$tenantId]);
   if((int)$c->fetchColumn()>=(int)$sub['max_students'])throw new RuntimeException('Your current plan student limit has been reached.');
  }
 }
}
