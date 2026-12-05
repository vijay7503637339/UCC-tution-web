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
   $c=Database::connection()->prepare("SELECT
    (SELECT COUNT(*) FROM student_children c JOIN students s ON s.id=c.family_id AND s.tenant_id=c.tenant_id WHERE c.tenant_id=? AND c.is_active=1 AND s.status='active')
    +
    (SELECT COUNT(*) FROM students s WHERE s.tenant_id=? AND s.status='active' AND NOT EXISTS(SELECT 1 FROM student_children c WHERE c.tenant_id=s.tenant_id AND c.family_id=s.id))");
   $c->execute([$tenantId,$tenantId]);
   if((int)$c->fetchColumn()>=(int)$sub['max_students'])throw new RuntimeException('Your current plan student limit has been reached.');
  }
 }
}
