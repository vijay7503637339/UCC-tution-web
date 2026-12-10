<?php
declare(strict_types=1);
namespace Ucc\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Ucc\Core\Database;
use Ucc\Core\Request;

final class PlatformAdminService {
 private const TENANT_STATUSES=['active','suspended','closed'];
 private const SUBSCRIPTION_STATUSES=['trial','active','past_due','suspended','cancelled','expired'];
 private const MEMBERSHIP_ROLES=['owner','admin','manager','teacher','accountant','staff'];
 private const MEMBERSHIP_STATUSES=['invited','active','suspended','removed'];

 private static function db():PDO { return Database::connection(); }

 private static function jsonValue(mixed $value):mixed {
  if(is_string($value)&&$value!==''){
   $decoded=json_decode($value,true);
   if(json_last_error()===JSON_ERROR_NONE)return $decoded;
  }
  return $value;
 }

 private static function audit(array $admin,string $action,string $entityType,?string $entityId,string $summary,mixed $before=null,mixed $after=null):void {
  $encode=static function(mixed $value):?string {
   if($value===null)return null;
   $json=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
   return $json===false?null:$json;
  };
  self::db()->prepare(
   'INSERT INTO platform_admin_audit_logs
    (admin_id,action,entity_type,entity_id,summary,before_data,after_data,ip_address,user_agent)
    VALUES(?,?,?,?,?,?,?,?,?)'
  )->execute([
   (int)$admin['id'],$action,$entityType,$entityId,substr($summary,0,500),
   $encode($before),$encode($after),
   substr((string)($_SERVER['REMOTE_ADDR']??''),0,45),
   substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)
  ]);
 }

 private static function paginate(string $sql,string $countSql,array $params,int $page,int $perPage):array {
  $count=self::db()->prepare($countSql);
  $count->execute($params);
  $total=(int)$count->fetchColumn();
  $offset=($page-1)*$perPage;
  $statement=self::db()->prepare($sql.' LIMIT '.$perPage.' OFFSET '.$offset);
  $statement->execute($params);
  return [
   'items'=>$statement->fetchAll(PDO::FETCH_ASSOC),
   'pagination'=>[
    'page'=>$page,'per_page'=>$perPage,'total'=>$total,
    'total_pages'=>$total===0?0:(int)ceil($total/$perPage)
   ]
  ];
 }

 private static function studentCountExpression(string $tenantAlias='t'):string {
  return "(
   (SELECT COUNT(*)
    FROM student_children pc
    JOIN students pf ON pf.id=pc.family_id AND pf.tenant_id=pc.tenant_id
    WHERE pc.tenant_id={$tenantAlias}.id AND pc.is_active=1 AND pf.status='active')
   +
   (SELECT COUNT(*)
    FROM students ps
    WHERE ps.tenant_id={$tenantAlias}.id AND ps.status='active'
      AND NOT EXISTS(
       SELECT 1 FROM student_children pnc
       WHERE pnc.tenant_id=ps.tenant_id AND pnc.family_id=ps.id
      ))
  )";
 }

 public static function dashboard():array {
  $db=self::db();
  $counts=$db->query(
   "SELECT
    (SELECT COUNT(*) FROM tenants) AS total_tuition_centres,
    (SELECT COUNT(*) FROM tenants WHERE status='active') AS active_tuition_centres,
    (SELECT COUNT(*) FROM tenants WHERE status='suspended') AS suspended_tuition_centres,
    (SELECT COUNT(*) FROM tenants WHERE status='closed') AS closed_tuition_centres,
    (SELECT COUNT(*) FROM tenants WHERE created_at>=DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-01')) AS new_centres_this_month,
    (SELECT COUNT(*) FROM users) AS total_users,
    (SELECT COUNT(*) FROM users WHERE is_active=1) AS active_users,
    (SELECT COUNT(*) FROM tenant_memberships WHERE status='active') AS active_memberships,
    (SELECT COALESCE(SUM(" . self::studentCountExpression('t') . "),0) FROM tenants t) AS total_students,
    (SELECT COUNT(*) FROM tenant_subscriptions WHERE status='trial') AS trial_subscriptions,
    (SELECT COUNT(*) FROM tenant_subscriptions WHERE status='active') AS active_subscriptions,
    (SELECT COUNT(*) FROM tenant_subscriptions WHERE status='past_due') AS past_due_subscriptions,
    (SELECT COUNT(*) FROM tenant_subscriptions WHERE status='suspended') AS suspended_subscriptions,
    (SELECT COUNT(*) FROM tenant_subscriptions WHERE status='cancelled') AS cancelled_subscriptions,
    (SELECT COUNT(*) FROM tenant_subscriptions WHERE status='expired') AS expired_subscriptions"
  )->fetch(PDO::FETCH_ASSOC);

  $revenue=$db->query(
   "SELECT
    COALESCE(SUM(CASE WHEN event_type IN ('subscription.charged','payment.captured')
      AND status='processed' THEN amount ELSE 0 END),0) AS total_revenue,
    COALESCE(SUM(CASE WHEN event_type IN ('subscription.charged','payment.captured')
      AND status='processed' AND created_at>=DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-01')
      THEN amount ELSE 0 END),0) AS revenue_this_month,
    COALESCE(SUM(CASE WHEN event_type IN ('subscription.charged','payment.captured')
      AND status='processed' AND created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)
      THEN amount ELSE 0 END),0) AS revenue_last_30_days,
    SUM(CASE WHEN event_type IN ('subscription.charged','payment.captured')
      AND status='processed' THEN 1 ELSE 0 END) AS successful_payment_events,
    SUM(CASE WHEN event_type='payment.failed' THEN 1 ELSE 0 END) AS failed_payment_events
    FROM tenant_billing_events"
  )->fetch(PDO::FETCH_ASSOC) ?: [];

  $subscriptionRows=$db->query(
   "SELECT s.status,COUNT(*) AS total FROM tenant_subscriptions s GROUP BY s.status"
  )->fetchAll(PDO::FETCH_ASSOC);
  $planRows=$db->query(
   "SELECT p.plan_code,p.name,COUNT(s.tenant_id) AS subscriptions
    FROM tenant_plans p LEFT JOIN tenant_subscriptions s ON s.plan_code=p.plan_code
    GROUP BY p.plan_code,p.name ORDER BY subscriptions DESC,p.name"
  )->fetchAll(PDO::FETCH_ASSOC);
  $monthlyRevenue=$db->query(
   "SELECT DATE_FORMAT(created_at,'%Y-%m') AS month,
     COALESCE(SUM(CASE WHEN event_type IN ('subscription.charged','payment.captured')
       AND status='processed' THEN amount ELSE 0 END),0) AS revenue,
     SUM(CASE WHEN event_type IN ('subscription.charged','payment.captured')
       AND status='processed' THEN 1 ELSE 0 END) AS payments
    FROM tenant_billing_events
    WHERE created_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 6 MONTH)
    GROUP BY DATE_FORMAT(created_at,'%Y-%m') ORDER BY month"
  )->fetchAll(PDO::FETCH_ASSOC);
  $newCentres=$db->query(
   "SELECT t.id,t.name,t.contact_email,t.status,t.created_at,s.plan_code,s.status AS subscription_status,
    (SELECT u.name FROM tenant_memberships m JOIN users u ON u.id=m.user_id
      WHERE m.tenant_id=t.id AND m.role='owner' AND m.status='active'
      ORDER BY m.is_default DESC,m.id ASC LIMIT 1) AS owner_name
    FROM tenants t LEFT JOIN tenant_subscriptions s ON s.tenant_id=t.id
    ORDER BY t.created_at DESC,t.id DESC LIMIT 8"
  )->fetchAll(PDO::FETCH_ASSOC);
  $recentEvents=$db->query(
   "SELECT e.id,e.event_type,e.amount,e.currency,e.status,e.created_at,t.id AS tenant_id,t.name AS tenant_name
    FROM tenant_billing_events e JOIN tenants t ON t.id=e.tenant_id
    ORDER BY e.created_at DESC,e.id DESC LIMIT 8"
  )->fetchAll(PDO::FETCH_ASSOC);
  $expiring=$db->query(
   "SELECT t.id AS tenant_id,t.name AS tenant_name,s.plan_code,p.name AS plan_name,
    s.status,s.current_period_ends_at,s.trial_ends_at
    FROM tenant_subscriptions s JOIN tenants t ON t.id=s.tenant_id
    JOIN tenant_plans p ON p.plan_code=s.plan_code
    WHERE (s.status='trial' AND s.trial_ends_at BETWEEN UTC_TIMESTAMP() AND DATE_ADD(UTC_TIMESTAMP(),INTERVAL 14 DAY))
       OR (s.status IN ('active','past_due') AND s.current_period_ends_at BETWEEN UTC_TIMESTAMP() AND DATE_ADD(UTC_TIMESTAMP(),INTERVAL 14 DAY))
    ORDER BY COALESCE(s.trial_ends_at,s.current_period_ends_at) ASC LIMIT 10"
  )->fetchAll(PDO::FETCH_ASSOC);

  return [
   'generated_at'=>gmdate('Y-m-d H:i:s'),
   'summary'=>$counts,
   'revenue'=>[
    'currency'=>'INR','total'=>(float)($revenue['total_revenue']??0),
    'this_month'=>(float)($revenue['revenue_this_month']??0),
    'last_30_days'=>(float)($revenue['revenue_last_30_days']??0),
    'successful_payment_events'=>(int)($revenue['successful_payment_events']??0),
    'failed_payment_events'=>(int)($revenue['failed_payment_events']??0)
   ],
   'subscriptions_by_status'=>$subscriptionRows,
   'subscriptions_by_plan'=>$planRows,
   'revenue_trend'=>$monthlyRevenue,
   'recent_tuition_centres'=>$newCentres,
   'recent_payment_events'=>$recentEvents,
   'expiring_within_14_days'=>$expiring
  ];
 }

 public static function tenants(array $filters):array {
  $page=max(1,(int)($filters['page']??1));$perPage=max(1,min(100,(int)($filters['per_page']??25)));
  $where=[];$params=[];$q=trim((string)($filters['q']??''));
  if($q!==''){
   $where[]="(t.name LIKE ? OR t.slug LIKE ? OR t.contact_email LIKE ? OR t.contact_phone LIKE ?
    OR EXISTS(SELECT 1 FROM tenant_memberships sm JOIN users su ON su.id=sm.user_id
      WHERE sm.tenant_id=t.id AND sm.role='owner' AND (su.name LIKE ? OR su.email LIKE ?)))";
   $like='%'.$q.'%';array_push($params,$like,$like,$like,$like,$like,$like);
  }
  $status=trim((string)($filters['status']??''));
  if($status!==''){if(!in_array($status,self::TENANT_STATUSES,true))throw new RuntimeException('Invalid tuition-centre status filter.');$where[]='t.status=?';$params[]=$status;}
  $plan=trim((string)($filters['plan_code']??''));if($plan!==''){$where[]='s.plan_code=?';$params[]=$plan;}
  $subStatus=trim((string)($filters['subscription_status']??''));
  if($subStatus!==''){if(!in_array($subStatus,self::SUBSCRIPTION_STATUSES,true))throw new RuntimeException('Invalid subscription status filter.');$where[]='s.status=?';$params[]=$subStatus;}
  $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
  $studentExpr=self::studentCountExpression('t');
  $select="SELECT t.id,t.name,t.slug,t.contact_name,t.contact_email,t.contact_phone,t.timezone,t.currency,
    t.status,t.created_at,t.updated_at,s.plan_code,p.name AS plan_name,s.status AS subscription_status,
    s.billing_interval,s.trial_ends_at,s.current_period_ends_at,
    (SELECT u.id FROM tenant_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=t.id AND m.role='owner' AND m.status='active' ORDER BY m.is_default DESC,m.id ASC LIMIT 1) AS owner_user_id,
    (SELECT u.name FROM tenant_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=t.id AND m.role='owner' AND m.status='active' ORDER BY m.is_default DESC,m.id ASC LIMIT 1) AS owner_name,
    (SELECT u.email FROM tenant_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=t.id AND m.role='owner' AND m.status='active' ORDER BY m.is_default DESC,m.id ASC LIMIT 1) AS owner_email,
    (SELECT COUNT(*) FROM tenant_memberships cm WHERE cm.tenant_id=t.id AND cm.status='active') AS active_users,
    {$studentExpr} AS active_students
    FROM tenants t LEFT JOIN tenant_subscriptions s ON s.tenant_id=t.id
    LEFT JOIN tenant_plans p ON p.plan_code=s.plan_code".$whereSql;
  return self::paginate($select.' ORDER BY t.created_at DESC,t.id DESC',
   'SELECT COUNT(*) FROM tenants t LEFT JOIN tenant_subscriptions s ON s.tenant_id=t.id'.$whereSql,
   $params,$page,$perPage);
 }

 public static function tenantDetail(int $tenantId):array {
  $q=self::db()->prepare('SELECT * FROM tenants WHERE id=? LIMIT 1');$q->execute([$tenantId]);$tenant=$q->fetch(PDO::FETCH_ASSOC);
  if(!$tenant)throw new RuntimeException('Tuition centre not found.');
  $owners=self::db()->prepare(
   "SELECT u.id,u.name,u.email,u.is_active,m.id AS membership_id,m.role,m.status,m.joined_at
    FROM tenant_memberships m JOIN users u ON u.id=m.user_id
    WHERE m.tenant_id=? AND m.role='owner' ORDER BY m.status,m.id"
  );$owners->execute([$tenantId]);
  $members=self::db()->prepare(
   'SELECT m.id AS membership_id,m.user_id,u.name,u.email,u.is_active,m.role,m.status,m.is_default,m.joined_at,m.created_at
    FROM tenant_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=?
    ORDER BY FIELD(m.role,"owner","admin","manager","accountant","teacher","staff"),u.name'
  );$members->execute([$tenantId]);
  $sub=self::db()->prepare(
   'SELECT s.*,p.name AS plan_name,p.monthly_price,p.annual_price,p.max_students,p.max_staff,p.feature_flags
    FROM tenant_subscriptions s JOIN tenant_plans p ON p.plan_code=s.plan_code WHERE s.tenant_id=? LIMIT 1'
  );$sub->execute([$tenantId]);$subscription=$sub->fetch(PDO::FETCH_ASSOC)?:null;
  if($subscription)$subscription['feature_flags']=self::jsonValue($subscription['feature_flags']??null);
  $studentCount=self::db()->prepare('SELECT '.self::studentCountExpression('t').' AS total FROM tenants t WHERE t.id=?');
  $studentCount->execute([$tenantId]);
  $usage=self::db()->prepare(
   "SELECT
    (SELECT COUNT(*) FROM students WHERE tenant_id=? AND status='active') AS active_families,
    (SELECT COUNT(*) FROM teachers WHERE tenant_id=?) AS teachers,
    (SELECT COUNT(*) FROM batches WHERE tenant_id=?) AS batches,
    (SELECT COUNT(*) FROM tenant_memberships WHERE tenant_id=? AND status='active') AS active_users,
    (SELECT COUNT(*) FROM api_tokens WHERE tenant_id=? AND expires_at>UTC_TIMESTAMP()) AS active_api_tokens,
    (SELECT COUNT(*) FROM fee_payments WHERE tenant_id=?) AS fee_payments,
    (SELECT COALESCE(SUM(amount),0) FROM fee_payments WHERE tenant_id=?) AS fees_collected"
  );$usage->execute([$tenantId,$tenantId,$tenantId,$tenantId,$tenantId,$tenantId,$tenantId]);
  $events=self::db()->prepare(
   'SELECT id,provider,event_type,provider_event_id,amount,currency,status,processed_at,created_at
    FROM tenant_billing_events WHERE tenant_id=? ORDER BY created_at DESC,id DESC LIMIT 20'
  );$events->execute([$tenantId]);
  return [
   'tenant'=>$tenant,'owners'=>$owners->fetchAll(PDO::FETCH_ASSOC),
   'memberships'=>$members->fetchAll(PDO::FETCH_ASSOC),'subscription'=>$subscription,
   'usage'=>['students'=>(int)$studentCount->fetchColumn(),'details'=>$usage->fetch(PDO::FETCH_ASSOC)],
   'recent_billing_events'=>$events->fetchAll(PDO::FETCH_ASSOC)
  ];
 }


 private static function requirePlatformTenant(int $tenantId):array {
  $q=self::db()->prepare('SELECT id,name,slug,status FROM tenants WHERE id=? LIMIT 1');
  $q->execute([$tenantId]);$tenant=$q->fetch(PDO::FETCH_ASSOC);
  if(!$tenant)throw new RuntimeException('Tuition centre not found.');
  return $tenant;
 }

 private static function studentDirectorySql():string {
  return "
   SELECT
    c.id AS student_id,f.id AS family_id,c.name AS student_name,
    COALESCE(NULLIF(c.class_name,''),f.class_name) AS class_name,
    COALESCE(c.batch_id,f.batch_id) AS batch_id,b.name AS batch_name,
    f.name AS parent_name,f.guardian_phone,f.monthly_fee,f.due_day,f.joined_on,
    CASE WHEN f.status='active' AND c.is_active=1 THEN 'active' ELSE 'inactive' END AS status,
    t.name AS teacher_name,
    (SELECT COUNT(*) FROM fee_payments fp WHERE fp.tenant_id=f.tenant_id AND fp.student_id=f.id) AS payment_count,
    (SELECT COALESCE(SUM(fp.amount),0) FROM fee_payments fp WHERE fp.tenant_id=f.tenant_id AND fp.student_id=f.id) AS total_paid
   FROM student_children c
   JOIN students f ON f.id=c.family_id AND f.tenant_id=c.tenant_id
   LEFT JOIN batches b ON b.id=COALESCE(c.batch_id,f.batch_id) AND b.tenant_id=f.tenant_id
   LEFT JOIN teachers t ON t.id=COALESCE(b.teacher_id,f.teacher_id) AND t.tenant_id=f.tenant_id
   WHERE c.tenant_id=? AND f.tenant_id=?
   UNION ALL
   SELECT
    f.id AS student_id,f.id AS family_id,f.name AS student_name,f.class_name,
    f.batch_id,b.name AS batch_name,f.name AS parent_name,f.guardian_phone,
    f.monthly_fee,f.due_day,f.joined_on,f.status,t.name AS teacher_name,
    (SELECT COUNT(*) FROM fee_payments fp WHERE fp.tenant_id=f.tenant_id AND fp.student_id=f.id) AS payment_count,
    (SELECT COALESCE(SUM(fp.amount),0) FROM fee_payments fp WHERE fp.tenant_id=f.tenant_id AND fp.student_id=f.id) AS total_paid
   FROM students f
   LEFT JOIN batches b ON b.id=f.batch_id AND b.tenant_id=f.tenant_id
   LEFT JOIN teachers t ON t.id=COALESCE(b.teacher_id,f.teacher_id) AND t.tenant_id=f.tenant_id
   WHERE f.tenant_id=?
    AND NOT EXISTS(SELECT 1 FROM student_children c WHERE c.tenant_id=f.tenant_id AND c.family_id=f.id)
  ";
 }

 public static function tenantStudents(int $tenantId,array $filters):array {
  $tenant=self::requirePlatformTenant($tenantId);
  $page=max(1,(int)($filters['page']??1));$perPage=max(1,min(100,(int)($filters['per_page']??25)));
  $status=trim((string)($filters['status']??'active'));
  if(!in_array($status,['active','inactive','all'],true))$status='active';
  $q=trim((string)($filters['q']??''));
  $where=[];$params=[$tenantId,$tenantId,$tenantId];
  if($status!=='all'){$where[]='directory.status=?';$params[]=$status;}
  if($q!==''){
   $where[]='(directory.student_name LIKE ? OR directory.parent_name LIKE ? OR directory.guardian_phone LIKE ? OR directory.class_name LIKE ? OR directory.batch_name LIKE ? OR directory.teacher_name LIKE ? OR CAST(directory.student_id AS CHAR)=?)';
   $like='%'.$q.'%';array_push($params,$like,$like,$like,$like,$like,$like,$q);
  }
  $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
  $derived='('.self::studentDirectorySql().') directory';
  $result=self::paginate(
   'SELECT directory.* FROM '.$derived.$whereSql.' ORDER BY directory.student_name ASC,directory.student_id ASC',
   'SELECT COUNT(*) FROM '.$derived.$whereSql,
   $params,$page,$perPage
  );
  return ['tenant'=>$tenant,'filters'=>['q'=>$q,'status'=>$status],'items'=>$result['items'],'pagination'=>$result['pagination']];
 }

 public static function tenantStudentDetail(int $tenantId,int $studentId):array {
  $tenant=self::requirePlatformTenant($tenantId);
  $db=self::db();
  $q=$db->prepare(
   "SELECT c.id AS student_id,c.family_id,c.name AS student_name,
    COALESCE(NULLIF(c.class_name,''),f.class_name) AS class_name,
    COALESCE(c.batch_id,f.batch_id) AS batch_id,c.is_active AS child_is_active,
    f.name AS parent_name,f.guardian_phone,f.monthly_fee,f.due_day,f.joined_on,
    f.status AS family_status,f.teacher_id,b.name AS batch_name,
    t.name AS teacher_name
    FROM student_children c
    JOIN students f ON f.id=c.family_id AND f.tenant_id=c.tenant_id
    LEFT JOIN batches b ON b.id=COALESCE(c.batch_id,f.batch_id) AND b.tenant_id=f.tenant_id
    LEFT JOIN teachers t ON t.id=COALESCE(b.teacher_id,f.teacher_id) AND t.tenant_id=f.tenant_id
    WHERE c.tenant_id=? AND c.id=? LIMIT 1"
  );
  $q->execute([$tenantId,$studentId]);$student=$q->fetch(PDO::FETCH_ASSOC);
  if(!$student){
   $q=$db->prepare(
    "SELECT f.id AS student_id,f.id AS family_id,f.name AS student_name,
     f.class_name,f.batch_id,1 AS child_is_active,f.name AS parent_name,
     f.guardian_phone,f.monthly_fee,f.due_day,f.joined_on,f.status AS family_status,
     f.teacher_id,b.name AS batch_name,t.name AS teacher_name
     FROM students f
     LEFT JOIN batches b ON b.id=f.batch_id AND b.tenant_id=f.tenant_id
     LEFT JOIN teachers t ON t.id=COALESCE(b.teacher_id,f.teacher_id) AND t.tenant_id=f.tenant_id
     WHERE f.tenant_id=? AND f.id=?
      AND NOT EXISTS(SELECT 1 FROM student_children c WHERE c.tenant_id=f.tenant_id AND c.family_id=f.id)
     LIMIT 1"
   );
   $q->execute([$tenantId,$studentId]);$student=$q->fetch(PDO::FETCH_ASSOC);
  }
  if(!$student)throw new RuntimeException('Student not found in this tuition centre.');
  $familyId=(int)$student['family_id'];
  $student['status']=((string)$student['family_status']==='active'&&(int)$student['child_is_active']===1)?'active':'inactive';

  $siblings=$db->prepare(
   "SELECT c.id AS student_id,c.name AS student_name,
    COALESCE(NULLIF(c.class_name,''),f.class_name) AS class_name,
    COALESCE(c.batch_id,f.batch_id) AS batch_id,b.name AS batch_name,
    c.is_active AS child_is_active,f.status AS family_status
    FROM student_children c
    JOIN students f ON f.id=c.family_id AND f.tenant_id=c.tenant_id
    LEFT JOIN batches b ON b.id=COALESCE(c.batch_id,f.batch_id) AND b.tenant_id=f.tenant_id
    WHERE c.tenant_id=? AND c.family_id=?
    ORDER BY c.is_active DESC,c.name ASC"
  );
  $siblings->execute([$tenantId,$familyId]);$familyStudents=$siblings->fetchAll(PDO::FETCH_ASSOC);
  if(!$familyStudents)$familyStudents=[[
   'student_id'=>(int)$student['student_id'],'student_name'=>$student['student_name'],
   'class_name'=>$student['class_name'],'batch_id'=>$student['batch_id'],
   'batch_name'=>$student['batch_name'],'child_is_active'=>1,'family_status'=>$student['family_status']
  ]];
  foreach($familyStudents as &$member){
   $member['status']=((string)$member['family_status']==='active'&&(int)$member['child_is_active']===1)?'active':'inactive';
  }
  unset($member);

  $payments=$db->prepare(
   'SELECT id,amount,fee_month,paid_on,method,note
    FROM fee_payments WHERE tenant_id=? AND student_id=?
    ORDER BY fee_month DESC,paid_on DESC,id DESC'
  );
  $payments->execute([$tenantId,$familyId]);$paymentHistory=$payments->fetchAll(PDO::FETCH_ASSOC);
  $adjustments=$db->prepare(
   'SELECT id,fee_month,adjusted_fee,reason,updated_at
    FROM fee_adjustments WHERE tenant_id=? AND student_id=?
    ORDER BY fee_month DESC,id DESC'
  );
  $adjustments->execute([$tenantId,$familyId]);$feeAdjustments=$adjustments->fetchAll(PDO::FETCH_ASSOC);

  $totalPaid=0.0;
  foreach($paymentHistory as $payment)$totalPaid+=(float)$payment['amount'];
  return [
   'tenant'=>$tenant,'student'=>$student,'family_students'=>$familyStudents,
   'fee_history'=>$paymentHistory,'fee_adjustments'=>$feeAdjustments,
   'fee_summary'=>[
    'monthly_fee'=>(float)$student['monthly_fee'],
    'total_paid'=>$totalPaid,
    'payment_count'=>count($paymentHistory),
    'active_students'=>count(array_filter($familyStudents,static fn(array $row):bool=>$row['status']==='active')),
    'total_students'=>count($familyStudents)
   ]
  ];
 }

 public static function tenantBatches(int $tenantId,array $filters=[]):array {
  $tenant=self::requirePlatformTenant($tenantId);
  $page=max(1,(int)($filters['page']??1));$perPage=max(1,min(100,(int)($filters['per_page']??25)));
  $q=trim((string)($filters['q']??''));$where=' WHERE b.tenant_id=?';$params=[$tenantId];
  if($q!==''){
   $where.=' AND (b.name LIKE ? OR b.subject LIKE ? OR b.schedule LIKE ? OR t.name LIKE ? OR CAST(b.id AS CHAR)=?)';
   $like='%'.$q.'%';array_push($params,$like,$like,$like,$like,$q);
  }
  $studentCount="(
   (SELECT COUNT(*) FROM student_children c
    JOIN students sf ON sf.id=c.family_id AND sf.tenant_id=c.tenant_id
    WHERE c.tenant_id=b.tenant_id AND COALESCE(c.batch_id,sf.batch_id)=b.id
      AND c.is_active=1 AND sf.status='active')
   +
   (SELECT COUNT(*) FROM students sf
    WHERE sf.tenant_id=b.tenant_id AND sf.status='active' AND sf.batch_id=b.id
      AND NOT EXISTS(SELECT 1 FROM student_children cx WHERE cx.tenant_id=sf.tenant_id AND cx.family_id=sf.id))
  )";
  $select="SELECT b.id,b.name,b.subject,b.schedule,b.teacher_id,t.name AS teacher_name,
   ".$studentCount." AS active_students
   FROM batches b LEFT JOIN teachers t ON t.id=b.teacher_id AND t.tenant_id=b.tenant_id";
  $result=self::paginate(
   $select.$where.' ORDER BY b.name ASC,b.id ASC',
   'SELECT COUNT(*) FROM batches b LEFT JOIN teachers t ON t.id=b.teacher_id AND t.tenant_id=b.tenant_id'.$where,
   $params,$page,$perPage
  );
  return ['tenant'=>$tenant,'items'=>$result['items'],'pagination'=>$result['pagination'],'filters'=>['q'=>$q]];
 }

 public static function tenantTeachers(int $tenantId,array $filters=[]):array {
  $tenant=self::requirePlatformTenant($tenantId);
  $page=max(1,(int)($filters['page']??1));$perPage=max(1,min(100,(int)($filters['per_page']??25)));
  $q=trim((string)($filters['q']??''));$where=' WHERE t.tenant_id=?';$params=[$tenantId];
  if($q!==''){
   $where.=' AND (t.name LIKE ? OR t.subject LIKE ? OR t.phone LIKE ? OR CAST(t.id AS CHAR)=?)';
   $like='%'.$q.'%';array_push($params,$like,$like,$like,$q);
  }
  $batchCount='(SELECT COUNT(*) FROM batches bt WHERE bt.tenant_id=t.tenant_id AND bt.teacher_id=t.id)';
  $studentCount="(
   (SELECT COUNT(*) FROM student_children c
    JOIN students sf ON sf.id=c.family_id AND sf.tenant_id=c.tenant_id
    LEFT JOIN batches sb ON sb.id=COALESCE(c.batch_id,sf.batch_id) AND sb.tenant_id=sf.tenant_id
    WHERE c.tenant_id=t.tenant_id AND c.is_active=1 AND sf.status='active'
      AND COALESCE(sb.teacher_id,sf.teacher_id)=t.id)
   +
   (SELECT COUNT(*) FROM students sf
    LEFT JOIN batches sb ON sb.id=sf.batch_id AND sb.tenant_id=sf.tenant_id
    WHERE sf.tenant_id=t.tenant_id AND sf.status='active'
      AND COALESCE(sb.teacher_id,sf.teacher_id)=t.id
      AND NOT EXISTS(SELECT 1 FROM student_children cx WHERE cx.tenant_id=sf.tenant_id AND cx.family_id=sf.id))
  )";
  $select='SELECT t.id,t.name,t.subject,t.phone,'.$batchCount.' AS assigned_batches,'.$studentCount.' AS active_students FROM teachers t';
  $result=self::paginate(
   $select.$where.' ORDER BY t.name ASC,t.id ASC',
   'SELECT COUNT(*) FROM teachers t'.$where,
   $params,$page,$perPage
  );
  return ['tenant'=>$tenant,'items'=>$result['items'],'pagination'=>$result['pagination'],'filters'=>['q'=>$q]];
 }

 public static function tenantFees(int $tenantId,array $filters=[]):array {
  $tenant=self::requirePlatformTenant($tenantId);
  $page=max(1,(int)($filters['page']??1));$perPage=max(1,min(100,(int)($filters['per_page']??25)));
  $q=trim((string)($filters['q']??''));$month=trim((string)($filters['month']??''));
  if($month!==''&&!preg_match('/^\\d{4}-\\d{2}$/',$month))$month='';
  $where=' WHERE fp.tenant_id=? AND f.tenant_id=?';$params=[$tenantId,$tenantId];
  if($month!==''){$where.=" AND DATE_FORMAT(fp.fee_month,'%Y-%m')=?";$params[]=$month;}
  if($q!==''){
   $where.=' AND (f.name LIKE ? OR f.guardian_phone LIKE ? OR EXISTS(SELECT 1 FROM student_children sx WHERE sx.tenant_id=f.tenant_id AND sx.family_id=f.id AND sx.name LIKE ?) OR CAST(fp.id AS CHAR)=?)';
   $like='%'.$q.'%';array_push($params,$like,$like,$like,$q);
  }
  $from=' FROM fee_payments fp JOIN students f ON f.id=fp.student_id AND f.tenant_id=fp.tenant_id';
  $select="SELECT fp.id,fp.student_id AS family_id,f.name AS parent_name,f.guardian_phone,
    (SELECT GROUP_CONCAT(DISTINCT sc.name ORDER BY sc.name SEPARATOR ', ')
     FROM student_children sc WHERE sc.tenant_id=f.tenant_id AND sc.family_id=f.id) AS student_names,
    fp.amount,fp.fee_month,fp.paid_on,fp.method,fp.note".$from;
  $result=self::paginate(
   $select.$where.' ORDER BY fp.paid_on DESC,fp.id DESC',
   'SELECT COUNT(*)'.$from.$where,
   $params,$page,$perPage
  );
  $summary=$dbSummary=self::db()->prepare(
   'SELECT COUNT(*) AS total_payments,COALESCE(SUM(fp.amount),0) AS total_collected,
    COALESCE(SUM(CASE WHEN fp.paid_on>=DATE_FORMAT(CURRENT_DATE(),"%Y-%m-01") THEN fp.amount ELSE 0 END),0) AS this_month_collected
    '.$from.$where
  );
  $summary->execute($params);$totals=$summary->fetch(PDO::FETCH_ASSOC)?:[];
  return [
   'tenant'=>$tenant,'items'=>$result['items'],'pagination'=>$result['pagination'],
   'filters'=>['q'=>$q,'month'=>$month],
   'summary'=>[
    'total_payments'=>(int)($totals['total_payments']??0),
    'total_collected'=>(float)($totals['total_collected']??0),
    'this_month_collected'=>(float)($totals['this_month_collected']??0)
   ]
  ];
 }


 public static function updateTenant(int $tenantId,array $data,array $admin):array {
  $q=self::db()->prepare('SELECT * FROM tenants WHERE id=? LIMIT 1');$q->execute([$tenantId]);$before=$q->fetch(PDO::FETCH_ASSOC);
  if(!$before)throw new RuntimeException('Tuition centre not found.');
  $allowed=['name','contact_name','contact_email','contact_phone','timezone','currency','status'];$updates=[];
  foreach($allowed as $key){
   if(!array_key_exists($key,$data))continue;
   $value=$data[$key];if($value!==null&&is_string($value))$value=trim($value);
   if($key==='name'&&($value===null||$value===''))throw new RuntimeException('Tuition centre name is required.');
   if($key==='contact_email'&&$value!==null&&$value!==''&&!filter_var($value,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Invalid contact email.');
   if($key==='status'&&!in_array($value,self::TENANT_STATUSES,true))throw new RuntimeException('Invalid tuition-centre status.');
   if($key==='currency'&&(!is_string($value)||!preg_match('/^[A-Z]{3}$/',$value)))throw new RuntimeException('Currency must be a 3-letter ISO code.');
   if($key==='timezone'&&(!is_string($value)||!in_array($value,DateTimeZone::listIdentifiers(),true)))throw new RuntimeException('Invalid timezone.');
   $updates[$key]=$value;
  }
  if(!$updates)throw new RuntimeException('No supported tuition-centre fields were provided.');
  $sets=[];$params=[];foreach($updates as $key=>$value){$sets[]=$key.'=?';$params[]=$value;}$params[]=$tenantId;
  self::db()->prepare('UPDATE tenants SET '.implode(',',$sets).' WHERE id=?')->execute($params);
  if(isset($updates['status'])&&$updates['status']!=='active'){
   self::db()->prepare('DELETE FROM api_tokens WHERE tenant_id=?')->execute([$tenantId]);
  }
  $afterQ=self::db()->prepare('SELECT * FROM tenants WHERE id=? LIMIT 1');$afterQ->execute([$tenantId]);$after=$afterQ->fetch(PDO::FETCH_ASSOC);
  self::audit($admin,'tenant.updated','tuition_centre',(string)$tenantId,'Tuition centre profile/status updated',$before,$after);
  return $after;
 }

 public static function users(array $filters):array {
  $page=max(1,(int)($filters['page']??1));$perPage=max(1,min(100,(int)($filters['per_page']??25)));
  $where=[];$params=[];$q=trim((string)($filters['q']??''));
  if($q!==''){$like='%'.$q.'%';$where[]='(u.name LIKE ? OR u.email LIKE ? OR CAST(u.id AS CHAR)=?)';array_push($params,$like,$like,$q);}
  if(array_key_exists('is_active',$filters)&&$filters['is_active']!==''){$where[]='u.is_active=?';$params[]=(int)((string)$filters['is_active']==='1');}
  $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
  $select="SELECT u.id,u.name,u.email,u.role,u.is_active,u.created_at,u.updated_at,
    (SELECT COUNT(*) FROM tenant_memberships m WHERE m.user_id=u.id) AS total_memberships,
    (SELECT COUNT(*) FROM tenant_memberships m WHERE m.user_id=u.id AND m.status='active') AS active_memberships,
    (SELECT COUNT(*) FROM api_tokens tok WHERE tok.user_id=u.id AND tok.expires_at>UTC_TIMESTAMP()) AS active_api_tokens,
    (SELECT MAX(tok.last_used_at) FROM api_tokens tok WHERE tok.user_id=u.id) AS last_api_activity
    FROM users u".$whereSql;
  return self::paginate($select.' ORDER BY u.created_at DESC,u.id DESC','SELECT COUNT(*) FROM users u'.$whereSql,$params,$page,$perPage);
 }

 public static function userDetail(int $userId):array {
  $q=self::db()->prepare('SELECT id,name,email,role,is_active,created_at,updated_at FROM users WHERE id=? LIMIT 1');
  $q->execute([$userId]);$user=$q->fetch(PDO::FETCH_ASSOC);if(!$user)throw new RuntimeException('User not found.');
  $members=self::db()->prepare(
   'SELECT m.id AS membership_id,m.tenant_id,t.name AS tenant_name,t.status AS tenant_status,
    m.role,m.status,m.is_default,m.joined_at,m.created_at,m.permissions
    FROM tenant_memberships m JOIN tenants t ON t.id=m.tenant_id
    WHERE m.user_id=? ORDER BY m.created_at DESC,m.id DESC'
  );$members->execute([$userId]);
  $tokens=self::db()->prepare(
   'SELECT id,tenant_id,expires_at,created_at,last_used_at FROM api_tokens
    WHERE user_id=? ORDER BY last_used_at DESC,created_at DESC LIMIT 50'
  );$tokens->execute([$userId]);
  return ['user'=>$user,'memberships'=>$members->fetchAll(PDO::FETCH_ASSOC),'api_sessions'=>$tokens->fetchAll(PDO::FETCH_ASSOC)];
 }

 public static function updateUser(int $userId,array $data,array $admin):array {
  $q=self::db()->prepare('SELECT id,name,email,role,is_active,created_at,updated_at FROM users WHERE id=? LIMIT 1');
  $q->execute([$userId]);$before=$q->fetch(PDO::FETCH_ASSOC);if(!$before)throw new RuntimeException('User not found.');
  $updates=[];
  if(array_key_exists('name',$data)){$name=trim((string)$data['name']);if($name==='')throw new RuntimeException('User name is required.');$updates['name']=$name;}
  if(array_key_exists('is_active',$data)){
   if(!is_bool($data['is_active'])&&!in_array($data['is_active'],[0,1,'0','1'],true))throw new RuntimeException('is_active must be true or false.');
   $updates['is_active']=(int)(bool)$data['is_active'];
  }
  $revokeSessions=false;
  if(array_key_exists('revoke_sessions',$data)){
   if(!is_bool($data['revoke_sessions'])&&!in_array($data['revoke_sessions'],[0,1,'0','1'],true))throw new RuntimeException('revoke_sessions must be true or false.');
   $revokeSessions=(bool)$data['revoke_sessions'];
  }
  if(!$updates&&!$revokeSessions)throw new RuntimeException('Only name, is_active and revoke_sessions can be updated here. Manage roles through a tuition-centre membership.');
  if($updates){
   $sets=[];$params=[];foreach($updates as $key=>$value){$sets[]=$key.'=?';$params[]=$value;}$params[]=$userId;
   self::db()->prepare('UPDATE users SET '.implode(',',$sets).' WHERE id=?')->execute($params);
  }
  if((isset($updates['is_active'])&&$updates['is_active']===0)||$revokeSessions){
   self::db()->prepare('DELETE FROM api_tokens WHERE user_id=?')->execute([$userId]);
  }
  $afterQ=self::db()->prepare('SELECT id,name,email,role,is_active,created_at,updated_at FROM users WHERE id=?');
  $afterQ->execute([$userId]);$after=$afterQ->fetch(PDO::FETCH_ASSOC);
  self::audit($admin,'user.updated','user',(string)$userId,$revokeSessions?'Global user account updated and sessions revoked':'Global user account updated',$before,$after);
  return $after;
 }

 public static function updateMembership(int $userId,int $membershipId,array $data,array $admin):array {
  $q=self::db()->prepare(
   'SELECT m.*,t.name AS tenant_name FROM tenant_memberships m
    JOIN tenants t ON t.id=m.tenant_id WHERE m.id=? AND m.user_id=? LIMIT 1'
  );$q->execute([$membershipId,$userId]);$before=$q->fetch(PDO::FETCH_ASSOC);
  if(!$before)throw new RuntimeException('Tuition-centre membership not found for this user.');
  $updates=[];
  if(array_key_exists('role',$data)){$role=trim((string)$data['role']);if(!in_array($role,self::MEMBERSHIP_ROLES,true))throw new RuntimeException('Invalid membership role.');$updates['role']=$role;}
  if(array_key_exists('status',$data)){$status=trim((string)$data['status']);if(!in_array($status,self::MEMBERSHIP_STATUSES,true))throw new RuntimeException('Invalid membership status.');$updates['status']=$status;}
  if(array_key_exists('permissions',$data)){
   if($data['permissions']!==null&&!is_array($data['permissions']))throw new RuntimeException('permissions must be an array or null.');
   $updates['permissions']=$data['permissions']===null?null:json_encode(array_values(array_unique(array_map('strval',$data['permissions']))),JSON_UNESCAPED_UNICODE);
  }
  if(!$updates)throw new RuntimeException('No membership fields were provided.');
  $willLoseOwner=($before['role']==='owner'&&$before['status']==='active')
   &&(($updates['role']??'owner')!=='owner'||($updates['status']??'active')!=='active');
  if($willLoseOwner){
   $count=self::db()->prepare("SELECT COUNT(*) FROM tenant_memberships WHERE tenant_id=? AND role='owner' AND status='active'");
   $count->execute([(int)$before['tenant_id']]);
   if((int)$count->fetchColumn()<=1)throw new RuntimeException('The last active tuition-centre owner cannot be removed or demoted.');
  }
  $sets=[];$params=[];foreach($updates as $key=>$value){$sets[]=$key.'=?';$params[]=$value;}$params[]=$membershipId;
  self::db()->prepare('UPDATE tenant_memberships SET '.implode(',',$sets).' WHERE id=?')->execute($params);
  if(isset($updates['status'])&&$updates['status']!=='active'){
   self::db()->prepare('DELETE FROM api_tokens WHERE user_id=? AND tenant_id=?')->execute([(int)$before['user_id'],(int)$before['tenant_id']]);
  }
  $afterQ=self::db()->prepare('SELECT id AS membership_id,user_id,tenant_id,role,status,is_default,permissions,joined_at FROM tenant_memberships WHERE id=?');
  $afterQ->execute([$membershipId]);$after=$afterQ->fetch(PDO::FETCH_ASSOC);$after['permissions']=self::jsonValue($after['permissions']??null);
  self::audit($admin,'membership.updated','tenant_membership',(string)$membershipId,'Tuition-centre membership updated for user '.$userId,$before,$after);
  return $after;
 }

 private static function planRow(array $row):array {
  $row['monthly_price']=$row['monthly_price']===null?null:(float)$row['monthly_price'];
  $row['annual_price']=$row['annual_price']===null?null:(float)$row['annual_price'];
  $row['max_students']=$row['max_students']===null?null:(int)$row['max_students'];
  $row['max_staff']=$row['max_staff']===null?null:(int)$row['max_staff'];
  $row['is_active']=(bool)$row['is_active'];
  $row['feature_flags']=self::jsonValue($row['feature_flags']??null)??[];
  $row['razorpay_monthly_configured']=!empty($row['razorpay_monthly_plan_id']);
  $row['razorpay_annual_configured']=!empty($row['razorpay_annual_plan_id']);
  unset($row['razorpay_monthly_plan_id'],$row['razorpay_annual_plan_id'],$row['razorpay_monthly_plan_amount'],$row['razorpay_annual_plan_amount']);
  return $row;
 }

 public static function plans(array $filters=[]):array {
  $where=[];
  if(array_key_exists('is_active',$filters)&&$filters['is_active']!=='')$where[]='is_active='.(int)((string)$filters['is_active']==='1');
  $rows=self::db()->query('SELECT * FROM tenant_plans'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY monthly_price ASC,name')->fetchAll(PDO::FETCH_ASSOC);
  return array_map([self::class,'planRow'],$rows);
 }

 public static function planDetail(string $planCode):array {
  $q=self::db()->prepare('SELECT * FROM tenant_plans WHERE plan_code=? LIMIT 1');$q->execute([$planCode]);$row=$q->fetch(PDO::FETCH_ASSOC);
  if(!$row)throw new RuntimeException('Subscription plan not found.');
  $usage=self::db()->prepare('SELECT COUNT(*) FROM tenant_subscriptions WHERE plan_code=?');$usage->execute([$planCode]);
  return ['plan'=>self::planRow($row),'assigned_tuition_centres'=>(int)$usage->fetchColumn()];
 }

 private static function normalizePrice(mixed $value,string $field):?string {
  if($value===null||$value==='')return null;
  if(!is_numeric($value))throw new RuntimeException($field.' must be a valid amount.');
  $number=(float)$value;
  if(!is_finite($number)||$number<0||$number>10000000)throw new RuntimeException($field.' is outside the allowed range.');
  return number_format($number,2,'.','');
 }

 private static function normalizeLimit(mixed $value,string $field):?int {
  if($value===null||$value==='')return null;
  $number=filter_var($value,FILTER_VALIDATE_INT);
  if($number===false||$number<0||$number>10000000)throw new RuntimeException($field.' must be a non-negative whole number or null.');
  return (int)$number;
 }

 private static function normalizePlan(array $data,?array $existing=null):array {
  $value=static function(string $key,mixed $default=null)use($data):mixed {
   return array_key_exists($key,$data)?$data[$key]:$default;
  };
  $name=trim((string)$value('name',$existing['name']??''));
  if($name==='')throw new RuntimeException('Plan name is required.');
  if(strlen($name)>100)throw new RuntimeException('Plan name cannot exceed 100 characters.');
  $description=$value('description',$existing['description']??null);
  if($description!==null){$description=trim((string)$description);if(strlen($description)>500)throw new RuntimeException('Plan description cannot exceed 500 characters.');}
  $monthly=self::normalizePrice($value('monthly_price',$existing['monthly_price']??null),'monthly_price');
  $annual=self::normalizePrice($value('annual_price',$existing['annual_price']??null),'annual_price');
  $students=self::normalizeLimit($value('max_students',$existing['max_students']??null),'max_students');
  $staff=self::normalizeLimit($value('max_staff',$existing['max_staff']??null),'max_staff');
  $features=$value('feature_flags',self::jsonValue($existing['feature_flags']??null)??[]);
  if(!is_array($features))throw new RuntimeException('feature_flags must be a JSON object or array.');
  $active=$value('is_active',$existing['is_active']??true);
  if(!is_bool($active)&&!in_array($active,[0,1,'0','1'],true))throw new RuntimeException('is_active must be true or false.');
  return [
   'name'=>$name,'description'=>$description,'monthly_price'=>$monthly,'annual_price'=>$annual,
   'max_students'=>$students,'max_staff'=>$staff,
   'feature_flags'=>json_encode($features,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
   'is_active'=>(int)(bool)$active
  ];
 }

 public static function createPlan(array $data,array $admin):array {
  $code=strtolower(trim((string)($data['plan_code']??'')));
  if(!preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/',$code))throw new RuntimeException('plan_code must be 2-40 lowercase letters, numbers, underscores or hyphens.');
  $plan=self::normalizePlan($data);
  self::db()->prepare(
   'INSERT INTO tenant_plans(plan_code,name,description,monthly_price,annual_price,max_students,max_staff,feature_flags,is_active)
    VALUES(?,?,?,?,?,?,?,?,?)'
  )->execute([$code,$plan['name'],$plan['description'],$plan['monthly_price'],$plan['annual_price'],$plan['max_students'],$plan['max_staff'],$plan['feature_flags'],$plan['is_active']]);
  $after=self::planDetail($code)['plan'];
  self::audit($admin,'plan.created','subscription_plan',$code,'Subscription plan created',null,$after);
  return $after;
 }

 public static function updatePlan(string $planCode,array $data,array $admin):array {
  $q=self::db()->prepare('SELECT * FROM tenant_plans WHERE plan_code=? LIMIT 1');$q->execute([$planCode]);$before=$q->fetch(PDO::FETCH_ASSOC);
  if(!$before)throw new RuntimeException('Subscription plan not found.');
  $plan=self::normalizePlan($data,$before);
  $sets=['name=?','description=?','monthly_price=?','annual_price=?','max_students=?','max_staff=?','feature_flags=?','is_active=?'];
  $params=[$plan['name'],$plan['description'],$plan['monthly_price'],$plan['annual_price'],$plan['max_students'],$plan['max_staff'],$plan['feature_flags'],$plan['is_active']];
  if((string)($before['monthly_price']??'')!==(string)($plan['monthly_price']??'')){$sets[]='razorpay_monthly_plan_id=NULL';$sets[]='razorpay_monthly_plan_amount=NULL';}
  if((string)($before['annual_price']??'')!==(string)($plan['annual_price']??'')){$sets[]='razorpay_annual_plan_id=NULL';$sets[]='razorpay_annual_plan_amount=NULL';}
  $params[]=$planCode;
  self::db()->prepare('UPDATE tenant_plans SET '.implode(',',$sets).' WHERE plan_code=?')->execute($params);
  $after=self::planDetail($planCode)['plan'];
  self::audit($admin,'plan.updated','subscription_plan',$planCode,'Subscription plan updated',self::planRow($before),$after);
  return $after;
 }

 public static function deletePlan(string $planCode,array $admin):array {
  if($planCode==='pilot')throw new RuntimeException('The built-in Pilot plan cannot be deleted or deactivated.');
  $q=self::db()->prepare('SELECT * FROM tenant_plans WHERE plan_code=? LIMIT 1');$q->execute([$planCode]);$before=$q->fetch(PDO::FETCH_ASSOC);
  if(!$before)throw new RuntimeException('Subscription plan not found.');
  $used=self::db()->prepare('SELECT COUNT(*) FROM tenant_subscriptions WHERE plan_code=?');$used->execute([$planCode]);$assignments=(int)$used->fetchColumn();
  if($assignments>0){
   self::db()->prepare('UPDATE tenant_plans SET is_active=0 WHERE plan_code=?')->execute([$planCode]);
   $action='plan.deactivated';$summary='Plan deactivated because existing tuition centres are assigned to it.';
  }else{
   self::db()->prepare('DELETE FROM tenant_plans WHERE plan_code=?')->execute([$planCode]);
   $action='plan.deleted';$summary='Unused subscription plan deleted.';
  }
  self::audit($admin,$action,'subscription_plan',$planCode,$summary,self::planRow($before),['assigned_tuition_centres'=>$assignments]);
  return ['plan_code'=>$planCode,'deactivated'=>$assignments>0,'deleted'=>$assignments===0,'assigned_tuition_centres'=>$assignments];
 }

 public static function subscriptions(array $filters):array {
  $page=max(1,(int)($filters['page']??1));$perPage=max(1,min(100,(int)($filters['per_page']??25)));
  $where=[];$params=[];$q=trim((string)($filters['q']??''));
  if($q!==''){$like='%'.$q.'%';$where[]='(t.name LIKE ? OR t.contact_email LIKE ? OR CAST(t.id AS CHAR)=? OR s.external_subscription_id LIKE ?)';array_push($params,$like,$like,$q,$like);}
  $status=trim((string)($filters['status']??''));
  if($status!==''){if(!in_array($status,self::SUBSCRIPTION_STATUSES,true))throw new RuntimeException('Invalid subscription status filter.');$where[]='s.status=?';$params[]=$status;}
  $plan=trim((string)($filters['plan_code']??''));if($plan!==''){$where[]='s.plan_code=?';$params[]=$plan;}
  $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
  $select="SELECT s.tenant_id,t.name AS tenant_name,t.contact_email,
    (SELECT u.name FROM tenant_memberships m JOIN users u ON u.id=m.user_id
      WHERE m.tenant_id=t.id AND m.role='owner' AND m.status='active'
      ORDER BY m.is_default DESC,m.id ASC LIMIT 1) AS owner_name,
    s.plan_code,p.name AS plan_name,s.status,s.billing_interval,s.starts_at,s.trial_ends_at,
    s.current_period_starts_at,s.current_period_ends_at,s.grace_ends_at,s.cancelled_at,
    s.external_subscription_id,s.created_at,s.updated_at
    FROM tenant_subscriptions s JOIN tenants t ON t.id=s.tenant_id
    JOIN tenant_plans p ON p.plan_code=s.plan_code".$whereSql;
  return self::paginate($select.' ORDER BY s.updated_at DESC,s.tenant_id DESC',
   'SELECT COUNT(*) FROM tenant_subscriptions s JOIN tenants t ON t.id=s.tenant_id'.$whereSql,$params,$page,$perPage);
 }

 public static function subscriptionDetail(int $tenantId):array {
  $q=self::db()->prepare(
   'SELECT s.*,t.name AS tenant_name,t.contact_name,t.contact_email,t.contact_phone,t.status AS tenant_status,
    p.name AS plan_name,p.description AS plan_description,p.monthly_price,p.annual_price,p.max_students,p.max_staff,p.feature_flags
    FROM tenant_subscriptions s JOIN tenants t ON t.id=s.tenant_id
    JOIN tenant_plans p ON p.plan_code=s.plan_code WHERE s.tenant_id=? LIMIT 1'
  );$q->execute([$tenantId]);$subscription=$q->fetch(PDO::FETCH_ASSOC);
  if(!$subscription)throw new RuntimeException('Subscription not found for this tuition centre.');
  $subscription['feature_flags']=self::jsonValue($subscription['feature_flags']??null);
  $subscription['metadata']=self::jsonValue($subscription['metadata']??null);
  $events=self::db()->prepare(
   'SELECT id,provider,event_type,provider_event_id,amount,currency,status,payload,processed_at,created_at
    FROM tenant_billing_events WHERE tenant_id=? ORDER BY created_at DESC,id DESC LIMIT 100'
  );$events->execute([$tenantId]);
  $history=$events->fetchAll(PDO::FETCH_ASSOC);
  foreach($history as &$event)$event['payload']=self::jsonValue($event['payload']??null);
  unset($event);
  return ['subscription'=>$subscription,'billing_events'=>$history];
 }

 private static function normalizeDate(mixed $value,string $field):?string {
  if($value===null||$value==='')return null;
  if(!is_string($value))throw new RuntimeException($field.' must be a date/time string or null.');
  try{return (new DateTimeImmutable($value,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
  catch(\Throwable){throw new RuntimeException('Invalid date/time for '.$field.'.');}
 }

 public static function updateSubscription(int $tenantId,array $data,array $admin):array {
  $q=self::db()->prepare('SELECT * FROM tenant_subscriptions WHERE tenant_id=? LIMIT 1');$q->execute([$tenantId]);$before=$q->fetch(PDO::FETCH_ASSOC);
  if(!$before)throw new RuntimeException('Subscription not found for this tuition centre.');
  $reason=trim((string)($data['reason']??''));
  if(strlen($reason)<5)throw new RuntimeException('A reason of at least 5 characters is required for a manual subscription change.');
  $updates=[];
  if(array_key_exists('plan_code',$data)){
   $code=trim((string)$data['plan_code']);
   $plan=self::db()->prepare('SELECT plan_code FROM tenant_plans WHERE plan_code=? AND is_active=1 LIMIT 1');$plan->execute([$code]);
   if($plan->fetchColumn()===false)throw new RuntimeException('Selected plan does not exist or is inactive.');
   if($code!==$before['plan_code']&&!empty($before['external_subscription_id'])
    &&in_array($before['status'],['created','trial','active','past_due','suspended'],true)){
    throw new RuntimeException('This tuition centre has a gateway-managed subscription. Change its plan through the payment provider workflow, not a local override.');
   }
   $updates['plan_code']=$code;
  }
  if(array_key_exists('status',$data)){
   $status=trim((string)$data['status']);if(!in_array($status,self::SUBSCRIPTION_STATUSES,true))throw new RuntimeException('Invalid subscription status.');
   $updates['status']=$status;
  }
  if(array_key_exists('billing_interval',$data)){
   $interval=trim((string)$data['billing_interval']);if(!in_array($interval,['monthly','annual','custom'],true))throw new RuntimeException('Invalid billing interval.');
   $updates['billing_interval']=$interval;
  }
  foreach(['starts_at','trial_ends_at','current_period_starts_at','current_period_ends_at','grace_ends_at'] as $field){
   if(array_key_exists($field,$data))$updates[$field]=self::normalizeDate($data[$field],$field);
  }
  if(!$updates)throw new RuntimeException('No supported subscription fields were provided.');
  $metadata=self::jsonValue($before['metadata']??null);if(!is_array($metadata))$metadata=[];
  $history=is_array($metadata['admin_overrides']??null)?$metadata['admin_overrides']:[];
  $history[]=['admin_id'=>(int)$admin['id'],'admin_email'=>(string)$admin['email'],'changed_at'=>gmdate('Y-m-d H:i:s'),'reason'=>$reason,'changes'=>$updates];
  $metadata['admin_overrides']=array_slice($history,-20);
  $updates['metadata']=json_encode($metadata,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  if(($updates['status']??null)==='cancelled')$updates['cancelled_at']=gmdate('Y-m-d H:i:s');
  elseif(($updates['status']??null)==='active')$updates['cancelled_at']=null;
  $sets=[];$params=[];foreach($updates as $key=>$value){$sets[]=$key.'=?';$params[]=$value;}$params[]=$tenantId;
  self::db()->prepare('UPDATE tenant_subscriptions SET '.implode(',',$sets).' WHERE tenant_id=?')->execute($params);
  $afterQ=self::db()->prepare('SELECT * FROM tenant_subscriptions WHERE tenant_id=? LIMIT 1');$afterQ->execute([$tenantId]);$after=$afterQ->fetch(PDO::FETCH_ASSOC);
  $after['metadata']=self::jsonValue($after['metadata']??null);
  self::audit($admin,'subscription.updated','subscription',(string)$tenantId,'Subscription manually updated: '.$reason,$before,$after);
  return $after;
 }

 public static function auditLogs(array $filters):array {
  $page=max(1,(int)($filters['page']??1));$perPage=max(1,min(100,(int)($filters['per_page']??25)));
  $where=[];$params=[];
  $adminId=(int)($filters['admin_id']??0);if($adminId>0){$where[]='l.admin_id=?';$params[]=$adminId;}
  $entity=trim((string)($filters['entity_type']??''));if($entity!==''){$where[]='l.entity_type=?';$params[]=$entity;}
  $action=trim((string)($filters['action']??''));if($action!==''){$where[]='l.action LIKE ?';$params[]='%'.$action.'%';}
  $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
  $select='SELECT l.id,l.admin_id,a.name AS admin_name,a.email AS admin_email,l.action,l.entity_type,l.entity_id,
    l.summary,l.before_data,l.after_data,l.ip_address,l.user_agent,l.created_at
    FROM platform_admin_audit_logs l LEFT JOIN platform_admins a ON a.id=l.admin_id'.$whereSql;
  $result=self::paginate($select.' ORDER BY l.created_at DESC,l.id DESC',
   'SELECT COUNT(*) FROM platform_admin_audit_logs l'.$whereSql,$params,$page,$perPage);
  foreach($result['items'] as &$item){$item['before_data']=self::jsonValue($item['before_data']??null);$item['after_data']=self::jsonValue($item['after_data']??null);}
  unset($item);
  return $result;
 }
}
