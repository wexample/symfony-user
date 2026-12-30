## Routes

`Routing\UserRoute` names every route the package sends users to. Its endpoints:

| Route | Path | What |
|---|---|---|
| `user_security_login_link` | `/login/link` | check route of the magic links |
| `user_security_logout` | `/logout` | handled by the firewall |
| `user_password_reset` | `/password/reset` | target of the reset mail |
| `user_password_activate` | `/password/activate` | target of the activation mail |
| `user_security_two_factor_resend` | `/login/2fa/resend` | sends the code again (POST) |
| `user_security_two_factor_skip` | `/login/2fa/skip` | `dev` only: goes on without the code, the password given — offered on the code's page in the development tone |
| `user_totp_setup_skip` | `/account/authenticator/setup/skip` | `dev` only: an account held until its app is set up goes on without it, for the session — offered on the setup page in the development tone |
| `user_totp_regenerate` | `/account/authenticator/backup-codes/regenerate` | new backup codes (POST) |
| `user_webauthn_creation_options` | `/account/authenticator/devices/options` | `two_factor.webauthn`: what the browser asks a device to make a key with (POST, JSON) |
| `user_webauthn_register` | `/account/authenticator/devices` | the device's answer, added (POST, JSON) |
| `user_webauthn_remove` | `/account/authenticator/devices/{credentialId}/remove` | a device removed (POST, form token) |
| `user_webauthn_request_options` | `/login/2fa/webauthn/options` | what the browser asks a device to sign at sign-in (POST, JSON) |
| `user_accounts_action` | `/accounts/{id}/{action}` | what an administrator does to one account (POST) |

The pages — `LOGIN`, `TWO_FACTOR`, `PASSWORD_FORGOT`, `PASSWORD_NEW`, `PASSWORD_ACTIVATION_INVALID`, `PROFILE`, `TERMS`, `TOTP`, `TOTP_BACKUP_CODES`, `TOTP_SETUP`, `ACCOUNTS`, `ACCOUNT`, `ACCOUNT_ACTIVITY` — are `symfony-user-ds`'s. The texts of the forms and the mails stay here, under `assets/forms/` and `assets/mails/`: a form reads its labels and errors from the domain of its class.

None of these routes is a page to find in a search engine: every controller of the package and of symfony-user-ds carries the route option `UserRoute::OPTIONS_NOINDEX` (`robots: 'noindex, nofollow'`). Where symfony-seo is installed, the pages say it in their robots meta and their `X-Robots-Tag`, and the sitemap leaves them out; without it, nothing reads it. An application drawing its own screens under these names gives its routes the same option.

## Showing the login form elsewhere

The login form is an ajax form: any page can render it, and a successful login lands on the target path saved beforehand — the way a tunnel step would use it.

```php
use TargetPathTrait;

$this->saveTargetPath($request->getSession(), 'main', $this->generateUrl('checkout_payment'));

return $this->renderPage('login_step', [
    'login_form' => $loginFormProcessor->createForm()->createView(),
]);
```

```twig
{{ form_load(render_pass, login_form, '@WexampleSymfonyUserDsBundle/forms/login_form.html.twig') }}
```

An ajax call reaching a protected URL gets a `401` JSON payload whose action redirects to `/login`, instead of an HTML redirect.

## Tunnel steps

Two steps for `symfony-tunnels`, for a checkout or a sign-up that does not start with a login:

- `LoginStep` (`login`) signs the visitor in with the package's login form — second factor included — and sends them on; a signed-in visitor goes straight through.
- `AbstractUserMailStep` (`user-mail`) asks an email. An activated account goes through the login step, the address typed already; any other address gets an account, not activated, created once per tunnel session. The application extends it:

```php
class CheckoutUserMailStep extends AbstractUserMailStep
{
    protected function getStepAfter(TunnelCursor $cursor): AbstractTunnelStep
    {
        return $this->addressesStep;
    }

    protected function createUser(string $email): AbstractUser
    {
        return new User();
    }

    protected function onUserResolved(AbstractUser $user, TunnelCursor $cursor): void
    {
        $this->cart->setUser($user);
    }
}
```

The later steps read the account with `getTunnelUser($cursor)`. The tunnel templates of the application include the bodies `symfony-user-ds` ships: `@WexampleSymfonyUserDsBundle/tunnels/partials/user_mail.html.twig` and `login.html.twig`.

## Magic links in application mails

```php
$link = $magicLinkService->createLink($user, '/invitations/42');
```

The link signs the user in and lands on the given local path. It dies with the next login or password change of the user. `MagicLinkService::createLink()` also works outside a request (commands, workers).

## The account's language

`AbstractUser` implements `HasLocaleInterface` (symfony-translations) and carries a nullable `locale` column, so the mails of an account can be written in its language even when they leave outside its requests (a worker, a webhook). An application adding this version generates a migration for the column.

The application fills it. With `remember_locale: true` and the URL prefixes of symfony-translations, an account reading a page whose URL names a language keeps that language. Otherwise the application calls `setLocale()` where the language is chosen (sign-up, a settings page), or leaves it empty, and mails go out in the default locale.

## Passwords

- `ChangePasswordForm`: the signed-in user, current password required.
- `SetPasswordForm` and `PasswordUpdaterService`: to let an administrator set a password in an application processor.
- `PasswordUpdaterService::update()` ends the other sessions of the account and kills the links sent before.
- At least 8 characters, and a medium score on Symfony's `PasswordStrength`. With `password.refuse_leaked`, one more constraint: the password must not be in a known breach. The check asks `api.pwnedpasswords.com` for the hashes sharing the first five characters of its own — never the password itself —, and lets it through when the API answers badly, so a bad minute at a third party refuses nobody their password. It needs `symfony/http-client`, which the package does not require: install it with the option. Off by default, for the applications on a closed network, which have nobody to ask.

### A password its holder did not choose

`AbstractUser::isPasswordChangeRequired()` marks an account whose password somebody else knows. `PasswordChangeGate`, the first of the account gates, then holds it on `/password/new` — the page of the reset walk, with the same form, asking for no current password: the one it would ask for is the one being taken away. The new password clears the flag.

`PasswordUpdaterService` keeps the flag in step with every password it writes: raised when the signed-in actor is someone else than the account — an administrator setting a password —, cleared in every other case, which are all the holder choosing their own. An application creating an account with a password of its own — a fixture, an import, a migration from another system — raises it itself with `setPasswordChangeRequired(true)`.

Nothing is forced after an invitation or a reset: there, the holder already chose the password, and `createAccount()` writes no password at all.

`AbstractUser` carries the flag as a `password_change_required` column: an application adding this version generates a migration for it.

## The account's own page

`/account` (`UserRoute::PROFILE`, symfony-user-ds) is what the holder reads and changes about itself: its address — shown, not changed, being the identifier it signs in with —, its initials, its roles, its last sign-in, then two forms and a link.

`ProfileForm` carries the name and the language, and only what the application's user class actually has: the first and last name when it uses `UserWithNameTrait`, the language when `framework.enabled_locales` holds more than one. With neither, `ProfileFormProcessor::hasFields()` is false and the page leaves the card out. `ChangePasswordForm` is the second one, and `/account/authenticator` the link.

The entry leading there is the application's to add: the user menu takes it in its `items`.

## Session lifetime

`session.idle_lifetime`, in seconds, signs out a session nobody has asked anything of — the screen left open in a workshop, the tab forgotten on a shared machine. `0`, the default, expires none: the session lives as long as its cookie. It is a delay apart from Symfony's `framework.session.cookie_lifetime` and `gc_maxlifetime`, which say how long a session may live at all, not how long it may live unused.

`SessionIdleSubscriber` stamps the session at each request and, past the delay, signs the account out — the remember-me cookie included, or it would sign straight back in —, journals `session.expired` and lands on `/login?session=expired`, which the login page reads to say why. An ajax call gets the `401` payload instead.

What pushes the delay back is a page being read. The requests under `/_`, which a script makes and not a reader, are held to the delay without pushing it back: a page left open polling keeps no session alive.

## Second factor

- `AbstractUser::setEmailTwoFactorEnabled(false)` spares an account the code — unless `two_factor.required` is on, which makes every sign-in ask a second factor, magic link and login after a reset included.
- `two_factor.app_required_roles` makes an authenticator app mandatory for some roles: the email code lets them in once, the authenticator gate then holds them on `/account/authenticator` until it is set up, and it cannot be turned off.
- `AbstractUser::revokeTrustedDevices()` makes every trusted device ask for a code again.
- Only password logins ask for the code; magic links and the login after a reset do not.
- A correct password waiting for its second factor opens nothing: no protected page (an ajax call gets a `401`), no last login date, no remember-me cookie, no impersonation, no reset proof. It waits `two_factor.pending_lifetime` seconds; past it, the session is dropped and the sign-in starts over from the password. Listeners of `LoginSuccessEvent` in the application should skip a `TwoFactorTokenInterface` token the same way: the event comes again once the code is checked.
- An authenticator app, once set up on `/account/authenticator`, replaces the email code. Its ten backup codes are shown once; each signs in once, on `/login/2fa?backup=1`.
- With `two_factor.webauthn`, a device — a fingerprint, a face, a security key — does too, through WebAuthn (web-auth/webauthn-lib). `/account/authenticator` then shows the app and the devices side by side: "Add this device" makes the browser ask the device for a key, which signs a challenge the session holds (`WebauthnService`); several devices per account, each named after the browser it was added from, removable. The first device of an account without backup codes hands them out, as the app does; the last one gone takes them, unless the app still uses them. At sign-in a device is asked first (scheb provider `webauthn`), the page offering the app and the backup codes besides (`/login/2fa?method=totp`). A device counts as the second factor `app_required_roles` asks for: an account holding the app or a device is not held, and the last of them cannot be removed. Journaled as `account.webauthn_added` and `account.webauthn_removed`.

## Roles

```php
$repository->findByRoles($reversedRoleHierarchy->getParentRoles('ROLE_MANAGER')); // managers and above
$assignableRoles->canAssign($editor, ['ROLE_ADMIN']);                            // never above the editor
```

`findByRoles()` matches whole roles: `ROLE_ADMIN` does not match `ROLE_SUPER_ADMIN`. For impersonation, enable `switch_user` on the firewall and test `is_granted('IS_IMPERSONATOR')` in templates.

## Administering accounts

An administrator creates an account with `createAccount()`: built by the application — email, roles, its own fields —, it is written enabled with no password, and its holder gets an activation mail to choose one (`/password/activate`, then `/password/new`, signed in afterwards; the second factor and the account gates apply as on any sign-in). With no password, nothing signs in with it. A dead activation link — expired, or the account already activated — shows a page telling to ask for a new one. `sendPasswordMail()` sends the activation mail again to an account waiting for it, a mail to choose a new password to an activated one; an earlier link keeps working until it expires, the password is chosen, or the address changes.

`edit()` changes what an account is called — its address, its username, its name where the user class holds one —, under the same rules as a change of roles: an actor edits no account holding a role they do not administer, and a new address must suit the roles held. Its holder is sent nothing.

Deactivate, reactivate, lock, unlock and change roles through `AccountAdministrationService`, not the entity setters — those stay for fixtures and migrations:

```php
try {
    $administration->changeRoles($this->getUser(), $account, ['ROLE_MANAGER']);
} catch (AccountAdministrationException $exception) {
    $exception->refusal; // Enum\AccountAdministrationRefusal, and $exception->roles it is about
}
```

Who may administer is the application's access control. The roles an actor administers are those they reach through the hierarchy — or, with `administration.manages`, those their roles manage: a relation apart from the hierarchy, not transitive, granting no security right, for an administrator who must not open the pages of the accounts they manage. An application narrows it further — the accounts of one organization — with an `AccountAdministrationGuardInterface`, asked before every change.

The service refuses:

- `role_not_assignable`: a role the actor does not administer, given or removed, or an account holding one;
- `target_out_of_scope`: an `AccountAdministrationGuardInterface` refused the pair;
- `account_inactive`: a password mail asked for a disabled or locked account;
- `self_deactivation`, `self_demotion`: the actor deactivating, locking, or removing a role from themselves;
- `last_protected_role_holder`: leaving a role of `administration.protected_roles` with no active holder. The holders are counted under a row lock: of two administrators deactivating each other at once, the second is refused;
- `email_domain_not_allowed`, `exclusive_roles`: the rules of `AccountRulesService`.

`AccountRulesService` holds what an account must always be, whoever writes it: a role of `administration.role_email_domains` held — directly or through the hierarchy — by an address of its domains, compared whole; the roles of `administration.exclusive_roles` never given together. Only given roles count there, so an administrator can reach the roles of the accounts they administer. A Doctrine listener applies these rules on every flush; a profile form changing the address calls `assertValid()` first, to show the refusal. A database `CHECK` constraint, in the application's schema, is the last line.

Each change is journaled — `account.created`, `account.activation_sent`, `account.activated`, `account.password_mail_sent`, `account.deactivated`, `.reactivated`, `.locked`, `.unlocked`, `account.roles_changed` with `roles_before` / `roles_after`, `account.edited` with the `fields` changed, never their values —, each refusal as `account.change_refused` with its code; `extra.actor_id` names the actor.

### The screens

`symfony-user-ds` draws them, and `administration.page_role` decides whether they exist at all: unset — the default — `/accounts` and everything under it answers 404, for everyone, the way the impersonation page does without `switch_user`. Set, that role opens them, and the rules above still say what each administrator may then do. Declare it only where administering accounts from the interface is the intent.

- `/accounts` (`UserRoute::ACCOUNTS`): every account, 25 to a page, searched by address, username or name; and the card that opens one — an address, the roles the actor administers, one switch each. An address another account holds is refused before the database is asked.
- `/accounts/{id}` (`UserRoute::ACCOUNT`): one account — its state, its roles, the change it owes —, the roles form again, and a button per action its state allows (`Enum\AccountAction`): deactivate, reactivate, lock, unlock, send the mail to choose a password. Each posts to `user_accounts_action` with the form CSRF token of the application (`submit`), and comes back to the page with `?done=` or `?refused=<code>`. Where symfony-activity is installed, its recent history too.
- `/accounts/{id}/edit` (`UserRoute::ACCOUNT_EDIT`): what the account is called — address, username, name —, opened in a modal from its page. An address or a username another account holds is refused before the database is asked. A username is 3 to 30 letters, digits, dashes or underscores; it keeps the case it was typed in, and is matched without it — at login, and when another account holds it.
- `/accounts/{id}/activity` (`UserRoute::ACCOUNT_ACTIVITY`): the whole history of the account, a page at a time, narrowed to one category — there only where symfony-activity is installed.

A refusal is shown, never an error page: the form processors call the service inside `formIsValid()`, so `AccountAdministrationRefusal` comes back as an error on the form. The roles the account holds outside the ones the actor administers are kept untouched.

An application drawing its own screens instead reads through the same services: `AccountDirectoryService` lists, searches, pages and describes, `AssignableRolesService` names the roles a field may offer.

## Memberships

An account belongs to groups of the application — a project, a team, an establishment —, with grants in each. The package knows neither the group nor the membership: the application implements the interfaces on its own entities, the way its `User` extends `AbstractUser`.

- `MembershipGroupInterface`: what others are members of — an id, a label, its memberships.
- `MemberInterface`: what holds grants — an account, an organization —, with its memberships. `RepresentativeInterface` is an account acting for other members, the organizations it belongs to: it holds their grants beside its own.
- `MembershipInterface`: a member, a group, and grants, which `Entity\Traits\HasGrantsTrait` stores in a JSON column. The relations to the member and the group are the application's.

```yaml
wexample_symfony_user:
  memberships:
    grants:                      # each grant, with the ones it includes
      administrator: [contributor]
      contributor: [watcher]
      client: [watcher]
      watcher: []
    roles:                       # the role a grant held in any group gives
      administrator: ROLE_PROJECT_ADMIN
    administer_grant: administrator
    oversee_role: ROLE_ADMIN       # a platform role reading every group
    access_scope:                  # the grants #[AccessScope] asks in a record's group
      view_grant: watcher
      edit_grant: contributor
```

A grant undeclared, included or given, or one including itself, stops the container from building.

- `is_granted('contributor', $project)` holds for a member granted `contributor` in that group, or `administrator`. `MembershipService` answers the same in code: `getGrants()`, `holds()`, `isMember()`, `getGroups($member, 'contributor')`.
- The roles of `memberships.roles` — and the roles they reach — are given by a voter, so `access_control` and `is_granted('ROLE_PROJECT_ADMIN')` see them. Both read the memberships at each request: a grant changed applies at the next one, and nobody is signed out. `AbstractUser::getRoles()` does not hold them, nor do the services reading it: the second factor policy, the landing page after login, the roles an administrator assigns.

Records of a group are read through `MembershipScopeService`, at each query rather than through a global Doctrine filter, invisible where the query is read and lifted for everyone by one forgotten `disable()`:

```php
$scope->restrictToCurrentMember($queryBuilder, 'note.project', 'contributor');
$scope->assertInScope($note->getProject());              // 404 outside, never 403
```

No group matches nothing, never everything: an account with no membership, or nobody signed in, reads no row. A record of another group answers 404, which does not tell that it exists.

`withUngrouped: true` keeps the rows of no group too, shared by every group — a catalog some groups add their own entries to.

### Who may view, edit, delete a record

A record says what it hangs from, and `AccessScopeVoter` votes `VIEW`, `EDIT` and `DELETE` (`AbstractEntityVoter`) from it — no voter to write per entity:

```php
#[AccessScope(group: 'project')]                    // the project's watchers view, its contributors change
#[AccessScope(parents: ['scenario'])]               // decided as its scenario is
#[AccessScope(owner: 'author', parents: ['note'])]  // its author always, otherwise as its note
#[AccessScope(group: 'project', catalog: true)]     // a project's own, or else every account's to view
#[AccessScope]                                      // the overseeing role alone
```

```yaml
wexample_symfony_user:
  memberships:
    access_scope:
      view_grant: watcher
      edit_grant: contributor
```

Tried in order: the owner (always allowed), the group (its grants), the first parent set (asked the same attribute), the catalog (viewing only), then `oversee_role`. A path is one property, read through its getter; unset, it is absent. A subclass without an attribute of its own follows its parent's — a Doctrine proxy is one. A record carrying none is left to other voters: with none, refused.

The voter decides on one record; a list is scoped by its query (`restrictToCurrentMember()`), never thinned row by row after paging.

The role of `oversee_role` is the platform's: whoever holds it reads every group as a member holding every grant — `restrictToCurrentMember()` keeps every row, `assertInScope()` lets every group through, `is_granted('contributor', $project)` holds. Records are scoped the same way for everyone, the administrator's case being the package's rather than an `if` in each controller. A role a grant gives under `roles` cannot oversee: holding it in one group would open them all.

With `administer_grant`, an account holding it in groups administers the accounts all of whose groups it holds it in (`Security\Guard\MembershipAdministrationGuard`): one group it does not, and a deactivation would cut that group off too. An account in no group is out of its reach, but for one it creates. An administrator holding the grant nowhere — a platform role — keeps the rules of `administration`.

### Managing members

`MembershipAdministrationService` adds a member to a group (`add($actor, $group, $member, ['contributor'])`), changes its grants (`changeGrants()`) and removes it (`remove()`). It refuses, with `Enum\MembershipAdministrationRefusal`:

- `group_not_administered`: the actor holds neither `memberships.administer_grant` in the group nor `administration.page_role`;
- `already_member`, `invalid_grants` (none, or one undeclared);
- `last_administrator`: the group would be left with no member holding `administer_grant`.

A group just made has nobody administering it to add its first member: `found($creator, $group)` makes its creator a member holding `administer_grant`, once — a group with members already is refused, `already_founded`.

Each change is journaled — `membership.added`, `membership.grants_changed`, `membership.removed`, `membership.change_refused` —, on the account it is about, with the group, the member and the grants before and after in `extra`.

The entities being the application's, it declares how they are made, one `MembershipManagerInterface` per kind of group: its name in urls (`team`), the group and member classes, `createMembership()` and `removeMembership()`. symfony-user-ds draws the screens on it.

The members screen is symfony-user-ds's `memberships(group)`: the members, their grants, and for an administrator the way to change each and to add one. A kind of group whose pages have a layout of their own hosts it in one of them — `{{ memberships(project) }}` in `/projects/{id}/members` —, its manager implementing `HostsMembershipsInterface` to name that page: `memberships_url(group)` and the forms, once a member changed, lead there, and the package's `/memberships/project:{id}` redirects to it. A manager hosting it nowhere keeps the package's page, in the application's private layout.

## Impersonation

Who may impersonate is the firewall's: its `switch_user` key, and the role it names. Without the key, nobody can, the impersonation page and search answer 404 — declare it under `when@dev` alone for an application impersonating in development only:

```yaml
when@dev:
    security:
        firewalls:
            main:
                switch_user: { role: IS_AUTHENTICATED }   # everyone, in development
```

Who may be impersonated is `impersonation.targets`: `administered`, the accounts whose roles the actor administers — the hierarchy, or `administration.manages`, read at each request —, or `any`, every account — a development setting, where the scope of the application's `AccountAdministrationGuardInterface` is not asked either. Never oneself, a disabled or a locked account. `ImpersonationService` applies the rule to the list, the search and — through `ImpersonationGuardSubscriber`, on `SwitchUserEvent` — the switch itself: an account absent from the list cannot be reached by its URL. A voter could not refuse it: with the default strategy, the role voter's grant wins.

The switch happens on the page the chosen account lands on once signed in (`post_login`), so it opens where that account starts. From an impersonation, the page offers the next account and the way back: Symfony leaves the current account before taking the next, so the rights and the rule are always the original account's.

A switch must come from `ImpersonateForm` (`require_intent`): a bare `?_switch_user=` link sent to an administrator switches nobody. A refusal is journaled as `access.denied`, the rule in `extra.reasons` (`impersonation=not_administered`, `no_intent`…).

`GET /account/impersonate/search?q=` (`UserRoute::IMPERSONATE_SEARCH`) answers the accounts matching by email, username or name: 2 characters at least, 20 results, 30 searches a minute per actor. The page is symfony-user-ds's.

## Account picker

Signing in by choosing an account, with no password and no second factor: for an application whose users trust each other, or a demonstration. It is turned on by the firewall alone — no option:

```yaml
security:
    firewalls:
        main:
            custom_authenticators:
                - Wexample\SymfonyUser\Security\Authenticator\LoginFormAuthenticator
                - Wexample\SymfonyUser\Security\Authenticator\AccountPickerAuthenticator
```

Without it, the page (`/login/accounts`, `UserRoute::ACCOUNT_PICKER`, symfony-user-ds) answers 404 and a crafted submission signs nobody in. Every active account can be chosen: all listed up to `impersonation.list_threshold`, searched above (30 searches a minute per IP). The session opens as an `AccountPickerToken`, a class scheb's `security_tokens` does not list, hence no second factor; the account gates still apply, and the journal records `login.succeeded` with the method `account_picker`. Whoever reaches the page signs in as anyone: list it only where that is the intent, or under `when@<env>` for one environment.

## Default account

For an application with a single user, on their own machine: nobody signs in, and whoever comes without a session is the default account. What the application attaches to a user — an author, a preference — has one from the first day, and the application grows into real accounts without changing its code. It takes both the firewall and a username:

```yaml
security:
    firewalls:
        main:
            user_checker: Wexample\SymfonyUser\Security\UserChecker
            custom_authenticators:
                # Last: the other ways in come first.
                - Wexample\SymfonyUser\Security\Authenticator\DefaultAccountAuthenticator

wexample_symfony_user:
    default_account:
        username: '%env(default::APP_DEFAULT_ACCOUNT)%'
        roles: [ROLE_ADMIN] # the default
```

Unset or empty, the default, nobody is signed in: read from an environment variable, the option is on for one machine and off for every other, with the same code and the same image. The firewall's provider must be the entity provider of the user class.

The account is found by its username, whatever its state, and created the first time it is needed: enabled, holding `roles`, without a password, its address `<username>@account.invalid`, a domain that never exists — no mail leaves for it, and it is asked no code by mail. An account already there is taken as it is, its roles included. The session opens as a `DefaultAccountToken`, a class scheb's `security_tokens` does not list; the account gates still apply, and the journal records `login.succeeded` with the method `default_account`. A session already open is left alone, and signing in as somebody else replaces it; signing out leads back to the default account. Disabled or locked, it is not signed in, and the visitor stays one.

A client that keeps no cookie — a probe, a script — opens a session at each request: give it a cookie jar.

**To put the application online**, two things, and the second is not implied by the first: leave the username empty, and have the firewall ask for an account (`access_control`), since a visitor no longer signed in as anyone would otherwise read whatever is open to all. The account itself is kept, with everything attached to it: `user:create-admin <username>@account.invalid` gives it a password.

## Automated accounts

An agent or a script that writes, or is written to, is a user like any other: an author, an addressee, a participant stays one kind of link. Its account is created by the user repository and nobody signs in to it:

```php
$user = $users->createAutomated('Proofreader', $agent->getId());
```

`automatedName`, null for a person, is what it is shown by (`getDisplayName()`); two may be called the same. It has no username, no password, an address that receives nothing (`<id>@account.invalid`), and `UserChecker` refuses it even enabled. The lists of people leave it out — the administration, the account picker, impersonation, `findByRoles()` —; a query of your own does so through `queryPeople()`. The id is optional: given, the account and what it stands for are one identity.

## After signing in

A user lands on the page they were sent away from, when `access_control` lets them in; otherwise on the route of the first role of `post_login.routes` they hold, through the hierarchy; otherwise on `post_login.default_route`, or the home page. Every way in ends there — password, second factor, reset, activation, terms accepted, magic link (`LoginLinkSuccessHandler`, the `success_handler` of `login_link`). A page refused by its controller rather than by `access_control` is not foreseen: it answers 403.

## Security journal

Every security fact is dispatched as a `Wexample\SymfonyUser\Event\SecurityEvent`: its `type` (`Enum\SecurityEventType` — `login.failed`, `second_factor.backup_code_used`, `password.set_by_admin`…), the real `cause` of a failure (`unknown_user`, `bad_password`, `disabled`, `locked`, `throttled`, `invalid_csrf`, `invalid_login_link`, `invalid`, `expired`, `too_many_attempts`, `rate_limited`), the `method` of a sign-in (`password`, `magic_link`, `password_reset`, `second_factor`), the user id, IP, user agent, firewall, request id (`X-Request-Id`, or one generated per request — the same for every package of the suite, see `symfony-security`) and UTC time. Its shape is `symfony-security`'s `AbstractSecurityEvent`, shared with the machine token journal of `symfony-api`.

Every access refused to a fully signed-in user — `access_control`, `#[IsGranted]`, a voter — is journaled as `access.denied`, with `extra.route`, `path` (without its query), `http_method`, `roles`, `attributes` and `reasons`: what the voters gave to `Vote::addReason()`, where an application names the scope it refused (`organization=42`). A visitor sent to the login page is not denied. The same denial — user, route, attributes — is journaled once a minute, the next entry carrying in `suppressed` the count held back. The response stays the application's.

Every security mail handed to the sender is journaled as `security_message.sent`, or `security_message.failed` with the exception class, with `extra.message_type` — never its link, code or body.

It never carries a secret. An identifier typed for an unknown account is kept as `extra.identifier_fingerprint`, an HMAC that groups the attempts without the text.

The package writes them to the `user_security` Monolog channel, warnings for failures: give that channel its own handler and retention. Facts of the application itself go through `SecurityJournalService::record()`.

### The history of an account

Where symfony-activity is installed and enabled, `SecurityActivitySubscriber` writes every fact naming an account into its history, in the `security` category: `security.<type>`, with the method, the cause of a failure, the IP, the user agent, and the actor when an administrator acted. A fact naming no account — an address none holds — has no history to go into. Nothing is kept until the application enables `security` in `wexample_symfony_activity.categories`; what to keep, for how long, and whether to anonymize is decided there. The login history of an account is this category of its history.

The signature of magic and reset links is masked in every log record, the exceptions it carries included: the router logs each request URI, and a 404 quotes the referer. The package declares a masker (`wexample_symfony_user.log_masker.link_signature`, the `hash` query parameter) to `symfony-security`'s redaction processor; an application adds its own there too. Keep `doctrine.dbal.logging` off outside development: the SQL log carries query parameters.

## Account gates

What a signed-in user must do before reaching anything else, once the second factor is checked — whatever the way they signed in. `AccountGateSubscriber` holds them on the page of the first gate still blocking (an ajax call gets a `403` naming it); logout stays open. The package ships three, in this order:

- the password change, when the account's password is one it did not choose: until it is replaced, the account signs in with a secret somebody else knows;
- the authenticator app setup, for `two_factor.app_required_roles`;
- the terms of use, when `terms.version` is set: `/account/terms` shows a link to `terms.text_route`, an accept button, and a way out (sign out). Each acceptance is a `TermsAcceptance` row — user id and identifier, version, UTC time, IP, user agent — never changed nor removed, one per version, journaled as `terms.accepted`. Changing the version asks everyone again at their next request. An administrator impersonating a user is not held, and cannot accept in their name.

An application adds a gate by implementing `Interface\AccountGateInterface`.
