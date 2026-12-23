<?php
declare(strict_types=1);
namespace Ucc\Services;

use PDO;
use DateTimeImmutable;
use RuntimeException;
use Ucc\Core\Database;
use Ucc\Core\TenantContext;

final class TuitionService {
 private const MAP = [
  'students'=>['table'=>'students','select'=>'id,tenant_id,name,class_name,guardian_phone,batch_id,teacher_id,monthly_fee,due_day,joined_on,is_fees_advance,status,last_reminder,last_payment_date,created_at,updated_at','order'=>'name ASC','fields'=>['name','class_name','guardian_phone','batch_id','teacher_id','monthly_fee','due_day','joined_on','is_fees_advance','status','last_reminder','last_payment_date']],
  'batches'=>['table'=>'batches','select'=>'id,tenant_id,name,subject,schedule,teacher_id,created_at,updated_at','order'=>'name ASC','fields'=>['name','subject','schedule','teacher_id']],
  'teachers'=>['table'=>'teachers','select'=>'id,tenant_id,name,subject,phone,created_at,updated_at','order'=>'name ASC','fields'=>['name','subject','phone']],
  'fees'=>['table'=>'fee_payments','select'=>'id,tenant_id,student_id,amount,fee_month,paid_on,method,note,raw_data,created_at,updated_at','order'=>'paid_on DESC, id DESC','fields'=>['student_id','amount','fee_month','paid_on','method','note']],
  'fee-adjustments'=>['table'=>'fee_adjustments','select'=>'id,tenant_id,student_id,fee_month,adjusted_fee,reason,created_at,updated_at','order'=>'fee_month DESC, id DESC','fields'=>['student_id','fee_month','adjusted_fee','reason']],
  'enquiries'=>['table'=>'enquiries','select'=>'id,tenant_id,student_name,class_name,parent_name,phone,address,enquiry_date,expected_join_date,notes,status,source,converted_to_student_id,admission_date,created_at,updated_at','order'=>'created_at DESC, id DESC','fields'=>['student_name','class_name','parent_name','phone','address','enquiry_date','expected_join_date','notes','status','source','converted_to_student_id','admission_date']],
  'expenses'=>['table'=>'expenses','select'=>'id,tenant_id,amount,description,category,expense_date,created_at,updated_at','order'=>'expense_date DESC, id DESC','fields'=>['amount','description','category','expense_date']],
  'action-logs'=>['table'=>'action_logs','select'=>'id,tenant_id,message,log_date,type','order'=>'log_date DESC, id DESC','fields'=>['message','log_date','type']]
 ];
 public static function map():array{return self::MAP;}
 public static function nextId(string $table):int {
  return IdSequence::next($table);
 }
 private static function assertReference(string $resource,mixed $id,string $label):void {
  if($id===null||$id===''||(int)$id===0)return;
  if(!self::find($resource,(int)$id))throw new RuntimeException('Selected '.$label.' does not belong to the current tuition centre');
 }
 private static function assertRecordOwnership(string $table,int $id):void {
  $allowed=['students','batches','teachers','fee_payments','fee_adjustments','enquiries','expenses','action_logs'];
  if(!in_array($table,$allowed,true))throw new RuntimeException('Invalid resource table');
  $q=Database::connection()->prepare('SELECT tenant_id FROM '.$table.' WHERE id=? LIMIT 1');$q->execute([$id]);$owner=$q->fetchColumn();
  if($owner!==false&&(int)$owner!==TenantContext::id())throw new RuntimeException('Record does not belong to the selected tuition centre');
 }
 private static function meta(string $key):array {
  if(!isset(self::MAP[$key]))throw new RuntimeException('Unknown resource');
  return self::MAP[$key];
 }
 public static function all(string $key,array $filters=[]):array {
  if($key==='attendance')return self::attendanceList($filters);
  $m=self::meta($key);$table=$m['table'];$select=$m['select'];$sql='SELECT '.$select.' FROM '.$table.' WHERE tenant_id=?';$params=[TenantContext::id()];
  $q=trim((string)($filters['q']??''));
  if($q!==''){
   $like='%'.$q.'%';
   $search=match($key){
    'students'=>'(name LIKE ? OR guardian_phone LIKE ? OR class_name LIKE ?)',
    'batches'=>'(name LIKE ? OR subject LIKE ? OR schedule LIKE ?)',
    'teachers'=>'(name LIKE ? OR subject LIKE ? OR phone LIKE ?)',
    'fees'=>"(CAST(id AS CHAR) LIKE ? OR method LIKE ? OR note LIKE ? OR EXISTS(SELECT 1 FROM students sx WHERE sx.tenant_id=fee_payments.tenant_id AND sx.id=fee_payments.student_id AND sx.name LIKE ?))",
    'enquiries'=>'(student_name LIKE ? OR parent_name LIKE ? OR phone LIKE ? OR class_name LIKE ?)',
    'expenses'=>'(description LIKE ? OR category LIKE ?)',
    'action-logs'=>'(message LIKE ? OR type LIKE ?)',
    default=>''
   };
   if($search!==''){$sql.=' AND '.$search;$count=substr_count($search,'?');for($i=0;$i<$count;$i++)$params[]=$like;}
  }
  if($key==='students'){
   if(in_array(($filters['status']??''),['active','inactive'],true)){$sql.=' AND status=?';$params[]=$filters['status'];}
   if(!empty($filters['batch_id'])){$sql.=' AND (EXISTS(SELECT 1 FROM student_children c WHERE c.tenant_id=students.tenant_id AND c.family_id=students.id AND COALESCE(c.batch_id,students.batch_id)=? AND c.is_active=1) OR (NOT EXISTS(SELECT 1 FROM student_children cx WHERE cx.tenant_id=students.tenant_id AND cx.family_id=students.id) AND students.batch_id=?))';$id=(int)$filters['batch_id'];array_push($params,$id,$id);}
   if(!empty($filters['teacher_id'])){$sql.=' AND teacher_id=?';$params[]=(int)$filters['teacher_id'];}
   if(!empty($filters['class_name'])){$sql.=' AND (EXISTS(SELECT 1 FROM student_children c WHERE c.tenant_id=students.tenant_id AND c.family_id=students.id AND c.is_active=1 AND COALESCE(NULLIF(c.class_name,\'\'),students.class_name)=?) OR (NOT EXISTS(SELECT 1 FROM student_children cx WHERE cx.tenant_id=students.tenant_id AND cx.family_id=students.id) AND students.class_name=?))';array_push($params,$filters['class_name'],$filters['class_name']);}
   if(!empty($filters['joined_from'])){$sql.=' AND joined_on>=?';$params[]=$filters['joined_from'];}
   if(!empty($filters['joined_to'])){$sql.=' AND joined_on<=?';$params[]=$filters['joined_to'];}
   if(isset($filters['min_fee'])&&$filters['min_fee']!==''){$sql.=' AND monthly_fee>=?';$params[]=(float)$filters['min_fee'];}
   if(isset($filters['max_fee'])&&$filters['max_fee']!==''){$sql.=' AND monthly_fee<=?';$params[]=(float)$filters['max_fee'];}
  }elseif($key==='batches'){
   if(!empty($filters['teacher_id'])){$sql.=' AND teacher_id=?';$params[]=(int)$filters['teacher_id'];}
   if(!empty($filters['subject_filter'])){$sql.=' AND subject LIKE ?';$params[]='%'.trim((string)$filters['subject_filter']).'%';}
   if(($filters['has_students']??'')==='yes')$sql.=' AND EXISTS(SELECT 1 FROM student_children c JOIN students s ON s.id=c.family_id AND s.tenant_id=c.tenant_id WHERE c.tenant_id=batches.tenant_id AND s.tenant_id=batches.tenant_id AND COALESCE(c.batch_id,s.batch_id)=batches.id AND c.is_active=1 AND s.status="active")';
   if(($filters['has_students']??'')==='no')$sql.=' AND NOT EXISTS(SELECT 1 FROM student_children c JOIN students s ON s.id=c.family_id AND s.tenant_id=c.tenant_id WHERE c.tenant_id=batches.tenant_id AND s.tenant_id=batches.tenant_id AND COALESCE(c.batch_id,s.batch_id)=batches.id AND c.is_active=1 AND s.status="active")';
  }elseif($key==='teachers'){
   if(!empty($filters['subject_filter'])){$sql.=' AND subject LIKE ?';$params[]='%'.trim((string)$filters['subject_filter']).'%';}
   if(!empty($filters['batch_id'])){$sql.=' AND EXISTS(SELECT 1 FROM batches b WHERE b.tenant_id=teachers.tenant_id AND b.teacher_id=teachers.id AND b.id=?)';$params[]=(int)$filters['batch_id'];}
  }elseif($key==='fee-adjustments'){
   if(!empty($filters['month'])&&preg_match('/^\\d{4}-\\d{2}$/',(string)$filters['month'])){$sql.=' AND fee_month=?';$params[]=$filters['month'].'-01';}
   if(!empty($filters['student_id'])){$sql.=' AND student_id=?';$params[]=(int)$filters['student_id'];}
  }elseif($key==='fees'){
   if(!empty($filters['month'])&&preg_match('/^\d{4}-\d{2}$/',(string)$filters['month'])){$sql.=' AND fee_month=?';$params[]=$filters['month'].'-01';}
   if(!empty($filters['student_id'])){$sql.=' AND student_id=?';$params[]=(int)$filters['student_id'];}
   if(!empty($filters['batch_id'])){$sql.=' AND EXISTS(SELECT 1 FROM students s LEFT JOIN student_children c ON c.family_id=s.id AND c.tenant_id=s.tenant_id AND c.is_active=1 WHERE s.tenant_id=fee_payments.tenant_id AND s.id=fee_payments.student_id AND COALESCE(c.batch_id,s.batch_id)=?)';$params[]=(int)$filters['batch_id'];}
   if(!empty($filters['class_name'])){$sql.=' AND EXISTS(SELECT 1 FROM students s LEFT JOIN student_children c ON c.family_id=s.id AND c.tenant_id=s.tenant_id AND c.is_active=1 WHERE s.tenant_id=fee_payments.tenant_id AND s.id=fee_payments.student_id AND (COALESCE(NULLIF(c.class_name,\'\'),s.class_name)=?))';$params[]=(string)$filters['class_name'];}
   if(!empty($filters['method'])){$sql.=' AND method=?';$params[]=$filters['method'];}
   if(isset($filters['min_amount'])&&$filters['min_amount']!==''){$sql.=' AND amount>=?';$params[]=(float)$filters['min_amount'];}
   if(isset($filters['max_amount'])&&$filters['max_amount']!==''){$sql.=' AND amount<=?';$params[]=(float)$filters['max_amount'];}
  }elseif($key==='enquiries'){
   if(!empty($filters['status'])){$sql.=' AND status=?';$params[]=$filters['status'];}
   if(!empty($filters['class_name'])){$sql.=' AND class_name=?';$params[]=$filters['class_name'];}
   if(!empty($filters['source'])){$sql.=' AND source=?';$params[]=$filters['source'];}
   if(($filters['converted']??'')==='yes')$sql.=' AND converted_to_student_id IS NOT NULL';
   if(($filters['converted']??'')==='no')$sql.=' AND converted_to_student_id IS NULL';
   if(!empty($filters['date_from'])){$sql.=' AND COALESCE(enquiry_date,DATE(created_at))>=?';$params[]=$filters['date_from'];}
   if(!empty($filters['date_to'])){$sql.=' AND COALESCE(enquiry_date,DATE(created_at))<=?';$params[]=$filters['date_to'];}
  }elseif($key==='expenses'){
   if(!empty($filters['category'])){$sql.=' AND category=?';$params[]=$filters['category'];}
   if(!empty($filters['date_from'])){$sql.=' AND expense_date>=?';$params[]=$filters['date_from'];}
   if(!empty($filters['date_to'])){$sql.=' AND expense_date<=?';$params[]=$filters['date_to'];}
   if(isset($filters['min_amount'])&&$filters['min_amount']!==''){$sql.=' AND amount>=?';$params[]=(float)$filters['min_amount'];}
   if(isset($filters['max_amount'])&&$filters['max_amount']!==''){$sql.=' AND amount<=?';$params[]=(float)$filters['max_amount'];}
  }elseif($key==='action-logs'){
   if(!empty($filters['type'])){$sql.=' AND type=?';$params[]=$filters['type'];}
   if(!empty($filters['date_from'])){$sql.=' AND DATE(log_date)>=?';$params[]=$filters['date_from'];}
   if(!empty($filters['date_to'])){$sql.=' AND DATE(log_date)<=?';$params[]=$filters['date_to'];}
  }
  $sql.=' ORDER BY '.$m['order'].' LIMIT 5000';$query=Database::connection()->prepare($sql);$query->execute($params);$rows=$query->fetchAll(PDO::FETCH_ASSOC);
  if($key==='students'){
   $childrenByFamily=self::childrenForFamilies(array_map('intval',array_column($rows,'id')));
   foreach($rows as &$row)$row['children']=$childrenByFamily[(int)$row['id']]??[];
   unset($row);
  }
  if($key==='fees'){
   foreach($rows as &$row)$row=self::localizePaymentRow($row);
   unset($row);
   $from=trim((string)($filters['paid_from']??''));$to=trim((string)($filters['paid_to']??''));
   if($from!==''||$to!=='')$rows=array_values(array_filter($rows,static function(array $row)use($from,$to):bool{
    $day=substr((string)$row['paid_on'],0,10);return ($from===''||$day>=$from)&&($to===''||$day<=$to);
   }));
  }
  if($key==='batches'){
   $countQuery=Database::connection()->prepare("SELECT COALESCE(c.batch_id,s.batch_id) AS batch_id,COUNT(*) AS student_count FROM student_children c JOIN students s ON s.id=c.family_id AND s.tenant_id=c.tenant_id WHERE c.tenant_id=? AND s.status='active' AND c.is_active=1 AND COALESCE(c.batch_id,s.batch_id) IS NOT NULL GROUP BY COALESCE(c.batch_id,s.batch_id)");$countQuery->execute([TenantContext::id()]);$counts=$countQuery->fetchAll(PDO::FETCH_KEY_PAIR);
   foreach($rows as &$row)$row['student_count']=(int)($counts[$row['id']]??0);
   unset($row);
  }
  if($key==='teachers'){
   $countQuery=Database::connection()->prepare('SELECT teacher_id,COUNT(*) AS batch_count FROM batches WHERE tenant_id=? AND teacher_id IS NOT NULL GROUP BY teacher_id');$countQuery->execute([TenantContext::id()]);$counts=$countQuery->fetchAll(PDO::FETCH_KEY_PAIR);
   foreach($rows as &$row)$row['batch_count']=(int)($counts[$row['id']]??0);
   unset($row);
  }
  return $rows;
 }
 public static function find(string $key,string|int $id):?array {
  if($key==='attendance')return self::attendanceFind((string)$id);
  $m=self::meta($key);$q=Database::connection()->prepare('SELECT '.$m['select'].' FROM '.$m['table'].' WHERE tenant_id=? AND id=? LIMIT 1');$q->execute([TenantContext::id(),$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
  if(!$row)return null;
  if($key==='students')$row['children']=self::children((int)$row['id']);
  if($key==='fees')$row=self::localizePaymentRow($row);
  return $row;
 }
 public static function batchStudents(int $batchId):array {
  $q=Database::connection()->prepare("SELECT c.id AS student_id,c.name,c.class_name,c.family_id,s.name AS family_name,s.guardian_phone,s.monthly_fee,s.status FROM student_children c JOIN students s ON s.id=c.family_id AND s.tenant_id=c.tenant_id WHERE c.tenant_id=? AND COALESCE(c.batch_id,s.batch_id)=? AND c.is_active=1 AND s.status='active' ORDER BY c.name");
  $q->execute([TenantContext::id(),$batchId]);return $q->fetchAll(PDO::FETCH_ASSOC);
 }
 public static function distinctValues(string $key,string $field):array {
  $allowed=[
   'students'=>['class_name'=>'students.class_name'],
   'batches'=>['subject_filter'=>'batches.subject'],
   'teachers'=>['subject_filter'=>'teachers.subject'],
   'enquiries'=>['class_name'=>'enquiries.class_name','source'=>'enquiries.source','status'=>'enquiries.status'],
   'expenses'=>['category'=>'expenses.category'],
   'action-logs'=>['type'=>'action_logs.type']
  ];
  if(!isset($allowed[$key][$field]))return [];
  if($key==='students'&&$field==='class_name'){$sql="SELECT DISTINCT value FROM (SELECT class_name AS value FROM students WHERE tenant_id=? UNION SELECT class_name AS value FROM student_children WHERE tenant_id=?) x WHERE value IS NOT NULL AND value<>'' ORDER BY value";$q=Database::connection()->prepare($sql);$q->execute([TenantContext::id(),TenantContext::id()]);return array_values(array_filter(array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN))));}
  $column=$allowed[$key][$field];$table=self::meta($key)['table'];$sql='SELECT DISTINCT '.$column.' AS value FROM '.$table.' WHERE tenant_id=? AND '.$column." IS NOT NULL AND ".$column."<>'' ORDER BY value";$q=Database::connection()->prepare($sql);$q->execute([TenantContext::id()]);
  return array_values(array_filter(array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN))));
 }
 public static function children(int $familyId):array {
  $q=Database::connection()->prepare('SELECT id,family_id,name,class_name,batch_id,is_active FROM student_children WHERE tenant_id=? AND family_id=? ORDER BY id');$q->execute([TenantContext::id(),$familyId]);return $q->fetchAll(PDO::FETCH_ASSOC);
 }

 /** Load child profiles for multiple families with one indexed query. */
 private static function childrenForFamilies(array $familyIds):array {
  $ids=array_values(array_unique(array_filter(array_map('intval',$familyIds),static fn($id)=>$id>0)));
  if(!$ids)return [];
  $grouped=[];
  foreach(array_chunk($ids,500) as $chunk){
   $marks=implode(',',array_fill(0,count($chunk),'?'));
   $sql='SELECT id,family_id,name,class_name,batch_id,is_active FROM student_children WHERE tenant_id=? AND family_id IN ('.$marks.') ORDER BY family_id,id';
   $q=Database::connection()->prepare($sql);
   $q->execute(array_merge([TenantContext::id()],$chunk));
   foreach($q->fetchAll(PDO::FETCH_ASSOC) as $child){
    $grouped[(int)$child['family_id']][]=$child;
   }
  }
  return $grouped;
 }

 // Firestore timestamps were exported as UTC ISO strings and the first importer
 // stored their UTC wall-clock value in MySQL DATETIME. Re-read the preserved
 // source timestamp and convert it to India time; web-entered DATETIME values
 // without a tagged Firestore timestamp are already local time.
 private static function paymentLocalDateTime(array $row):DateTimeImmutable {
  $timezone=new \DateTimeZone('Asia/Kolkata');
  $raw=$row['raw_data']??null;
  if(is_string($raw)&&$raw!==''){
   $source=json_decode($raw,true);
   $sourceDate=is_array($source)?($source['date']??null):null;
   if(is_array($sourceDate)&&($sourceDate['__ucc_type__']??null)==='timestamp'&&!empty($sourceDate['value'])){
    try{return (new DateTimeImmutable((string)$sourceDate['value']))->setTimezone($timezone);}catch(\Throwable){}
   }
  }
  return new DateTimeImmutable((string)($row['paid_on']??'now'),$timezone);
 }
 private static function localizePaymentRow(array $row):array {
  $local=self::paymentLocalDateTime($row);
  unset($row['raw_data']);
  $row['paid_on_stored']=$row['paid_on']??null;
  $row['paid_on']=$local->format('Y-m-d H:i:s');
  $row['paid_on_local']=$row['paid_on'];
  return $row;
 }
 public static function receivedPayments(string $start,string $end,array $filters=[],bool $includeDetails=false):array {
  $timezone=new \DateTimeZone('Asia/Kolkata');
  // Imported Firestore timestamps may be stored using UTC wall-clock values.
  // Fetch a safe storage window, then decide each payment's exact IST date in PHP.
  $from=(new DateTimeImmutable($start,$timezone))->modify('-2 days')->format('Y-m-d H:i:s');
  $until=(new DateTimeImmutable($end,$timezone))->modify('+2 days')->format('Y-m-d H:i:s');
  $needsStudentFilter=$includeDetails||!empty($filters['batch_id'])||!empty($filters['class_name']);
  $join=$needsStudentFilter?' JOIN students s ON s.id=p.student_id AND s.tenant_id=p.tenant_id':'';
  // Dashboard aggregation does not need the full payment row or student name.
  $columns=$includeDetails
   ?'p.id,p.student_id,p.amount,p.fee_month,p.paid_on,p.method,p.note,p.raw_data,s.name AS student_name,s.class_name AS student_class'
   :'p.id,p.student_id,p.amount,p.paid_on,p.raw_data';
  $sql='SELECT '.$columns.'
   FROM fee_payments p'.$join.'
   WHERE p.tenant_id=? AND p.paid_on>=? AND p.paid_on<?';
  $params=[TenantContext::id(),$from,$until];
  if(!empty($filters['batch_id'])){
   $sql.=' AND (EXISTS(SELECT 1 FROM student_children c WHERE c.tenant_id=s.tenant_id AND c.family_id=s.id AND COALESCE(c.batch_id,s.batch_id)=? AND c.is_active=1) OR (NOT EXISTS(SELECT 1 FROM student_children cx WHERE cx.tenant_id=s.tenant_id AND cx.family_id=s.id) AND s.batch_id=?))';
   $id=(int)$filters['batch_id'];array_push($params,$id,$id);
  }
  if(!empty($filters['class_name'])){
   $sql.=' AND EXISTS(SELECT 1 FROM student_children c WHERE c.tenant_id=s.tenant_id AND c.family_id=s.id AND c.is_active=1 AND COALESCE(NULLIF(c.class_name,\'\'),s.class_name)=?)';
   $params[]=(string)$filters['class_name'];
  }
  $sql.=' ORDER BY p.paid_on DESC,p.id DESC';
  $q=Database::connection()->prepare($sql);$q->execute($params);$out=[];
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
   $local=self::paymentLocalDateTime($row);$localDate=$local->format('Y-m-d');
   if($localDate<$start||$localDate>=$end)continue;
   unset($row['raw_data']);
   $row['paid_on_local']=$local->format('Y-m-d H:i:s');$row['local_paid_date']=$localDate;$out[]=$row;
  }
  return $out;
 }
 private static function normalize(string $field,mixed $value):mixed {
  if($value==='')return null;
  if(in_array($field,['batch_id','teacher_id','converted_to_student_id'],true))return $value===null||((int)$value<=0)?null:(int)$value;
  if(in_array($field,['student_id','due_day'],true))return $value===null?null:(int)$value;
  if(in_array($field,['amount','monthly_fee','adjusted_fee'],true))return round((float)$value,2);
  if($field==='is_fees_advance')return (int)(bool)$value;
  if(in_array($field,['joined_on','fee_month','enquiry_date','expected_join_date','admission_date','expense_date'],true)){if($value===null)return null;$t=strtotime((string)$value);if(!$t)throw new RuntimeException('Invalid date');return date('Y-m-d',$t);}
  if(in_array($field,['paid_on','last_reminder','last_payment_date','log_date'],true)){if($value===null)return null;$t=strtotime((string)$value);if(!$t)throw new RuntimeException('Invalid date/time');return date('Y-m-d H:i:s',$t);}
  return is_string($value)?trim($value):$value;
 }
 private static function upsert(string $table,array $values):void {
  $cols=array_keys($values);$colSql=implode(',',$cols);$marks=implode(',',array_fill(0,count($cols),'?'));
  $updates=array_values(array_filter($cols,static fn($c)=>$c!=='id'));
  $set=$updates?implode(',',array_map(static fn($c)=>$c.'=VALUES('.$c.')',$updates)):'id=VALUES(id)';
  Database::connection()->prepare('INSERT INTO '.$table.' ('.$colSql.') VALUES ('.$marks.') ON DUPLICATE KEY UPDATE '.$set)->execute(array_values($values));
 }
 public static function save(string $key,array $data,string|int|null $requestedId=null):int|string {
  PlanLimitService::assertCanManageRecords(TenantContext::id());
  if($key==='attendance')return self::saveAttendance($data,$requestedId);
  $meta=self::meta($key);$table=$meta['table'];$tenantId=TenantContext::id();
  $id=$requestedId!==null?(int)$requestedId:(int)($data['id']??self::nextId($table));
  if($id<=0)throw new RuntimeException('Invalid record ID');
  self::assertRecordOwnership($table,$id);
  $values=['id'=>$id,'tenant_id'=>$tenantId];
  foreach($meta['fields'] as $field)if(array_key_exists($field,$data))$values[$field]=self::normalize($field,$data[$field]);

  if($key==='students'){
   if(!self::find('students',$id))PlanLimitService::assertCanCreateStudent($tenantId);
   if(empty($values['name']))throw new RuntimeException('Student name is required');
   self::assertReference('batches',$values['batch_id']??null,'batch');
   self::assertReference('teachers',$values['teacher_id']??null,'teacher');
   $values['joined_on']=$values['joined_on']??date('Y-m-d');
   $values['status']=$values['status']??'active';
   $db=Database::connection();$db->beginTransaction();
   try{
    self::upsert($table,$values);
    if(array_key_exists('children',$data))self::replaceChildren($id,is_array($data['children'])?$data['children']:[]);
    elseif(!self::children($id))self::replaceChildren($id,[]);
    $db->commit();DashboardCache::invalidate($tenantId);return $id;
   }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
  }

  if($key==='batches')self::assertReference('teachers',$values['teacher_id']??null,'teacher');
  if($key==='enquiries')self::assertReference('students',$values['converted_to_student_id']??null,'converted student');

  if($key==='fees'){
   if(empty($values['student_id'])||!self::find('students',(int)$values['student_id']))throw new RuntimeException('Choose a valid student');
   $values['fee_month']=$values['fee_month']??date('Y-m-01');
   $values['paid_on']=$values['paid_on']??date('Y-m-d H:i:s');
   if(array_key_exists('paid_on',$data))$values['raw_data']=null;
  }elseif($key==='fee-adjustments'){
   if(empty($values['student_id'])||!self::find('students',(int)$values['student_id']))throw new RuntimeException('Choose a valid student');
   $values['fee_month']=$values['fee_month']??date('Y-m-01');
   $values['adjusted_fee']=$values['adjusted_fee']??0;
   $existing=Database::connection()->prepare('SELECT id FROM fee_adjustments WHERE tenant_id=? AND student_id=? AND fee_month=? LIMIT 1');
   $existing->execute([$tenantId,$values['student_id'],$values['fee_month']]);
   $existingId=$existing->fetchColumn();
   if($existingId!==false&&$requestedId===null&&!isset($data['id']))$id=(int)$existingId;
   $values['id']=$id;
  }elseif($key==='expenses'){
   $values['expense_date']=$values['expense_date']??date('Y-m-d');
  }elseif($key==='enquiries'){
   $values['status']=$values['status']??'New';
  }elseif($key==='action-logs'){
   $values['log_date']=$values['log_date']??date('Y-m-d H:i:s');
  }

  self::upsert($table,$values);DashboardCache::invalidate($tenantId);return $id;
 }
 /**
  * Save fee, affected student payment dates and its audit log atomically.
  * A failure at any stage rolls back the complete operation.
  */
 public static function collectFee(array $data,?int $requestedId=null):array {
  PlanLimitService::assertCanManageRecords(TenantContext::id());
  $db=Database::connection();$tenantId=TenantContext::id();
  $studentId=(int)($data['student_id']??0);
  $amount=(float)self::normalize('amount',$data['amount']??0);
  if($studentId<=0)throw new RuntimeException('Choose a valid student');
  if($amount<=0)throw new RuntimeException('Enter an amount greater than zero');

  $feeMonth=self::normalize('fee_month',$data['fee_month']??date('Y-m-01'));
  $paidOn=self::normalize('paid_on',$data['paid_on']??date('Y-m-d H:i:s'));
  $method=trim((string)($data['method']??''));
  $note=trim((string)($data['note']??''));

  $db->beginTransaction();
  try{
   $previousStudentId=null;
   if($requestedId!==null){
    if($requestedId<=0)throw new RuntimeException('Invalid fee payment ID');
    $existing=$db->prepare('SELECT student_id FROM fee_payments WHERE tenant_id=? AND id=? FOR UPDATE');
    $existing->execute([$tenantId,$requestedId]);
    $previous=$existing->fetchColumn();
    if($previous===false)throw new RuntimeException('Fee payment not found');
    $previousStudentId=(int)$previous;
   }

   $studentIds=array_values(array_unique(array_filter(
    [$studentId,$previousStudentId],
    static fn($id)=>$id!==null&&(int)$id>0
   )));
   sort($studentIds,SORT_NUMERIC);
   $marks=implode(',',array_fill(0,count($studentIds),'?'));
   $studentQuery=$db->prepare(
    'SELECT id,name FROM students WHERE tenant_id=? AND id IN ('.$marks.') ORDER BY id FOR UPDATE'
   );
   $studentQuery->execute(array_merge([$tenantId],$studentIds));
   $studentRows=$studentQuery->fetchAll(PDO::FETCH_ASSOC);
   $studentNames=[];
   foreach($studentRows as $studentRow)$studentNames[(int)$studentRow['id']]=(string)$studentRow['name'];
   if(!isset($studentNames[$studentId]))throw new RuntimeException('Choose a valid student');
   if($previousStudentId!==null&&!isset($studentNames[$previousStudentId])){
    throw new RuntimeException('The original fee student is no longer available');
   }

   $paymentId=$requestedId??IdSequence::next('fee_payments');
   if($requestedId===null){
    $db->prepare(
     'INSERT INTO fee_payments(id,tenant_id,student_id,amount,fee_month,paid_on,method,note,raw_data) VALUES(?,?,?,?,?,?,?,?,NULL)'
    )->execute([$paymentId,$tenantId,$studentId,$amount,$feeMonth,$paidOn,$method,$note]);
   }else{
    $db->prepare(
     'UPDATE fee_payments SET student_id=?,amount=?,fee_month=?,paid_on=?,method=?,note=?,raw_data=NULL WHERE tenant_id=? AND id=?'
    )->execute([$studentId,$amount,$feeMonth,$paidOn,$method,$note,$tenantId,$paymentId]);
   }

   $lastPaymentDates=[];
   foreach($studentIds as $affectedStudentId){
    $latest=$db->prepare('SELECT MAX(paid_on) FROM fee_payments WHERE tenant_id=? AND student_id=?');
    $latest->execute([$tenantId,$affectedStudentId]);
    $lastPaid=$latest->fetchColumn();
    $lastPaymentDates[$affectedStudentId]=$lastPaid===false?null:$lastPaid;
    $db->prepare('UPDATE students SET last_payment_date=? WHERE tenant_id=? AND id=?')
       ->execute([$lastPaymentDates[$affectedStudentId],$tenantId,$affectedStudentId]);
   }

   $studentName=$studentNames[$studentId];
   $message=$requestedId===null
    ?'Added fee payment of ₹'.number_format($amount,2).' for '.$studentName
    :'Updated fee payment of ₹'.number_format($amount,2).' for '.$studentName;
   $logId=IdSequence::next('action_logs');$logDate=date('Y-m-d H:i:s');
   $db->prepare(
    'INSERT INTO action_logs(id,tenant_id,message,log_date,type) VALUES(?,?,?,?,?)'
   )->execute([$logId,$tenantId,$message,$logDate,'Fee']);

   $db->commit();
   DashboardCache::invalidate($tenantId);
   return [
    'payment'=>[
     'id'=>$paymentId,'student_id'=>$studentId,'amount'=>$amount,
     'fee_month'=>$feeMonth,'paid_on'=>$paidOn,'method'=>$method,'note'=>$note
    ],
    'students_last_payment'=>$lastPaymentDates,
    'activity_log'=>[
     'id'=>$logId,'message'=>$message,'log_date'=>$logDate,'type'=>'Fee'
    ]
   ];
  }catch(\Throwable $error){
   if($db->inTransaction())$db->rollBack();
   throw $error;
  }
 }
 private static function replaceChildren(int $familyId,array $children):void {
  $db=Database::connection();$tenantId=TenantContext::id();
  $existingQuery=$db->prepare('SELECT id,name,class_name,batch_id,is_active FROM student_children WHERE tenant_id=? AND family_id=? ORDER BY id');
  $existingQuery->execute([$tenantId,$familyId]);
  $existingRows=[];
  foreach($existingQuery->fetchAll(PDO::FETCH_ASSOC) as $row){
   $existingRows[(int)$row['id']]=$row;
  }
  if(!$children){
   if($existingRows)return;
   $s=self::find('students',$familyId);
   $children=[['id'=>$familyId,'name'=>$s['name']??'Student','class_name'=>$s['class_name']??'','batch_id'=>$s['batch_id']??null,'is_active'=>1]];
  }
  $keptIds=[];
  $upsert=$db->prepare(
   'INSERT INTO student_children(tenant_id,id,family_id,name,class_name,batch_id,is_active,raw_data)
    VALUES(?,?,?,?,?,?,?,?)
    ON DUPLICATE KEY UPDATE name=VALUES(name),class_name=VALUES(class_name),batch_id=VALUES(batch_id),is_active=VALUES(is_active),raw_data=VALUES(raw_data)'
  );
  foreach($children as $c){
   $cid=(int)($c['id']??0);
   $name=(string)($c['name']??'');
   $className=(string)($c['class_name']??$c['className']??'');
   $batchId=!empty($c['batch_id'])?(int)$c['batch_id']:(!empty($c['batchId'])?(int)$c['batchId']:null);
   $isActive=isset($c['is_active'])?(int)(bool)$c['is_active']:1;
   $belongsToFamily=$cid>0&&isset($existingRows[$cid]);
   if($belongsToFamily){
    $keptIds[$cid]=true;
    $prev=$existingRows[$cid];
    if(
     (string)$prev['name']===$name
     &&(string)$prev['class_name']===$className
     &&($prev['batch_id']===null?null:(int)$prev['batch_id'])===$batchId
     &&(int)$prev['is_active']===$isActive
    ){
     continue;
    }
   }elseif($cid<=0||self::childIdExists($cid)){
    $cid=self::nextChildId();
   }
   $keptIds[$cid]=true;
   $upsert->execute([$tenantId,$cid,$familyId,$name,$className,$batchId,$isActive,json_encode($c,JSON_UNESCAPED_UNICODE)]);
  }
  // Deactivate omitted children instead of deleting so historical attendance_records keep their student_id.
  $removedIds=array_values(array_filter(
   array_keys($existingRows),
   static fn(int $existingId):bool=>!isset($keptIds[$existingId])&&(int)$existingRows[$existingId]['is_active']===1
  ));
  if($removedIds){
   $marks=implode(',',array_fill(0,count($removedIds),'?'));
   $db->prepare('UPDATE student_children SET is_active=0 WHERE tenant_id=? AND family_id=? AND id IN ('.$marks.')')
      ->execute(array_merge([$tenantId,$familyId],$removedIds));
  }
 }
 private static function childIdExists(int $id):bool{$q=Database::connection()->prepare('SELECT 1 FROM student_children WHERE id=?');$q->execute([$id]);return(bool)$q->fetchColumn();}
 private static function nextChildId():int{return IdSequence::next('student_children');}
 public static function delete(string $key,string|int $id):void {
  PlanLimitService::assertCanManageRecords(TenantContext::id());
  $tenantId=TenantContext::id();$db=Database::connection();
  if($key==='attendance'){$db->prepare('DELETE FROM attendance_sessions WHERE tenant_id=? AND id=?')->execute([$tenantId,(string)$id]);DashboardCache::invalidate($tenantId);return;}
  $m=self::meta($key);
  if($key==='students'){$q=$db->prepare('SELECT COUNT(*) FROM fee_payments WHERE tenant_id=? AND student_id=?');$q->execute([$tenantId,$id]);if((int)$q->fetchColumn()>0){$db->prepare("UPDATE students SET status='inactive' WHERE tenant_id=? AND id=?")->execute([$tenantId,$id]);DashboardCache::invalidate($tenantId);return;}}
  if($key==='fees'){
   $db->beginTransaction();
   try{
    $ownerQuery=$db->prepare('SELECT student_id FROM fee_payments WHERE tenant_id=? AND id=? FOR UPDATE');
    $ownerQuery->execute([$tenantId,$id]);$studentId=$ownerQuery->fetchColumn();
    $db->prepare('DELETE FROM fee_payments WHERE tenant_id=? AND id=?')->execute([$tenantId,$id]);
    if($studentId!==false&&(int)$studentId>0){
     $latest=$db->prepare('SELECT MAX(paid_on) FROM fee_payments WHERE tenant_id=? AND student_id=?');
     $latest->execute([$tenantId,(int)$studentId]);$lastPaid=$latest->fetchColumn();
     $db->prepare('UPDATE students SET last_payment_date=? WHERE tenant_id=? AND id=?')
        ->execute([$lastPaid===false?null:$lastPaid,$tenantId,(int)$studentId]);
    }
    $db->commit();DashboardCache::invalidate($tenantId);return;
   }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
  }
  $db->prepare('DELETE FROM '.$m['table'].' WHERE tenant_id=? AND id=?')->execute([$tenantId,$id]);
  DashboardCache::invalidate($tenantId);
 }
 private static function saveAttendance(array $data,string|int|null $id):string {
  $db=Database::connection();$batch=(int)($data['batch_id']??0);$date=self::normalize('expense_date',$data['session_date']??date('Y-m-d'));
  $b=$db->prepare('SELECT name FROM batches WHERE tenant_id=? AND id=?');$b->execute([TenantContext::id(),$batch]);$batchName=(string)$b->fetchColumn();if(!$batchName)throw new RuntimeException('Select a batch');
  $session=(string)($id??($data['id']??($date.'_'.$batch)));
  $existing=$db->prepare('SELECT tenant_id FROM attendance_sessions WHERE id=? LIMIT 1');$existing->execute([$session]);$owner=$existing->fetchColumn();
  if($owner!==false&&(int)$owner!==TenantContext::id())throw new RuntimeException('Attendance session belongs to another tuition centre');
  $records=is_array($data['records']??null)?$data['records']:[];
  $allowedStudents=array_map('intval',array_column(self::attendanceStudents($batch),'id'));
  foreach(array_keys($records) as $studentId)if(!in_array((int)$studentId,$allowedStudents,true))throw new RuntimeException('Attendance contains a student outside the selected batch or tuition centre');
  $db->beginTransaction();try{
   $statuses=array_values($records);$present=count(array_filter($statuses,static fn($s)=>$s==='present'));$absent=count(array_filter($statuses,static fn($s)=>$s==='absent'));
   $q=$db->prepare('INSERT INTO attendance_sessions(tenant_id,id,batch_id,batch_name,session_date,present_count,absent_count,total_students,raw_data) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE batch_id=VALUES(batch_id),batch_name=VALUES(batch_name),session_date=VALUES(session_date),present_count=VALUES(present_count),absent_count=VALUES(absent_count),total_students=VALUES(total_students),raw_data=VALUES(raw_data)');
   $q->execute([TenantContext::id(),$session,$batch,$batchName,$date,$present,$absent,count($records),json_encode($records)]);
   $db->prepare('DELETE FROM attendance_records WHERE tenant_id=? AND session_id=?')->execute([TenantContext::id(),$session]);
   $insert=$db->prepare('INSERT INTO attendance_records(tenant_id,session_id,student_id,attendance_status) VALUES(?,?,?,?)');
   foreach($records as $studentId=>$status)if(in_array($status,['present','absent','leave'],true))$insert->execute([TenantContext::id(),$session,(int)$studentId,$status]);
   $db->commit();DashboardCache::invalidate(TenantContext::id());return $session;
  }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
 }
 private static function attendanceList(array $filters=[]):array {
  $sql='SELECT id,tenant_id,batch_id,batch_name,session_date,present_count,absent_count,total_students,raw_data,created_at,updated_at FROM attendance_sessions WHERE tenant_id=?';$p=[TenantContext::id()];
  if(!empty($filters['batch_id'])){$sql.=' AND batch_id=?';$p[]=(int)$filters['batch_id'];}
  if(!empty($filters['month'])&&preg_match('/^\d{4}-\d{2}$/',(string)$filters['month'])){$sql.=' AND DATE_FORMAT(session_date,"%Y-%m")=?';$p[]=$filters['month'];}
  if(!empty($filters['date_from'])){$sql.=' AND session_date>=?';$p[]=$filters['date_from'];}
  if(!empty($filters['date_to'])){$sql.=' AND session_date<=?';$p[]=$filters['date_to'];}
  if(!empty($filters['q'])){$sql.=' AND batch_name LIKE ?';$p[]='%'.trim((string)$filters['q']).'%';}
  $sql.=' ORDER BY session_date DESC LIMIT 1000';$q=Database::connection()->prepare($sql);$q->execute($p);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
  foreach($rows as &$row){$records=json_decode((string)($row['raw_data']??''),true);$row['records']=is_array($records)?$records:[];unset($row['raw_data']);}
  unset($row);return $rows;
 }
 private static function attendanceFind(string $id):?array {
  $q=Database::connection()->prepare('SELECT id,tenant_id,batch_id,batch_name,session_date,present_count,absent_count,total_students,created_at,updated_at FROM attendance_sessions WHERE tenant_id=? AND id=?');$q->execute([TenantContext::id(),$id]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)return null;
  $r=Database::connection()->prepare('SELECT student_id,attendance_status FROM attendance_records WHERE tenant_id=? AND session_id=?');$r->execute([TenantContext::id(),$id]);$row['records']=$r->fetchAll(PDO::FETCH_KEY_PAIR);return $row;
 }
 public static function attendanceStudents(int $batchId):array {
  $q=Database::connection()->prepare("SELECT c.id,c.name,c.class_name,c.family_id FROM student_children c JOIN students s ON s.id=c.family_id AND s.tenant_id=c.tenant_id WHERE c.tenant_id=? AND COALESCE(c.batch_id,s.batch_id)=? AND c.is_active=1 AND s.status='active' ORDER BY c.name");$q->execute([TenantContext::id(),$batchId]);return $q->fetchAll(PDO::FETCH_ASSOC);
 }
 public static function dashboard(string $month,array $filters=[]):array {
  if(!preg_match('/^\\d{4}-\\d{2}$/',$month))$month=date('Y-m');
  $start=$month.'-01';
  $end=(new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
  $db=Database::connection();

  // A billable family must be active and must contain at least one active child profile.
  // This prevents inactive/empty families from inflating the selected month's overdue balance.
  $sql="SELECT s.*,COALESCE(p.paid,0) paid,fa.adjusted_fee AS month_adjusted_fee
   FROM students s
   LEFT JOIN (
    SELECT student_id,SUM(amount) paid
    FROM fee_payments WHERE tenant_id=? AND fee_month=? GROUP BY student_id
   ) p ON p.student_id=s.id
   LEFT JOIN fee_adjustments fa ON fa.tenant_id=s.tenant_id AND fa.student_id=s.id AND fa.fee_month=?
   WHERE s.tenant_id=? AND s.status='active' AND s.joined_on<?";$queryParams=[TenantContext::id(),$start,$start,TenantContext::id(),$end];
  if(!empty($filters['batch_id'])){$sql.=' AND (EXISTS(SELECT 1 FROM student_children fc WHERE fc.tenant_id=s.tenant_id AND fc.family_id=s.id AND COALESCE(fc.batch_id,s.batch_id)=? AND fc.is_active=1) OR (NOT EXISTS(SELECT 1 FROM student_children fcx WHERE fcx.tenant_id=s.tenant_id AND fcx.family_id=s.id) AND s.batch_id=?))';$batch=(int)$filters['batch_id'];array_push($queryParams,$batch,$batch);}
  if(!empty($filters['class_name'])){$sql.=' AND (EXISTS(SELECT 1 FROM student_children fc WHERE fc.tenant_id=s.tenant_id AND fc.family_id=s.id AND fc.is_active=1 AND COALESCE(NULLIF(fc.class_name,\'\'),s.class_name)=?) OR (NOT EXISTS(SELECT 1 FROM student_children fcx WHERE fcx.tenant_id=s.tenant_id AND fcx.family_id=s.id) AND s.class_name=?))';$class=(string)$filters['class_name'];array_push($queryParams,$class,$class);}
  $q=$db->prepare($sql);$q->execute($queryParams);
  $rows=$q->fetchAll(PDO::FETCH_ASSOC);
  $childrenByFamily=self::childrenForFamilies(array_map('intval',array_column($rows,'id')));

  $expected=0.0;$collected=0.0;$pending=0.0;$overdue=0.0;
  $overdueCount=0;$paidCount=0;$partialCount=0;$unpaidCount=0;
  $new=0;$activeChildren=0;$today=new DateTimeImmutable('today');

  foreach($rows as $s){
   $fee=max(0,$s['month_adjusted_fee']!==null?(float)$s['month_adjusted_fee']:(float)$s['monthly_fee']);
   $got=max(0,(float)$s['paid']);
   $due=max(0,$fee-$got);
   $expected+=$fee;$collected+=$got;$pending+=$due;

   if($due<=0)$paidCount++;elseif($got>0)$partialCount++;else$unpaidCount++;

   $children=$childrenByFamily[(int)$s['id']]??[];
   $count=count(array_filter($children,static function($c)use($filters,$s):bool{
    if((int)$c['is_active']!==1)return false;
    if(!empty($filters['batch_id'])&&((int)($c['batch_id']?:($s['batch_id']??0)))!==(int)$filters['batch_id'])return false;
    if(!empty($filters['class_name'])){$childClass=trim((string)$c['class_name']);if($childClass!==''?$childClass!==(string)$filters['class_name']:(string)$s['class_name']!==(string)$filters['class_name'])return false;}
    return true;
   }));
   $activeChildren+=$count;

   $dueMonth=(int)$s['is_fees_advance']
    ?new DateTimeImmutable($month.'-01')
    :new DateTimeImmutable($month.'-01 +1 month');
   $day=min(max(1,(int)$s['due_day']),(int)$dueMonth->format('t'));
   $dueDate=$dueMonth->setDate((int)$dueMonth->format('Y'),(int)$dueMonth->format('m'),$day);
   $joinedOn=new DateTimeImmutable((string)$s['joined_on']);

   // Overdue is counted only when this active family has an active child
   // and the family joined on or before the selected month's due date.
   if($count>0 && $due>0 && $today>$dueDate && $joinedOn<=$dueDate){
    $overdue+=$due;
    $overdueCount++;
   }
   if(substr((string)$s['joined_on'],0,7)===$month)$new+=max(1,$count);
  }

  // Receiving is grouped by the original payment instant converted to India time.
  // Fee-month allocation remains separate from the actual date money was received.
  $monthPayments=self::receivedPayments($start,$end,$filters);
  $byDay=[];$received=0.0;
  foreach($monthPayments as $payment){
   $date=(string)$payment['local_paid_date'];$amount=(float)$payment['amount'];
   $received+=$amount;
   if(!isset($byDay[$date]))$byDay[$date]=['amount'=>0.0,'transactions'=>0];
   $byDay[$date]['amount']+=$amount;$byDay[$date]['transactions']++;
  }

  $timezone=new \DateTimeZone('Asia/Kolkata');
  $todayLocal=new DateTimeImmutable('today',$timezone);
  $todayStart=$todayLocal->format('Y-m-d');
  $currentMonth=$todayLocal->format('Y-m');
  $calendarMonthStart=$todayLocal->modify('first day of this month');
  $calendarMonthEnd=$calendarMonthStart->modify('+1 month');
  $weekStart=$todayLocal->modify('monday this week');
  $weekEndExclusive=$weekStart->modify('+7 days');

  // Reuse one current-window payment query for today, week and month totals.
  // The window includes the previous-month tail if this week crosses a month.
  $currentWindowStart=$weekStart<$calendarMonthStart?$weekStart:$calendarMonthStart;
  if($month===$currentMonth&&$currentWindowStart->format('Y-m-d')===$start){
   $currentWindowPayments=$monthPayments;
  }else{
   $currentWindowPayments=self::receivedPayments(
    $currentWindowStart->format('Y-m-d'),
    $calendarMonthEnd->format('Y-m-d'),
    $filters
   );
  }

  $receivedToday=0.0;$todayTransactions=0;
  $weekByDay=[];$weekReceived=0.0;$weekTransactions=0;
  $calendarMonthReceived=0.0;$calendarMonthTransactions=0;
  foreach($currentWindowPayments as $payment){
   $date=(string)$payment['local_paid_date'];$amount=(float)$payment['amount'];
   if($date===$todayStart){$receivedToday+=$amount;$todayTransactions++;}
   if($date>=$weekStart->format('Y-m-d')&&$date<$weekEndExclusive->format('Y-m-d')){
    $weekReceived+=$amount;$weekTransactions++;
    if(!isset($weekByDay[$date]))$weekByDay[$date]=['amount'=>0.0,'transactions'=>0];
    $weekByDay[$date]['amount']+=$amount;$weekByDay[$date]['transactions']++;
   }
   if($date>=$calendarMonthStart->format('Y-m-d')&&$date<$calendarMonthEnd->format('Y-m-d')){
    $calendarMonthReceived+=$amount;$calendarMonthTransactions++;
   }
  }
  $weekDailyReceiving=[];
  for($offset=0;$offset<7;$offset++){
   $date=$weekStart->modify('+'.$offset.' days')->format('Y-m-d');
   $weekDailyReceiving[]=[
    'date'=>$date,
    'amount'=>(float)($weekByDay[$date]['amount']??0),
    'transactions'=>(int)($weekByDay[$date]['transactions']??0)
   ];
  }

  // Show every elapsed day in the selected month, including zero-receipt days.
  $monthDate=new DateTimeImmutable($start,$timezone);
  $daysInMonth=(int)$monthDate->format('t');
  $lastDay=$month===$currentMonth?(int)$todayLocal->format('j'):($month<$currentMonth?$daysInMonth:0);
  $dailyReceiving=[];
  for($day=$lastDay;$day>=1;$day--){
   $date=$monthDate->setDate((int)$monthDate->format('Y'),(int)$monthDate->format('m'),$day)->format('Y-m-d');
   $dailyReceiving[]=[
    'date'=>$date,
    'amount'=>(float)($byDay[$date]['amount']??0),
    'transactions'=>(int)($byDay[$date]['transactions']??0)
   ];
  }

  $q=$db->prepare('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE tenant_id=? AND expense_date>=? AND expense_date<?');
  $q->execute([TenantContext::id(),$start,$end]);$expenses=(float)$q->fetchColumn();
  $q=$db->prepare('SELECT COUNT(*) FROM enquiries WHERE tenant_id=? AND created_at>=? AND created_at<?');
  $q->execute([TenantContext::id(),$start,$end]);$enquiries=(int)$q->fetchColumn();

  return [
   'month'=>$month,'active_students'=>$activeChildren,'student_families'=>count($rows),
   'new_admissions'=>$new,'expected'=>$expected,'collected_for_month'=>$collected,
   'received_during_month'=>$received,'received_today'=>$receivedToday,
   'today_transactions'=>$todayTransactions,'daily_receiving'=>$dailyReceiving,
   'week_receiving'=>$weekReceived,'week_transactions'=>$weekTransactions,
   'week_daily_receiving'=>$weekDailyReceiving,
   'calendar_month_receiving'=>$calendarMonthReceived,
   'calendar_month_transactions'=>$calendarMonthTransactions,
   'pending'=>$pending,'overdue'=>$overdue,'overdue_count'=>$overdueCount,
   'paid_count'=>$paidCount,'partial_count'=>$partialCount,'unpaid_count'=>$unpaidCount,
   'expenses'=>$expenses,'net'=>$received-$expenses,'enquiries'=>$enquiries
  ];
 }
 public static function reminders(string $month,array $filters=[]):array {
  $studentFilters=$filters;$studentFilters['status']='active';$students=self::all('students',$studentFilters);
  $payments=self::all('fees',['month'=>$month]);$paid=[];
  foreach($payments as $p)$paid[(int)$p['student_id']]=($paid[(int)$p['student_id']]??0)+(float)$p['amount'];
  $adjustments=self::all('fee-adjustments',['month'=>$month]);$adjusted=[];
  foreach($adjustments as $adjustment)$adjusted[(int)$adjustment['student_id']]=(float)$adjustment['adjusted_fee'];
  $today=new DateTimeImmutable('today',new \DateTimeZone('Asia/Kolkata'));$out=[];
  foreach($students as $s){
   $joinedMonth=substr((string)($s['joined_on']??''),0,7);if($joinedMonth!==''&&$joinedMonth>$month)continue;
   $payable=$adjusted[(int)$s['id']]??(float)$s['monthly_fee'];$balance=max(0,$payable-($paid[(int)$s['id']]??0));if($balance<=0)continue;
   $dueMonth=(int)$s['is_fees_advance']?new DateTimeImmutable($month.'-01'):new DateTimeImmutable($month.'-01 +1 month');$day=min(max(1,(int)$s['due_day']),(int)$dueMonth->format('t'));$date=$dueMonth->setDate((int)$dueMonth->format('Y'),(int)$dueMonth->format('m'),$day);
   $out[]=$s+['payable_for_month'=>$payable,'paid_for_month'=>$paid[(int)$s['id']]??0,'pending_amount'=>$balance,'due_date'=>$date->format('Y-m-d'),'days_overdue'=>$today>$date?(int)$date->diff($today)->format('%a'):0];
  }
  usort($out,static fn($a,$b)=>$b['days_overdue']<=>$a['days_overdue']?:$b['pending_amount']<=>$a['pending_amount']);return $out;
 }
 public static function attendanceRecords(string $sessionId):array {
  $q=Database::connection()->prepare('SELECT r.student_id,r.attendance_status,c.name,c.class_name FROM attendance_records r LEFT JOIN student_children c ON c.id=r.student_id AND c.tenant_id=r.tenant_id WHERE r.tenant_id=? AND r.session_id=? ORDER BY c.name');$q->execute([TenantContext::id(),$sessionId]);return $q->fetchAll(PDO::FETCH_ASSOC);
 }
}