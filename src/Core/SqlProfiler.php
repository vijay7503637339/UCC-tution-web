<?php
declare(strict_types=1);
namespace Ucc\Core;

/**
 * Opt-in request and SQL profiler for diagnosing slow shared-hosting APIs.
 * It never logs bound parameter values or request bodies.
 */
final class SqlProfiler {
 public static function enabled():bool {
  return filter_var($_ENV['APP_PROFILE']??'false',FILTER_VALIDATE_BOOLEAN);
 }

 public static function slowQueryThresholdMs():int {
  return max(1,(int)($_ENV['SLOW_QUERY_THRESHOLD_MS']??'200'));
 }

 public static function slowRequestThresholdMs():int {
  return max(1,(int)($_ENV['SLOW_REQUEST_THRESHOLD_MS']??'500'));
 }

 public static function record(string $sql,int $elapsedNanoseconds):void {
  if(!self::enabled())return;
  $durationMs=$elapsedNanoseconds/1000000;
  $threshold=self::slowQueryThresholdMs();
  if($durationMs<$threshold)return;
  $normalized=preg_replace('/\s+/',' ',trim($sql))??trim($sql);
  $normalized=substr($normalized,0,1800);
  error_log(sprintf(
   '[UCC_SQL] duration_ms=%.1f threshold_ms=%d sql=%s',
   $durationMs,$threshold,$normalized
  ));
 }

 public static function recordRequest(
  string $method,
  string $path,
  int $statusCode,
  int $elapsedNanoseconds
 ):void {
  if(!self::enabled())return;
  $durationMs=$elapsedNanoseconds/1000000;
  $threshold=self::slowRequestThresholdMs();
  if($durationMs<$threshold)return;
  error_log(sprintf(
   '[UCC_API_PROFILE] method=%s path=%s status=%d duration_ms=%.1f threshold_ms=%d memory_peak_bytes=%d',
   strtoupper($method),substr($path,0,240),$statusCode,$durationMs,$threshold,memory_get_peak_usage(true)
  ));
 }
}
