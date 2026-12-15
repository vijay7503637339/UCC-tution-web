<?php
declare(strict_types=1);
namespace Ucc\Core;

use PDO;
use Ucc\Services\TenantService;

final class Auth {
 private static ?array $issuedToken=null;

 public static function bootSession():void {
  if(session_status()===PHP_SESSION_ACTIVE)return;
  ini_set('session.use_strict_mode','1');
  $secure=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off');
  session_name('ucc_web_session');
  session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
  session_start();
 }

 public static function user():?array {
  return isset($_SESSION['user'])&&is_array($_SESSION['user'])?$_SESSION['user']:null;
 }

 private static function membershipForUser(int $userId,?int $tenantId=null):?array {
  $sql="SELECT m.id AS membership_id,m.tenant_id,m.user_id,m.role,m.permissions,m.is_default,
    t.name AS tenant_name,t.slug AS tenant_slug,t.timezone,t.currency,t.status AS tenant_status
    FROM tenant_memberships m JOIN tenants t ON t.id=m.tenant_id
    WHERE m.user_id=? AND m.status='active' AND t.status='active'";
  $params=[$userId];
  if($tenantId!==null){$sql.=' AND m.tenant_id=?';$params[]=$tenantId;}
  $sql.=' ORDER BY m.is_default DESC,m.id ASC LIMIT 1';
  $q=Database::connection()->prepare($sql);$q->execute($params);$m=$q->fetch(PDO::FETCH_ASSOC);
  if(!$m)return null;
  if(is_string($m['permissions']??null))$m['permissions']=json_decode($m['permissions'],true);
  return $m;
 }

 private static function activateMembership(array $user,array $membership):array {
  $permissions=is_array($membership['permissions']??null)?$membership['permissions']:null;
  TenantContext::set((int)$membership['tenant_id'],(int)$user['id'],(string)$membership['role'],(int)$membership['membership_id'],$permissions);
  $user['tenant_id']=(int)$membership['tenant_id'];
  $user['membership_id']=(int)$membership['membership_id'];
  $user['membership_role']=(string)$membership['role'];
  // Expose the effective membership overrides to PHP API clients. The
  // TenantAuthorizer remains authoritative for every protected endpoint.
  $user['permissions']=$permissions;
  $user['tenant']=[
   'id'=>(int)$membership['tenant_id'],'name'=>$membership['tenant_name'],
   'slug'=>$membership['tenant_slug'],'timezone'=>$membership['timezone'],
   'currency'=>$membership['currency']
  ];
  return $user;
 }

 public static function requireWeb():array {
  $u=self::user();
  if(!$u)Response::redirect('/login');
  $membershipId=(int)($u['membership_id']??0);
  if($membershipId<=0){self::logout();Response::redirect('/login');}
  $q=Database::connection()->prepare(
   "SELECT m.id AS membership_id,m.tenant_id,m.user_id,m.role,m.permissions,m.is_default,
    t.name AS tenant_name,t.slug AS tenant_slug,t.timezone,t.currency,t.status AS tenant_status
    FROM tenant_memberships m JOIN tenants t ON t.id=m.tenant_id
    WHERE m.id=? AND m.user_id=? AND m.status='active' AND t.status='active' LIMIT 1"
  );
  $q->execute([$membershipId,(int)$u['id']]);$membership=$q->fetch(PDO::FETCH_ASSOC);
  if(!$membership){self::logout();Response::redirect('/login');}
  if(is_string($membership['permissions']??null))$membership['permissions']=json_decode($membership['permissions'],true);
  return self::activateMembership($u,$membership);
 }

 public static function login(string $email,string $password,?int $tenantId=null):bool {
  $q=Database::connection()->prepare('SELECT id,name,email,password_hash,role FROM users WHERE email=? AND is_active=1 LIMIT 1');
  $q->execute([strtolower(trim($email))]);$u=$q->fetch(PDO::FETCH_ASSOC);
  if(!$u||!password_verify($password,$u['password_hash']))return false;
  $membership=self::membershipForUser((int)$u['id'],$tenantId);
  if(!$membership)return false;
  session_regenerate_id(true);unset($u['password_hash']);
  $u=self::activateMembership($u,$membership);
  $_SESSION['user']=$u;
  return true;
 }

 public static function loginToken(string $email,string $password,?int $tenantId=null):bool {
  $q=Database::connection()->prepare('SELECT id,name,email,password_hash,role FROM users WHERE email=? AND is_active=1 LIMIT 1');
  $q->execute([strtolower(trim($email))]);$u=$q->fetch(PDO::FETCH_ASSOC);
  if(!$u||!password_verify($password,$u['password_hash']))return false;
  $membership=self::membershipForUser((int)$u['id'],$tenantId);
  if(!$membership)return false;
  unset($u['password_hash']);
  $u=self::activateMembership($u,$membership);
  self::issueToken($u,$membership);
  return true;
 }

 private static function issueToken(array $user,array $membership):void {
  $token=bin2hex(random_bytes(32));$expires=gmdate('Y-m-d H:i:s',time()+604800);
  Database::connection()->prepare(
   'INSERT INTO api_tokens(user_id,tenant_id,membership_id,token_hash,expires_at) VALUES(?,?,?,?,?)'
  )->execute([(int)$user['id'],(int)$membership['tenant_id'],(int)$membership['membership_id'],hash('sha256',$token),$expires]);
  self::$issuedToken=[
   'token'=>$token,'token_type'=>'Bearer','expires_at'=>$expires,
   'user'=>['id'=>(int)$user['id'],'name'=>$user['name'],'email'=>$user['email']],
   'tenant'=>$user['tenant'],
   'membership'=>[
    'id'=>(int)$membership['membership_id'],
    'role'=>$membership['role'],
    'permissions'=>$membership['permissions']??null
   ]
  ];
 }

 public static function lastIssuedToken():?array{return self::$issuedToken;}

 public static function switchApiTenant(int $tenantId):?array {
  $user=self::apiUser();if(!$user)return null;
  $membership=self::membershipForUser((int)$user['id'],$tenantId);
  if(!$membership)return null;
  $selectedUser=self::activateMembership($user,$membership);
  self::issueToken($selectedUser,$membership);
  $old=Request::bearer();
  if($old)Database::connection()->prepare('DELETE FROM api_tokens WHERE token_hash=?')->execute([hash('sha256',$old)]);
  return self::$issuedToken;
 }

 public static function tenantsForCurrentApiUser():array {
  $user=self::apiUser();if(!$user)return [];
  return TenantService::membershipsForUser((int)$user['id']);
 }

 public static function logout():void {
  TenantContext::reset();
  $_SESSION=[];
  if(ini_get('session.use_cookies')){
   $p=session_get_cookie_params();
   setcookie(session_name(),'',['expires'=>time()-42000,'path'=>$p['path'],'domain'=>$p['domain'],'secure'=>$p['secure'],'httponly'=>$p['httponly'],'samesite'=>'Lax']);
  }
  session_destroy();
 }

 public static function apiUser():?array {
  $token=Request::bearer();if(!$token)return null;
  $hash=hash('sha256',$token);
  $q=Database::connection()->prepare(
   "SELECT u.id,u.name,u.email,u.role,t.id AS tenant_id,t.name AS tenant_name,t.slug AS tenant_slug,
    t.timezone,t.currency,m.id AS membership_id,m.role AS membership_role,m.permissions
    FROM api_tokens tok
    JOIN users u ON u.id=tok.user_id
    JOIN tenant_memberships m ON m.id=tok.membership_id AND m.user_id=u.id AND m.tenant_id=tok.tenant_id
    JOIN tenants t ON t.id=tok.tenant_id
    WHERE tok.token_hash=? AND tok.expires_at>UTC_TIMESTAMP() AND u.is_active=1
      AND m.status='active' AND t.status='active' LIMIT 1"
  );
  $q->execute([$hash]);$u=$q->fetch(PDO::FETCH_ASSOC);
  if(!$u){TenantContext::reset();return null;}
  if(is_string($u['permissions']??null))$u['permissions']=json_decode($u['permissions'],true);
  $membership=[
   'membership_id'=>(int)$u['membership_id'],'tenant_id'=>(int)$u['tenant_id'],
   'role'=>(string)$u['membership_role'],'permissions'=>$u['permissions']??null,
   'tenant_name'=>$u['tenant_name'],'tenant_slug'=>$u['tenant_slug'],
   'timezone'=>$u['timezone'],'currency'=>$u['currency']
  ];
  $u=self::activateMembership($u,$membership);
  Database::connection()->prepare('UPDATE api_tokens SET last_used_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$hash]);
  return $u;
 }

 public static function requireApi():array {
  $u=self::apiUser();
  if(!$u)Response::json(['ok'=>false,'error'=>['code'=>'UNAUTHENTICATED','message'=>'A valid bearer token and active tuition-centre membership are required']],401);
  return $u;
 }

 public static function requirePermission(string $permission):void {
  if(!TenantAuthorizer::allows($permission)){
   Response::json(['ok'=>false,'error'=>['code'=>'FORBIDDEN','message'=>'Your role does not have permission for this action','permission'=>$permission]],403);
  }
 }
}
