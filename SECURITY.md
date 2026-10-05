# Security policy

## Supported versions

The latest 1.x release of the Amazon plugin receives security fixes.

## Reporting a vulnerability

Please do not open a public issue. Email **security@inventoros.com** with a description, the steps to reproduce and the versions of the plugin and Inventoros you used. We acknowledge reports within three working days and tell you when a fix is released.

## What the plugin guards

- The Login with Amazon client id, client secret and refresh token are stored encrypted with the application key, hidden from serialization, never sent to the browser, and scrubbed from every log and error message (including `Atza|` and `Atzr|` token shapes, `amzn1.oa2-cs.v1.` secrets, `x-amz-access-token` headers and form fields).
- Access tokens are cached encrypted, keyed by a hash of the credentials, and expire before Amazon's expiry. Restricted Data Tokens are used for one call and never stored.
- Requests go only to Amazon's fixed regional endpoints and the LWA token endpoint over HTTPS; no user-entered address is ever called, and redirects are not followed.
- Buyer personal information is requested only when the user turns it on, and only reaches the Inventoros order it belongs to. Webhook events, the MCP tool and the status API never include it.
- Every page and action checks `amazon.view` or `amazon.manage` on the server, the API also checks the token's abilities, and every query is scoped to the user's organization; another organization's ids answer 404.
- Failed work can only be retried as one of this plugin's own jobs, for its own connection.
- Core records change only through core services (`OrderService`, `StockAdjustment::adjust()`, `ProductLocationStockService`), inside transactions, with the connecting user as the actor. The plugin never signs a user in.
