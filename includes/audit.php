<?php
declare(strict_types=1);

/**
 * Write one append-only audit log row.
 *
 * Password hashes must never be passed to this function.
 */
function writeAuditLog(
    PDO $pdo,
    ?int $userId,
    string $action,
    ?string $entityType = null,
    ?int $entityId = null,
    ?array $oldValues = null,
    ?array $newValues = null
): void {
    $statement = $pdo->prepare(
        'INSERT INTO audit_logs
            (user_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent)
         VALUES
            (:user_id, :action, :entity_type, :entity_id, :old_values, :new_values, :ip_address, :user_agent)'
    );

    $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    $statement->execute([
        'user_id'     => $userId,
        'action'      => substr($action, 0, 50),
        'entity_type' => $entityType === null ? null : substr($entityType, 0, 50),
        'entity_id'   => $entityId,
        'old_values'  => $oldValues === null
            ? null
            : json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        'new_values'  => $newValues === null
            ? null
            : json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        'ip_address'  => $ipAddress === '' ? null : $ipAddress,
        'user_agent'  => $userAgent === '' ? null : $userAgent,
    ]);
}