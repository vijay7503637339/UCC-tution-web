<?php
declare(strict_types=1);
namespace Ucc\Core;

/** Central role-to-permission policy for API and future web actions. */
final class TenantAuthorizer {
 private const ROLE_PERMISSIONS=[
  'owner'=>['*'],
  'admin'=>['*'],
  'manager'=>[
   'dashboard.read','analytics.read','reports.read','students.*','batches.*','teachers.*',
   'fees.*','fee-adjustments.*','attendance.*','enquiries.*','expenses.*','reminders.read',
   'action-logs.read','action-logs.create','tenant.read','tenant.update','members.read'
  ],
  'accountant'=>[
   'dashboard.read','analytics.read','reports.read','students.read','batches.read','teachers.read',
   'fees.*','fee-adjustments.*','expenses.*','reminders.read','action-logs.read'
  ],
  'teacher'=>[
   'dashboard.read','students.read','batches.read','teachers.read','attendance.read','attendance.create',
   'attendance.update','analytics.read'
  ],
  'staff'=>[
   'dashboard.read','students.read','students.create','students.update','batches.read','teachers.read',
   'fees.read','fees.create','attendance.read','attendance.create','attendance.update',
   'enquiries.read','enquiries.create','enquiries.update','expenses.read','expenses.create',
   'reminders.read','reports.read','analytics.read','action-logs.read','action-logs.create'
  ]
 ];

 public static function allows(string $permission):bool {
  $overrides=TenantContext::permissions();
  $grants=is_array($overrides)?$overrides:(self::ROLE_PERMISSIONS[TenantContext::role()]??[]);
  foreach($grants as $grant){
   if($grant==='*'||$grant===$permission)return true;
   if(str_ends_with((string)$grant,'.*')&&str_starts_with($permission,substr((string)$grant,0,-1)))return true;
  }
  return false;
 }
}
