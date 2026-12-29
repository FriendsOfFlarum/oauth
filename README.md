# OAuth by FriendsOfFlarum

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/fof/oauth.svg)](https://packagist.org/packages/fof/oauth) [![Total Downloads](https://img.shields.io/packagist/dt/fof/oauth.svg)](https://packagist.org/packages/fof/oauth)  [![OpenCollective](https://img.shields.io/badge/opencollective-fof-blue.svg)](https://opencollective.com/fof/donate)

A [Flarum](http://flarum.org) extension. Allow users to log in and register using OAuth 2.0 providers. Supports account linking, automatic email-match linking, and a security-settings page where users can manage their connected providers.

### Bundled providers

By default these providers are included:

- Discord
- Facebook
- Flarum
- GitHub
- GitLab
- Google
- LinkedIn

### Features

- **Login & registration** via any enabled OAuth 2.0 provider
- **Account linking** — authenticated users can connect a provider from their security settings page
- **Email-match auto-link** — if a provider returns a *verified* email address that matches an existing account, the provider is linked automatically and the user is logged in (see [Email trust](#email-trust))
- **Account linked confirmation** — a modal is shown the first time a provider is linked, confirming the connection
- **PKCE support** — providers that support Proof Key for Code Exchange can opt in per-provider
- **Provider avatars** — members who sign up with a provider get its avatar, and so do existing members without an avatar when they link a provider (on its first link, whether from their settings or by a matching confirmed email). An avatar a member already has is never replaced. Turn this off with **Disable avatars from provider**. The avatar is downloaded by a queued job; without a queue worker (the default `sync` driver) that happens during the login, so a first link can take a few seconds longer
- **Group assignment** — automatically assign users to a forum group when they register via a specific provider
- **Admin moderation** — view and manage users' linked provider accounts from the admin panel
- **OAuth-only mode** — optionally make providers the only way members log in and sign up, while administrators keep password login (see [OAuth-only mode](#oauth-only-mode))

### Permissions

This extension provides the ability to view the status of linked OAuth providers (intended for admin and/or moderator use). In order for this to function correctly, you must also set the permission `Moderate Access Tokens` to at least the same group as you require for `Moderate user's linked accounts`.

### Group Assignment

You can configure each OAuth provider to automatically assign users to a specific group when they register. This is useful for tracking which provider users signed up with or for granting specific permissions based on the authentication method.

To configure group assignment:
1. Go to the extension settings
2. Enable the desired OAuth provider
3. Click the settings icon for that provider
4. Select a group from the "Assign Group" dropdown
5. Save your changes

Users who register through that provider will automatically be assigned to the selected group.

### Additional providers

Additional OAuth providers are available for this extension. Here's a handy list of known extensions:

- [Amazon](https://discuss.flarum.org/d/29191-login-with-amazon)
- [Apple](https://discuss.flarum.org/d/31938-blomstra-sign-in-with-apple)
- [Auth0](https://extiverse.com/extension/lodge104/flarum-ext-oauth-auth0)
- [Line](https://discuss.flarum.org/d/31860-sign-in-with-line)
- [Microsoft](https://flarum.org/extension/xrh0905/oauth-microsoft)
- [Slack](https://discuss.flarum.org/d/31039-blomstra-sign-in-with-slack)
- [Twitch](https://github.com/imorland/flarum-ext-oauth-twitch)

If you know of others, please open a PR to add them to this list.

### Screenshots

Default provider settings example
![provider setup example](https://user-images.githubusercontent.com/16573496/201470744-ca8be058-f79c-4fc4-8c19-3ac5af2bd44b.png)

Login/signup example with `Github`, `Twitter`, `Twitch` and `Google` enabled.
![example login](https://user-images.githubusercontent.com/16573496/201470704-91874f67-284a-4fb2-967c-fd9d0eff2d9f.png)

### Installation

```sh
composer require fof/oauth
```

### Updating

```sh
composer update fof/oauth
php flarum migrate
php flarum cache:clear
```

### Configuration

#### Translation

You can replace the text for the forum sign in buttons in two ways:
- Use `fof-oauth.forum.providers.<name>` to replace the name of the provider on the forum side
- Use `fof-oauth.forum.log_in.with_<name>_button` to replace the entire button "Log In with \<name\>" text

A provider whose button label is an admin setting uses that setting instead (see `label()` in [UPGRADE.md](UPGRADE.md)).

#### Logging in with another Flarum forum

The **Flarum** provider lets members log in with their account on another Flarum forum, which needs the [OAuth Provider](https://github.com/flarum/oauth-provider) extension:

1. On that forum's OAuth Provider admin page, add a confidential client whose redirect URI is this forum's callback URL, `https://<your forum>/auth/flarum` (also shown in the provider's settings here). This forum must be served over HTTPS: the OAuth Provider extension only accepts `http://` redirect URIs on loopback addresses. Leave the client's **Allowed scopes** empty, or include `openid profile email`: without `openid` or `email`, logins fail.
2. Here, enable the Flarum provider and enter that forum's URL, exactly as set in its `config.php`, with the client's ID and secret. The URL must use `https://`; plain `http://` is only accepted for `localhost` and loopback addresses, or while this forum is in debug mode. If logins fail because the URL doesn't match, the forum log says "unexpected issuer" and which URL the other forum uses.

Linked accounts belong to that forum: they are stored with its user ID and its host and path. If you point the provider at a different forum, members link their accounts again (a confirmed email that matches links automatically). Changing only `http://` to `https://` keeps the links.

Logins are checked with OpenID Connect: the ID token's signature is verified against the other forum's `/.well-known/jwks.json`, and it must have been issued by that forum URL to this client.

#### Updating email addresses from the provider

With **Update email address from provider** enabled, logging in with an OAuth provider whose email differs from the forum account's starts an email change, but only when the provider confirms the address is verified:

- A confirmation link is sent to the new address, using Flarum's normal email change flow. The account's email only changes once the link is followed.
- A notice is sent to the current address, in the user's preferred language, saying a change was requested and through which provider. If the user didn't do this, their provider account may be compromised.
- While a change to the same address is waiting for confirmation (up to 24 hours), further logins do not send these emails again.

Unverified addresses never start a change, and an address already used by another account is skipped without affecting the login.

| Provider | Starts a change when |
|---|---|
| Discord | the email is marked verified |
| Facebook | always (Facebook does not return unconfirmed addresses) |
| Flarum | the email is confirmed on the provider forum |
| GitHub | the account has a primary, verified email (the public profile email is not used) |
| GitLab | the account's email is confirmed |
| Google | the email is marked verified (see below) |
| LinkedIn | the email is marked verified |

**Google and personal accounts:** Google marks an address verified once the user has proved they control that mailbox, including a personal Google account registered with a non-Gmail address such as `you@yourdomain.com`. Google's own guidance only treats Gmail and Google Workspace addresses as authoritative, because for other domains the mailbox may since have changed hands. This extension also trusts Google's `email_verified` flag for those addresses, since control of the mailbox is already what Flarum relies on for password resets. Without it, such users could never link Google to their existing forum account.

Providers from other extensions only sync once they support this (see [Email trust](#email-trust)). Until then their emails are not synced, and a warning naming the provider is written to the forum log once a day.

#### Signing in when the provider's email isn't confirmed

If a provider reports an email address it hasn't confirmed, and an existing forum account already uses that address, the user is not offered the sign-up form (which could only fail with "email already taken"). Instead they're returned to the forum and the Log In form opens with that provider's button hidden, explaining that the provider hasn't confirmed the address and that, if they already have an account, they can log in and link the provider from their account settings. The email address is not put in the URL, so the form isn't pre-filled. An unconfirmed address can never sign in to or link an existing account automatically.

In [OAuth-only mode](#oauth-only-mode), members can't log in with a password, so the message instead asks them to confirm the address with the provider, or to contact an administrator.

#### OAuth-only mode

Enable **Only allow logging in and signing up with OAuth providers** to make the enabled providers the only way members log in and sign up. While it's on:

- The Log In modal shows only the provider buttons, and the header's Sign Up button is removed. New members sign up through a provider, then complete the usual sign-up form, pre-filled with what the provider shares.
- Members can't log in, sign up or reset their password with a password. The server enforces this, so it isn't just hidden: password logins through the API are rejected too, and a password reset requested for a member sends no email.
- **Change password** and **Change email** are hidden from members' settings, because both need a password.

Administrators keep password login, so you can still get in if a provider stops working, or while the forum is in maintenance mode. Click **Administrator login** at the bottom of the Log In modal to show the password form and the forgot password link.

Before enabling it:

- Keep **Sign up** set to **Open** under Permissions. Flarum uses that setting for sign-ups through providers as well, so closing it stops new members joining at all. The extension settings page shows a warning while OAuth-only mode is on and sign-up is closed.
- Make sure at least one provider is enabled and working. OAuth-only mode has no effect while no provider is enabled, so disabling the last one can't lock members out.
- Existing members who signed up with a password are linked to a provider the first time they log in with it, as long as the provider confirms the same email address their forum account uses (see [Email trust](#email-trust)). Anyone else can't log in until that's resolved. For example, an administrator can change the member's forum email to the address they use with the provider.
- Extensions that ask members to confirm their password reject it in this mode. flarum/gdpr and fof/username-request skip that check for members with a linked provider.

### Extending

It is possible to add additional providers using an extender. See [UPGRADE.md](UPGRADE.md) for a full guide, including a complete example provider class and notes on breaking changes between versions.

In short:

- In your new extension, require `fof/oauth` as a dependency
- Define a new `Provider` class which extends `FoF\OAuth\Provider`
- From your new extension's `extend.php`, register the provider: `(new FoF\OAuth\Extend\RegisterProvider(MyNewProvider::class))`
- Provide the required translations under the `fof-oauth` namespace (see [UPGRADE.md](UPGRADE.md) for required keys)
- Implement `getProviderVerifiedEmail()` so the provider's email can be trusted. See [Email trust](#email-trust).

> **Upgrading an existing provider extension to Flarum 2.x?** See [UPGRADE.md](UPGRADE.md) for the full list of breaking changes.

### Email trust

A provider's email address is only as trustworthy as the provider's own verification of it. Many providers let a user put an address on their account without proving they own it. Your provider decides whether to trust an email in two places.

**1. `suggestions()`, for registration and login.** Call `provideTrustedEmail()` only for an address the provider confirms the user owns. Flarum treats a trusted email as proof of ownership: if it matches an existing account, that account is logged in and linked to the provider identity. Anything else must go through `suggestEmail()`, which only pre-fills the sign-up form.

**2. `getProviderVerifiedEmail()`, for the email sync.** When `Update email address from provider` is enabled, an OAuth login starts a confirmed email change, but only to the address this method returns. Return the email if the provider confirms it is verified, otherwise `null`.

The default implementation returns `null`. A provider that does not implement it never has its email synced, and the forum log records a warning (at most once a day per provider) pointing here. Login and registration are unaffected.

Use one check for both, so they can never disagree:

```php
use Flarum\Forum\Auth\Registration;
use FoF\OAuth\Provider;

class MyProvider extends Provider
{
    // ...

    public function suggestions(Registration $registration, mixed $user, string $token): void
    {
        $this->verifyEmail($email = $user->getEmail());

        if ($this->getProviderVerifiedEmail($user, $token) !== null) {
            $registration->provideTrustedEmail($email);
        } else {
            $registration->suggestEmail($email);
        }

        $registration
            ->suggestUsername($user->getNickname() ?: '')
            ->setPayload($user->toArray());
    }

    public function getProviderVerifiedEmail(mixed $user, string $token): ?string
    {
        // Compare against `true` exactly, so a string such as "false" is not treated as verified.
        return ($user->toArray()['verified'] ?? false) === true ? $user->getEmail() : null;
    }
}
```

What to check depends on the provider:

- **OpenID Connect providers:** the standard `email_verified` claim, e.g. `($user->toArray()['email_verified'] ?? false) === true`. Some providers publish stricter guidance (Google, for instance, only considers itself authoritative for Gmail and Workspace addresses); the bundled Google provider explains in its code why it trusts `email_verified` anyway.
- **Providers with their own flag:** check that flag. The bundled Discord provider uses `verified` and GitLab uses `confirmed_at`.
- **Providers that only return verified addresses** but expose no flag, such as Facebook: return the email, and add a comment stating what the assumption rests on (documentation, or observed behaviour) so it is visible and can be revisited.
- **Providers with no verification signal:** keep the default `null`, and only ever call `suggestEmail()`.

The bundled providers in `src/Providers` are working examples of each case.

### Native app sign-in

A provider can let the forum's own mobile or desktop apps sign members in, for forums that have such an app. No bundled provider does. The app signs in with the provider itself, in the device's browser, as a client of its own at the provider. It then exchanges the ID token it got for a forum token:

```
POST /api/fof/oauth/{provider}/token
Content-Type: application/x-www-form-urlencoded

grant_type=urn:ietf:params:oauth:grant-type:token-exchange
&subject_token=<ID token>
&subject_token_type=urn:ietf:params:oauth:token-type:id_token
```

```json
{
  "access_token": "<forum token>",
  "issued_token_type": "urn:ietf:params:oauth:token-type:access_token",
  "token_type": "Token",
  "user_id": "123",
  "token_id": "456"
}
```

The app sends `Authorization: Token <access_token>` with its API requests, and `DELETE /api/access-tokens/<token_id>` signs it out. It's an ordinary session token: it shows under **Sessions** in the member's security settings, and lasts as long as the forum's "remember me" sessions.

Accounts are matched by linked account, then by email address, which both the provider and the forum must have verified. This doesn't use core's `ResponseFactory`, so an extension that overrides `findUserToLink()` to restrict linking on the website has to refuse here too (see below). Errors are JSON with an `error` member:

| `error` | Status | Meaning |
|---|---|---|
| `registration_required` | 400 | Nobody has this account yet. `username` and `email` hold suggestions. Send the same request again with a `username` to sign up. |
| `email_unverified` | 400 | An account uses this email address, but the provider or the forum hasn't verified it. The member can log in on the website and link the provider there. |
| `invalid_email` | 400 | A new member's ID token has no email address. |
| `registration_closed` | 403 | The person has no account, and sign-up is closed. |
| `invalid_request` | 400 | The ID token isn't valid, was issued more than a few minutes ago, or has signed someone in already. |
| `access_denied` | 400 | The provider refused the person. |
| `too_many_attempts` | 429 | Too many wrong answers to another extension's check, such as a two-factor code. |
| `unsupported_grant_type` | 400 | `grant_type` isn't the one above. |
| `temporarily_unavailable` | 503 | The provider couldn't be reached, or its signing keys are being fetched. Try again after a few seconds. |

Other extensions can add errors of their own. A username the forum doesn't accept, too many invalid ID tokens (429) and maintenance mode (503) give Flarum's usual JSON:API errors instead.

ID tokens must be signed with RS256.

#### Supporting it in a provider

Implement `FoF\OAuth\NativeSignIn\SupportsNativeSignIn`:

```php
use FoF\OAuth\NativeSignIn\NativeApp;
use FoF\OAuth\NativeSignIn\SupportsNativeSignIn;
use FoF\OAuth\Provider;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;

class MyProvider extends Provider implements SupportsNativeSignIn
{
    // ...

    public function nativeApp(): ?NativeApp
    {
        $clientId = $this->getSetting('app_client_id');

        // null switches it off: the endpoint then returns 404.
        return $clientId === '' ? null : new NativeApp(
            issuer: 'https://id.example.com',
            jwksUri: 'https://id.example.com/jwks',
            clientIds: [$clientId]
        );
    }

    public function nativeResourceOwner(array $claims): ResourceOwnerInterface
    {
        // Its getId() must match what the website's sign-in gives.
        return new MyResourceOwner($claims);
    }
}
```

- **Only list your own apps' client IDs.** Whoever runs a listed client can sign in to the forum as any member who uses it.
- **Email addresses** are trusted only if the ID token has `email_verified: true`, whatever `suggestions()` does.
- **Signing everyone out of the app:** `resolve(FoF\OAuth\NativeSignIn\NativeTokens::class)->revoke('my-provider')`. Returning `null` from `nativeApp()` only stops new sign-ins.

#### Checking native sign-ins in an extension

`OAuthLoginSuccessful` isn't dispatched for these sign-ins, as there's no browser session. **An extension that uses it to add a step to signing in, such as a second factor, has to handle native sign-in as well**, or the app skips that step. Listen for `FoF\OAuth\Events\SigningInFromNativeApp`, which comes before anything is changed, and throw a `FoF\OAuth\NativeSignIn\NativeSignInException` to refuse. When the app sent a wrong code, set its `failedAttempt`: 5 within 10 minutes block that person's sign-ins from the app until the 10 minutes are over. `FoF\OAuth\Events\NativeSignInSuccessful` comes afterwards.

### Links

[![OpenCollective](https://img.shields.io/badge/donate-friendsofflarum-44AEE5?style=for-the-badge&logo=open-collective)](https://opencollective.com/fof/donate)

- [Discuss](https://discuss.flarum.org/d/25182)
- [Packagist](https://packagist.org/packages/fof/oauth)
- [GitHub](https://github.com/FriendsOfFlarum/oauth)
- [Flarum 2.0 Upgrade guide for provider extensions](UPGRADE.md)

An extension by [FriendsOfFlarum](https://github.com/FriendsOfFlarum).
