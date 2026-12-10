<?php
declare(strict_types=1);
namespace Ucc\Controllers;

use Ucc\Core\PlatformAdminAuth;
use Ucc\Core\Request;
use Ucc\Core\Response;
use Ucc\Services\PlatformAdminService;

final class PlatformAdminController {
 public function handle(string $method,string $path):never {
  if($path==='/api/v1/platform-admin/auth/login'&&$method==='POST'){
   $body=Request::json();
   PlatformAdminAuth::login((string)($body['email']??''),(string)($body['password']??''));
  }
  if($path==='/api/v1/platform-admin/auth/logout'&&$method==='POST'){
   $admin=PlatformAdminAuth::requireApi();
   PlatformAdminAuth::logout($admin);
  }
  $admin=PlatformAdminAuth::requireApi();
  if($path==='/api/v1/platform-admin/auth/me'&&$method==='GET'){
   Response::json(['ok'=>true,'data'=>PlatformAdminAuth::me($admin)]);
  }
  if($path==='/api/v1/platform-admin/dashboard'&&$method==='GET'){
   PlatformAdminAuth::requirePermission('dashboard.read',$admin);
   Response::json(['ok'=>true,'data'=>PlatformAdminService::dashboard()]);
  }

  if($path==='/api/v1/platform-admin/tenants'&&$method==='GET'){
   PlatformAdminAuth::requirePermission('tenants.read',$admin);
   Response::json(['ok'=>true,'data'=>PlatformAdminService::tenants($_GET)]);
  }
  if(preg_match('#^/api/v1/platform-admin/tenants/([0-9]+)$#',$path,$m)){
   $tenantId=(int)$m[1];
   if($method==='GET'){
    PlatformAdminAuth::requirePermission('tenants.read',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::tenantDetail($tenantId)]);
   }
   if($method==='PUT'||$method==='PATCH'){
    PlatformAdminAuth::requirePermission('tenants.update',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::updateTenant($tenantId,Request::json(),$admin)]);
   }
  }

  if($path==='/api/v1/platform-admin/users'&&$method==='GET'){
   PlatformAdminAuth::requirePermission('users.read',$admin);
   Response::json(['ok'=>true,'data'=>PlatformAdminService::users($_GET)]);
  }
  if(preg_match('#^/api/v1/platform-admin/users/([0-9]+)$#',$path,$m)){
   $userId=(int)$m[1];
   if($method==='GET'){
    PlatformAdminAuth::requirePermission('users.read',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::userDetail($userId)]);
   }
   if($method==='PUT'||$method==='PATCH'){
    PlatformAdminAuth::requirePermission('users.update',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::updateUser($userId,Request::json(),$admin)]);
   }
  }
  if(preg_match('#^/api/v1/platform-admin/users/([0-9]+)/memberships/([0-9]+)$#',$path,$m)&&($method==='PUT'||$method==='PATCH')){
   PlatformAdminAuth::requirePermission('users.update',$admin);
   Response::json(['ok'=>true,'data'=>PlatformAdminService::updateMembership((int)$m[1],(int)$m[2],Request::json(),$admin)]);
  }

  if($path==='/api/v1/platform-admin/plans'&&$method==='GET'){
   PlatformAdminAuth::requirePermission('plans.read',$admin);
   Response::json(['ok'=>true,'data'=>['items'=>PlatformAdminService::plans($_GET)]]);
  }
  if($path==='/api/v1/platform-admin/plans'&&$method==='POST'){
   PlatformAdminAuth::requirePermission('plans.manage',$admin);
   Response::json(['ok'=>true,'data'=>PlatformAdminService::createPlan(Request::json(),$admin)],201);
  }
  if(preg_match('#^/api/v1/platform-admin/plans/([a-z0-9_-]+)$#',$path,$m)){
   $planCode=$m[1];
   if($method==='GET'){
    PlatformAdminAuth::requirePermission('plans.read',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::planDetail($planCode)]);
   }
   if($method==='PUT'||$method==='PATCH'){
    PlatformAdminAuth::requirePermission('plans.manage',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::updatePlan($planCode,Request::json(),$admin)]);
   }
   if($method==='DELETE'){
    PlatformAdminAuth::requirePermission('plans.manage',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::deletePlan($planCode,$admin)]);
   }
  }

  if($path==='/api/v1/platform-admin/subscriptions'&&$method==='GET'){
   PlatformAdminAuth::requirePermission('subscriptions.read',$admin);
   Response::json(['ok'=>true,'data'=>PlatformAdminService::subscriptions($_GET)]);
  }
  if(preg_match('#^/api/v1/platform-admin/subscriptions/([0-9]+)$#',$path,$m)){
   $tenantId=(int)$m[1];
   if($method==='GET'){
    PlatformAdminAuth::requirePermission('subscriptions.read',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::subscriptionDetail($tenantId)]);
   }
   if($method==='PUT'||$method==='PATCH'){
    PlatformAdminAuth::requirePermission('subscriptions.update',$admin);
    Response::json(['ok'=>true,'data'=>PlatformAdminService::updateSubscription($tenantId,Request::json(),$admin)]);
   }
  }

  if($path==='/api/v1/platform-admin/audit-logs'&&$method==='GET'){
   PlatformAdminAuth::requirePermission('audit.read',$admin);
   Response::json(['ok'=>true,'data'=>PlatformAdminService::auditLogs($_GET)]);
  }
  Response::json(['ok'=>false,'error'=>['code'=>'ROUTE_NOT_FOUND','message'=>'Platform admin API route not found.']],404);
 }
}
