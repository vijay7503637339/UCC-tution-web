<?php
declare(strict_types=1);
namespace Ucc\Controllers;

use Ucc\Core\Auth;
use Ucc\Core\Database;
use Ucc\Core\Request;
use Ucc\Core\Response;
use Ucc\Services\TuitionService;
use Ucc\Services\AnalyticsService;
use Ucc\Services\TenantService;
use Ucc\Services\TenantOnboardingService;
use Ucc\Services\RazorpayService;
use Ucc\Services\DashboardCache;

final class ApiController {
 public function handle(string $method,string $path):never {
  if($method==='GET'&&$path==='/api/v1/health'){
   Response::json(['ok'=>true,'data'=>[
    'service'=>'ucc-tuition-web','api_version'=>'1','database'=>$this->databaseStatus()
   ]]);
  }
  if($method==='POST'&&$path==='/api/v1/auth/register'){
   $body=Request::json();
   $ownerName=(string)($body['owner_name']??'');
   $tenantName=(string)($body['tuition_centre_name']??'');
   $mobileNumber=(string)($body['mobile_number']??'');
   $email=(string)($body['email']??'');$password=(string)($body['password']??'');
   $created=TenantOnboardingService::registerOwner($ownerName,$tenantName,$mobileNumber,$email,$password);
   if(!Auth::loginToken($email,$password,(int)$created['tenant_id'])){
    Response::json(['ok'=>false,'error'=>['code'=>'REGISTRATION_FAILED','message'=>'Account was created but an API session could not be started']],500);
   }
   Response::json(['ok'=>true,'data'=>Auth::lastIssuedToken()],201);
  }
  if($method==='POST'&&$path==='/api/v1/auth/invitations/accept'){
   $body=Request::json();
   Response::json(['ok'=>true,'data'=>TenantOnboardingService::acceptRegistration((string)($body['token']??''),(string)($body['name']??''),(string)($body['password']??''))],201);
  }
  if($method==='POST'&&$path==='/api/v1/webhooks/razorpay'){
   $rawBody=file_get_contents('php://input')?:'';
   $signature=(string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']??'');
   $eventId=(string)($_SERVER['HTTP_X_RAZORPAY_EVENT_ID']??'');
   try{$result=RazorpayService::handleWebhook($rawBody,$signature,$eventId);}
   catch(\RuntimeException $e){Response::json(['ok'=>false,'error'=>['code'=>'INVALID_WEBHOOK','message'=>$e->getMessage()]],400);}
   Response::json(['ok'=>true,'data'=>$result]);
  }
  if($method==='GET'&&$path==='/api/v1/tenant/plans'){
   Auth::requireApi();Auth::requirePermission('tenant.read');
   Response::json(['ok'=>true,'data'=>['items'=>RazorpayService::plans()]]);
  }
  if($method==='GET'&&$path==='/api/v1/tenant/billing/status'){
   Auth::requireApi();Auth::requirePermission('tenant.read');
   Response::json(['ok'=>true,'data'=>RazorpayService::status()]);
  }
  if($method==='POST'&&$path==='/api/v1/tenant/billing/subscriptions'){
   $user=Auth::requireApi();Auth::requirePermission('tenant.update');
   $body=Request::json();
   Response::json(['ok'=>true,'data'=>RazorpayService::createSubscription((string)($body['plan_code']??''),(string)($body['interval']??'monthly'),$user)],201);
  }
  if($method==='POST'&&$path==='/api/v1/tenant/billing/verify'){
   Auth::requireApi();Auth::requirePermission('tenant.update');
   $body=Request::json();
   Response::json(['ok'=>true,'data'=>RazorpayService::verifyCheckout((string)($body['razorpay_subscription_id']??''),(string)($body['razorpay_payment_id']??''),(string)($body['razorpay_signature']??''))]);
  }
  if($method==='POST'&&$path==='/api/v1/auth/login')$this->login();
  if($method==='GET'&&$path==='/api/v1/auth/me'){
   $user=Auth::requireApi();Response::json(['ok'=>true,'data'=>$user]);
  }
  if($method==='GET'&&$path==='/api/v1/auth/tenants'){
   $user=Auth::requireApi();Response::json(['ok'=>true,'data'=>['items'=>TenantService::membershipsForUser((int)$user['id'])]]);
  }
  if($method==='POST'&&$path==='/api/v1/auth/switch-tenant'){
   Auth::requireApi();$body=Request::json();$tenantId=(int)($body['tenant_id']??0);
   if($tenantId<=0)Response::json(['ok'=>false,'error'=>['code'=>'VALIDATION_ERROR','message'=>'tenant_id is required']],422);
   $token=Auth::switchApiTenant($tenantId);
   if(!$token)Response::json(['ok'=>false,'error'=>['code'=>'TENANT_ACCESS_DENIED','message'=>'You are not an active member of this tuition centre']],403);
   Response::json(['ok'=>true,'data'=>$token]);
  }
  if($method==='POST'&&$path==='/api/v1/auth/logout')$this->logout();

  if($path==='/api/v1/tenant'&&$method==='GET'){
   Auth::requireApi();Auth::requirePermission('tenant.read');
   Response::json(['ok'=>true,'data'=>TenantService::current()]);
  }
  if($path==='/api/v1/tenant'&&$method==='PUT'){
   Auth::requireApi();Auth::requirePermission('tenant.update');
   Response::json(['ok'=>true,'data'=>TenantService::updateCurrent(Request::json())]);
  }
  if($path==='/api/v1/tenant/subscription'&&$method==='GET'){
   Auth::requireApi();Auth::requirePermission('tenant.read');
   Response::json(['ok'=>true,'data'=>TenantService::currentSubscription()]);
  }
  if($path==='/api/v1/tenant/invitations'&&$method==='GET'){
   Auth::requireApi();Auth::requirePermission('members.read');
   Response::json(['ok'=>true,'data'=>['items'=>TenantOnboardingService::invitations()]]);
  }
  if($path==='/api/v1/tenant/invitations'&&$method==='POST'){
   Auth::requireApi();Auth::requirePermission('members.invite');
   $body=Request::json();
   Response::json(['ok'=>true,'data'=>TenantOnboardingService::invite((string)($body['email']??''),(string)($body['role']??'staff'))],201);
  }
  if($path==='/api/v1/tenant/invitations/accept'&&$method==='POST'){
   Auth::requireApi();$body=Request::json();
   Response::json(['ok'=>true,'data'=>TenantOnboardingService::accept((string)($body['token']??''))]);
  }
  if(preg_match('#^/api/v1/tenant/invitations/([0-9]+)/revoke$#',$path,$m)&&$method==='POST'){
   Auth::requireApi();Auth::requirePermission('members.invite');
   TenantOnboardingService::revoke((int)$m[1]);
   Response::json(['ok'=>true,'data'=>['revoked'=>true]]);
  }
  if($path==='/api/v1/tenant/members'&&$method==='GET'){
   Auth::requireApi();Auth::requirePermission('members.read');
   Response::json(['ok'=>true,'data'=>['items'=>TenantService::members()]]);
  }

  if(preg_match('#^/api/v1/tenant/app-settings/([a-zA-Z0-9_-]+)$#',$path,$settingsMatch)){
   $user=Auth::requireApi();
   $settingKey=$settingsMatch[1];
   if($method==='GET'){
    Auth::requirePermission('tenant.read');
    Response::json(['ok'=>true,'data'=>TenantService::appSetting($settingKey)]);
   }
   if($method==='PUT'){
    Auth::requirePermission('tenant.update');
    $body=Request::json();$value=$body['value']??null;
    if(!is_array($value))Response::json(['ok'=>false,'error'=>['code'=>'VALIDATION_ERROR','message'=>'value must be a JSON object or array']],422);
    Response::json(['ok'=>true,'data'=>TenantService::saveAppSetting($settingKey,$value,(int)$user['id'])]);
   }
  }

  // A single endpoint atomically records the fee, student payment dates and audit event.
  if($method==='POST'&&$path==='/api/v1/fees/collect'){
   Auth::requireApi();Auth::requirePermission('fees.create');
   Response::json(['ok'=>true,'data'=>TuitionService::collectFee(Request::json())],201);
  }
  if($method==='PUT'&&preg_match('#^/api/v1/fees/([0-9]+)/collect$#',$path,$feeCollectMatch)){
   Auth::requireApi();Auth::requirePermission('fees.update');
   Response::json(['ok'=>true,'data'=>TuitionService::collectFee(Request::json(),(int)$feeCollectMatch[1])]);
  }

  if($method==='GET'&&$path==='/api/v1/dashboard'){
   Auth::requireApi();Auth::requirePermission('dashboard.read');
   $month=(string)($_GET['month']??date('Y-m'));
   $filters=$_GET;
   $data=DashboardCache::remember(
    $month,$filters,static fn()=>TuitionService::dashboard($month,$filters)
   );
   Response::json(['ok'=>true,'data'=>$data]);
  }
  if($method==='GET'&&$path==='/api/v1/analytics'){
   Auth::requireApi();Auth::requirePermission('analytics.read');
   $month=(string)($_GET['month']??date('Y-m'));
   Response::json(['ok'=>true,'data'=>AnalyticsService::overview($month)]);
  }
  if($method==='GET'&&$path==='/api/v1/reminders'){
   Auth::requireApi();Auth::requirePermission('reminders.read');
   $month=(string)($_GET['month']??date('Y-m'));
   Response::json(['ok'=>true,'data'=>TuitionService::reminders($month)]);
  }
  if($method==='GET'&&$path==='/api/v1/reports/fees'){
   Auth::requireApi();Auth::requirePermission('reports.read');
   $month=(string)($_GET['month']??date('Y-m'));
   $filters=$_GET;
   $data=DashboardCache::remember(
    $month,$filters,static fn()=>TuitionService::dashboard($month,$filters)
   );
   Response::json(['ok'=>true,'data'=>$data]);
  }
  if($method==='GET'&&$path==='/api/v1/attendance/students'){
   Auth::requireApi();Auth::requirePermission('attendance.read');
   $batch=(int)($_GET['batch_id']??0);
   Response::json(['ok'=>true,'data'=>TuitionService::attendanceStudents($batch)]);
  }
  if($path==='/api/v1/attendance'&&$method==='GET'){
   Auth::requireApi();Auth::requirePermission('attendance.read');
   Response::json(['ok'=>true,'data'=>['items'=>TuitionService::all('attendance',$_GET)]]);
  }
  if(preg_match('#^/api/v1/attendance/([^/]+)$#',$path,$m)&&$method==='GET'){
   Auth::requireApi();Auth::requirePermission('attendance.read');
   $data=TuitionService::find('attendance',rawurldecode($m[1]));
   if(!$data)Response::json(['ok'=>false,'error'=>['code'=>'NOT_FOUND','message'=>'Attendance session not found']],404);
   Response::json(['ok'=>true,'data'=>$data]);
  }
  if($path==='/api/v1/attendance'&&$method==='POST'){
   Auth::requireApi();Auth::requirePermission('attendance.create');
   $data=Request::json();$id=TuitionService::save('attendance',$data);
   Response::json(['ok'=>true,'data'=>['id'=>$id]],201);
  }

  if(preg_match('#^/api/v1/attendance/([^/]+)$#',$path,$m)&&$method==='PUT'){
   Auth::requireApi();Auth::requirePermission('attendance.update');
   $data=Request::json();$id=TuitionService::save('attendance',$data,rawurldecode($m[1]));
   Response::json(['ok'=>true,'data'=>['id'=>$id]]);
  }
  if(preg_match('#^/api/v1/attendance/([^/]+)$#',$path,$m)&&$method==='DELETE'){
   Auth::requireApi();Auth::requirePermission('attendance.delete');
   TuitionService::delete('attendance',rawurldecode($m[1]));
   Response::json(['ok'=>true,'data'=>['deleted'=>true]]);
  }

  if(preg_match('#^/api/v1/([a-z-]+)(?:/([^/]+))?$#',$path,$m)){
   $key=$m[1];$id=$m[2]??null;
   $resources=array_keys(TuitionService::map());
   if(!in_array($key,$resources,true))Response::json(['ok'=>false,'error'=>['code'=>'UNKNOWN_RESOURCE','message'=>'Unknown API resource']],404);
   Auth::requireApi();
   if($method==='GET'&&$id===null){
    Auth::requirePermission($key.'.read');
    Response::json(['ok'=>true,'data'=>['items'=>TuitionService::all($key,$_GET)]]);
   }
   if($method==='GET'&&$id!==null){
    Auth::requirePermission($key.'.read');
    $record=TuitionService::find($key,$id);
    if(!$record)Response::json(['ok'=>false,'error'=>['code'=>'NOT_FOUND','message'=>'Record not found']],404);
    Response::json(['ok'=>true,'data'=>$record]);
   }
   if($method==='POST'&&$id===null){
    Auth::requirePermission($key.'.create');
    $newId=TuitionService::save($key,Request::json());
    Response::json(['ok'=>true,'data'=>['id'=>$newId]],201);
   }
   if($method==='PUT'&&$id!==null){
    Auth::requirePermission($key.'.update');
    $newId=TuitionService::save($key,Request::json(),$id);
    Response::json(['ok'=>true,'data'=>['id'=>$newId]]);
   }
   if($method==='DELETE'&&$id!==null){
    Auth::requirePermission($key.'.delete');
    TuitionService::delete($key,$id);
    Response::json(['ok'=>true,'data'=>['deleted'=>true]]);
   }
  }
  Response::json(['ok'=>false,'error'=>['code'=>'ROUTE_NOT_FOUND','message'=>'API route not found']],404);
 }

 private function login():never {
  $body=Request::json();
  $tenantId=isset($body['tenant_id'])?(int)$body['tenant_id']:null;
  if(!Auth::loginToken((string)($body['email']??''),(string)($body['password']??''),$tenantId)){
   Response::json(['ok'=>false,'error'=>['code'=>'INVALID_CREDENTIALS_OR_TENANT','message'=>'Invalid credentials or no active membership for the requested tuition centre']],401);
  }
  Response::json(['ok'=>true,'data'=>Auth::lastIssuedToken()]);
 }

 private function logout():never {
  Auth::requireApi();
  $token=Request::bearer();
  if($token)Database::connection()->prepare('DELETE FROM api_tokens WHERE token_hash=?')->execute([hash('sha256',$token)]);
  Response::json(['ok'=>true,'data'=>['logged_out'=>true]]);
 }

 private function databaseStatus():string {
  try{Database::connection()->query('SELECT 1');return 'connected';}
  catch(\Throwable){return 'not_configured';}
 }
}
