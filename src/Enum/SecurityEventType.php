<?php

namespace Wexample\SymfonyUser\Enum;

use Wexample\SymfonySecurity\Interface\SecurityEventTypeInterface;

/**
 * Every security fact the package records: the stable codes an audit or a
 * support reads. Failures carry their real cause, in SecurityEvent::$cause.
 */
enum SecurityEventType: string implements SecurityEventTypeInterface
{
    case LOGIN_SUCCEEDED = 'login.succeeded';
    case LOGIN_FAILED = 'login.failed';
    case LOGIN_SECOND_FACTOR_REQUIRED = 'login.second_factor_required';
    case LOGIN_SECOND_FACTOR_EXPIRED = 'login.second_factor_expired';

    case SECOND_FACTOR_CODE_SENT = 'second_factor.code_sent';
    case SECOND_FACTOR_CODE_RESENT = 'second_factor.code_resent';
    case SECOND_FACTOR_SUCCEEDED = 'second_factor.succeeded';
    case SECOND_FACTOR_FAILED = 'second_factor.failed';
    case SECOND_FACTOR_BACKUP_CODE_USED = 'second_factor.backup_code_used';
    /** Development alone: the code not asked, by the click of TwoFactorSkipController. */
    case SECOND_FACTOR_SKIPPED = 'second_factor.skipped';

    case PASSWORD_RESET_REQUESTED = 'password.reset_requested';
    case PASSWORD_RESET = 'password.reset';
    case PASSWORD_CHANGED = 'password.changed';
    case PASSWORD_SET_BY_ADMIN = 'password.set_by_admin';

    case MAGIC_LINK_REQUESTED = 'magic_link.requested';

    case ACCOUNT_TOTP_ENABLED = 'account.totp_enabled';
    /** Development alone: the app not set up, the gate let go for the session (TotpSetupSkipController). */
    case ACCOUNT_TOTP_SETUP_SKIPPED = 'account.totp_setup_skipped';
    case ACCOUNT_TOTP_DISABLED = 'account.totp_disabled';
    case ACCOUNT_WEBAUTHN_ADDED = 'account.webauthn_added';
    case ACCOUNT_WEBAUTHN_REMOVED = 'account.webauthn_removed';
    case ACCOUNT_BACKUP_CODES_REGENERATED = 'account.backup_codes_regenerated';
    case ACCOUNT_TRUSTED_DEVICES_REVOKED = 'account.trusted_devices_revoked';
    case ACCOUNT_IMPERSONATION_STARTED = 'account.impersonation_started';
    case ACCOUNT_IMPERSONATION_ENDED = 'account.impersonation_ended';

    case ACCOUNT_CREATED = 'account.created';
    case ACCOUNT_ACTIVATION_SENT = 'account.activation_sent';
    case ACCOUNT_ACTIVATED = 'account.activated';
    case ACCOUNT_PASSWORD_MAIL_SENT = 'account.password_mail_sent';
    case ACCOUNT_DEACTIVATED = 'account.deactivated';
    case ACCOUNT_REACTIVATED = 'account.reactivated';
    case ACCOUNT_LOCKED = 'account.locked';
    case ACCOUNT_UNLOCKED = 'account.unlocked';
    case ACCOUNT_ROLES_CHANGED = 'account.roles_changed';
    case ACCOUNT_EDITED = 'account.edited';
    case ACCOUNT_CHANGE_REFUSED = 'account.change_refused';

    case MEMBERSHIP_ADDED = 'membership.added';
    case MEMBERSHIP_GRANTS_CHANGED = 'membership.grants_changed';
    case MEMBERSHIP_REMOVED = 'membership.removed';
    case MEMBERSHIP_CHANGE_REFUSED = 'membership.change_refused';

    case TERMS_ACCEPTED = 'terms.accepted';

    /** A fully signed-in user refused a page or an action. */
    case ACCESS_DENIED = 'access.denied';

    /** A security mail handed to the transport; never its link, code or body. */
    case SECURITY_MESSAGE_SENT = 'security_message.sent';
    case SECURITY_MESSAGE_FAILED = 'security_message.failed';

    case LOGOUT = 'logout';

    /** A session signed out for having been left alone too long. */
    case SESSION_EXPIRED = 'session.expired';

    public function isFailure(): bool
    {
        return in_array($this, [self::LOGIN_FAILED, self::SECOND_FACTOR_FAILED, self::ACCOUNT_CHANGE_REFUSED, self::MEMBERSHIP_CHANGE_REFUSED, self::SECURITY_MESSAGE_FAILED, self::ACCESS_DENIED], true);
    }
}
