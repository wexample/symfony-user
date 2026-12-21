<?php

namespace Wexample\SymfonyUser\Routing;

/**
 * The routes the package sends users to. The endpoints are its own; the
 * pages are symfony-user-ds's, or the application's under these names when
 * it draws its own screens.
 */
final class UserRoute
{
    /**
     * What every route of the package and of symfony-user-ds carries: none is
     * a page to find in a search engine — a sign-in, a password, an account.
     * symfony-seo reads the option `robots` (the page's robots meta,
     * `X-Robots-Tag`, left out of the sitemap); without it, nothing reads it.
     */
    public const array OPTIONS_NOINDEX = ['robots' => 'noindex, nofollow'];

    // Endpoints, served by this package.
    public const string LOGIN_LINK = 'user_security_login_link';
    public const string LOGOUT = 'user_security_logout';
    public const string PASSWORD_RESET = 'user_password_reset';
    public const string PASSWORD_ACTIVATE = 'user_password_activate';
    public const string TWO_FACTOR_RESEND = 'user_security_two_factor_resend';
    public const string TWO_FACTOR_SKIP = 'user_security_two_factor_skip';
    public const string TOTP_REGENERATE = 'user_totp_regenerate';
    public const string IMPERSONATE_SEARCH = 'user_impersonate_search';
    public const string ACCOUNT_ACTION = 'user_accounts_action';

    // Pages.
    public const string LOGIN = 'user_security_login';
    public const string TWO_FACTOR = 'user_security_two_factor';
    public const string PASSWORD_FORGOT = 'user_password_forgot';
    public const string PASSWORD_NEW = 'user_password_new';
    public const string PASSWORD_ACTIVATION_INVALID = 'user_password_activation_invalid';
    public const string PROFILE = 'user_profile_index';
    public const string ACCOUNTS = 'user_accounts_index';
    public const string ACCOUNT = 'user_accounts_show';
    public const string ACCOUNT_CREATE = 'user_accounts_create';
    public const string ACCOUNT_EDIT = 'user_accounts_edit';
    public const string ACCOUNT_ACTIVITY = 'user_accounts_activity';
    public const string TERMS = 'user_terms_index';
    public const string TOTP = 'user_totp_index';
    public const string TOTP_BACKUP_CODES = 'user_totp_backup_codes';
    public const string WEBAUTHN_CREATION_OPTIONS = 'user_webauthn_creation_options';
    public const string WEBAUTHN_REGISTER = 'user_webauthn_register';
    public const string WEBAUTHN_REMOVE = 'user_webauthn_remove';
    public const string WEBAUTHN_REQUEST_OPTIONS = 'user_webauthn_request_options';
    public const string TOTP_SETUP = 'user_totp_setup_index';
    public const string TOTP_SETUP_SKIP = 'user_totp_setup_skip';
    public const string IMPERSONATE = 'user_impersonate_index';

    public const string IMPERSONATE_ACCOUNT = 'user_impersonate_account';
    public const string ACCOUNT_PICKER = 'user_account_picker';
    public const string MEMBERSHIPS = 'user_memberships_index';
    public const string MEMBERSHIP = 'user_memberships_show';
    public const string MEMBERSHIP_REMOVE = 'user_memberships_remove';

    /** The query parameter telling the forgot page it was reached by a dead link. */
    public const string PARAMETER_LINK = 'link';
    public const string LINK_INVALID = 'invalid';

    /** And the one telling the login page why it is being read again. */
    public const string PARAMETER_SESSION = 'session';
    public const string SESSION_EXPIRED = 'expired';

    /**
     * A page asked for a signed-in visitor: the login page says so, and the
     * page is reached once signed in.
     */
    public const string SESSION_REQUIRED = 'required';
}
