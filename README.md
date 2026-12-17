# pbAuth

Login, registration, password recovery, two-factor authentication, passkeys,
social login and user profile for sites built on [PageBlocks](https://pageblocks.pro) 3.

**📖 Documentation — [pbauth.pageblocks.pro](https://pbauth.pageblocks.pro)**
([English](https://pbauth.pageblocks.pro/docs/) ·
[Русский](https://pbauth.pageblocks.pro/ru/docs/) ·
[Українська](https://pbauth.pageblocks.pro/uk/docs/) ·
[Deutsch](https://pbauth.pageblocks.pro/de/docs/))

[DEMO](https://pbauth-demo.pageblocks.pro/)

### Features

- `/login`, `/register`, `/profile` and `/profile/security` answer right after install — no resources to create
- password reset, password change, confirmed email changes and `POST`-only `/logout` + `/verify-email/confirm`
- sign in by username, e-mail or phone number
- passwordless sign-in via **Passkeys (WebAuthn + Conditional UI)** and **Email Login** (magic link + 6-digit code)
- **TOTP 2FA** with built-in server-side SVG QR codes, 8 backup codes, mandatory 2FA for user groups, and trusted devices
- **Pwned Passwords** breach check (k-anonymity) on new passwords and asynchronously on login
- login activity log, "Sign out everywhere", optional single-session mode, security notification emails, and opt-in self-service account deletion
- **8 social providers** with zero third-party libraries: Google, Yandex, Mail.ru, GitHub, Facebook, Telegram, **VK ID (OAuth 2.1 + PKCE)** and **Sign in with Apple (OIDC + ES256 + RS256 JWKS)**
- **MODX Manager tools** (for `sudo`): "View on the site", "Log in as user" (with return banner, TTL and security guards), and the **"Security (pbAuth)" tab** on user edit pages (reset 2FA, sign out everywhere, manage passkeys/social links, view login log)
- **23 events** (`Dispatcher`), public **`Support\Auth` facade**, replaceable controllers, and one-file configuration
- **`ElementSources` (`pbauth:`) proxy stubs** for templates and `array_replace` merge-loaders for translations (`ru`, `en`, `uk`, `de`)

### Quick start

1. Install **PageBlocks 3**, then pbAuth.
2. **System → System Settings**, filter `pageblocks`: set `pageblocks_routing`
   to **Route Only** or **Full API** — otherwise `/login` and `/register` answer
   "page not found".
3. Enable `pageblocks_load_scripts` so forms submit without a page reload and
   errors highlight in place.
4. Clear the site cache and open `/login`.

Then add one of the shipped chunks to your site header —
`{include 'file:auth/chunks/auth.tpl'}` for links to separate pages, or
`{include 'file:auth/chunks/auth_modal.tpl'}` for modal windows.

Database migrations (`pba_social_accounts`, `pba_user_state`, `pba_login_log`,
`pba_trusted_devices`, `pba_email_logins`, `pba_passkeys`) run automatically at
install inside the installer's PHP process through PageBlocks — `exec()` is not
needed.

### Configuration

The installer seeds a commented stub at `core/App/config/pbauth.php`. The file
belongs to the site; pbAuth only reads it, so upgrades never overwrite it. Write
**only what differs** from `core/components/pbauth/config/defaults.php`.

```php
return [
    'views' => ['profile' => 'file:templates/profile'],
    'rules' => ['profile' => ['phone' => 'required|string', 'fullname' => null]],
    'passkeys_enabled' => true,
    'listeners' => [
        \Boshnik\PbAuth\Events\Dispatcher::USER_SAVING => [MyExtendedFields::class],
    ],
];
```

Dictionaries merge recursively by key; lists are replaced whole. `rules` merges
field by field (`null` drops a shipped field).

### Files and updates

`bootstrap.php` registers the `pbauth:` `ElementSources` provider pointing at
`core/components/pbauth/elements/auth/`. The installer puts thin proxy stubs
(`{include 'pbauth:...'}`) in `core/App/elements/auth/` and `array_replace`
merge-loaders in `core/App/lang/{ru,en,uk,de}/auth.php`. Untouched files
automatically receive fixes and new translation keys on upgrade; any file you
edit stays yours and is never overwritten.

If `core/App/routes/auth.php` exists (pre-1.1.0 layout), pbAuth leaves the site
on its own web routes and does not register component web routes. Delete
`App/routes/auth.php` after moving overrides into `App/config/pbauth.php`.
