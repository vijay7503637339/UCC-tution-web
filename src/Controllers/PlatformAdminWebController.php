<?php
declare(strict_types=1);
namespace Ucc\Controllers;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Ucc\Core\Database;
use Ucc\Core\Response;
use Ucc\Services\PlatformAdminService;

final class PlatformAdminWebController {
 private ?array $admin=null;
 private const ROLE_PERMISSIONS=[
  'super_admin'=>['*'],
  'finance_admin'=>['dashboard.read','tenants.read','users.read','plans.read','subscriptions.read','subscriptions.update','payments.read','audit.read'],
  'operations_admin'=>['dashboard.read','tenants.read','tenants.update','users.read','users.update','plans.read','subscriptions.read','subscriptions.update','audit.read'],
  'support_admin'=>['dashboard.read','tenants.read','users.read','subscriptions.read','plans.read','audit.read'],
  'viewer'=>['dashboard.read','tenants.read','users.read','plans.read','subscriptions.read','payments.read','audit.read']
 ];
 public function handle(string $method,string $path):never {
  $this->session();
  if($path==='/platform-admin/login'){if($method==='POST')$this->login();if(isset($_SESSION['platform_admin_id']))Response::redirect('/platform-admin');$this->loginPage();}
  if($path==='/platform-admin/logout'&&$method==='POST')$this->logout();
  $this->authenticate();
  if(($path==='/platform-admin'||$path==='/platform-admin/dashboard')&&$method==='GET')$this->dashboard();
  if($path==='/platform-admin/tenants'&&$method==='GET')$this->tenants();
  if(preg_match('#^/platform-admin/tenants/([0-9]+)/students/([0-9]+)$#',$path,$m)&&$method==='GET')$this->tenantStudent((int)$m[1],(int)$m[2]);
  if(preg_match('#^/platform-admin/tenants/([0-9]+)/students$#',$path,$m)&&$method==='GET')$this->tenantStudents((int)$m[1]);
  if(preg_match('#^/platform-admin/tenants/([0-9]+)/batches$#',$path,$m)&&$method==='GET')$this->tenantBatches((int)$m[1]);
  if(preg_match('#^/platform-admin/tenants/([0-9]+)/teachers$#',$path,$m)&&$method==='GET')$this->tenantTeachers((int)$m[1]);
  if(preg_match('#^/platform-admin/tenants/([0-9]+)/fees$#',$path,$m)&&$method==='GET')$this->tenantFees((int)$m[1]);
  if(preg_match('#^/platform-admin/tenants/([0-9]+)$#',$path,$m)&&$method==='GET')$this->tenant((int)$m[1]);
  if(preg_match('#^/platform-admin/tenants/([0-9]+)/save$#',$path,$m)&&$method==='POST')$this->saveTenant((int)$m[1]);
  if($path==='/platform-admin/users'&&$method==='GET')$this->users();
  if(preg_match('#^/platform-admin/users/([0-9]+)$#',$path,$m)&&$method==='GET')$this->user((int)$m[1]);
  if(preg_match('#^/platform-admin/users/([0-9]+)/save$#',$path,$m)&&$method==='POST')$this->saveUser((int)$m[1]);
  if(preg_match('#^/platform-admin/users/([0-9]+)/memberships/([0-9]+)/save$#',$path,$m)&&$method==='POST')$this->saveMembership((int)$m[1],(int)$m[2]);
  if($path==='/platform-admin/plans'&&$method==='GET')$this->plans();
  if($path==='/platform-admin/plans/new'&&$method==='GET')$this->planForm(null);
  if($path==='/platform-admin/plans/create'&&$method==='POST')$this->createPlan();
  if(preg_match('#^/platform-admin/plans/([a-z0-9_-]+)/edit$#',$path,$m)&&$method==='GET')$this->planForm($m[1]);
  if(preg_match('#^/platform-admin/plans/([a-z0-9_-]+)/save$#',$path,$m)&&$method==='POST')$this->savePlan($m[1]);
  if(preg_match('#^/platform-admin/plans/([a-z0-9_-]+)/remove$#',$path,$m)&&$method==='POST')$this->removePlan($m[1]);
  if($path==='/platform-admin/subscriptions'&&$method==='GET')$this->subscriptions();
  if(preg_match('#^/platform-admin/subscriptions/([0-9]+)$#',$path,$m)&&$method==='GET')$this->subscription((int)$m[1]);
  if(preg_match('#^/platform-admin/subscriptions/([0-9]+)/save$#',$path,$m)&&$method==='POST')$this->saveSubscription((int)$m[1]);
  if($path==='/platform-admin/audit-logs'&&$method==='GET')$this->auditLogs();
  $this->page('Not found','<section class="pa-panel"><h2>Page not found</h2><p class="pa-muted">The requested page does not exist.</p><a class="pa-btn primary" href="/platform-admin">Back to dashboard</a></section>');
 }
 private function session():void {
  if(session_status()===PHP_SESSION_ACTIVE)return;
  ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');
  $secure=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
  session_name('ucc_platform_admin_session');
  session_set_cookie_params(['lifetime'=>0,'path'=>(defined('UCC_BASE_PATH')&&UCC_BASE_PATH!=='')?UCC_BASE_PATH.'/':'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Strict']);
  session_start();
 }
 private function login():never {
  $this->verifyCsrf();$email=strtolower(trim((string)($_POST['email']??'')));$password=(string)($_POST['password']??'');
  if(!filter_var($email,FILTER_VALIDATE_EMAIL)||$password===''){$this->flash('error','Enter a valid email address and password.');Response::redirect('/platform-admin/login');}
  $db=Database::connection();$ip=substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);
  $q=$db->prepare('SELECT COUNT(*) FROM platform_admin_login_attempts WHERE email=? AND ip_address=? AND succeeded=0 AND attempted_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)');
  $q->execute([$email,$ip]);$ipq=$db->prepare('SELECT COUNT(*) FROM platform_admin_login_attempts WHERE ip_address=? AND succeeded=0 AND attempted_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)');$ipq->execute([$ip]);
  if((int)$q->fetchColumn()>=8||(int)$ipq->fetchColumn()>=30){$this->flash('error','Too many failed attempts. Try again after 15 minutes.');Response::redirect('/platform-admin/login');}
  $q=$db->prepare('SELECT id,name,email,password_hash,role,is_active FROM platform_admins WHERE email=? LIMIT 1');$q->execute([$email]);$row=$q->fetch(\PDO::FETCH_ASSOC);
  $valid=$row&&(int)$row['is_active']===1&&password_verify($password,(string)$row['password_hash']);
  $db->prepare('INSERT INTO platform_admin_login_attempts(email,ip_address,succeeded) VALUES(?,?,?)')->execute([$email,$ip,$valid?1:0]);
  if(!$valid){$this->flash('error','Email or password is incorrect, or this administrator is disabled.');Response::redirect('/platform-admin/login');}
  session_regenerate_id(true);$_SESSION['platform_admin_id']=(int)$row['id'];$_SESSION['_csrf']=bin2hex(random_bytes(32));
  $db->prepare('UPDATE platform_admins SET last_login_at=UTC_TIMESTAMP() WHERE id=?')->execute([(int)$row['id']]);
  $db->prepare("INSERT INTO platform_admin_audit_logs(admin_id,action,entity_type,entity_id,summary,ip_address,user_agent) VALUES(?,'auth.web_login','platform_admin',?,'Signed in to Super Admin web portal',?,?)")
   ->execute([(int)$row['id'],(string)$row['id'],$ip,substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)]);
  Response::redirect('/platform-admin');
 }
 private function authenticate():void {
  $id=(int)($_SESSION['platform_admin_id']??0);if($id<=0)Response::redirect('/platform-admin/login');
  $q=Database::connection()->prepare('SELECT id,name,email,role,permissions,is_active,last_login_at FROM platform_admins WHERE id=? LIMIT 1');$q->execute([$id]);$a=$q->fetch(\PDO::FETCH_ASSOC);
  if(!$a||(int)$a['is_active']!==1){unset($_SESSION['platform_admin_id']);Response::redirect('/platform-admin/login');}
  $perms=$a['permissions']??null;if(is_string($perms)&&$perms!=='')$perms=json_decode($perms,true);
  $a['permissions']=is_array($perms)?$perms:(self::ROLE_PERMISSIONS[$a['role']]??[]);$this->admin=$a;
 }
 private function logout():never {
  $this->verifyCsrf();$id=(int)($_SESSION['platform_admin_id']??0);
  if($id>0){$ip=substr((string)($_SERVER['REMOTE_ADDR']??''),0,45);Database::connection()->prepare("INSERT INTO platform_admin_audit_logs(admin_id,action,entity_type,entity_id,summary,ip_address,user_agent) VALUES(?,'auth.web_logout','platform_admin',?,'Signed out of Super Admin web portal',?,?)")->execute([$id,(string)$id,$ip,substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,500)]);}
  $_SESSION=[];if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',['expires'=>time()-42000,'path'=>$p['path'],'domain'=>$p['domain'],'secure'=>$p['secure'],'httponly'=>$p['httponly'],'samesite'=>'Strict']);}
  session_destroy();Response::redirect('/platform-admin/login');
 }
 private function verifyCsrf():void {$sent=(string)($_POST['_csrf']??'');$known=(string)($_SESSION['_csrf']??'');if($sent===''||$known===''||!hash_equals($known,$sent))Response::html('Form expired. Refresh the page and try again.',419);}
 private function csrf():string {if(empty($_SESSION['_csrf']))$_SESSION['_csrf']=bin2hex(random_bytes(32));return (string)$_SESSION['_csrf'];}
 private function csrfField():string{return '<input type="hidden" name="_csrf" value="'.$this->e($this->csrf()).'">';}
 private function flash(string $type,string $message):void{$_SESSION['_flash']=['type'=>$type,'message'=>$message];}
 private function takeFlash():?array{$f=$_SESSION['_flash']??null;unset($_SESSION['_flash']);return is_array($f)?$f:null;}
 private function e(mixed $v):string{return htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
 private function money(mixed $v):string{return '₹'.number_format((float)$v,2);}
 private function can(string $permission):bool{foreach(($this->admin['permissions']??[]) as $g){$g=(string)$g;if($g==='*'||$g===$permission)return true;if(str_ends_with($g,'.*')&&str_starts_with($permission,substr($g,0,-1)))return true;}return false;}
 private function guard(string $permission):void{if(!$this->can($permission))$this->page('Access denied','<section class="pa-panel"><h2>Access denied</h2><p class="pa-muted">Your platform role does not have access to this action.</p></section>',403);}
 private function badge(string $status):string{$tone=match(strtolower($status)){'active','success','processed'=>'green','trial','pending','invited'=>'blue','past_due'=>'amber','suspended','closed','cancelled','expired','failed','removed','disabled'=>'red',default=>'gray'};return '<span class="pa-badge '.$tone.'">'.$this->e(ucwords(str_replace('_',' ',$status))).'</span>';}
 private function field(string $name,string $label,mixed $value='',string $type='text',string $attrs=''):string{return '<label class="pa-field"><span>'.$this->e($label).'</span><input type="'.$this->e($type).'" name="'.$this->e($name).'" value="'.$this->e($value).'" '.$attrs.'></label>';}
 private function select(string $name,string $label,array $options,mixed $selected=null):string{$h='<label class="pa-field"><span>'.$this->e($label).'</span><select name="'.$this->e($name).'">';foreach($options as $v=>$text)$h.='<option value="'.$this->e($v).'"'.((string)$selected===(string)$v?' selected':'').'>'.$this->e($text).'</option>';return $h.'</select></label>';}
 private function pageHeader(string $eyebrow,string $title,string $description,string $actions=''):string{return '<div class="pa-page-heading"><div><p class="pa-eyebrow">'.$this->e($eyebrow).'</p><h2>'.$this->e($title).'</h2><p>'.$this->e($description).'</p></div>'.$actions.'</div>';}
 private function stat(string $label,string $value,string $note,string $symbol,string $tone):string{return '<article class="pa-stat"><div><span>'.$this->e($label).'</span><i class="'.$tone.'">'.$symbol.'</i></div><strong>'.$this->e($value).'</strong><small>'.$this->e($note).'</small></article>';}
 private function linkedStat(string $label,string $value,string $note,string $symbol,string $tone,string $href):string{return '<a class="pa-stat pa-stat-link" href="'.$this->e($href).'"><div><span>'.$this->e($label).'</span><i class="'.$tone.'">'.$symbol.'</i></div><strong>'.$this->e($value).'</strong><small>'.$this->e($note).'</small></a>';}
 private function emptyRow(int $n,string $msg='No records found.'):string{return '<tr><td class="pa-empty" colspan="'.$n.'">'.$this->e($msg).'</td></tr>';}
 private function page(string $title,string $body,int $status=200):never{Response::html($this->document($title,$body),$status);}
 private function loginPage():never {
  $f=$this->takeFlash();$notice=$f?'<div class="pa-alert error">'.$this->e($f['message']).'</div>':'';
  $body='<main class="pa-login-wrap"><section class="pa-login-card"><div class="pa-logo-mark">U</div><p class="pa-eyebrow">UCC PLATFORM CONTROL</p><h1>Super Admin</h1><p class="pa-muted">Sign in to manage tuition centres, users, plans and subscriptions.</p>'.$notice.'<form method="post" action="/platform-admin/login" class="pa-form-stack">'.$this->csrfField().$this->field('email','Email address','','email','required autocomplete="username"').$this->field('password','Password','','password','required autocomplete="current-password"').'<button class="pa-btn primary full">Sign in to Control Centre →</button></form><div class="pa-login-foot">◈ Private administrator portal · Secure session</div></section><p class="pa-login-caption">UNIQUE COACHING CLASSES · PLATFORM OPERATIONS</p></main>';
  Response::html($this->document('Super Admin Login',$body,false));
 }
 private function routePath():string{$path=parse_url((string)($_SERVER['REQUEST_URI']??'/'),PHP_URL_PATH)?:'/';$base=defined('UCC_BASE_PATH')?UCC_BASE_PATH:'';if($base!==''&&str_starts_with($path,$base.'/'))$path=substr($path,strlen($base));return $path;}
 private function document(string $title,string $body,bool $auth=true):string {
  header('Cache-Control: no-store, private');
  if(!$auth)return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>'.$this->e($title).' · UCC</title><link rel="stylesheet" href="/assets/platform-admin.css"></head><body class="pa-login-body">'.$body.'</body></html>';
  $f=$this->takeFlash();$notice=$f?'<div class="pa-alert '.$this->e($f['type']).'">'.$this->e($f['message']).'</div>':'';
  $route=$this->routePath();$links=[['Dashboard','/platform-admin','▦','dashboard.read'],['Tuition Centres','/platform-admin/tenants','⌂','tenants.read'],['User Management','/platform-admin/users','♙','users.read'],['Plans','/platform-admin/plans','◇','plans.read'],['Subscriptions','/platform-admin/subscriptions','◷','subscriptions.read'],['Audit Logs','/platform-admin/audit-logs','≋','audit.read']];
  $nav='';foreach($links as [$label,$href,$icon,$perm]){if(!$this->can($perm))continue;$active=$href==='/platform-admin'?($route==='/platform-admin'||$route==='/platform-admin/dashboard'):str_starts_with($route,$href);$nav.='<a class="pa-nav-link'.($active?' active':'').'" href="'.$href.'"><span>'.$icon.'</span><b>'.$this->e($label).'</b></a>';}
  $name=$this->e($this->admin['name']??'Platform Admin');$role=$this->e(str_replace('_',' ',(string)($this->admin['role']??'')));
  return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>'.$this->e($title).' · UCC Super Admin</title><link rel="stylesheet" href="/assets/platform-admin.css"></head><body class="pa-app">
   <div class="pa-scrim" data-pa-close></div><aside class="pa-sidebar" id="pa-sidebar"><a class="pa-brand" href="/platform-admin"><span class="pa-logo-mark small">U</span><span><strong>UCC Admin</strong><small>Platform Control</small></span></a><p class="pa-nav-caption">WORKSPACE</p><nav class="pa-nav">'.$nav.'</nav><div class="pa-sidebar-foot"><div class="pa-secure"><i></i><span><b>Secure workspace</b><small>Platform-wide access</small></span></div><form method="post" action="/platform-admin/logout">'.$this->csrfField().'<button class="pa-logout">↪ <span>Sign out</span></button></form></div></aside>
   <main class="pa-main"><header class="pa-topbar"><div class="pa-top-left"><button class="pa-menu" data-pa-menu type="button">☰</button><div><p class="pa-breadcrumb">UCC Platform <span>/</span> '.$this->e($title).'</p><h1>'.$this->e($title).'</h1></div></div><div class="pa-top-right"><span class="pa-live"><i></i> LIVE DATA</span><div class="pa-admin-chip"><span class="pa-avatar">'.strtoupper(substr((string)($this->admin['name']??'A'),0,1)).'</span><span><b>'.$name.'</b><small>'.$role.'</small></span></div></div></header><div class="pa-content">'.$notice.$body.'</div><footer class="pa-footer">UCC Platform Control Centre <span>·</span> Private Super Admin Portal</footer></main><script src="/assets/platform-admin.js" defer></script></body></html>';
 }
 private function pagination(array $meta,string $url,array $filters):string {
  $page=(int)($meta['page']??1);$total=(int)($meta['total_pages']??0);if($total<=1)return '';
  $h='<div class="pa-pagination"><span>Page '.$page.' of '.$total.' · '.number_format((int)($meta['total']??0)).' records</span><div>';
  foreach(['Previous'=>$page-1,'Next'=>$page+1] as $label=>$n){if($n<1||$n>$total)continue;$h.='<a class="pa-btn quiet" href="'.$this->e($url.'?'.http_build_query(array_merge($filters,['page'=>$n]))).'">'.$label.'</a>';}
  return $h.'</div></div>';
 }

 private function dashboard():never {
  $this->guard('dashboard.read');$d=PlatformAdminService::dashboard();$s=$d['summary']??[];$r=$d['revenue']??[];
  $body=$this->pageHeader('GLOBAL OVERVIEW','Platform at a glance','Registrations, account activity, subscriptions and recorded revenue.','<a class="pa-btn primary" href="/platform-admin/tenants">View tuition centres →</a>');
  $body.='<div class="pa-stats-grid">';
  $body.=$this->stat('Total tuition centres',number_format((int)($s['total_tuition_centres']??0)),'All registered centres','⌂','blue');
  $body.=$this->stat('Active centres',number_format((int)($s['active_tuition_centres']??0)),number_format((int)($s['suspended_tuition_centres']??0)).' suspended','◉','green');
  $body.=$this->stat('Total users',number_format((int)($s['total_users']??0)),number_format((int)($s['active_users']??0)).' active accounts','♙','violet');
  $body.=$this->stat('Active students',number_format((int)($s['total_students']??0)),'Across all centres','▤','cyan');
  $body.=$this->stat('Revenue this month',$this->money($r['this_month']??0),'Processed billing events','₹','green');
  $body.=$this->stat('Lifetime revenue',$this->money($r['total']??0),'Recorded successful collections','↗','blue');
  $body.=$this->stat('Trial subscriptions',number_format((int)($s['trial_subscriptions']??0)),'Currently on trial','◷','amber');
  $body.=$this->stat('Past due subscriptions',number_format((int)($s['past_due_subscriptions']??0)),'Require follow-up','!','red').'</div>';
  $max=1.0;$trend=$d['revenue_trend']??[];foreach($trend as $row)$max=max($max,(float)($row['revenue']??0));$bars='';
  foreach($trend as $row){$amount=(float)($row['revenue']??0);$height=max(4,(int)round($amount/$max*100));$bars.='<div class="pa-bar-col"><div class="pa-bar-wrap"><small>'.$this->e($this->money($amount)).'</small><i style="height:'.$height.'%"></i></div><b>'.$this->e(date('M y',strtotime((string)$row['month'].'-01'))).'</b></div>';}
  if($bars==='')$bars='<p class="pa-empty">Revenue chart appears after processed Razorpay payment events are recorded.</p>';
  $plans='';foreach($d['subscriptions_by_plan']??[] as $p)$plans.='<div class="pa-plan-row"><span><b>'.$this->e($p['name']).'</b><small>'.$this->e($p['plan_code']).'</small></span><strong>'.number_format((int)$p['subscriptions']).'</strong></div>';
  $body.='<div class="pa-two-col pa-section"><section class="pa-panel"><div class="pa-panel-head"><div><h3>Revenue trend</h3><p>Six-month recorded collections · INR</p></div><span class="pa-soft-label">Webhook ledger</span></div><div class="pa-chart">'.$bars.'</div><p class="pa-help">This is based on processed payment events, not Razorpay settlement reconciliation.</p></section><section class="pa-panel"><div class="pa-panel-head"><div><h3>Subscription mix</h3><p>Assignments by plan</p></div><a href="/platform-admin/plans">Plans →</a></div>'.$plans.'</section></div>';
  $recent='';foreach($d['recent_tuition_centres']??[] as $t)$recent.='<tr><td><a class="pa-link" href="/platform-admin/tenants/'.(int)$t['id'].'">'.$this->e($t['name']).'</a><small>#'.(int)$t['id'].' · '.$this->e($t['contact_email']??'').'</small></td><td>'.$this->e($t['owner_name']??'—').'</td><td>'.$this->badge((string)$t['status']).'</td><td>'.$this->e($t['plan_code']??'—').'</td><td>'.$this->e(substr((string)$t['created_at'],0,10)).'</td></tr>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Recently registered centres</h3><p>Latest sign-ups</p></div><a href="/platform-admin/tenants">All centres →</a></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Centre</th><th>Owner</th><th>Status</th><th>Plan</th><th>Registered</th></tr></thead><tbody>'.$recent.($recent===''?$this->emptyRow(5):'').'</tbody></table></div></section>';
  $events='';foreach($d['recent_payment_events']??[] as $e)$events.='<tr><td>'.$this->e($e['tenant_name']).'</td><td>'.$this->e($e['event_type']).'</td><td>'.$this->e($e['amount']===null?'—':$this->money($e['amount'])).'</td><td>'.$this->badge((string)$e['status']).'</td><td>'.$this->e($e['created_at']).'</td></tr>';
  $expiring='';foreach($d['expiring_within_14_days']??[] as $x){$date=$x['trial_ends_at']?:$x['current_period_ends_at'];$expiring.='<a class="pa-expiring" href="/platform-admin/subscriptions/'.(int)$x['tenant_id'].'"><span><b>'.$this->e($x['tenant_name']).'</b><small>'.$this->e($x['plan_name']).' · '.$this->e($date??'').'</small></span>'.$this->badge((string)$x['status']).'</a>';}
  if($expiring==='')$expiring='<p class="pa-muted">No subscriptions expire within 14 days.</p>';
  $body.='<div class="pa-two-col pa-section"><section class="pa-panel"><div class="pa-panel-head"><div><h3>Recent billing events</h3><p>Latest provider events</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Centre</th><th>Event</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead><tbody>'.$events.($events===''?$this->emptyRow(5):'').'</tbody></table></div></section><section class="pa-panel"><div class="pa-panel-head"><div><h3>Expiring soon</h3><p>Trials and billing periods ending within 14 days</p></div></div>'.$expiring.'</section></div>';
  $this->page('Dashboard',$body);
 }

 private function tenants():never {
  $this->guard('tenants.read');$f=['q'=>trim((string)($_GET['q']??'')),'status'=>(string)($_GET['status']??''),'plan_code'=>(string)($_GET['plan_code']??''),'subscription_status'=>(string)($_GET['subscription_status']??''),'page'=>max(1,(int)($_GET['page']??1)),'per_page'=>25];
  $r=PlatformAdminService::tenants($f);$rows='';
  foreach($r['items'] as $t)$rows.='<tr><td><a class="pa-link" href="/platform-admin/tenants/'.(int)$t['id'].'">'.$this->e($t['name']).'</a><small>#'.(int)$t['id'].' · '.$this->e($t['slug']).'</small></td><td><b>'.$this->e($t['owner_name']??'No owner').'</b><small>'.$this->e($t['owner_email']??'').'</small></td><td>'.$this->badge((string)$t['status']).'</td><td>'.$this->e($t['plan_name']??'—').'<small>'.$this->badge((string)($t['subscription_status']??'none')).'</small></td><td>'.number_format((int)$t['active_students']).'</td><td>'.number_format((int)$t['active_users']).'</td><td>'.$this->e(substr((string)$t['created_at'],0,10)).'</td><td><a class="pa-btn quiet small" href="/platform-admin/tenants/'.(int)$t['id'].'">Manage</a></td></tr>';
  $planOptions=[];foreach(PlatformAdminService::plans() as $p)$planOptions[$p['plan_code']]=$p['name'];
  $body=$this->pageHeader('CUSTOMER MANAGEMENT','Tuition centres','Search and manage all tuition centres registered on UCC.');
  $body.='<form method="get" class="pa-filter" action="/platform-admin/tenants">'.$this->field('q','Search centre / owner',$f['q'],'search','placeholder="Name, email, phone or ID"').$this->select('status','Centre status',[''=>'All statuses','active'=>'Active','suspended'=>'Suspended','closed'=>'Closed'],$f['status']).$this->select('plan_code','Plan',[''=>'All plans']+$planOptions,$f['plan_code']).$this->select('subscription_status','Subscription',[''=>'All statuses','trial'=>'Trial','active'=>'Active','past_due'=>'Past due','suspended'=>'Suspended','cancelled'=>'Cancelled','expired'=>'Expired'],$f['subscription_status']).'<div class="pa-filter-actions"><button class="pa-btn primary">Apply</button><a class="pa-btn quiet" href="/platform-admin/tenants">Reset</a></div></form>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>All tuition centres</h3><p>'.number_format((int)$r['pagination']['total']).' registered centres</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Tuition centre</th><th>Owner</th><th>Centre status</th><th>Subscription</th><th>Students</th><th>Users</th><th>Registered</th><th></th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(8):'').'</tbody></table></div>'.$this->pagination($r['pagination'],'/platform-admin/tenants',$f).'</section>';
  $this->page('Tuition Centres',$body);
 }
 private function tenant(int $id):never {
  $this->guard('tenants.read');$d=PlatformAdminService::tenantDetail($id);$t=$d['tenant'];$sub=$d['subscription'];$u=$d['usage']['details'];
  $body='<div class="pa-back"><a href="/platform-admin/tenants">← All tuition centres</a><span>Centre #'.$id.'</span></div>'.$this->pageHeader('TUITION CENTRE PROFILE',(string)$t['name'],'Owner details, platform usage, memberships and subscription.');
  $body.='<div class="pa-stats-grid">'.$this->linkedStat('Active students',number_format((int)$d['usage']['students']),'Open student directory','▤','blue','/platform-admin/tenants/'.$id.'/students').$this->linkedStat('Batches',number_format((int)$u['batches']),'View academic batches','▦','violet','/platform-admin/tenants/'.$id.'/batches').$this->linkedStat('Teachers',number_format((int)$u['teachers']),'View teaching staff','✦','cyan','/platform-admin/tenants/'.$id.'/teachers').$this->linkedStat('Total fees collected',$this->money($u['fees_collected']??0),number_format((int)($u['fee_payments']??0)).' payment records','₹','green','/platform-admin/tenants/'.$id.'/fees').$this->stat('Active users',number_format((int)$u['active_users']),'Centre memberships','♙','violet').$this->stat('API sessions',number_format((int)$u['active_api_tokens']),'Unexpired sessions','⌁','green').'</div>'.$this->tenantTabs($id,'overview');
  $body.='<div class="pa-two-col"><section class="pa-panel"><div class="pa-panel-head"><div><h3>Centre information</h3><p>Edit contact details or centre access status</p></div>'.$this->badge((string)$t['status']).'</div>';
  if($this->can('tenants.update'))$body.='<form method="post" action="/platform-admin/tenants/'.$id.'/save" class="pa-form-grid">'.$this->csrfField().$this->field('name','Centre name',$t['name']).$this->field('contact_name','Contact person',$t['contact_name']).$this->field('contact_email','Contact email',$t['contact_email'],'email').$this->field('contact_phone','Contact phone',$t['contact_phone'],'tel').$this->field('timezone','Timezone',$t['timezone']).$this->field('currency','Currency',$t['currency']).$this->select('status','Centre status',['active'=>'Active','suspended'=>'Suspended','closed'=>'Closed'],$t['status']).'<div class="pa-form-actions"><button class="pa-btn primary">Save centre</button></div></form>';
  else $body.='<div class="pa-readonly"><b>'.$this->e($t['name']).'</b><p>'.$this->e($t['contact_name']).' · '.$this->e($t['contact_email']).'</p><p>'.$this->e($t['contact_phone']).' · '.$this->e($t['timezone']).' · '.$this->e($t['currency']).'</p></div>';
  $body.='</section><section class="pa-panel"><div class="pa-panel-head"><div><h3>Current subscription</h3><p>Commercial access assigned to this centre</p></div><a href="/platform-admin/subscriptions/'.$id.'">Manage →</a></div>';
  if($sub)$body.='<div class="pa-current-plan"><span><small>CURRENT PLAN</small><b>'.$this->e($sub['plan_name']).'</b><small>'.$this->e($sub['billing_interval']).'</small></span>'.$this->badge((string)$sub['status']).'</div><div class="pa-info-grid"><div><small>Trial ends</small><b>'.$this->e($sub['trial_ends_at']??'—').'</b></div><div><small>Period ends</small><b>'.$this->e($sub['current_period_ends_at']??'—').'</b></div></div>';
  else $body.='<p class="pa-muted">No subscription record.</p>';
  $body.='</section></div>';
  $members='';foreach($d['memberships'] as $m)$members.='<tr><td><b>'.$this->e($m['name']).'</b><small>'.$this->e($m['email']).'</small></td><td>'.$this->badge((string)$m['role']).'</td><td>'.$this->badge((string)$m['status']).'</td><td>#'.(int)$m['user_id'].'</td><td><a class="pa-link" href="/platform-admin/users/'.(int)$m['user_id'].'">Open user →</a></td></tr>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Centre members</h3><p>Owners, admins, teachers and other staff</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>User</th><th>Role</th><th>Membership</th><th>User ID</th><th></th></tr></thead><tbody>'.$members.($members===''?$this->emptyRow(5):'').'</tbody></table></div></section>';
  $events='';foreach($d['recent_billing_events'] as $e)$events.='<tr><td>'.$this->e($e['event_type']).'</td><td>'.$this->e($e['amount']===null?'—':$this->money($e['amount'])).'</td><td>'.$this->badge((string)$e['status']).'</td><td>'.$this->e($e['created_at']).'</td></tr>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Recent billing events</h3><p>Latest provider activity</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Event</th><th>Amount</th><th>Status</th><th>Created</th></tr></thead><tbody>'.$events.($events===''?$this->emptyRow(4):'').'</tbody></table></div></section>';
  $this->page('Tuition Centre · '.$t['name'],$body);
 }

 private function tenantTabs(int $tenantId,string $active):string {
  $tabs=[
   'overview'=>['Centre overview','/platform-admin/tenants/'.$tenantId],
   'students'=>['Students','/platform-admin/tenants/'.$tenantId.'/students'],
   'batches'=>['Batches','/platform-admin/tenants/'.$tenantId.'/batches'],
   'teachers'=>['Teachers','/platform-admin/tenants/'.$tenantId.'/teachers'],
   'fees'=>['Fees & payments','/platform-admin/tenants/'.$tenantId.'/fees']
  ];
  $html='<nav class="pa-tenant-tabs" aria-label="Tuition centre sections">';
  foreach($tabs as $key=>$tab)$html.='<a class="pa-tenant-tab'.($active===$key?' active':'').'" href="'.$tab[1].'">'.$this->e($tab[0]).'</a>';
  return $html.'</nav>';
 }

 private function tenantStudents(int $id):never {
  $this->guard('tenants.read');
  $f=[
   'q'=>trim((string)($_GET['q']??'')),
   'status'=>(string)($_GET['status']??'active'),
   'page'=>max(1,(int)($_GET['page']??1)),
   'per_page'=>25
  ];
  $r=PlatformAdminService::tenantStudents($id,$f);$t=$r['tenant'];$rows='';
  foreach($r['items'] as $student){
   $studentId=(int)$student['student_id'];
   $rows.='<tr><td><a class="pa-link" href="/platform-admin/tenants/'.$id.'/students/'.$studentId.'"><b>'.$this->e($student['student_name']).'</b></a><small>Student #'.$studentId.' · Family #'.(int)$student['family_id'].'</small></td>'
    .'<td>'.$this->e($student['parent_name']).'<small>'.$this->e($student['guardian_phone']).'</small></td>'
    .'<td>'.$this->e($student['class_name']?:'—').'</td>'
    .'<td>'.$this->e($student['batch_name']?:'—').'<small>'.$this->e($student['teacher_name']?:'No teacher assigned').'</small></td>'
    .'<td>'.$this->money($student['monthly_fee']).'<small>Family monthly fee</small></td>'
    .'<td>'.$this->money($student['total_paid']).'<small>'.(int)$student['payment_count'].' payments · family total</small></td>'
    .'<td>'.$this->badge((string)$student['status']).'</td>'
    .'<td><a class="pa-btn quiet small" href="/platform-admin/tenants/'.$id.'/students/'.$studentId.'">Profile →</a></td></tr>';
  }
  $base='/platform-admin/tenants/'.$id.'/students';
  $body='<div class="pa-back"><a href="/platform-admin/tenants/'.$id.'">← Centre overview</a><span>'.$this->e($t['name']).' · Student directory</span></div>'
   .$this->pageHeader('TUITION CENTRE · STUDENTS','Student directory','Student-level records with parent account, class, batch and fee details.')
   .$this->tenantTabs($id,'students');
  $body.='<form method="get" class="pa-filter compact" action="'.$base.'">'.$this->field('q','Search students',$f['q'],'search','placeholder="Student, parent, class, batch, phone or ID"').$this->select('status','Student status',['active'=>'Active students','inactive'=>'Inactive students','all'=>'All students'],$f['status']).'<div class="pa-filter-actions"><button class="pa-btn primary">Apply</button><a class="pa-btn quiet" href="'.$base.'">Reset</a></div></form>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Students of '.$this->e($t['name']).'</h3><p>'.number_format((int)$r['pagination']['total']).' student records · Each row opens the student profile and family fee history.</p></div></div>'
   .'<div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Student</th><th>Parent / family</th><th>Class</th><th>Batch / teacher</th><th>Monthly fee</th><th>Fees paid</th><th>Status</th><th></th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(8,'No students found for this centre and filter.'):'').'</tbody></table></div>'
   .$this->pagination($r['pagination'],$base,$f).'</section>';
  $this->page('Students · '.$t['name'],$body);
 }

 private function tenantStudent(int $id,int $studentId):never {
  $this->guard('tenants.read');
  $d=PlatformAdminService::tenantStudentDetail($id,$studentId);$t=$d['tenant'];$s=$d['student'];$summary=$d['fee_summary'];
  $paymentRows='';
  foreach($d['fee_history'] as $payment){
   $paymentRows.='<tr><td>'.$this->e($payment['fee_month']).'</td><td>'.$this->e($payment['paid_on']).'</td><td><b>'.$this->money($payment['amount']).'</b></td><td>'.$this->e($payment['method']?:'—').'</td><td>'.$this->e($payment['note']?:'—').'</td></tr>';
  }
  $adjustmentRows='';
  foreach($d['fee_adjustments'] as $adjustment){
   $adjustmentRows.='<tr><td>'.$this->e($adjustment['fee_month']).'</td><td>'.$this->money($adjustment['adjusted_fee']).'</td><td>'.$this->e($adjustment['reason']?:'—').'</td><td>'.$this->e($adjustment['updated_at']?:'—').'</td></tr>';
  }
  $familyRows='';
  foreach($d['family_students'] as $member){
   $memberId=(int)$member['student_id'];
   $familyRows.='<tr><td><a class="pa-link" href="/platform-admin/tenants/'.$id.'/students/'.$memberId.'">'.$this->e($member['student_name']).'</a><small>Student #'.$memberId.'</small></td><td>'.$this->e($member['class_name']?:'—').'</td><td>'.$this->e($member['batch_name']?:'—').'</td><td>'.$this->badge((string)$member['status']).'</td></tr>';
  }
  $back='/platform-admin/tenants/'.$id.'/students';
  $body='<div class="pa-back"><a href="'.$back.'">← All students</a><span>'.$this->e($t['name']).' · Student #'.$studentId.'</span></div>'
   .$this->pageHeader('STUDENT PROFILE',(string)$s['student_name'],'Student profile, family account, academic placement and complete recorded fee history.')
   .$this->tenantTabs($id,'students');
  $body.='<div class="pa-stats-grid">'
   .$this->stat('Monthly family fee',$this->money($summary['monthly_fee']),'Tuition fee configured on parent account','₹','blue')
   .$this->stat('Total fees paid',$this->money($summary['total_paid']),'All recorded payments for this family','↗','green')
   .$this->stat('Payment records',number_format($summary['payment_count']),'Recorded fee transactions','▤','violet')
   .$this->stat('Family students',number_format($summary['active_students']).' active',''.$summary['total_students'].' total child profiles','♙','cyan')
   .'</div>';
  $body.='<div class="pa-two-col"><section class="pa-panel"><div class="pa-panel-head"><div><h3>Student information</h3><p>Student-level academic record</p></div>'.$this->badge((string)$s['status']).'</div><div class="pa-info-grid">'
   .'<div><small>Student name</small><b>'.$this->e($s['student_name']).'</b></div>'
   .'<div><small>Class</small><b>'.$this->e($s['class_name']?:'—').'</b></div>'
   .'<div><small>Batch</small><b>'.$this->e($s['batch_name']?:'—').'</b></div>'
   .'<div><small>Teacher</small><b>'.$this->e($s['teacher_name']?:'—').'</b></div>'
   .'<div><small>Admission date</small><b>'.$this->e($s['joined_on']?:'—').'</b></div>'
   .'<div><small>Student ID</small><b>#'.(int)$s['student_id'].'</b></div>'
   .'</div></section><section class="pa-panel"><div class="pa-panel-head"><div><h3>Parent / family account</h3><p>Fee ownership and contact information</p></div></div><div class="pa-info-grid">'
   .'<div><small>Parent / account name</small><b>'.$this->e($s['parent_name']).'</b></div>'
   .'<div><small>Family account ID</small><b>#'.(int)$s['family_id'].'</b></div>'
   .'<div><small>Guardian phone</small><b>'.$this->e($s['guardian_phone']?:'—').'</b></div>'
   .'<div><small>Monthly family fee</small><b>'.$this->money($s['monthly_fee']).'</b></div>'
   .'<div><small>Fee due day</small><b>'.(int)$s['due_day'].'</b></div>'
   .'<div><small>Family status</small><b>'.$this->badge((string)$s['family_status']).'</b></div>'
   .'</div></section></div>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Children in this family account</h3><p>All sibling/student profiles linked to the same fee account.</p></div><span class="pa-soft-label">'.count($d['family_students']).' profiles</span></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Student</th><th>Class</th><th>Batch</th><th>Status</th></tr></thead><tbody>'.$familyRows.'</tbody></table></div></section>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Fee payment history</h3><p>Payments are linked to family account #'.(int)$s['family_id'].'; amounts are shown once per payment record.</p></div><span class="pa-soft-label">'.$this->money($summary['total_paid']).' total paid</span></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Fee month</th><th>Payment date</th><th>Amount</th><th>Method</th><th>Note</th></tr></thead><tbody>'.$paymentRows.($paymentRows===''?$this->emptyRow(5,'No fee payments have been recorded for this family yet.'):'').'</tbody></table></div></section>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Fee adjustments</h3><p>Recorded fee changes or concessions for the family account.</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Fee month</th><th>Adjusted fee</th><th>Reason</th><th>Updated at</th></tr></thead><tbody>'.$adjustmentRows.($adjustmentRows===''?$this->emptyRow(4,'No fee adjustments recorded.'):'').'</tbody></table></div></section>';
  $this->page('Student · '.$s['student_name'],$body);
 }

 private function tenantBatches(int $id):never {
  $this->guard('tenants.read');$f=['q'=>trim((string)($_GET['q']??'')),'page'=>max(1,(int)($_GET['page']??1)),'per_page'=>25];
  $r=PlatformAdminService::tenantBatches($id,$f);$t=$r['tenant'];$rows='';
  foreach($r['items'] as $batch){
   $rows.='<tr><td><b>'.$this->e($batch['name']).'</b><small>Batch #'.(int)$batch['id'].'</small></td><td>'.$this->e($batch['subject']?:'—').'</td><td>'.$this->e($batch['schedule']?:'—').'</td><td>'.$this->e($batch['teacher_name']?:'Not assigned').'</td><td>'.$this->e(number_format((int)$batch['active_students'])).'</td></tr>';
  }
  $base='/platform-admin/tenants/'.$id.'/batches';
  $body='<div class="pa-back"><a href="/platform-admin/tenants/'.$id.'">← Centre overview</a><span>'.$this->e($t['name']).' · Batches</span></div>'
   .$this->pageHeader('TUITION CENTRE · BATCHES','Academic batches','All batches, subjects, schedules, assigned teachers and active student counts.')
   .$this->tenantTabs($id,'batches')
   .'<form method="get" class="pa-filter compact" action="'.$base.'">'.$this->field('q','Search batches',$f['q'],'search','placeholder="Batch, subject, teacher or ID"').'<div class="pa-filter-actions"><button class="pa-btn primary">Apply</button><a class="pa-btn quiet" href="'.$base.'">Reset</a></div></form>'
   .'<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Batch directory</h3><p>'.number_format((int)$r['pagination']['total']).' batches</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Batch</th><th>Subject</th><th>Schedule</th><th>Teacher</th><th>Active students</th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(5,'No batches found for this tuition centre.'):'').'</tbody></table></div>'.$this->pagination($r['pagination'],$base,$f).'</section>';
  $this->page('Batches · '.$t['name'],$body);
 }

 private function tenantTeachers(int $id):never {
  $this->guard('tenants.read');$f=['q'=>trim((string)($_GET['q']??'')),'page'=>max(1,(int)($_GET['page']??1)),'per_page'=>25];
  $r=PlatformAdminService::tenantTeachers($id,$f);$t=$r['tenant'];$rows='';
  foreach($r['items'] as $teacher){
   $rows.='<tr><td><b>'.$this->e($teacher['name']).'</b><small>Teacher #'.(int)$teacher['id'].'</small></td><td>'.$this->e($teacher['subject']?:'—').'</td><td>'.$this->e($teacher['phone']?:'—').'</td><td>'.(int)$teacher['assigned_batches'].'</td><td>'.(int)$teacher['active_students'].'</td></tr>';
  }
  $base='/platform-admin/tenants/'.$id.'/teachers';
  $body='<div class="pa-back"><a href="/platform-admin/tenants/'.$id.'">← Centre overview</a><span>'.$this->e($t['name']).' · Teachers</span></div>'
   .$this->pageHeader('TUITION CENTRE · FACULTY','Teacher directory','Registered teachers, contact details, assigned batches and active student counts.')
   .$this->tenantTabs($id,'teachers')
   .'<form method="get" class="pa-filter compact" action="'.$base.'">'.$this->field('q','Search teachers',$f['q'],'search','placeholder="Name, subject, phone or ID"').'<div class="pa-filter-actions"><button class="pa-btn primary">Apply</button><a class="pa-btn quiet" href="'.$base.'">Reset</a></div></form>'
   .'<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Teaching staff</h3><p>'.number_format((int)$r['pagination']['total']).' teachers</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Teacher</th><th>Subject</th><th>Phone</th><th>Assigned batches</th><th>Active students</th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(5,'No teachers found for this tuition centre.'):'').'</tbody></table></div>'.$this->pagination($r['pagination'],$base,$f).'</section>';
  $this->page('Teachers · '.$t['name'],$body);
 }

 private function tenantFees(int $id):never {
  $this->guard('tenants.read');$f=['q'=>trim((string)($_GET['q']??'')),'month'=>trim((string)($_GET['month']??'')),'page'=>max(1,(int)($_GET['page']??1)),'per_page'=>25];
  $r=PlatformAdminService::tenantFees($id,$f);$t=$r['tenant'];$summary=$r['summary'];$rows='';
  foreach($r['items'] as $payment){
   $rows.='<tr><td><b>'.$this->e($payment['paid_on']).'</b><small>Payment #'.(int)$payment['id'].'</small></td><td>'.$this->e($payment['student_names']?:$payment['parent_name']).'<small>'.$this->e($payment['parent_name']).' · Family #'.(int)$payment['family_id'].'</small></td><td>'.$this->e($payment['fee_month']).'</td><td><b>'.$this->money($payment['amount']).'</b></td><td>'.$this->e($payment['method']?:'—').'</td><td>'.$this->e($payment['note']?:'—').'</td></tr>';
  }
  $base='/platform-admin/tenants/'.$id.'/fees';
  $body='<div class="pa-back"><a href="/platform-admin/tenants/'.$id.'">← Centre overview</a><span>'.$this->e($t['name']).' · Fees</span></div>'
   .$this->pageHeader('TUITION CENTRE · FINANCE','Fee payments','Recorded student fee collections and payment history for this tuition centre.')
   .$this->tenantTabs($id,'fees')
   .'<div class="pa-stats-grid">'.$this->stat('Total collected',$this->money($summary['total_collected']),'For the selected filters','₹','green').$this->stat('This month',$this->money($summary['this_month_collected']),'Collected from matching records','↗','blue').$this->stat('Payment records',number_format($summary['total_payments']),'Matching fee transactions','▤','violet').'</div>'
   .'<form method="get" class="pa-filter compact" action="'.$base.'">'.$this->field('q','Search payments',$f['q'],'search','placeholder="Student, parent, phone or payment ID"').$this->field('month','Fee month',$f['month'],'month').'<div class="pa-filter-actions"><button class="pa-btn primary">Apply</button><a class="pa-btn quiet" href="'.$base.'">Reset</a></div></form>'
   .'<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Payment ledger</h3><p>'.number_format((int)$r['pagination']['total']).' fee payment records</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Paid on</th><th>Student / family</th><th>Fee month</th><th>Amount</th><th>Method</th><th>Note</th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(6,'No fee payment records found for this tuition centre and filter.'):'').'</tbody></table></div>'.$this->pagination($r['pagination'],$base,$f).'</section>';
  $this->page('Fees · '.$t['name'],$body);
 }


 private function saveTenant(int $id):never{$this->verifyCsrf();$this->guard('tenants.update');try{PlatformAdminService::updateTenant($id,$_POST,$this->admin);$this->flash('success','Tuition centre updated. Non-active status revokes tenant API sessions.');}catch(\Throwable $e){$this->flash('error',$e->getMessage());}Response::redirect('/platform-admin/tenants/'.$id);}

 private function users():never {
  $this->guard('users.read');$f=['q'=>trim((string)($_GET['q']??'')),'is_active'=>(string)($_GET['is_active']??''),'page'=>max(1,(int)($_GET['page']??1)),'per_page'=>25];$r=PlatformAdminService::users($f);$rows='';
  foreach($r['items'] as $u)$rows.='<tr><td><a class="pa-link" href="/platform-admin/users/'.(int)$u['id'].'">'.$this->e($u['name']).'</a><small>#'.(int)$u['id'].'</small></td><td>'.$this->e($u['email']).'</td><td>'.$this->badge($u['is_active']?'active':'disabled').'</td><td>'.(int)$u['active_memberships'].' active / '.(int)$u['total_memberships'].' total</td><td>'.(int)$u['active_api_tokens'].'</td><td>'.$this->e($u['last_api_activity']??'—').'</td><td><a class="pa-btn quiet small" href="/platform-admin/users/'.(int)$u['id'].'">Manage</a></td></tr>';
  $body=$this->pageHeader('ACCOUNT DIRECTORY','User management','All user accounts across every tuition centre.');
  $body.='<form method="get" class="pa-filter compact" action="/platform-admin/users">'.$this->field('q','Search user',$f['q'],'search','placeholder="Name, email or ID"').$this->select('is_active','Account',[''=>'All users','1'=>'Active','0'=>'Disabled'],$f['is_active']).'<div class="pa-filter-actions"><button class="pa-btn primary">Apply</button><a class="pa-btn quiet" href="/platform-admin/users">Reset</a></div></form>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>All users</h3><p>'.number_format((int)$r['pagination']['total']).' user accounts</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>User</th><th>Email</th><th>Account</th><th>Memberships</th><th>API sessions</th><th>Last activity</th><th></th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(7):'').'</tbody></table></div>'.$this->pagination($r['pagination'],'/platform-admin/users',$f).'</section>';
  $this->page('User Management',$body);
 }
 private function user(int $id):never {
  $this->guard('users.read');$d=PlatformAdminService::userDetail($id);$u=$d['user'];$body='<div class="pa-back"><a href="/platform-admin/users">← All users</a><span>User #'.$id.'</span></div>'.$this->pageHeader('GLOBAL USER PROFILE',(string)$u['name'],'Global account status and centre-specific role assignments.');
  $body.='<div class="pa-two-col"><section class="pa-panel"><div class="pa-panel-head"><div><h3>Global account</h3><p>Changes apply across all centres</p></div>'.$this->badge($u['is_active']?'active':'disabled').'</div>';
  if($this->can('users.update'))$body.='<form method="post" action="/platform-admin/users/'.$id.'/save" class="pa-form-grid">'.$this->csrfField().$this->field('name','Full name',$u['name']).'<label class="pa-field"><span>Email address</span><input value="'.$this->e($u['email']).'" disabled><small>Email changes are not offered here.</small></label>'.$this->select('is_active','Account status',['1'=>'Active','0'=>'Disabled'],(string)$u['is_active']).'<label class="pa-check"><input type="checkbox" name="revoke_sessions" value="1"><span>Revoke all active API sessions</span></label><div class="pa-form-actions"><button class="pa-btn primary">Save user</button></div></form>';
  else $body.='<div class="pa-readonly"><b>'.$this->e($u['name']).'</b><p>'.$this->e($u['email']).'</p><p>Created '.$this->e($u['created_at']).'</p></div>';
  $body.='</section><section class="pa-panel"><div class="pa-panel-head"><div><h3>Account summary</h3><p>Global identity information</p></div></div><div class="pa-info-grid"><div><small>Created</small><b>'.$this->e($u['created_at']).'</b></div><div><small>Updated</small><b>'.$this->e($u['updated_at']).'</b></div><div><small>Linked centres</small><b>'.count($d['memberships']).'</b></div><div><small>API sessions</small><b>'.count($d['api_sessions']).'</b></div></div></section></div>';
  $cards='';foreach($d['memberships'] as $m){$perms=$m['permissions']??null;if(is_string($perms))$perms=json_decode($perms,true);$text=is_array($perms)?json_encode($perms,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES):'';
   $cards.='<section class="pa-panel"><div class="pa-panel-head"><div><h3><a class="pa-link" href="/platform-admin/tenants/'.(int)$m['tenant_id'].'">'.$this->e($m['tenant_name']).'</a></h3><p>Centre #'.(int)$m['tenant_id'].' · '.$this->badge((string)$m['tenant_status']).'</p></div>'.$this->badge((string)$m['status']).'</div>';
   if($this->can('users.update'))$cards.='<form method="post" action="/platform-admin/users/'.$id.'/memberships/'.(int)$m['membership_id'].'/save" class="pa-form-grid">'.$this->csrfField().$this->select('role','Centre role',['owner'=>'Owner','admin'=>'Admin','manager'=>'Manager','teacher'=>'Teacher','accountant'=>'Accountant','staff'=>'Staff'],$m['role']).$this->select('status','Membership status',['active'=>'Active','suspended'=>'Suspended','removed'=>'Removed','invited'=>'Invited'],$m['status']).'<label class="pa-field wide"><span>Permission overrides · JSON array; blank uses role defaults</span><textarea name="permissions" rows="3">'.$this->e($text).'</textarea></label><div class="pa-form-actions"><button class="pa-btn primary">Update membership</button></div></form>';
   else $cards.='<p class="pa-muted">Role: '.$this->e($m['role']).' · Status: '.$this->e($m['status']).'</p>';$cards.='</section>';
  }
  $body.='<div class="pa-section-heading"><div><h3>Tuition-centre memberships</h3><p>Role and permission changes are scoped to one centre.</p></div></div><div class="pa-memberships">'.$cards.'</div>';
  $sessions='';foreach($d['api_sessions'] as $s)$sessions.='<tr><td>#'.(int)$s['id'].'</td><td>Centre #'.(int)$s['tenant_id'].'</td><td>'.$this->e($s['created_at']).'</td><td>'.$this->e($s['last_used_at']??'—').'</td><td>'.$this->e($s['expires_at']).'</td></tr>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>API sessions</h3><p>Only session metadata is shown, never bearer tokens.</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Session</th><th>Centre</th><th>Created</th><th>Last used</th><th>Expires</th></tr></thead><tbody>'.$sessions.($sessions===''?$this->emptyRow(5):'').'</tbody></table></div></section>';
  $this->page('User · '.$u['name'],$body);
 }
 private function saveUser(int $id):never{$this->verifyCsrf();$this->guard('users.update');try{$d=$_POST;$d['is_active']=(string)($d['is_active']??'')==='1';$d['revoke_sessions']=isset($d['revoke_sessions']);PlatformAdminService::updateUser($id,$d,$this->admin);$this->flash('success','User account updated.');}catch(\Throwable $e){$this->flash('error',$e->getMessage());}Response::redirect('/platform-admin/users/'.$id);}
 private function saveMembership(int $id,int $mid):never{$this->verifyCsrf();$this->guard('users.update');try{$d=$_POST;$raw=trim((string)($d['permissions']??''));if($raw==='')$d['permissions']=null;else{$p=json_decode($raw,true);if(!is_array($p))throw new RuntimeException('Permission overrides must be a valid JSON array.');$d['permissions']=$p;}PlatformAdminService::updateMembership($id,$mid,$d,$this->admin);$this->flash('success','Centre membership updated.');}catch(\Throwable $e){$this->flash('error',$e->getMessage());}Response::redirect('/platform-admin/users/'.$id);}

 private function plans():never {
  $this->guard('plans.read');$filter=(string)($_GET['is_active']??'');$plans=PlatformAdminService::plans(['is_active'=>$filter]);$rows='';
  foreach($plans as $p){$name=$this->can('plans.manage')?'<a class="pa-link" href="/platform-admin/plans/'.rawurlencode($p['plan_code']).'/edit">'.$this->e($p['name']).'</a>':'<b>'.$this->e($p['name']).'</b>';
   $rows.='<tr><td>'.$name.'<small>'.$this->e($p['plan_code']).'</small></td><td>'.$this->e($p['description']??'—').'</td><td><b>'.$this->e($p['monthly_price']===null?'—':$this->money($p['monthly_price'])).'</b><small>Annual: '.$this->e($p['annual_price']===null?'Not configured':$this->money($p['annual_price'])).'</small></td><td>'.$this->e($p['max_students']===null?'Unlimited':number_format($p['max_students'])).'</td><td>'.$this->e($p['max_staff']===null?'Unlimited':number_format($p['max_staff'])).'</td><td>'.$this->badge($p['is_active']?'active':'inactive').'</td><td>'.$this->e($p['razorpay_monthly_configured']?'Monthly configured':'Monthly pending').'</td></tr>';
  }
  $action=$this->can('plans.manage')?'<a class="pa-btn primary" href="/platform-admin/plans/new">＋ Create plan</a>':'';
  $body=$this->pageHeader('COMMERCIAL CATALOGUE','Plan management','Configure subscription pricing, quotas and feature flags. Changes affect future checkouts.',$action);
  $body.='<form method="get" class="pa-filter compact" action="/platform-admin/plans">'.$this->select('is_active','Plan status',[''=>'All plans','1'=>'Active','0'=>'Inactive'],$filter).'<div class="pa-filter-actions"><button class="pa-btn primary">Filter</button><a class="pa-btn quiet" href="/platform-admin/plans">Reset</a></div></form>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Subscription catalogue</h3><p>'.count($plans).' plans</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Plan</th><th>Description</th><th>Pricing</th><th>Students</th><th>Staff</th><th>Status</th><th>Razorpay</th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(7):'').'</tbody></table></div></section>';
  $this->page('Plan Management',$body);
 }
 private function planForm(?string $code):never {
  $this->guard('plans.manage');$plan=$code===null?null:PlatformAdminService::planDetail($code)['plan'];$title=$plan?'Edit '.$plan['name']:'Create subscription plan';$action=$plan?'/platform-admin/plans/'.$this->e($code).'/save':'/platform-admin/plans/create';$features=json_encode($plan['feature_flags']??[],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)?:'{}';
  $body=$this->pageHeader('PLAN CONFIGURATION',$title,'Configure pricing, student/staff quotas and JSON feature flags.');
  $body.='<div class="pa-back"><a href="/platform-admin/plans">← Plan catalogue</a>'.($plan?'<span>'.(int)PlatformAdminService::planDetail($code)['assigned_tuition_centres'].' assigned centres</span>':'').'</div>';
  $body.='<section class="pa-panel"><form method="post" action="'.$action.'" class="pa-form-grid">'.$this->csrfField();
  $body.=$plan?'<label class="pa-field"><span>Plan code</span><input value="'.$this->e($plan['plan_code']).'" disabled></label>':$this->field('plan_code','Plan code','','text','required pattern="[a-z0-9][a-z0-9_-]{1,39}" placeholder="starter"');
  $body.=$this->field('name','Plan name',$plan['name']??'').$this->field('description','Description',$plan['description']??'').$this->field('monthly_price','Monthly price (INR)',$plan['monthly_price']??'','number','min="0" step="0.01"').$this->field('annual_price','Annual price (INR)',$plan['annual_price']??'','number','min="0" step="0.01"').$this->field('max_students','Maximum students',$plan['max_students']??'','number','min="0" step="1" placeholder="Blank = unlimited"').$this->field('max_staff','Maximum staff',$plan['max_staff']??'','number','min="0" step="1" placeholder="Blank = unlimited"');
  $body.=$this->select('is_active','Visibility',['1'=>'Active / visible','0'=>'Inactive / hidden'],$plan?(!empty($plan['is_active'])?'1':'0'):'1');
  $body.='<label class="pa-field wide"><span>Feature flags (JSON object)</span><textarea name="feature_flags" rows="9" spellcheck="false">'.$this->e($features).'</textarea><small>Example: {"whatsapp_reminders":true,"ai_assistant":false,"advanced_reports":true}</small></label><div class="pa-form-actions"><a class="pa-btn quiet" href="/platform-admin/plans">Cancel</a><button class="pa-btn primary">'.($plan?'Save changes':'Create plan').'</button></div></form></section>';
  if($plan&&$code!=='pilot')$body.='<section class="pa-panel pa-danger"><div><h3>Deactivate or delete plan</h3><p>Assigned plans are deactivated to preserve existing subscriptions. The Pilot plan is protected.</p></div><form method="post" action="/platform-admin/plans/'.$this->e($code).'/remove" data-confirm="Remove this plan? Assigned plans will be deactivated.">'.$this->csrfField().'<button class="pa-btn danger">Deactivate / delete plan</button></form></section>';
  $this->page($title,$body);
 }
 private function planPayload():array{$d=$_POST;$d['is_active']=(string)($d['is_active']??'0')==='1';$p=json_decode((string)($d['feature_flags']??'{}'),true);if(!is_array($p))throw new RuntimeException('Feature flags must be valid JSON.');$d['feature_flags']=$p;foreach(['monthly_price','annual_price','max_students','max_staff'] as $k)if(!isset($d[$k])||$d[$k]==='')$d[$k]=null;return $d;}
 private function createPlan():never{$this->verifyCsrf();$this->guard('plans.manage');try{$p=PlatformAdminService::createPlan($this->planPayload(),$this->admin);$this->flash('success','Plan created.');Response::redirect('/platform-admin/plans/'.$p['plan_code'].'/edit');}catch(\Throwable $e){$this->flash('error',$e->getMessage());Response::redirect('/platform-admin/plans/new');}}
 private function savePlan(string $code):never{$this->verifyCsrf();$this->guard('plans.manage');try{PlatformAdminService::updatePlan($code,$this->planPayload(),$this->admin);$this->flash('success','Plan updated. Price changes refresh the provider plan for future checkouts.');}catch(\Throwable $e){$this->flash('error',$e->getMessage());}Response::redirect('/platform-admin/plans/'.$code.'/edit');}
 private function removePlan(string $code):never{$this->verifyCsrf();$this->guard('plans.manage');try{$r=PlatformAdminService::deletePlan($code,$this->admin);$this->flash('success',$r['deactivated']?'Plan deactivated because centres use it.':'Unused plan deleted.');}catch(\Throwable $e){$this->flash('error',$e->getMessage());}Response::redirect('/platform-admin/plans');}

 private function subscriptions():never {
  $this->guard('subscriptions.read');$f=['q'=>trim((string)($_GET['q']??'')),'status'=>(string)($_GET['status']??''),'plan_code'=>(string)($_GET['plan_code']??''),'page'=>max(1,(int)($_GET['page']??1)),'per_page'=>25];$r=PlatformAdminService::subscriptions($f);$rows='';
  foreach($r['items'] as $s)$rows.='<tr><td><a class="pa-link" href="/platform-admin/subscriptions/'.(int)$s['tenant_id'].'">'.$this->e($s['tenant_name']).'</a><small>Centre #'.(int)$s['tenant_id'].' · '.$this->e($s['owner_name']??'').'</small></td><td>'.$this->e($s['plan_name']).'</td><td>'.$this->badge((string)$s['status']).'</td><td>'.$this->e(ucfirst((string)$s['billing_interval'])).'</td><td>'.$this->e($s['trial_ends_at']??'—').'</td><td>'.$this->e($s['current_period_ends_at']??'—').'</td><td class="pa-mono">'.$this->e($s['external_subscription_id']??'—').'</td><td><a class="pa-btn quiet small" href="/platform-admin/subscriptions/'.(int)$s['tenant_id'].'">Manage</a></td></tr>';
  $po=[];foreach(PlatformAdminService::plans() as $p)$po[$p['plan_code']]=$p['name'];
  $body=$this->pageHeader('RECURRING BILLING','Subscription management','Review tenant plans, trial periods, provider IDs and renewal windows.');
  $body.='<form method="get" class="pa-filter" action="/platform-admin/subscriptions">'.$this->field('q','Search subscription',$f['q'],'search','placeholder="Centre, email, ID or provider ID"').$this->select('status','Status',[''=>'All statuses','trial'=>'Trial','active'=>'Active','past_due'=>'Past due','suspended'=>'Suspended','cancelled'=>'Cancelled','expired'=>'Expired'],$f['status']).$this->select('plan_code','Plan',[''=>'All plans']+$po,$f['plan_code']).'<div class="pa-filter-actions"><button class="pa-btn primary">Apply</button><a class="pa-btn quiet" href="/platform-admin/subscriptions">Reset</a></div></form>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>All subscriptions</h3><p>'.number_format((int)$r['pagination']['total']).' records</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Tuition centre</th><th>Plan</th><th>Status</th><th>Interval</th><th>Trial ends</th><th>Period ends</th><th>Provider ID</th><th></th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(8):'').'</tbody></table></div>'.$this->pagination($r['pagination'],'/platform-admin/subscriptions',$f).'</section>';
  $this->page('Subscriptions',$body);
 }
 private function subscription(int $tenantId):never {
  $this->guard('subscriptions.read');$d=PlatformAdminService::subscriptionDetail($tenantId);$s=$d['subscription'];$po=[];
  foreach(PlatformAdminService::plans() as $p)$po[$p['plan_code']]=$p['name'].($p['monthly_price']===null?'':' · '.$this->money($p['monthly_price']).'/mo');
  if(!isset($po[$s['plan_code']]))$po[$s['plan_code']]=$s['plan_name'].' (inactive)';
  $fmt=static function($v):string{if(!$v)return '';try{return (new DateTimeImmutable((string)$v,new DateTimeZone('UTC')))->format('Y-m-d\TH:i');}catch(\Throwable){return ''; }};
  $body='<div class="pa-back"><a href="/platform-admin/subscriptions">← All subscriptions</a><a href="/platform-admin/tenants/'.$tenantId.'">Centre profile →</a></div>'.$this->pageHeader('SUBSCRIPTION DETAIL',(string)$s['tenant_name'],'Centre #'.$tenantId.' · Provider lifecycle and manual overrides.');
  $body.='<div class="pa-two-col"><section class="pa-panel"><div class="pa-panel-head"><div><h3>'.$this->e($s['plan_name']).'</h3><p>'.$this->e($s['billing_interval']).' · '.($s['external_subscription_id']?'Provider-managed':'Manual / trial record').'</p></div>'.$this->badge((string)$s['status']).'</div><div class="pa-info-grid"><div><small>Centre status</small><b>'.$this->e($s['tenant_status']).'</b></div><div><small>Owner email</small><b>'.$this->e($s['contact_email']??'—').'</b></div><div><small>Monthly price</small><b>'.$this->e($s['monthly_price']===null?'—':$this->money($s['monthly_price'])).'</b></div><div><small>Annual price</small><b>'.$this->e($s['annual_price']===null?'—':$this->money($s['annual_price'])).'</b></div></div></section>';
  if($this->can('subscriptions.update'))$body.='<section class="pa-panel"><div class="pa-panel-head"><div><h3>Manual subscription controls</h3><p>Every override requires a reason and is audited.</p></div></div><form method="post" action="/platform-admin/subscriptions/'.$tenantId.'/save" class="pa-form-grid">'.$this->csrfField().$this->select('plan_code','Plan',$po,$s['plan_code']).$this->select('status','Status',['trial'=>'Trial','active'=>'Active','past_due'=>'Past due','suspended'=>'Suspended','cancelled'=>'Cancelled','expired'=>'Expired'],$s['status']).$this->select('billing_interval','Interval',['monthly'=>'Monthly','annual'=>'Annual','custom'=>'Custom'],$s['billing_interval']).$this->field('starts_at','Starts at (UTC)',$fmt($s['starts_at']??null),'datetime-local').$this->field('trial_ends_at','Trial ends (UTC)',$fmt($s['trial_ends_at']??null),'datetime-local').$this->field('current_period_starts_at','Period starts (UTC)',$fmt($s['current_period_starts_at']??null),'datetime-local').$this->field('current_period_ends_at','Period ends (UTC)',$fmt($s['current_period_ends_at']??null),'datetime-local').$this->field('grace_ends_at','Grace ends (UTC)',$fmt($s['grace_ends_at']??null),'datetime-local').'<label class="pa-field wide"><span>Reason (required)</span><textarea name="reason" rows="2" required minlength="5" placeholder="Example: approved 14-day trial extension"></textarea></label><div class="pa-form-actions"><button class="pa-btn primary">Save subscription</button></div></form></section>';
  else $body.='<section class="pa-panel"><h3>Read-only access</h3><p class="pa-muted">Your role cannot change subscription settings.</p></section>';
  $body.='</div><section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Billing events</h3><p>Razorpay checkout verification and webhook activity</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Event</th><th>Provider event ID</th><th>Amount</th><th>Status</th><th>Processed</th><th>Created</th></tr></thead><tbody>';
  foreach($d['billing_events'] as $e)$body.='<tr><td>'.$this->e($e['event_type']).'</td><td class="pa-mono">'.$this->e($e['provider_event_id']??'—').'</td><td>'.$this->e($e['amount']===null?'—':$this->money($e['amount'])).' '.$this->e($e['currency']).'</td><td>'.$this->badge((string)$e['status']).'</td><td>'.$this->e($e['processed_at']??'—').'</td><td>'.$this->e($e['created_at']).'</td></tr>';
  $body.='</tbody></table></div></section>';$this->page('Subscription · '.$s['tenant_name'],$body);
 }
 private function saveSubscription(int $id):never {
  $this->verifyCsrf();$this->guard('subscriptions.update');
  try{$d=$_POST;foreach(['starts_at','trial_ends_at','current_period_starts_at','current_period_ends_at','grace_ends_at'] as $k)if(($d[$k]??'')==='')$d[$k]=null;PlatformAdminService::updateSubscription($id,$d,$this->admin);$this->flash('success','Subscription updated and override audited.');}
  catch(\Throwable $e){$this->flash('error',$e->getMessage());}
  Response::redirect('/platform-admin/subscriptions/'.$id);
 }

 private function auditLogs():never {
  $this->guard('audit.read');$f=['admin_id'=>$_GET['admin_id']??'','entity_type'=>$_GET['entity_type']??'','action'=>$_GET['action']??'','page'=>max(1,(int)($_GET['page']??1)),'per_page'=>25];$r=PlatformAdminService::auditLogs($f);$rows='';
  foreach($r['items'] as $a)$rows.='<tr><td>'.$this->e($a['created_at']).'</td><td><b>'.$this->e($a['admin_name']??'Deleted admin').'</b><small>'.$this->e($a['admin_email']??'').'</small></td><td class="pa-mono">'.$this->e($a['action']).'</td><td>'.$this->e($a['entity_type']).' · '.$this->e($a['entity_id']??'—').'</td><td>'.$this->e($a['summary']).'</td><td>'.$this->e($a['ip_address']??'—').'</td></tr>';
  $body=$this->pageHeader('SECURITY & COMPLIANCE','Audit logs','Search Super Admin sign-ins and sensitive platform changes.');
  $body.='<form method="get" class="pa-filter compact" action="/platform-admin/audit-logs">'.$this->field('admin_id','Admin ID',$f['admin_id'],'number').$this->field('entity_type','Entity type',$f['entity_type'],'text','placeholder="tuition_centre, user, plan"').$this->field('action','Action contains',$f['action'],'search').'<div class="pa-filter-actions"><button class="pa-btn primary">Filter</button><a class="pa-btn quiet" href="/platform-admin/audit-logs">Reset</a></div></form>';
  $body.='<section class="pa-panel pa-section"><div class="pa-panel-head"><div><h3>Administrator activity</h3><p>'.number_format((int)$r['pagination']['total']).' log entries</p></div></div><div class="pa-table-wrap"><table class="pa-table"><thead><tr><th>Timestamp</th><th>Admin</th><th>Action</th><th>Entity</th><th>Summary</th><th>IP</th></tr></thead><tbody>'.$rows.($rows===''?$this->emptyRow(6):'').'</tbody></table></div>'.$this->pagination($r['pagination'],'/platform-admin/audit-logs',$f).'</section>';
  $this->page('Audit Logs',$body);
 }
}
