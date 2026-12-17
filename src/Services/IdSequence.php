<?php
declare(strict_types=1);
namespace Ucc\Services;

use RuntimeException;
use Ucc\Core\Database;

/**
 * Allocates globally unique integer IDs across tenants.
 *
 * It locks one sequence row per resource and re-checks MAX(id) each time.
 * Re-checking is intentional: it also handles Firestore snapshot imports that
 * preserve legacy IDs after the sequence table was first seeded.
 */
final class IdSequence {
 private const TABLES=[
  'students'=>'students',
  'student_children'=>'student_children',
  'batches'=>'batches',
  'teachers'=>'teachers',
  'fee_payments'=>'fee_payments',
  'fee_adjustments'=>'fee_adjustments',
  'enquiries'=>'enquiries',
  'expenses'=>'expenses',
  'action_logs'=>'action_logs'
 ];

 public static function next(string $resource):int {
  if(!isset(self::TABLES[$resource]))throw new RuntimeException('Invalid ID sequence');
  $db=Database::connection();$table=self::TABLES[$resource];
  $ownsTransaction=!$db->inTransaction();
  if($ownsTransaction)$db->beginTransaction();
  try {
   $q=$db->prepare('SELECT next_id FROM tenant_id_sequences WHERE resource_name=? FOR UPDATE');
   $q->execute([$resource]);$stored=$q->fetchColumn();

   // Use prepared statements even for table-safe MAX queries so the
   // opt-in PDO statement profiler records ID allocation latency.
   $maxQuery=$db->prepare('SELECT COALESCE(MAX(id),0) FROM '.$table);
   $maxQuery->execute();
   $max=(int)$maxQuery->fetchColumn();
   if($resource==='student_children'){
    $familyMaxQuery=$db->prepare('SELECT COALESCE(MAX(id),0) FROM students');
    $familyMaxQuery->execute();
    $max=max($max,(int)$familyMaxQuery->fetchColumn());
   }
   $next=max($stored===false?1:(int)$stored,$max+1);

   if($stored===false){
    $db->prepare('INSERT INTO tenant_id_sequences(resource_name,next_id) VALUES(?,?)')->execute([$resource,$next+1]);
   }else{
    $db->prepare('UPDATE tenant_id_sequences SET next_id=? WHERE resource_name=?')->execute([$next+1,$resource]);
   }

   if($ownsTransaction)$db->commit();
   return $next;
  }catch(\Throwable $e){
   if($ownsTransaction&&$db->inTransaction())$db->rollBack();
   throw $e;
  }
 }
}
