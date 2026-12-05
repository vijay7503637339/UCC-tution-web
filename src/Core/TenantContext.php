<?php
declare(strict_types=1);
namespace Ucc\Core;

use RuntimeException;

/**
 * Request-scoped tenant identity. It is populated only after an authenticated
 * membership/token has been validated. Services fail closed when it is absent.
 */
final class TenantContext {
 private static ?int $tenantId=null;
 private static ?int $membershipId=null;
 private static ?int $userId=null;
 private static ?string $role=null;
 private static ?array $permissions=null;

 public static function set(int $tenantId,int $userId,string $role,?int $membershipId=null,?array $permissions=null):void {
  if($tenantId<=0||$userId<=0)throw new RuntimeException('Invalid tenant context');
  self::$tenantId=$tenantId;self::$userId=$userId;self::$role=$role;
  self::$membershipId=$membershipId;self::$permissions=$permissions;
 }
 public static function id():int {
  if(self::$tenantId===null)throw new RuntimeException('Tenant context is missing. Authenticate and select a tuition centre first.');
  return self::$tenantId;
 }
 public static function userId():int {
  if(self::$userId===null)throw new RuntimeException('Authenticated user context is missing.');
  return self::$userId;
 }
 public static function role():string{return self::$role??'guest';}
 public static function membershipId():?int{return self::$membershipId;}
 public static function permissions():?array{return self::$permissions;}
 public static function isSet():bool{return self::$tenantId!==null;}
 public static function reset():void {
  self::$tenantId=null;self::$membershipId=null;self::$userId=null;self::$role=null;self::$permissions=null;
 }
}
