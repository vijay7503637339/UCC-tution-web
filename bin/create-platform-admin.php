<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){
 http_response_code(404);
 exit("Not found\n");
}
require dirname(__DIR__).'/src/bootstrap.php';

use Ucc\Core\Database;

$options=getopt('', ['name:', 'email:', 'role::']);
$name=trim((string)($options['name']??''));
$email=strtolower(trim((string)($options['email']??'')));
$role=trim((string)($options['role']??'super_admin'));
$roles=['super_admin','finance_admin','operations_admin','support_admin','viewer'];
if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||!in_array($role,$roles,true)){
 fwrite(STDERR,"Usage: php bin/create-platform-admin.php --name=\"Platform Owner\" --email=\"owner@example.com\" [--role=super_admin|finance_admin|operations_admin|support_admin|viewer]\n");
 exit(2);
}

fwrite(STDOUT,"New platform administrator password (minimum 16 characters): ");
if(function_exists('shell_exec'))@shell_exec('stty -echo');
$password=trim((string)fgets(STDIN));
if(function_exists('shell_exec'))@shell_exec('stty echo');
fwrite(STDOUT,"\n");
if(strlen($password)<16){fwrite(STDERR,"Use a password of at least 16 characters.\n");exit(2);}

$db=Database::connection();
$q=$db->prepare('SELECT id FROM platform_admins WHERE email=? LIMIT 1');
$q->execute([$email]);
if($q->fetchColumn()!==false){
 fwrite(STDERR,"A platform administrator already exists for this email. Use a different email.\n");
 exit(2);
}
$db->prepare(
 "INSERT INTO platform_admins(name,email,password_hash,role,is_active)
  VALUES(?,?,?,?,1)"
)->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT),$role]);
fwrite(STDOUT,$role." platform administrator account created.\n");
fwrite(STDOUT,"Sign in through /api/v1/platform-admin/auth/login.\n");
fwrite(STDOUT,"Keep this password private; it is not stored in plaintext.\n");
