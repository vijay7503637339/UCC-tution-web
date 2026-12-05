<?php
declare(strict_types=1);
namespace Ucc\Services;

use PDO;
use RuntimeException;
use Ucc\Core\Database;

/**
 * Allocates globally unique legacy integer IDs safely across concurrent tenants.
 * A single row per resource is locked for the duration of the increment.
 */
final class IdSequence {
 public static function next(string $resource):int {
  $allowed=['students','student_children','batches','teachers','fee_payments','fee_adjustments','enquiries','expenses','action_logs'];
  if(!in_array($resource,$allowed,true))throw new RuntimeException('Invalid ID sequence');
  $db=Database::connection();$ownsTransaction=!$db->inTransaction();
  if($ownsTransaction)$db->beginTransaction();
  try {
   $q=$db->prepare('SELECT next_id FROM tenant_id_sequences WHERE resource_name=? FOR UPDATE');
   $q->execute([$resource]);$next=$q->fetchColumn();
   if($next===false){
    $table=$resource==='student_children'?'student_children':$resource;
    $max=(int)$db->query('SELECT COALESCE(MAX(id),0) FROM '.$table)->fetchColumn();
    if($resource==='student_children'){
     $max=max($max,(int)$db->query('SELECT COALESCE(MAX(id),0) FROM students')->fetchColumn());
    }
    $next=$max+1;
    $db->prepare('INSERT INTO tenant_id_sequences(resource_name,next_id) VALUES(?,?)')->execute([$resource,$next+1]);
   }else{
    $db->prepare('UPDATE tenant_id_sequences SET next_id=? WHERE resource_name=?')->execute([(int)$next+1,$resource]);
   }
   if($ownsTransaction)$db->commit();
   return (int)$next;
  }catch(\Throwable $e){
   if($ownsTransaction&&$db->inTransaction())$db->rollBack();
   throw $e;
  }
 }
}
