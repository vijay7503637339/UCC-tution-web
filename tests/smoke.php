<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit("Not found\n");}
require dirname(__DIR__).'/src/bootstrap.php';
use Ucc\Core\Auth;
use Ucc\Core\Database;
use Ucc\Core\TenantContext;
use Ucc\Services\AnalyticsService;
use Ucc\Services\TuitionService;
use Ucc\Services\TenantOnboardingService;
use Ucc\Services\RazorpayService;
use Ucc\Services\DashboardCache;

$signatureSecret='ci-razorpay-test-secret';
$subscriptionId='sub_ci_test_123';
$paymentId='pay_ci_test_123';
$checkoutSignature=hash_hmac('sha256',$paymentId.'|'.$subscriptionId,$signatureSecret);
if(!RazorpayService::verifyCheckoutSignature($subscriptionId,$paymentId,$checkoutSignature,$signatureSecret))throw new RuntimeException('Razorpay subscription checkout signature verification failed');
if(RazorpayService::verifyCheckoutSignature($subscriptionId,$paymentId,'invalid-signature',$signatureSecret))throw new RuntimeException('Razorpay accepted an invalid checkout signature');
$webhookBody='{"event":"subscription.activated","payload":{}}';
$webhookSignature=hash_hmac('sha256',$webhookBody,$signatureSecret);
if(!RazorpayService::verifyWebhookSignature($webhookBody,$webhookSignature,$signatureSecret))throw new RuntimeException('Razorpay webhook signature verification failed');
if(RazorpayService::verifyWebhookSignature($webhookBody,'invalid-signature',$signatureSecret))throw new RuntimeException('Razorpay accepted an invalid webhook signature');

$db=Database::connection();
$suffix=(string)random_int(100000,999999);
$teacherId=(int)('91'.$suffix);
$batchId=(int)('92'.$suffix);
$unassignedBatchId=(int)('920'.$suffix);
$studentId=(int)('93'.$suffix);
$childId=(int)('94'.$suffix);
$feeId=(int)('95'.$suffix);
$enquiryId=(int)('96'.$suffix);
$expenseId=(int)('97'.$suffix);
$logId=(int)('98'.$suffix);
$adjustmentId=(int)('99'.$suffix);
$tenantSlug='ci-'.$suffix;
$email='ci-'.$suffix.'@example.test';
try {
 $migrationCheck=$db->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version=?');
 $migrationCheck->execute(['20261205_001_commercial_multitenancy']);
 if((int)$migrationCheck->fetchColumn()!==1)throw new RuntimeException('Commercial migration completion marker missing');
 $migrationCheck->execute(['20261217_001_api_performance']);
 if((int)$migrationCheck->fetchColumn()!==1)throw new RuntimeException('API performance migration completion marker missing');
 TenantContext::set(1,1);
 TuitionService::save('teachers',['name'=>'CI Teacher','subject'=>'Maths','phone'=>'9999999999'],$teacherId);
 TuitionService::save('batches',['name'=>'CI Batch','subject'=>'Maths','schedule'=>'Mon-Fri','teacher_id'=>$teacherId],$batchId);
 TuitionService::save('batches',['name'=>'CI Unassigned Batch','subject'=>'General','schedule'=>'Flexible','teacher_id'=>0],$unassignedBatchId);
 $unassignedBatch=TuitionService::find('batches',$unassignedBatchId);
 if(!$unassignedBatch||$unassignedBatch['teacher_id']!==null)throw new RuntimeException('Optional zero teacher ID normalization failed');
 TuitionService::save('students',[
  'name'=>'CI Student','class_name'=>'Class 8','guardian_phone'=>'9999999999',
  'batch_id'=>$batchId,'teacher_id'=>$teacherId,'monthly_fee'=>1250,'due_day'=>1,
  'joined_on'=>date('Y-m-d'),'is_fees_advance'=>1,'status'=>'active',
  'children'=>[['id'=>$childId,'name'=>'CI Child','class_name'=>'Class 8','batch_id'=>$batchId,'is_active'=>1]]
 ],$studentId);
 TuitionService::save('fees',['student_id'=>$studentId,'amount'=>500,'fee_month'=>date('Y-m-01'),'paid_on'=>date('Y-m-d H:i:s'),'method'=>'UPI','note'=>'CI payment'],$feeId);
 $atomicFee=TuitionService::collectFee([
  'student_id'=>$studentId,
  'amount'=>125,
  'fee_month'=>date('Y-m-01',strtotime('-1 month')),
  'paid_on'=>date('Y-m-d H:i:s'),
  'method'=>'UPI',
  'note'=>'CI atomic fee'
 ]);
 $atomicId=(int)($atomicFee['payment']['id']??0);
 $atomicLogId=(int)($atomicFee['activity_log']['id']??0);
 if($atomicId<=0||$atomicLogId<=0)throw new RuntimeException('Atomic fee transaction did not return IDs');
 $studentAfterAtomic=TuitionService::find('students',$studentId);
 $atomicLastDate=$atomicFee['students_last_payment'][$studentId]??null;
 if(($studentAfterAtomic['last_payment_date']??null)!==$atomicLastDate)throw new RuntimeException('Atomic fee transaction did not update last_payment_date');
 $atomicLog=TuitionService::find('action-logs',$atomicLogId);
 if(!$atomicLog||($atomicLog['type']??'')!=='Fee')throw new RuntimeException('Atomic fee transaction did not create a Fee action log');

 $cacheLoads=0;
 $cacheOne=DashboardCache::remember(date('Y-m'),[],static function()use(&$cacheLoads):array{$cacheLoads++;return ['generation'=>$cacheLoads];});
 $cacheTwo=DashboardCache::remember(date('Y-m'),[],static function()use(&$cacheLoads):array{$cacheLoads++;return ['generation'=>$cacheLoads];});
 if($cacheLoads!==1||$cacheOne!==$cacheTwo)throw new RuntimeException('Dashboard cache did not return the cached response');
 DashboardCache::invalidate(1);
 DashboardCache::remember(date('Y-m'),[],static function()use(&$cacheLoads):array{$cacheLoads++;return ['generation'=>$cacheLoads];});
 if($cacheLoads!==2)throw new RuntimeException('Dashboard cache invalidation did not evict tenant data');
 TuitionService::save('fee-adjustments',[
  'student_id'=>$studentId,'fee_month'=>date('Y-m-01'),'adjusted_fee'=>1000,'reason'=>'CI monthly adjustment'
 ],$adjustmentId);

 TuitionService::save('attendance',['batch_id'=>$batchId,'session_date'=>date('Y-m-d'),'records'=>[$childId=>'present']]);
 TuitionService::save('enquiries',['student_name'=>'CI Enquiry','class_name'=>'Class 8','parent_name'=>'Guardian','phone'=>'9999999999','enquiry_date'=>date('Y-m-d'),'expected_join_date'=>date('Y-m-d'),'status'=>'New'],$enquiryId);
 TuitionService::save('expenses',['amount'=>100,'description'=>'CI expense','category'=>'Other','expense_date'=>date('Y-m-d')],$expenseId);
 TuitionService::save('action-logs',['message'=>'CI log','type'=>'test','log_date'=>date('Y-m-d H:i:s')],$logId);

 $month=date('Y-m');
 $dashboard=TuitionService::dashboard($month);
 if(abs((float)$dashboard['expected']-1000.0)>0.01)throw new RuntimeException('Dashboard month-specific fee adjustment failed');
 if(abs((float)$dashboard['collected_for_month']-500.0)>0.01)throw new RuntimeException('Dashboard collection calculation failed');
 if(abs((float)$dashboard['pending']-500.0)>0.01)throw new RuntimeException('Dashboard pending calculation failed');
 if(!array_key_exists('week_receiving',$dashboard)||!array_key_exists('week_daily_receiving',$dashboard)||!array_key_exists('calendar_month_receiving',$dashboard))throw new RuntimeException('Server-side weekly/month dashboard aggregates are missing');
 if((float)$dashboard['week_receiving']<500.0||(float)$dashboard['calendar_month_receiving']<500.0)throw new RuntimeException('Server-side weekly/month receiving totals failed');
 if((int)$dashboard['today_transactions']<1)throw new RuntimeException('Server-side today transaction count failed');
 TenantContext::set(1,1);
 $profile=TuitionService::find('students',$studentId);
 if(!$profile||count($profile['children'])!==1)throw new RuntimeException('Student child-profile save/read failed');
 $attendance=TuitionService::find('attendance',date('Y-m-d').'_'.$batchId);
 if(!$attendance||($attendance['records'][(string)$childId]??null)!=='present')throw new RuntimeException('Attendance save/read failed');
 $analytics=AnalyticsService::overview($month);
 if((int)$analytics['totals']['students']<1)throw new RuntimeException('Student analytics failed');
 if((int)$analytics['totals']['batches']<1||(int)$analytics['totals']['teachers']<1)throw new RuntimeException('Server-side analytics batch/teacher totals failed');
 $reminders=TuitionService::reminders($month);
 if(!count($reminders))throw new RuntimeException('Fee reminder calculation failed');
 if(abs((float)$reminders[0]['payable_for_month']-1000.0)>0.01||abs((float)$reminders[0]['pending_amount']-500.0)>0.01)throw new RuntimeException('Reminder fee-adjustment calculation failed');

 $password='CI-Passphrase-'.$suffix;
 $db->prepare('INSERT INTO users(name,email,password_hash,role,is_active) VALUES(?,?,?,"admin",1)')->execute(['CI Admin',$email,password_hash($password,PASSWORD_DEFAULT)]);
 $testUserId=(int)$db->lastInsertId();
 $db->prepare("INSERT INTO tenant_memberships(tenant_id,user_id,role,status,is_default,joined_at) VALUES(1,?,'owner','active',1,UTC_TIMESTAMP())")->execute([$testUserId]);
 if(!Auth::loginToken($email,$password))throw new RuntimeException('API token login failed');
 $token=Auth::lastIssuedToken()['token']??'';
 $_SERVER['HTTP_AUTHORIZATION']='Bearer '.$token;
 if(!Auth::apiUser())throw new RuntimeException('API bearer-token validation failed');

 TenantContext::set(1,$testUserId);
 $inviteEmail='ci-invite-'.$suffix.'@example.test';
 $invite=TenantOnboardingService::invite($inviteEmail,'teacher');
 $invitePassword='Invite-Passphrase-'.$suffix;
 $accepted=TenantOnboardingService::acceptRegistration($invite['invitation_token'],'CI Invited Teacher',$invitePassword);
 if(($accepted['role']??null)!=='teacher'||empty($accepted['joined']))throw new RuntimeException('Staff invitation registration failed');
 if(!Auth::loginToken($inviteEmail,$invitePassword,1))throw new RuntimeException('Invited member API login failed');
 $memberSession=Auth::lastIssuedToken();
 if(($memberSession['membership']['role']??null)!=='teacher'||($memberSession['membership']['permissions']??null)!==['*']){
  throw new RuntimeException('Invited member did not receive full application access');
 }
 $_SERVER['HTTP_AUTHORIZATION']='Bearer '.($memberSession['token']??'');
 $memberUser=Auth::apiUser();
 if(!is_array($memberUser)||($memberUser['permissions']??null)!==['*']){
  throw new RuntimeException('Restored invited-member session did not retain full application access');
 }
 $inviteRows=TenantOnboardingService::invitations();
 if(!count(array_filter($inviteRows,static fn($row)=>$row['email']===$inviteEmail&&$row['status']==='accepted')))throw new RuntimeException('Staff invitation status tracking failed');


 $db->prepare('INSERT INTO tenants(name,slug,timezone,currency,status) VALUES(?,?, "Asia/Kolkata","INR","active")')
  ->execute(['CI Other Centre',$tenantSlug]);
 $otherTenantId=(int)$db->lastInsertId();
 TenantContext::set($otherTenantId,$testUserId);
 if(TuitionService::find('students',$studentId)!==null)throw new RuntimeException('Cross-tenant student read was not blocked');
 if(abs((float)AnalyticsService::overview($month)['totals']['expected'])>0.01)throw new RuntimeException('Cross-tenant analytics isolation failed');
 $blocked=false;
 try{TuitionService::save('students',['name'=>'Cross Tenant Write'], $studentId);}catch(RuntimeException){$blocked=true;}
 if(!$blocked)throw new RuntimeException('Cross-tenant ID overwrite was not blocked');

 echo "PASS: MySQL schema, tenant isolation, tenant auth, staff invitation registration, CRUD, fee adjustments, dashboard, child profiles, attendance, analytics and reminders.\n";
} finally {
 $db->prepare("DELETE FROM tenant_invitations WHERE tenant_id=1 AND email LIKE 'ci-invite-%@example.test'")->execute();
 $db->prepare("DELETE FROM api_tokens WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'ci-invite-%@example.test')")->execute();
 $db->prepare("DELETE FROM tenant_memberships WHERE user_id IN (SELECT id FROM users WHERE email LIKE 'ci-invite-%@example.test')")->execute();
 $db->prepare("DELETE FROM users WHERE email LIKE 'ci-invite-%@example.test'")->execute();
 $db->prepare('DELETE FROM api_tokens WHERE user_id IN (SELECT id FROM users WHERE email=?)')->execute([$email]);
 $db->prepare('DELETE FROM tenant_memberships WHERE user_id IN (SELECT id FROM users WHERE email=?)')->execute([$email]);
 $db->prepare('DELETE FROM users WHERE email=?')->execute([$email]);
 $db->prepare('DELETE FROM attendance_sessions WHERE id=?')->execute([date('Y-m-d').'_'.$batchId]);
 $db->prepare('DELETE FROM fee_adjustments WHERE id=?')->execute([$adjustmentId]);
 $db->prepare('DELETE FROM fee_payments WHERE id=?')->execute([$feeId]);
 $db->prepare('DELETE FROM enquiries WHERE id=?')->execute([$enquiryId]);
 $db->prepare('DELETE FROM expenses WHERE id=?')->execute([$expenseId]);
 $db->prepare('DELETE FROM action_logs WHERE id=?')->execute([$logId]);
 $db->prepare('DELETE FROM students WHERE id=?')->execute([$studentId]);
 $db->prepare('DELETE FROM batches WHERE id=?')->execute([$unassignedBatchId]);
 $db->prepare('DELETE FROM batches WHERE id=?')->execute([$batchId]);
 $db->prepare('DELETE FROM teachers WHERE id=?')->execute([$teacherId]);
 if(isset($atomicFee['activity_log']['id']))$db->prepare('DELETE FROM action_logs WHERE id=?')->execute([(int)$atomicFee['activity_log']['id']]);
 if(isset($atomicFee['payment']['id']))$db->prepare('DELETE FROM fee_payments WHERE id=?')->execute([(int)$atomicFee['payment']['id']]);
 DashboardCache::invalidate(1);
 if(isset($tenantSlug))$db->prepare('DELETE FROM tenants WHERE slug=?')->execute([$tenantSlug]);
 TenantContext::reset();
}
