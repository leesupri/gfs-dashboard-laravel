<?php

namespace App\Services\Staff;

use RuntimeException;

/** Phase 6E.3 RM-05: a staff or permission change that was refused. Nothing was changed. */
final class StaffChangeRefused extends RuntimeException
{
    public const SELF_DEACTIVATE = 'self_deactivate';

    public const SELF_DELETE = 'self_delete';

    public const SELF_SECURITY = 'self_security';

    public const LAST_SECURITY_ADMIN = 'last_security_admin';

    /** Phase 6E.3A (D-RM05-1). */
    public const LAST_STAFF_ADMIN = 'last_staff_admin';

    public const REFERENCED = 'referenced';

    /** Phase 6E.3B: Change Password with a wrong current password (not audited). */
    public const WRONG_PASSWORD = 'wrong_password';

    /** Phase 6E.3B: the password changed in another session while this one was changing it. */
    public const STALE_SESSION = 'stale_session';

    private const MESSAGES = [
        self::SELF_DEACTIVATE     => 'You cannot deactivate your own account. Ask another administrator.',
        self::SELF_DELETE         => 'You cannot delete your own account.',
        self::SELF_SECURITY       => 'You cannot remove your own Security Settings access. Ask another administrator.',
        self::LAST_SECURITY_ADMIN => 'At least one active account must keep Security Settings access. Give that access to another active account first.',
        self::LAST_STAFF_ADMIN    => 'At least one active account must keep Staff Settings access. Give that access to another active account first.',
        self::REFERENCED          => 'This account cannot be deleted because other records refer to it. Deactivate it instead.',
        self::WRONG_PASSWORD      => 'Current password is incorrect.',
        self::STALE_SESSION       => 'Your password was changed in another session. Sign in again with the new password.',
    ];

    /** The fixed message of a refusal reason, or null for an unknown one (used by the audit history). */
    public static function messageFor(string $reason): ?string
    {
        return self::MESSAGES[$reason] ?? null;
    }

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'This change is not allowed.');
    }
}
