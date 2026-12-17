<?php
declare(strict_types=1);
namespace Ucc\Core;

/**
 * Backwards-compatible shim for any older internal caller.
 *
 * Application access is granted to every authenticated active tenant member.
 * Authentication and tenant isolation are enforced separately.
 */
final class TenantAuthorizer {
 public static function allows(string $permission):bool {
  return true;
 }
}
