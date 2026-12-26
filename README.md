# RebelSAML

[![PHPCS check](https://github.com/Digitalist-Open-Cloud/RebelSAML/actions/workflows/phpcs.yaml/badge.svg)](https://github.com/Digitalist-Open-Cloud/RebelSAML/actions/workflows/phpcs.yaml)
[![Semgrep OSS scan](https://github.com/Digitalist-Open-Cloud/RebelSAML/actions/workflows/semgrep.yaml/badge.svg)](https://github.com/Digitalist-Open-Cloud/RebelSAML/actions/workflows/semgrep.yaml)
[![Test plugin with Matomo](https://github.com/Digitalist-Open-Cloud/RebelSAML/actions/workflows/matomo.yaml/badge.svg)](https://github.com/Digitalist-Open-Cloud/RebelSAML/actions/workflows/matomo.yaml)
[![PHPStan check](https://github.com/Digitalist-Open-Cloud/RebelSAML/actions/workflows/phpstan.yaml/badge.svg)](https://github.com/Digitalist-Open-Cloud/RebelSAML/actions/workflows/phpstan.yaml)

Sign in to Matomo with SAML single sign-on. Works with any SAML 2.0 identity provider.

## Install

Put the plugin in `plugins/RebelSAML` and activate it:

```sh
./console plugin:activate RebelSAML
```

The packages it uses are in `vendor`. To update them, run `composer update --no-dev` in the plugin.

It needs Matomo 6 and PHP 8.4 or newer. It cannot be active next to another login plugin
(RebelOIDC, LoginSaml, LoginLdap, LoginOIDC, LoginHttpAuth).

## Set up

At the identity provider, register Matomo as a service provider:

| Field | Value |
| --- | --- |
| Entity ID (audience) | The address of Matomo, for example `https://matomo.example.com/` |
| ACS URL (reply URL) | `https://matomo.example.com/index.php?module=RebelSAML&action=acs` |
| Metadata | `https://matomo.example.com/index.php?module=RebelSAML&action=metadata` |

The identity provider has to sign its answer or the assertion in it.

In Matomo, under Administration → General settings → RebelSAML, fill in the entity ID, the
sign-in address and the certificate of the identity provider. The login page then has a
"Sign in with SSO" button.

## Accounts

- A person is linked to a Matomo account by the NameID the identity provider sends. Use a NameID
  that does not change.
- At the first sign-in, a person is linked to the existing account with the same e-mail address
  (or username, or never: a setting).
- A person without an account gets one, with view access to the websites you set. Switch this off
  to let in only people who already have an account.

## Keycloak

1. In Keycloak, create a client of the type SAML. Its client ID is the entity ID that the Identity
   provider page of the plugin shows.
2. Give the client the reply URL of that page as "Assertion Consumer Service POST Binding URL" and
   as a valid redirect URI.
3. Turn "Sign assertions" on. Turn "Client signature required" off, or give Keycloak the
   certificate of Matomo from the Identity provider page.
4. Add two mappers to the client: "User Property" with the property `email` and the SAML attribute
   name `email`, and "Group list" with the attribute name `groups`, "Single Group Attribute" on
   and "Full group path" off.
5. In Matomo, on the Identity provider page, save the metadata address of the realm:
   `https://<keycloak>/realms/<realm>/protocol/saml/descriptor`.
6. In the settings of the plugin, set the attribute for the email address to `email`.
7. For single logout, give the client the logout address
   `https://<your Matomo>/index.php?module=RebelSAML&action=sls` as "Logout Service Redirect
   Binding URL".

Use "Test the sign-in" on the status page to see what Keycloak sends.

## Identity provider page

Under Administration → SAML SSO → Identity provider you find the values your identity provider asks
for, each with a copy button, and three ways to tell Matomo about the identity provider:

- its metadata address, which Matomo reads again every day, so a replaced certificate is picked up
- its metadata as XML
- by hand, in the settings

Several certificates may be in use at once, which lets an identity provider change its certificate
without a break.

Matomo can sign its requests. Make a certificate on the same page, or use one of your own, and give
it to the identity provider.

## Status and test

The status page shows how single sign-on is set up, when the certificates run out, what a security
check remarks on, and the sign-ins that were refused lately with the reason.

"Test the sign-in" sends you to the identity provider and shows what Matomo is told about you: the
NameID, the attributes, the groups, the account it would use and the access it would give. Nobody is
signed in and nothing is changed.

## Group mappings

Under Administration → SAML SSO → Group mappings, give the groups your identity provider sends
access to websites: view, write or admin, or super user.

- The groups are read from the attribute `groups`, or the one you name in the settings.
- A person's access is brought in line with their groups at every sign-in. Of several groups, the
  highest role wins.
- Access that someone gave by hand in Matomo is left alone. The plugin only takes away what it gave.
- A person without a mapped group may view the default websites of the settings.
- The last super user is never removed.
- "Review changes" shows who gains and who loses access before anything is saved.

Under Accounts you see the linked accounts, their access and where it comes from, and you can
unlink one.

## Passwords and logout

In the settings you choose who may sign in with a password: everyone, accounts that are not linked
to the identity provider, or nobody. The rule applies once the identity provider is set up, and an
account that may not use a password cannot reset one.

Super users may always sign in with a password unless you turn that off. Leave it on to keep a way
in when the identity provider cannot be reached.

With a logout address of the identity provider, read from its metadata or filled in by hand,
logging out of Matomo logs out at the identity provider too, and a signed logout request of the
identity provider ends the session in Matomo.

Matomo asks for the password before sensitive changes. After a sign-in with SSO it does not, since
the account may have no password. You can turn that off in the settings.

## SCIM

With SCIM 2.0 your identity provider makes accounts before people sign in, keeps group membership
up to date, and deactivates the account of someone who leaves.

1. Under Administration → SAML SSO → Identity provider, make a token. It is shown once.
2. Add a rewrite rule to your web server, so the SCIM address reaches the plugin.

   nginx:

   ```nginx
   location /scim/v2/ {
       rewrite ^/scim/v2(/.*)?$ /index.php?module=RebelSAML&action=scim&path=$1 last;
   }
   ```

   Apache:

   ```apache
   RewriteRule ^scim/v2(/.*)?$ index.php?module=RebelSAML&action=scim&path=$1 [QSA,L]
   ```

   The web server must pass the `Authorization` header on to PHP.
3. Give your identity provider the SCIM address, `https://<your Matomo>/scim/v2`, and the token.

What it does:

- An account is known by its username, which cannot be changed. The email address can.
- An account that SCIM makes has no password. It is linked at the first sign-in, by the rule for
  matching accounts in the settings.
- Members of a SCIM group get the access of the group mapping with the same name, at once. Groups
  of SCIM and groups the sign-in names count together.
- A deactivated or deleted account cannot sign in, and its sessions and tokens end at once. What it
  owns in Matomo stays. A super user can reactivate it on the Accounts page.
- The last super user is never deactivated.

Whoever has the token can make accounts, change email addresses and put accounts in groups, and so
reach what your group mappings give. Keep it as safe as a super user's password.

## Tests against identity providers

Two UI tests sign in at a real identity provider:

- `tests/UI/RebelSAMLKeycloak_spec.js` at a Keycloak with the realm of `tests/keycloak/realm.json`,
  by default reached as `http://keycloak:8080`.
- `tests/UI/RebelSAMLSimpleSaml_spec.js` at a SimpleSAMLphp set up with the files in
  `tests/simplesamlphp`, by default reached as `http://simplesamlphp`.

The tests skip when their identity provider is not there. Set `REBELSAML_KEYCLOAK_URL` or
`REBELSAML_SIMPLESAML_URL` to use another address; the tests then fail when it is not reached.
`tests/ci/identity-providers.sh` starts both for a Matomo at `http://localhost`.

Both only take what Matomo signs with `tests/keycloak/matomo.key`. That key is for the tests only:
never use it anywhere else.

## Security

- An answer is taken only when it is signed with the saved certificate, meant for this Matomo,
  not expired, and not used before.
- With "Bind the sign-in to the browser" on, the answer is taken only in the browser that started
  the sign-in. This needs HTTPS.
- Why a sign-in was refused is written to Matomo's log, not shown to the person.
- Matomo trusts what the identity provider says about a person. With accounts matched by email
  address or username, someone who can choose that value at the identity provider gets the Matomo
  account with the same value. Match accounts only by a value people cannot set themselves, or turn
  matching off.
- An existing super user account is linked only when its email address is the one the identity
  provider sends, also when accounts are matched by username.
- Use an HTTPS address for the metadata of the identity provider: its certificate is taken from
  there.
- A deactivated account, or one that may not use a password, gets the same answer as a wrong
  password, and cannot make a token for the API with its password.
