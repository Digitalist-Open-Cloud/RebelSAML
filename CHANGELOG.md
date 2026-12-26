# Changelog

## Unreleased

### Added

- Sign in with SAML single sign-on: a button on the login page, accounts created at the first sign-in or linked to an existing account, and the metadata of Matomo for the identity provider.
- Group mappings: a group of the identity provider gives access to websites as view, write or admin, or makes super user. Access follows a person's groups at every sign-in, and access given by hand is left alone.
- A preview of who gains and who loses access before mappings are saved.
- An accounts page with the linked accounts, their access and where it comes from.
- A status page: how single sign-on is set up, when certificates run out, a security check, and the sign-ins that were refused with the reason.
- A test of the sign-in that shows what the identity provider sends, without signing anyone in.
- An identity provider page: the values for the identity provider with copy buttons, and set-up from a metadata address, read again every day, or from metadata as XML.
- Several certificates of the identity provider at once, for a change of certificate without a break.
- A certificate for Matomo to sign its requests with: made by the plugin or one of your own.
- A rule for who may sign in with a password: everyone, accounts that are not linked, or nobody, with super users kept as a way in.
- No password reset for an account that may not use a password.
- Single logout: logging out of Matomo logs out at the identity provider, and a signed logout request of the identity provider ends the session in Matomo.
- No password confirmation after a sign-in with SSO.
- SCIM 2.0: the identity provider makes, changes and deactivates accounts and keeps group membership up to date, with a token that is kept as a hash.
- Deactivated accounts cannot sign in, lose their sessions and tokens, and can be reactivated on the accounts page.
- The anonymous user is never signed in or given access through the identity provider.
- An existing super user account is linked only when its email address matches the one the identity provider sends.
- With a certificate of its own Matomo also signs what it sends about logging out.
