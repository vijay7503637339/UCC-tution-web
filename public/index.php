<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';

use Ucc\Core\Auth;
use Ucc\Controllers\ApiController;
use Ucc\Controllers\PlatformAdminController;
use Ucc\Controllers\PlatformAdminWebController;
use Ucc\Controllers\WebController;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
$method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';
$basePath=UCC_BASE_PATH;
if($basePath!=='' && ($path===$basePath || str_starts_with($path,$basePath.'/'))){
 $path=substr($path,strlen($basePath));
 if($path==='')$path='/';
}
if(str_starts_with($path,'/api/')&&\Ucc\Core\SqlProfiler::enabled()){
 $profileStarted=hrtime(true);
 register_shutdown_function(static function()use($profileStarted,$method,$path):void{
  \Ucc\Core\SqlProfiler::recordRequest(
   $method,$path,http_response_code(),hrtime(true)-$profileStarted
  );
 });
}
if(str_starts_with($path,'/api/v1/platform-admin/')){
 (new PlatformAdminController())->handle($method,$path);
}
if($path==='/platform-admin'||str_starts_with($path,'/platform-admin/')){
 (new PlatformAdminWebController())->handle($method,$path);
}
if(str_starts_with($path,'/api/')){
 (new ApiController())->handle($method,$path);
}
Auth::bootSession();
(new WebController())->handle($method,$path);
