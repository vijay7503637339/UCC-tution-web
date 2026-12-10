<?php
declare(strict_types=1);
namespace Ucc\Core;

use PDO;

final class PlatformAdminAuth {
 private const TOKEN_TTL_SECONDS=28800;

 private const ROLE_PERMISSIONS=[
  'super_admin'=>['*'],
  'finance_admin'=>[
   'dashboard.read','tenants.read','users.read','plans.read',
   'subscriptions.read','subscriptions.update','payments.read','audit.read'
  ],
  'operations_admin'=>[
   'dashboard.read','tenants.read','tenants.update','users.read','users.update',
   'plans.read','subscriptions.read','subscriptions.update','audit.read'
  ],
  'support_admin'=>[
   'dashboard.read','tenants.read','users.read','subscriptions.read','plans.read','audit.read'
  ],
  'viewer'=>[
   'dashboard.read','tenants.read','users.read','plans.read','subscriptions.read','payments.read','audit.read'
  ]
 ];

 public static function login(string $email,string $password):never {
  $email=strtolower(trim($email));
  if(!filter_var($email,FILTER_VALIDATE_EMAIL)||$password===''){
   Response::json(['ok'=>false,'error'=>['code'=>'INVALID_CREDENTIALS','message'=>'Invalid email or password.']],401);
  }

  $db=Database::connection();
  $ip=substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);
  $emailAttempts=$db->prepare(
   'SELECT COUNT(*) FROM platform_admin_login_attempts
    WHERE email=? AND ip_address=? AND succeeded=0
      AND attempted_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)'
  );
  $emailAttempts->execute([$email,$ip]);
  $ipAttempts=$db->prepare(
   'SELECT COUNT(*) FROM platform_admin_login_attempts
    WHERE ip_address=? AND succeeded=0
      AND attempted_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)'
  );
  $ipAttempts->execute([$ip]);
  if((int)$emailAttempts->fetchColumn()>=8||(int)$ipAttempts->fetchColumn()>=30){
   Response::json(['ok'=>false,'error'=>['code'=>'LOGIN_RATE_LIMITED','message'=>'Too many failed sign-in attempts. Try again after 15 minutes.']],429);
  }

  $q=$db->prepare('SELECT id,name,email,password_hash,role,permissions,is_active FROM platform_admins WHERE email=? LIMIT 1');
  $q->execute([$email]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  $valid=$row && (int)$row['is_active']===1 && password_verify($password,(string)$row['password_hash']);
  $db->prepare('INSERT INTO platform_admin_login_attempts(email,ip_address,succeeded) VALUES(?,?,?)')
     ->execute([$email,$ip,$valid?1:0]);
  if(!$valid){
   Response::json(['ok'=>false,'error'=>['code'=>'INVALID_CREDENTIALS','message'=>'Invalid email or password.']],401);
  }

  $token=bin2hex(random_bytes(32));
  $expires=gmdate('Y-m-d H:i:s',time()+self::TOKEN_TTL_SECONDS);
  $db->prepare(
   'INSERT INTO platform_admin_tokens(admin_id,token_hash,expires_at,ip_address,user_agent)
    VALUES(?,?,?,?,?)'
  )->execute([
   (int)$row['id'],hash('sha256',$token),$expires,$ip,
   substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)
  ]);
  $db->prepare('UPDATE platform_admins SET last_login_at=UTC_TIMESTAMP() WHERE id=?')->execute([(int)$row['id']]);
  $db->prepare(
   "INSERT INTO platform_admin_audit_logs(admin_id,action,entity_type,entity_id,summary,ip_address,user_agent)
    VALUES(?,'auth.login','platform_admin',?,'Platform administrator signed in',?,?)"
  )->execute([
   (int)$row['id'],(string)$row['id'],$ip,
   substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)
  ]);

  Response::json([
   'ok'=>true,
   'data'=>[
    'token'=>$token,
    'token_type'=>'Bearer',
    'expires_at'=>$expires,
    'admin'=>[
     'id'=>(int)$row['id'],'name'=>$row['name'],'email'=>$row['email'],
     'role'=>$row['role'],'permissions'=>self::decodePermissions($row['permissions']??null)
    ]
   ]
  ]);
 }

 public static function requireApi():array {
  $token=Request::bearer();
  if(!$token){
   Response::json(['ok'=>false,'error'=>['code'=>'UNAUTHENTICATED','message'=>'A platform administrator bearer token is required.']],401);
  }
  $hash=hash('sha256',$token);
  $q=Database::connection()->prepare(
   'SELECT a.id,a.name,a.email,a.role,a.permissions,a.is_active,t.id AS token_id
    FROM platform_admin_tokens t
    JOIN platform_admins a ON a.id=t.admin_id
    WHERE t.token_hash=? AND t.expires_at>UTC_TIMESTAMP() AND a.is_active=1
    LIMIT 1'
  );
  $q->execute([$hash]);
  $admin=$q->fetch(PDO::FETCH_ASSOC);
  if(!$admin){
   Response::json(['ok'=>false,'error'=>['code'=>'UNAUTHENTICATED','message'=>'Platform administrator session is invalid or expired.']],401);
  }
  Database::connection()->prepare('UPDATE platform_admin_tokens SET last_used_at=UTC_TIMESTAMP() WHERE id=?')
   ->execute([(int)$admin['token_id']]);
  $admin['id']=(int)$admin['id'];
  $admin['permissions']=self::decodePermissions($admin['permissions']??null);
  return $admin;
 }

 public static function requirePermission(string $permission,array $admin):void {
  $grants=is_array($admin['permissions']??null)
   ?$admin['permissions']
   :(self::ROLE_PERMISSIONS[(string)($admin['role']??'')]??[]);
  foreach($grants as $grant){
   $grant=trim((string)$grant);
   if($grant==='*'||$grant===$permission)return;
   if(str_ends_with($grant,'.*')&&str_starts_with($permission,substr($grant,0,-1)))return;
  }
  Response::json([
   'ok'=>false,
   'error'=>[
    'code'=>'FORBIDDEN',
    'message'=>'Your platform administrator role cannot perform this action.',
    'permission'=>$permission
   ]
  ],403);
 }

 public static function me(array $admin):array {
  return [
   'id'=>(int)$admin['id'],'name'=>$admin['name'],'email'=>$admin['email'],
   'role'=>$admin['role'],'permissions'=>$admin['permissions']??null
  ];
 }

 public static function logout(array $admin):never {
  $token=Request::bearer();
  if($token){
   Database::connection()->prepare('DELETE FROM platform_admin_tokens WHERE token_hash=?')
    ->execute([hash('sha256',$token)]);
  }
  $ip=substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);
  Database::connection()->prepare(
   "INSERT INTO platform_admin_audit_logs(admin_id,action,entity_type,entity_id,summary,ip_address,user_agent)
    VALUES(?,'auth.logout','platform_admin',?,'Platform administrator signed out',?,?)"
  )->execute([
   (int)$admin['id'],(string)$admin['id'],$ip,
   substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)
  ]);
  Response::json(['ok'=>true,'data'=>['logged_out'=>true]]);
 }

 private static function decodePermissions(mixed $value):?array {
  if(is_array($value))return array_values(array_filter(array_map('strval',$value),static fn($v)=>$v!==''));
  if(is_string($value)&&$value!==''){
   $decoded=json_decode($value,true);
   if(is_array($decoded))return array_values(array_filter(array_map('strval',$decoded),static fn($v)=>$v!==''));
  }
  return null;
 }
}
