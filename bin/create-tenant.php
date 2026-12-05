<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit("Not found\n");}
require dirname(__DIR__).'/src/bootstrap.php';
use Ucc\Core\Database;

$options=getopt('', ['name:', 'slug:', 'owner-name:', 'owner-email:']);
$name=trim((string)($options['name']??''));
$slug=strtolower(trim((string)($options['slug']??'')));
$ownerName=trim((string)($options['owner-name']??''));
$ownerEmail=strtolower(trim((string)($options['owner-email']??'')));
if($name===''||!preg_match('/^[a-z0-9][a-z0-9-]{1,98}[a-z0-9]$/',$slug)||$ownerName===''||!filter_var($ownerEmail,FILTER_VALIDATE_EMAIL)){
 fwrite(STDERR,"Usage: php bin/create-tenant.php --name=\"Tuition Centre\" --slug=\"tuition-centre\" --owner-name=\"Owner\" --owner-email=\"owner@example.com\"\n");
 exit(2);
}
$db=Database::connection();
if(!$db->query("SHOW TABLES LIKE 'tenant_memberships'")->fetchColumn()){
 fwrite(STDERR,"Commercial tenant migration has not been applied. Run database/migrations/20261205_001_commercial_multitenancy.sql first.\n");exit(2);
}
$q=$db->prepare('SELECT id FROM users WHERE email=? LIMIT 1');$q->execute([$ownerEmail]);$ownerId=$q->fetchColumn();
$password=null;
if(!$ownerId){
 fwrite(STDOUT,"Create owner password (minimum 12 characters): ");
 if(function_exists('shell_exec'))@shell_exec('stty -echo');
 $password=trim((string)fgets(STDIN));
 if(function_exists('shell_exec'))@shell_exec('stty echo');
 fwrite(STDOUT,"\n");
 if(strlen($password)<12){fwrite(STDERR,"Use a password of at least 12 characters.\n");exit(2);}
}
try {
 $db->beginTransaction();
 $db->prepare('INSERT INTO tenants(name,slug,contact_name,contact_email,timezone,currency,status) VALUES(?,?,?,?, "Asia/Kolkata","INR","active")')
  ->execute([$name,$slug,$ownerName,$ownerEmail]);
 $tenantId=(int)$db->lastInsertId();
 if(!$ownerId){
  $hash=password_hash((string)$password,PASSWORD_DEFAULT);
  $db->prepare('INSERT INTO users(name,email,password_hash,role,is_active) VALUES(?,?,?,"admin",1)')
   ->execute([$ownerName,$ownerEmail,$hash]);
  $ownerId=(int)$db->lastInsertId();
 }
 $q=$db->prepare('SELECT COUNT(*) FROM tenant_memberships WHERE user_id=? AND status="active"');$q->execute([(int)$ownerId]);
 $isDefault=(int)$q->fetchColumn()===0?1:0;
 $db->prepare("INSERT INTO tenant_memberships(tenant_id,user_id,role,status,is_default,joined_at) VALUES(?,?,'owner','active',?,UTC_TIMESTAMP())")
  ->execute([$tenantId,(int)$ownerId,$isDefault]);
 $db->prepare("INSERT INTO tenant_subscriptions(tenant_id,plan_code,status,billing_interval,starts_at) VALUES(?,'pilot','trial','custom',UTC_TIMESTAMP())")
  ->execute([$tenantId]);
 $db->commit();
 fwrite(STDOUT,"Tuition centre created successfully.\nTenant ID: {$tenantId}\nSlug: {$slug}\nOwner: {$ownerEmail}\n");
 fwrite(STDOUT,"The owner can sign in with this account and select the tuition centre.\n");
} catch(Throwable $e) {
 if($db->inTransaction())$db->rollBack();
 error_log((string)$e);fwrite(STDERR,"Could not create tuition centre. Check slug uniqueness and server logs.\n");exit(1);
}
