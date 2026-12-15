<?php
declare(strict_types=1);
namespace Ucc\Services;

use RuntimeException;
use Ucc\Core\Database;
use Ucc\Core\TenantContext;

/**
 * Razorpay Subscriptions integration.
 *
 * API secrets stay on the PHP server. This class does not trust checkout
 * callback fields until the HMAC signature has been verified.
 */
final class RazorpayService {
 private const API_BASE='https://api.razorpay.com/v1';

 private static function config(string $key):string {
  $value=trim((string)($_ENV[$key]??getenv($key)?:''));
  if($value==='')throw new RuntimeException('Razorpay is not configured on the server.');
  return $value;
 }

 private static function utcTimestamp(mixed $value):?int {
  if($value===null||$value==='')return null;
  try{return (new \\DateTimeImmutable((string)$value,new \\DateTimeZone('UTC')))->getTimestamp();}
  catch(\\Throwable){return null;}
 }

 private static function hasUnexpiredSubscription(array $row):bool {
  if(empty($row['external_subscription_id']))return false;
  $now=time();
  $period=self::utcTimestamp($row['current_period_ends_at']??null);
  $trial=self::utcTimestamp($row['trial_ends_at']??null);
  $grace=self::utcTimestamp($row['grace_ends_at']??null);
  return match((string)($row['status']??'')){
   'created'=>true,
   'active'=>$period===null||$period>=$now,
   'trial'=>$trial===null||$trial>=$now,
   'past_due'=>$grace!==null&&$grace>=$now,
   'cancelled'=>$period!==null&&$period>=$now,
   default=>false
  };
 }

 private static function request(string $method,string $path,?array $payload=null):array {
  $keyId=self::config('RAZORPAY_KEY_ID');
  $secret=self::config('RAZORPAY_KEY_SECRET');
  if(!function_exists('curl_init'))throw new RuntimeException('PHP cURL extension is required for Razorpay integration.');
  $ch=curl_init(self::API_BASE.$path);
  if($ch===false)throw new RuntimeException('Could not initialize Razorpay API request.');
  $headers=['Accept: application/json','Content-Type: application/json'];
  curl_setopt_array($ch,[
   CURLOPT_RETURNTRANSFER=>true,
   CURLOPT_CUSTOMREQUEST=>strtoupper($method),
   CURLOPT_HTTPHEADER=>$headers,
   CURLOPT_USERPWD=>$keyId.':'.$secret,
   CURLOPT_TIMEOUT=>20,
   CURLOPT_CONNECTTIMEOUT=>8,
   CURLOPT_SSL_VERIFYPEER=>true,
   CURLOPT_SSL_VERIFYHOST=>2
  ]);
  if($payload!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
  $body=curl_exec($ch);
  $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
  $curlError=curl_error($ch);
  curl_close($ch);
  if($body===false)throw new RuntimeException('Razorpay API network error: '.($curlError?:'unknown error'));
  $decoded=json_decode((string)$body,true);
  if(!is_array($decoded))throw new RuntimeException('Razorpay returned an invalid response.');
  if($status<200||$status>=300){
   $message=(string)($decoded['error']['description']??$decoded['error']['reason']??'Razorpay API request failed.');
   error_log('Razorpay API '.$status.': '.$message);
   throw new RuntimeException('Razorpay request failed: '.$message);
  }
  return $decoded;
 }

 public static function plans():array {
  $q=Database::connection()->query("SELECT plan_code,name,description,monthly_price,annual_price,max_students,max_staff,feature_flags FROM tenant_plans WHERE is_active=1 AND plan_code<>'pilot' ORDER BY monthly_price ASC");
  $rows=$q->fetchAll(\PDO::FETCH_ASSOC);
  foreach($rows as &$row){
   $row['monthly_price']=$row['monthly_price']===null?null:(float)$row['monthly_price'];
   $row['annual_price']=$row['annual_price']===null?null:(float)$row['annual_price'];
   $row['max_students']=$row['max_students']===null?null:(int)$row['max_students'];
   $row['max_staff']=$row['max_staff']===null?null:(int)$row['max_staff'];
   $row['feature_flags']=is_string($row['feature_flags'])?json_decode($row['feature_flags'],true):($row['feature_flags']??[]);
  }
  unset($row);
  return $rows;
 }

 public static function createSubscription(string $planCode,string $interval,array $user):array {
  if(!in_array($interval,['monthly','annual'],true))throw new RuntimeException('Billing interval must be monthly or annual.');
  $tenantId=TenantContext::id();
  $db=Database::connection();
  $q=$db->prepare("SELECT plan_code,name,monthly_price,annual_price,razorpay_monthly_plan_id,razorpay_annual_plan_id,razorpay_monthly_plan_amount,razorpay_annual_plan_amount FROM tenant_plans WHERE plan_code=? AND is_active=1 LIMIT 1");
  $q->execute([$planCode]);$plan=$q->fetch(\PDO::FETCH_ASSOC);
  if(!$plan||$planCode==='pilot')throw new RuntimeException('Selected plan is not available for purchase.');
  $price=$plan[$interval.'_price'];
  if($price===null||(float)$price<=0)throw new RuntimeException('This billing interval is not configured for the selected plan.');

  // Reuse a pending Razorpay subscription so a user can resume Checkout after
  // closing the app. Active/trial/past-due subscriptions cannot be duplicated.
  $existing=$db->prepare("SELECT plan_code,billing_interval,status,external_subscription_id,current_period_ends_at,trial_ends_at,grace_ends_at FROM tenant_subscriptions WHERE tenant_id=? LIMIT 1");
  $existing->execute([$tenantId]);$current=$existing->fetch(\PDO::FETCH_ASSOC);
  if($current && !empty($current['external_subscription_id'])){
   $currentStatus=(string)$current['status'];
   if($currentStatus==='created'){
    if((string)$current['plan_code']!==$planCode||(string)$current['billing_interval']!==$interval){
     throw new RuntimeException('A subscription checkout is already in progress. Continue the existing plan checkout first.');
    }
    $keyId=self::config('RAZORPAY_KEY_ID');
    $subscriptionId=(string)$current['external_subscription_id'];
    return [
     'provider'=>'razorpay','key_id'=>$keyId,'subscription_id'=>$subscriptionId,
     'plan'=>['code'=>$planCode,'name'=>$plan['name'],'amount'=>(float)$price,'currency'=>'INR','interval'=>$interval],
     'checkout'=>[
      'key'=>$keyId,'subscription_id'=>$subscriptionId,'name'=>'UCC Tuition Manager',
      'description'=>$plan['name'].' plan - '.ucfirst($interval),
      'prefill'=>['name'=>(string)($user['name']??''),'email'=>(string)($user['email']??'')]
     ],
     'message'=>'Resuming the existing Razorpay Checkout session.'
    ];
   }
   if(self::hasUnexpiredSubscription($current)){
    throw new RuntimeException('This tuition centre already has a current subscription. New checkout is available after its paid or grace period ends.');
   }
  }

  $amountPaise=(int)round((float)$price*100);
  $idField=$interval==='monthly'?'razorpay_monthly_plan_id':'razorpay_annual_plan_id';
  $amountField=$interval==='monthly'?'razorpay_monthly_plan_amount':'razorpay_annual_plan_amount';
  $planId=(string)($plan[$idField]??'');
  if($planId===''||(int)($plan[$amountField]??0)!==$amountPaise){
   $remotePlan=self::request('POST','/plans',[
    'period'=>$interval==='monthly'?'monthly':'yearly',
    'interval'=>1,
    'item'=>[
     'name'=>'UCC '.$plan['name'].' - '.ucfirst($interval),
     'amount'=>$amountPaise,
     'currency'=>'INR',
     'description'=>'UCC Tuition Manager '.$plan['name'].' subscription'
    ],
    'notes'=>['ucc_plan_code'=>$planCode,'ucc_billing_interval'=>$interval]
   ]);
   $planId=(string)($remotePlan['id']??'');
   if($planId==='')throw new RuntimeException('Razorpay did not return a plan ID.');
   $db->prepare("UPDATE tenant_plans SET {$idField}=?,{$amountField}=? WHERE plan_code=?")->execute([$planId,$amountPaise,$planCode]);
  }

  $subscription=self::request('POST','/subscriptions',[
   'plan_id'=>$planId,
   'total_count'=>$interval==='monthly'?120:10,
   'customer_notify'=>1,
   'notes'=>[
    'ucc_tenant_id'=>(string)$tenantId,
    'ucc_plan_code'=>$planCode,
    'ucc_billing_interval'=>$interval,
    'ucc_user_id'=>(string)($user['id']??'')
   ]
  ]);
  $subscriptionId=(string)($subscription['id']??'');
  if($subscriptionId==='')throw new RuntimeException('Razorpay did not return a subscription ID.');

  $status=self::mapStatus((string)($subscription['status']??'created'));
  $starts=self::timestampToSql($subscription['start_at']??null);
  $periodStart=self::timestampToSql($subscription['current_start']??null);
  $periodEnd=self::timestampToSql($subscription['current_end']??$subscription['charge_at']??null);
  $metadata=json_encode(['provider'=>'razorpay','plan_id'=>$planId,'checkout_status'=>$subscription['status']??'created'],JSON_UNESCAPED_SLASHES);
  $db->prepare("INSERT INTO tenant_subscriptions(tenant_id,plan_code,status,billing_interval,starts_at,current_period_starts_at,current_period_ends_at,external_subscription_id,metadata)
   VALUES(?,?,?,?,?,?,?,?,?)
   ON DUPLICATE KEY UPDATE plan_code=VALUES(plan_code),status=VALUES(status),billing_interval=VALUES(billing_interval),starts_at=VALUES(starts_at),current_period_starts_at=VALUES(current_period_starts_at),current_period_ends_at=VALUES(current_period_ends_at),cancelled_at=NULL,external_subscription_id=VALUES(external_subscription_id),metadata=VALUES(metadata)")
   ->execute([$tenantId,$planCode,$status,$interval,$starts,$periodStart,$periodEnd,$subscriptionId,$metadata]);

  $keyId=self::config('RAZORPAY_KEY_ID');
  return [
   'provider'=>'razorpay','key_id'=>$keyId,'subscription_id'=>$subscriptionId,
   'plan'=>['code'=>$planCode,'name'=>$plan['name'],'amount'=>(float)$price,'currency'=>'INR','interval'=>$interval],
   'checkout'=>[
    'key'=>$keyId,'subscription_id'=>$subscriptionId,'name'=>'UCC Tuition Manager',
    'description'=>$plan['name'].' plan - '.ucfirst($interval),
    'prefill'=>['name'=>(string)($user['name']??''),'email'=>(string)($user['email']??'')]
   ],
   'message'=>'Subscription created. Complete Razorpay Checkout, then send its response to the verification endpoint.'
  ];
 }

 public static function verifyCheckout(string $subscriptionId,string $paymentId,string $signature):array {
  if($subscriptionId===''||$paymentId===''||$signature==='')throw new RuntimeException('Subscription ID, payment ID and signature are required.');
  $tenantId=TenantContext::id();
  $q=Database::connection()->prepare('SELECT plan_code,billing_interval,external_subscription_id FROM tenant_subscriptions WHERE tenant_id=? LIMIT 1');
  $q->execute([$tenantId]);$local=$q->fetch(\PDO::FETCH_ASSOC);
  if(!$local||!hash_equals((string)$local['external_subscription_id'],$subscriptionId))throw new RuntimeException('Subscription does not belong to the current tuition centre.');
  $expected=hash_hmac('sha256',$paymentId.'|'.$subscriptionId,self::config('RAZORPAY_KEY_SECRET'));
  if(!hash_equals($expected,$signature))throw new RuntimeException('Razorpay checkout signature verification failed.');

  // Fetch the authoritative subscription snapshot before granting paid access.
  $remote=self::request('GET','/subscriptions/'.rawurlencode($subscriptionId));
  $remoteStatus=(string)($remote['status']??'');
  if(!in_array($remoteStatus,['authenticated','active'],true))throw new RuntimeException('Razorpay subscription is not in an authorised state.');
  $status='active';
  $periodStart=self::timestampToSql($remote['current_start']??$remote['start_at']??time());
  $periodEnd=self::timestampToSql($remote['current_end']??$remote['charge_at']??null);
  $db=Database::connection();$db->beginTransaction();
  try{
   $db->prepare("UPDATE tenant_subscriptions SET status=?,starts_at=COALESCE(starts_at,?),current_period_starts_at=COALESCE(?,current_period_starts_at),current_period_ends_at=COALESCE(?,current_period_ends_at),external_customer_id=COALESCE(?,external_customer_id),grace_ends_at=NULL WHERE tenant_id=? AND external_subscription_id=?")
    ->execute([$status,$periodStart,$periodStart,$periodEnd,$remote['customer_id']??null,$tenantId,$subscriptionId]);
   $payload=json_encode(['subscription_id'=>$subscriptionId,'payment_id'=>$paymentId,'remote_status'=>$remoteStatus],JSON_UNESCAPED_SLASHES);
   $db->prepare("INSERT IGNORE INTO tenant_billing_events(tenant_id,provider,event_type,provider_event_id,amount,currency,status,payload,processed_at) VALUES(?,'razorpay','checkout.signature_verified',?,NULL,'INR','processed',?,UTC_TIMESTAMP())")
    ->execute([$tenantId,'checkout:'.$paymentId,$payload]);
   $db->commit();
  }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
  return ['verified'=>true,'subscription_id'=>$subscriptionId,'payment_id'=>$paymentId,'status'=>'active','plan_code'=>$local['plan_code']];
 }

 public static function handleWebhook(string $rawBody,string $signature,?string $eventId):array {
  if($rawBody==='')throw new RuntimeException('Empty Razorpay webhook payload.');
  $expected=hash_hmac('sha256',$rawBody,self::config('RAZORPAY_WEBHOOK_SECRET'));
  if($signature===''||!hash_equals($expected,$signature))throw new RuntimeException('Invalid Razorpay webhook signature.');
  $event=json_decode($rawBody,true);
  if(!is_array($event))throw new RuntimeException('Invalid Razorpay webhook JSON.');
  $eventType=(string)($event['event']??'unknown');
  $subscription=$event['payload']['subscription']['entity']??[];
  $payment=$event['payload']['payment']['entity']??[];
  $subscriptionId=(string)($subscription['id']??$payment['subscription_id']??'');
  if($subscriptionId==='')return ['received'=>true,'matched'=>false,'event'=>$eventType];
  $db=Database::connection();
  $q=$db->prepare('SELECT tenant_id FROM tenant_subscriptions WHERE external_subscription_id=? LIMIT 1');
  $q->execute([$subscriptionId]);$tenantId=$q->fetchColumn();
  if($tenantId===false){
   $noteTenant=(int)($subscription['notes']['ucc_tenant_id']??0);
   if($noteTenant>0)$tenantId=$noteTenant;
  }
  if($tenantId===false||$tenantId===null||(int)$tenantId<=0)return ['received'=>true,'matched'=>false,'event'=>$eventType];
  $tenantId=(int)$tenantId;
  $providerEventId=trim((string)$eventId);
  if($providerEventId==='')$providerEventId=hash('sha256',$rawBody);
  $mapped=self::webhookStatus($eventType);
  $amount=isset($payment['amount'])?(float)$payment['amount']/100:null;
  $currency=(string)($payment['currency']??'INR');
  $db->beginTransaction();
  try{
   $payload=json_encode($event,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
   $insert=$db->prepare("INSERT IGNORE INTO tenant_billing_events(tenant_id,provider,event_type,provider_event_id,amount,currency,status,payload,processed_at) VALUES(?,'razorpay',?,?,?,?,'processed',?,UTC_TIMESTAMP())");
   $insert->execute([$tenantId,$eventType,$providerEventId,$amount,$currency,$payload]);
   if($insert->rowCount()===0){$db->commit();return ['received'=>true,'duplicate'=>true,'event'=>$eventType];}
   if($mapped!==null){
    $periodStart=self::timestampToSql($subscription['current_start']??null);
    $periodEnd=self::timestampToSql($subscription['current_end']??$subscription['charge_at']??null);
    $grace=$mapped==='past_due'?gmdate('Y-m-d H:i:s',time()+259200):null;
    $db->prepare("UPDATE tenant_subscriptions SET status=?,current_period_starts_at=COALESCE(?,current_period_starts_at),current_period_ends_at=COALESCE(?,current_period_ends_at),grace_ends_at=?,cancelled_at=IF(?='cancelled',UTC_TIMESTAMP(),cancelled_at),external_customer_id=COALESCE(?,external_customer_id) WHERE tenant_id=? AND external_subscription_id=?")
     ->execute([$mapped,$periodStart,$periodEnd,$grace,$mapped,$subscription['customer_id']??null,$tenantId,$subscriptionId]);
   }
   $db->commit();
  }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
  return ['received'=>true,'matched'=>true,'event'=>$eventType,'status'=>$mapped];
 }

 public static function status():?array {
  $q=Database::connection()->prepare("SELECT s.plan_code,p.name AS plan_name,s.status,s.billing_interval,s.starts_at,s.current_period_starts_at,s.current_period_ends_at,s.trial_ends_at,s.grace_ends_at,s.cancelled_at,s.external_subscription_id FROM tenant_subscriptions s JOIN tenant_plans p ON p.plan_code=s.plan_code WHERE s.tenant_id=? LIMIT 1");
  $q->execute([TenantContext::id()]);$row=$q->fetch(\PDO::FETCH_ASSOC);
  if(!$row)return null;
  $row['subscription_locked']=self::hasUnexpiredSubscription($row);
  $row['access_locked']=!PlanLimitService::canManageRecords(TenantContext::id());
  unset($row['external_subscription_id']);
  return $row;
 }

 public static function verifyCheckoutSignature(string $subscriptionId,string $paymentId,string $signature,string $secret):bool {
  if($subscriptionId===''||$paymentId===''||$signature===''||$secret==='')return false;
  return hash_equals(hash_hmac('sha256',$paymentId.'|'.$subscriptionId,$secret),$signature);
 }

 public static function verifyWebhookSignature(string $rawBody,string $signature,string $secret):bool {
  if($rawBody===''||$signature===''||$secret==='')return false;
  return hash_equals(hash_hmac('sha256',$rawBody,$secret),$signature);
 }

 private static function webhookStatus(string $event):?string {
  return match($event){
   'subscription.activated','subscription.charged','subscription.resumed'=>'active',
   'payment.failed'=>'past_due',
   'subscription.halted','subscription.paused'=>'suspended',
   'subscription.cancelled','subscription.completed'=>'cancelled',
   default=>null
  };
 }

 private static function mapStatus(string $status):string {
  return match($status){
   'active','authenticated'=>'active',
   'created'=>'created',
   'halted','paused'=>'suspended',
   'cancelled','completed','expired'=>'cancelled',
   'pending'=>'past_due',
   default=>'suspended'
  };
 }

 private static function timestampToSql(mixed $value):?string {
  if($value===null||$value===''||(int)$value<=0)return null;
  return gmdate('Y-m-d H:i:s',(int)$value);
 }
}
