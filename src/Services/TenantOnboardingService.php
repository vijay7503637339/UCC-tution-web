<?php
declare(strict_types=1);
namespace Ucc\Services;

use RuntimeException;
use Ucc\Core\Database;
use Ucc\Core\TenantContext;

final class TenantOnboardingService {
 public static function registerOwner(
  string $ownerName,
  string $tenantName,
  string $mobileNumber,
  string $email,
  string $password
 ):array {
  $ownerName=trim($ownerName);
  $tenantName=trim($tenantName);
  $mobileNumber=preg_replace('/[^0-9+]/','',trim($mobileNumber))??'';
  $email=strtolower(trim($email));
  if($ownerName===''||mb_strlen($ownerName)>120)throw new RuntimeException('A valid owner name is required');
  if($tenantName===''||mb_strlen($tenantName)>160)throw new RuntimeException('A valid tuition centre name is required');
  $digits=preg_replace('/\\D/','',$mobileNumber)??'';
  if(strlen($digits)<10||strlen($digits)>15)throw new RuntimeException('A valid mobile number is required');
  if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('A valid email address is required');
  if(strlen($password)<8)throw new RuntimeException('Password must contain at least 8 characters');
  $db=Database::connection();
  $exists=$db->prepare('SELECT id FROM users WHERE email=? LIMIT 1');$exists->execute([$email]);
  if($exists->fetchColumn()!==false)throw new RuntimeException('An account already exists for this email. Sign in instead.');
  $slugBase=strtolower(trim(preg_replace('/[^a-z0-9]+/i','-',$tenantName)??'tuition-centre','-'));
  $slug=substr($slugBase,0,78).'-'.bin2hex(random_bytes(4));
  $db->beginTransaction();
  try {
   $db->prepare("INSERT INTO users(name,phone,email,password_hash,role,is_active) VALUES(?,?,?,?,'admin',1)")
      ->execute([$ownerName,$mobileNumber,$email,password_hash($password,PASSWORD_DEFAULT)]);
   $userId=(int)$db->lastInsertId();
   $db->prepare("INSERT INTO tenants(name,slug,contact_name,contact_email,contact_phone,timezone,currency,status) VALUES(?,?,?,?,?, 'Asia/Kolkata','INR','active')")
      ->execute([$tenantName,$slug,$ownerName,$email,$mobileNumber]);
   $tenantId=(int)$db->lastInsertId();
   $db->prepare("INSERT INTO tenant_memberships(tenant_id,user_id,role,status,is_default,joined_at) VALUES(?,?,'owner','active',1,UTC_TIMESTAMP())")
      ->execute([$tenantId,$userId]);
   $db->prepare("INSERT INTO tenant_subscriptions(tenant_id,plan_code,status,billing_interval,starts_at,trial_ends_at) VALUES(?,'pilot','trial','custom',UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY))")
      ->execute([$tenantId]);
   $db->commit();
   return ['user_id'=>$userId,'tenant_id'=>$tenantId,'tenant_name'=>$tenantName,'trial_days'=>30];
  } catch(\\Throwable $e) {
   if($db->inTransaction())$db->rollBack();
   throw $e;
  }
 }
 public static function invite(string $email,string $role):array {
  $email=strtolower(trim($email));
  if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('A valid staff email is required');
  $roles=['admin','manager','teacher','accountant','staff'];
  if(!in_array($role,$roles,true))throw new RuntimeException('Invalid staff role');
  self::assertStaffCapacity();
  $db=Database::connection();
  $q=$db->prepare("SELECT id FROM users WHERE email=? AND is_active=1 LIMIT 1");$q->execute([$email]);$userId=$q->fetchColumn();
  if($userId!==false){
   $q=$db->prepare("SELECT id,status FROM tenant_memberships WHERE tenant_id=? AND user_id=? LIMIT 1");
   $q->execute([TenantContext::id(),(int)$userId]);$existing=$q->fetch(\PDO::FETCH_ASSOC);
   if($existing&&$existing['status']==='active')throw new RuntimeException('This user is already a member of this tuition centre');
  }
  $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
  $expires=gmdate('Y-m-d H:i:s',time()+604800);
  $db->prepare("UPDATE tenant_invitations SET status='revoked' WHERE tenant_id=? AND email=? AND status='pending'")
     ->execute([TenantContext::id(),$email]);
  $db->prepare("INSERT INTO tenant_invitations(tenant_id,email,role,token_hash,invited_by,expires_at) VALUES(?,?,?,?,?,?)")
     ->execute([TenantContext::id(),$email,$role,$hash,TenantContext::userId(),$expires]);
  return ['email'=>$email,'role'=>$role,'expires_at'=>$expires,'invitation_token'=>$token];
 }

 public static function accept(string $token):array {
  if(strlen($token)!==64||!ctype_xdigit($token))throw new RuntimeException('Invalid invitation token');
  $user=\Ucc\Core\Auth::apiUser();
  if(!$user)throw new RuntimeException('Sign in before accepting an invitation');
  $db=Database::connection();$db->beginTransaction();
  try{
   $q=$db->prepare("SELECT * FROM tenant_invitations WHERE token_hash=? AND status='pending' AND expires_at>UTC_TIMESTAMP() FOR UPDATE");
   $q->execute([hash('sha256',$token)]);$invite=$q->fetch(\PDO::FETCH_ASSOC);
   if(!$invite)throw new RuntimeException('Invitation is invalid, expired or already used');
   if(strtolower((string)$user['email'])!==strtolower((string)$invite['email']))throw new RuntimeException('Sign in with the email address that received this invitation');
   $tenantId=(int)$invite['tenant_id'];$userId=(int)$user['id'];
   self::assertStaffCapacity($tenantId);
   $db->prepare("INSERT INTO tenant_memberships(tenant_id,user_id,role,status,is_default,invited_by,joined_at) VALUES(?,?,?,'active',0,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE role=VALUES(role),status='active',invited_by=VALUES(invited_by),joined_at=UTC_TIMESTAMP()")
      ->execute([$tenantId,$userId,$invite['role'],(int)$invite['invited_by']]);
   $db->prepare("UPDATE tenant_invitations SET status='accepted',accepted_at=UTC_TIMESTAMP() WHERE id=?")->execute([(int)$invite['id']]);
   $db->commit();
   return ['tenant_id'=>$tenantId,'role'=>$invite['role'],'joined'=>true];
  }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }

 public static function acceptRegistration(string $token,string $name,string $password):array {
  if(strlen($token)!==64||!ctype_xdigit($token))throw new RuntimeException('Invalid invitation token');
  $name=trim($name);
  if($name==='')throw new RuntimeException('Your name is required');
  if(strlen($password)<12)throw new RuntimeException('Password must contain at least 12 characters');
  $db=Database::connection();$db->beginTransaction();
  try{
   $q=$db->prepare("SELECT * FROM tenant_invitations WHERE token_hash=? AND status='pending' AND expires_at>UTC_TIMESTAMP() FOR UPDATE");
   $q->execute([hash('sha256',$token)]);$invite=$q->fetch(\PDO::FETCH_ASSOC);
   if(!$invite)throw new RuntimeException('Invitation is invalid, expired or already used');
   $q=$db->prepare('SELECT id FROM users WHERE email=? LIMIT 1');$q->execute([strtolower((string)$invite['email'])]);
   if($q->fetchColumn()!==false)throw new RuntimeException('An account already exists for this email. Sign in and accept the invitation instead.');
   self::assertStaffCapacity((int)$invite['tenant_id']);
   $db->prepare('INSERT INTO users(name,email,password_hash,role,is_active) VALUES(?,?,?,\'admin\',1)')
      ->execute([$name,strtolower((string)$invite['email']),password_hash($password,PASSWORD_DEFAULT)]);
   $userId=(int)$db->lastInsertId();
   $db->prepare("INSERT INTO tenant_memberships(tenant_id,user_id,role,status,is_default,invited_by,joined_at) VALUES(?,?,?,'active',1,?,UTC_TIMESTAMP())")
      ->execute([(int)$invite['tenant_id'],$userId,$invite['role'],(int)$invite['invited_by']]);
   $db->prepare("UPDATE tenant_invitations SET status='accepted',accepted_at=UTC_TIMESTAMP() WHERE id=?")->execute([(int)$invite['id']]);
   $db->commit();
   return ['user_id'=>$userId,'tenant_id'=>(int)$invite['tenant_id'],'role'=>$invite['role'],'joined'=>true];
  }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }

 public static function invitations():array {
  $q=Database::connection()->prepare("SELECT id,email,role,status,expires_at,accepted_at,created_at FROM tenant_invitations WHERE tenant_id=? ORDER BY id DESC LIMIT 200");
  $q->execute([TenantContext::id()]);return $q->fetchAll(\PDO::FETCH_ASSOC);
 }

 public static function revoke(int $id):void {
  Database::connection()->prepare("UPDATE tenant_invitations SET status='revoked' WHERE tenant_id=? AND id=? AND status='pending'")
   ->execute([TenantContext::id(),$id]);
 }

 private static function assertStaffCapacity(?int $tenantId=null):void {
  $tenantId??=TenantContext::id();
  PlanLimitService::assertCanManageRecords($tenantId);
  $q=Database::connection()->prepare("SELECT p.max_staff,s.status,s.current_period_ends_at,s.trial_ends_at,s.grace_ends_at FROM tenant_subscriptions s JOIN tenant_plans p ON p.plan_code=s.plan_code WHERE s.tenant_id=? LIMIT 1");
  $q->execute([$tenantId]);$sub=$q->fetch(\PDO::FETCH_ASSOC);
  if(!$sub)throw new RuntimeException('This tuition centre has no subscription plan configured.');
  PlanLimitService::assertSubscriptionCanProvision($sub);
  if($sub['max_staff']!==null){
   $c=Database::connection()->prepare("SELECT COUNT(*) FROM tenant_memberships WHERE tenant_id=? AND status='active' AND role<>'owner'");
   $c->execute([$tenantId]);
   if((int)$c->fetchColumn()>=(int)$sub['max_staff'])throw new RuntimeException('Your current plan staff limit has been reached.');
  }
 }
}
