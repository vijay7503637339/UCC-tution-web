<?php
declare(strict_types=1);
namespace Ucc\Core;

use PDOStatement;

/** Measures SQL execution time without recording bound values. */
final class ProfilingPDOStatement extends PDOStatement {
 protected function __construct() {}

 public function execute(?array $params=null):bool {
  $started=hrtime(true);
  try {
   return parent::execute($params);
  } finally {
   SqlProfiler::record($this->queryString,hrtime(true)-$started);
  }
 }
}
