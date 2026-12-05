<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit("Not found\n");}
require dirname(__DIR__).'/src/bootstrap.php';
use Ucc\Core\Database;

$options=getopt('', ['name:', 'email:']);
$name=trim((string)($options['name']??''));
$email=strtolower(trim((string)($options['email']??'')));
if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)){
 fwrite(STDERR,"Usage: php bin/create-admin.php --name=\"Admin Name\" --email=\"admin@example.com\"\n");
 exit(2);
}
fwrite(STDOUT,"New admin password: ");
if(function_exists('shell_exec'))@shell_exec('stty -echo');
$password=trim((string)fgets(STDIN));
if(function_exists('shell_exec'))@shell_exec('stty echo');
fwrite(STDOUT,"\n");
if(strlen($password)<12){fwrite(STDERR,"Use a password of at least 12 characters.\n");exit(2);}

$db=Database::connection();
$tenant=$db->query("SELECT id FROM tenants WHERE id=1 AND status='active' LIMIT 1")->fetchColumn();
if(!$tenant){fwrite(STDERR,"Default tenant is missing. Run database/migrations/20261205_001_commercial_multitenancy.sql first.\n");exit(2);}
try {
 $db->beginTransaction();
 $q=$db->prepare('SELECT id FROM users WHERE email=? LIMIT 1');$q->execute([$email]);$userId=$q->fetchColumn();
 $hash=password_hash($password,PASSWORD_DEFAULT);
 if($userId){
  $db->prepare('UPDATE users SET name=?,password_hash=?,role="admin",is_active=1 WHERE id=?')->execute([$name,$hash,$userId]);
  fwrite(STDOUT,"Admin account updated.\n");
 }else{
  $db->prepare('INSERT INTO users(name,email,password_hash,role,is_active) VALUES(?,?,?,"admin",1)')->execute([$name,$email,$hash]);
  $userId=(int)$db->lastInsertId();
  fwrite(STDOUT,"Admin account created.\n");
 }
 $db->prepare(
  "INSERT INTO tenant_memberships(tenant_id,user_id,role,status,is_default,joined_at)
   VALUES(1,?,'owner','active',1,UTC_TIMESTAMP())
   ON DUPLICATE KEY UPDATE role='owner',status='active',is_default=1"
 )->execute([(int)$userId]);
 $db->commit();
 fwrite(STDOUT,"Owner membership linked to the default Unique Coaching Classes tenant.\n");
 fwrite(STDOUT,"Sign in at /login. Keep this password private.\n");
} catch(Throwable $e) {
 if($db->inTransaction())$db->rollBack();
 error_log((string)$e);
 fwrite(STDERR,"Could not create admin. Check database migration and server logs.\n");
 exit(1);
}
