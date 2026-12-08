# Test Microsoft sign-in locally with AzureGraphMock

AzureGraphMock provides a local OpenID Connect server for Microsoft sign-in and a mock Microsoft Graph API for testing user and group lookups. You do not need an Azure tenant or Microsoft credentials.

The sign-in example uses the bundled test identity **Max Mustermann** and an existing local PowerUI account. Signing in does not require a Graph connection, PHP code changes, or a database migration.

## Sign in as Max Mustermann

### 1. Start WAMP and the mock

Start WAMP and open your local PowerUI test installation. Sign in with your usual local admin account and keep that browser window open. Use a separate test installation and test database, not a shared or production environment.

In Windows Explorer, open `vendor\axenox\Microsoft365Connector\AzureGraphMock` under your PowerUI installation and double-click **`Start-AzureGraphMock.bat`**. You do not need to open PowerShell yourself.

At the callback prompt, append `api/oauth2client` to your PowerUI base URL. For example, if PowerUI is at `http://localhost/exface/exface/`, enter the following URL instead of the launcher's default:

```text
http://localhost/exface/exface/api/oauth2client
```

The callback is where the mock sends your browser back after issuing a one-time sign-in code. `api/oauth2client` is the route defined by PowerUI's existing `OAuth2ClientFacade`; it is not a route on the mock. PowerUI receives the code there and exchanges it with the mock for an ID token. If your installation uses a different base URL, append `api/oauth2client` to that URL and use the exact same host, scheme, port, and installation path when opening PowerUI. The launcher accepts `localhost` and `127.0.0.1` for the callback.

Keep the mock window open and copy the value labeled **Local test secret**. On the first launch, the starter generates the secret and saves it in `%LOCALAPPDATA%\AzureGraphMock\client-secret.txt`. It displays and reuses the same value on future launches under your Windows account. Enter it in PowerUI once; you do not need to update the configuration after each restart. If you previously used the launcher that generated a new secret every time, replace the old `client_secret` once with the newly displayed value.

The window also shows the temporary directory containing the copied `fixture.json`. Keep its `profile` set to `"old"` for the first login. The fixture, signing key, and logs remain temporary and are stored separately from the secret.

### 2. Add the mock authenticator to PowerUI

Back up `Config\System.config.json` from your PowerUI installation directory to a protected location outside the web root. Then add the following object to the `SECURITY.AUTHENTICATORS` list in that **installation-local** file. Replace the placeholder with the **Local test secret** from the running mock. Do not use real Microsoft credentials. The example uses the mock's fixed, synthetic tenant and client IDs; leave those values as shown.

**Keep the existing list entries, especially the password authenticator.** If the list does not exist in your local file, copy the existing default list from `vendor\exface\core\Config\System.config.json` into your local file first. The local list replaces the default list rather than adding to it. Do not edit the file under `vendor`.

```json
{
  "class": "\\axenox\\Microsoft365Connector\\AzureGraphMock\\LocalMicrosoftOAuth2Authenticator",
  "id": "AZURE_AD_LOCAL_MOCK",
  "name": "Microsoft 365 (local mock)",
  "tenant": "35070000-0000-4000-8000-000000000010",
  "client_id": "35070000-0000-4000-8000-000000000020",
  "client_secret": "<Local test secret from the mock window>",
  "create_new_users": false
}
```

Leave token sharing and role synchronization at sign-in unconfigured for this test.

### 3. Map the mock identity to the existing user

In the admin window, go to **Administration → Users & Security → Users**. Open the local test account you want to use, for example **Max Mustermann** (`max.mustermann`). Create a local test account first if you do not have one. Open its **Authentication** tab and select **Add**. If the mapping already exists, check it instead of creating a duplicate.

| Field | Value |
|---|---|
| Authenticator | **Microsoft 365 (local mock)**, ID `AZURE_AD_LOCAL_MOCK` |
| Authenticator username | `max.mustermann@example.com` |
| Disabled | No |

Save the mapping. `max.mustermann@example.com` is the external sign-in name (UPN) supplied by the mock. `max.mustermann` is the existing local PowerUI username. You do not need an external UID field for this test.

### 4. Sign in and confirm the result

Open PowerUI at the base URL you used for the callback, in a **private browser window**, and click **Sign in with Microsoft 365** (or **Anmelden mit Microsoft 365** in the German UI). The browser briefly visits the mock and returns to PowerUI. No Microsoft password is requested.

You should now be signed in as the existing `max.mustermann` account. In the admin window, you can check that **Last authenticated on** (`LAST_AUTHENTICATED_ON`) was updated on the mapping. With `create_new_users: false`, a missing mapping causes the sign-in to fail instead of creating another account.

#### Optional: Check what happens when the external sign-in name changes

1. In the running mock window, copy the folder path shown after **`Fixture and logs:`**. It ends in `\runtime`. Paste it into the Windows Explorer address bar and open `fixture.json` there. Edit this temporary copy, **not** the original under `vendor`.
2. Near the top of the file, change `"profile": "old",` to `"profile": "new",` and save. Leave the `profiles` section alone. The change takes effect without restarting the mock.
3. Keep the PowerUI mapping unchanged: **Authenticator username** stays `max.mustermann@example.com`. Close all private browser windows, open a new one, and try **Sign in with Microsoft 365** again.
4. After the test, change `"profile": "new",` back to `"profile": "old",` in the same file and save.

The `new` profile keeps the same external user ID but sends `max.mustermann-renamed@example.com` as the sign-in name. With a username-only mapping, sign-in fails because the stored name no longer matches. If your installation supports lookup by external ID and the ID is already mapped, the same user should still be found.

A profile may also contain an `identity` object. Its values (e.g. `id` or `mail`) replace the global `identity` for this profile, so one fixture can simulate several Entra accounts. The ID token, the `/users` list and `memberOf` all use the merged identity. The [Devman-3507 profile tests](ManualTest_profiles.md) use this.

## Check the mock without changing PowerUI

For these checks, only WAMP PHP and the mock need to run; Apache and PowerUI can stay stopped. The default callback is sufficient because these requests do not use it. Always access the mock through `127.0.0.1:8765`, even if PowerUI uses `localhost`.

| URL | Expected result |
|---|---|
| <http://127.0.0.1:8765/35070000-0000-4000-8000-000000000010/v2.0/.well-known/openid-configuration> | A discovery document with `issuer`, `authorization_endpoint`, `token_endpoint`, and `jwks_uri`, all pointing to the local mock. |
| <http://127.0.0.1:8765/jwks> | A public RSA key (`kty: RSA`, `alg: RS256`). |
| <http://127.0.0.1:8765/v1.0/users> | A `value` array containing Max Mustermann and another test account. |
| <http://127.0.0.1:8765/v1.0/users/35070000-0000-4000-8000-000000000001/memberOf/> | The group `Mock Alt` for Max. |

To check the active-user lookup used by the current sync, run this in a second PowerShell window:

```powershell
$filter = [uri]::EscapeDataString("accountEnabled eq true and userPrincipalName eq 'max.mustermann@example.com'")
$url = 'http://127.0.0.1:8765/v1.0/users?$filter=' + $filter
(Invoke-RestMethod -Uri $url).value | Format-Table displayName, userPrincipalName, accountEnabled
```

The query should return exactly one row for Max. Edit the **copied** `fixture.json` in the directory shown by the launcher, not the file under `vendor`. Changes take effect without restarting the mock.

| Change | Expected result |
|---|---|
| Set `profile` to `"new"`. | The old UPN no longer matches. The new UPN is `max.mustermann-renamed@example.com`, and the group changes to `Mock Neu`. The user ID and email stay the same. |
| Restore `profile` to `"old"` and set `accountEnabled` to `false`. | The active-user lookup returns no rows. The unfiltered list still shows Max with `accountEnabled: false`. |
| Restore `accountEnabled` to `true` and set `graphUnavailable` to `true`. | Graph returns HTTP `503`, not an empty result. |

Restore `profile: "old"`, `accountEnabled: true`, and `graphUnavailable: false` before testing sign-in or sync. `graph.ndjson` in the runtime directory records paths, filters, and query option names, not OAuth codes, tokens, or credentials.

## Optional: Test background synchronization

In the local test installation only, create a connection using `exface\UrlDataConnector\DataConnectors\OData4Connector` with `http://127.0.0.1:8765/v1.0/` as the base URL. If you copy the Graph connection template, remove its `authentication` configuration entirely. Do not use `AzureAppRegistrationAuth`: it targets the real Microsoft token endpoint. Point the data source used by `axenox.Microsoft365Connector.users` and `axenox.Microsoft365Connector.userGroups` at the test connection. Creating a connection by itself does not change the data source.

Run `SyncEntraIdRoles` for **Max only**, with profile `"old"` and the following options:

```json
{
  "authenticator_id": "AZURE_AD_LOCAL_MOCK",
  "use_user_mail_as_fallback": false,
  "disabled_azure_authenticated_users": false,
  "sync_user_mail": false
}
```

In `graph.ndjson`, check how the action looks up the active user and then requests Max's groups. A username-based sync filters by `userPrincipalName` and `accountEnabled`. If the mapping has a saved `AUTHENTICATOR_USER_ID` and the authenticator uses a fixed tenant, the sync filters by `id` instead. Until the `id` attribute has `filter_remote` in the model, this filter is applied in memory and `graph.ndjson` shows `"filter":null` (see Devman-3507 `Status.md`). For PowerUI to assign a role, map a local test role to the external group ID of `Mock Alt` for the mock authenticator. Keep the existing OData4 query builder so that the test exercises the same filter generation as the real sync.

The mock handles `eq`, `in`, `and`, `or`, parentheses, string and Boolean literals, and basic paging and counts. Unsupported filters return HTTP `400` rather than silently matching nothing. `$select` is accepted without projecting the response. The mock does not provide `$metadata`, `/v1.0/me/memberOf`, `@odata.nextLink`, or an app-only `client_credentials` flow.

## How OpenID Connect works in the mock

`LocalMicrosoftOAuth2Authenticator` points the existing Azure provider from `thenetworg/oauth2-azure` at the local mock. The regular authenticator is unchanged. Setting only `url_authorize` and `url_access_token` is not enough because the Azure provider gets its endpoint URLs from discovery.

| Mock route | Purpose |
|---|---|
| `GET /{test-tenant}/v2.0/.well-known/openid-configuration` | Returns the local issuer and endpoint URLs. The client adds `?appid=…`. |
| `GET /{test-tenant}/oauth2/v2.0/authorize` | Sends the browser back to the configured callback with a single-use code and the original `state`. PowerUI performs its normal state check. |
| `POST /{test-tenant}/oauth2/v2.0/token` | Exchanges the code for an access token and a signed ID token. The code expires after two minutes; the ID token lasts one hour. No refresh token is issued. |
| `GET /jwks` | Returns the public RSA signing key. Its `kid` matches the header of the ID token. |

PowerUI reads the identity from the ID token, not from Graph. The token uses the discovery issuer, the mock client ID as its audience, and a stable `oid`, `tid`, and `sub`. `preferred_username` changes with the profile. The client also fetches the signing key when restoring a stored token, so keep the mock running for the whole test session. This setup does not test Azure app registration, Microsoft consent, or tenant policies.

## Troubleshooting and cleanup

| Symptom | What to check |
|---|---|
| `127.0.0.1:8765` is unreachable. | Keep the launcher window open. If the port is occupied, check which process is using it. The mock uses a fixed port. |
| The launcher cannot find PHP or `/jwks` returns `500`. | Check that `php.exe` from WAMP is on `PATH` and `php -m` lists `openssl`. The launcher uses `OPENSSL_CONF` if set, otherwise `extras\ssl\openssl.cnf` under the PHP directory. Check the message in the mock window. |
| Windows blocks the PowerShell script. | Have it approved under your workstation policy. The batch launcher does not bypass that policy. |
| Only the password form appears. | Check that the local `SECURITY.AUTHENTICATORS` list is valid JSON and that PowerUI shows the mock authenticator under **Login Types**. Reload the page and check the Workbench log if needed. |
| The mock returns `invalid_request` or `invalid_client`. | For `invalid_request`, compare the exact callback URL. For `invalid_client`, check the mock client ID and the secret from the currently running instance. |
| The launcher reports an invalid local test secret. | An empty or invalid secret file stops startup. Follow the reset steps below rather than editing the secret by hand. |
| PowerUI cannot match a user. | Check that the copied fixture uses profile `"old"` and that the active `AZURE_AD_LOCAL_MOCK` mapping uses `max.mustermann@example.com`. |

When finished, remove the test authenticator and the mapping you created. If you changed the Graph data source, restore its original connection without exporting the test configuration as the app model. Stop the mock with **Ctrl+C** and delete its temporary directory, including the key and logs.

To reset the secret, stop the mock and delete `%LOCALAPPDATA%\AzureGraphMock\client-secret.txt`. Start the mock again and copy the new **Local test secret** into `client_secret` in the local PowerUI configuration. For routine cleanup, leave the secret file in place so the next launch can reuse it.

Run the mock only on loopback with the supplied launcher, which uses PHP's built-in server, one worker, and an empty document root. Keep the temporary directory outside all web roots. Never deploy the mock configuration or commit the generated secret, private key, or runtime logs.
