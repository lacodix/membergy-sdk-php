# API/SDK compatibility

All SDK transport now requires a Tenant-owned CMS credential through the trailing named
`cmsToken` constructor argument or Laravel `membergy.cms_token` / `MEMBERGY_CMS_TOKEN`.
It travels only in `X-Membergy-Cms-Token`, independently of the visitor bearer. Missing
configuration fails locally, including guest auth/registration calls. No existing
constructor position changes; injected connectors own their credential. All client copies
retain it. CMS credentials never identify registration applicants or static user tokens.
HTTP 401 with the exact top-level code `cms_client_unauthenticated` maps to
`CmsAuthenticationException`, which extends `MembergyException` independently of visitor
`AuthenticationException`. Visitor 401 codes, including `cms_unauthenticated`, keep their
existing mappings. A CMS denial must not clear an otherwise valid visitor session.
Browser binary image/file delivery and credential-free media URL builders are unchanged.
Redirects/off-origin requests are blocked, debug output is suppressed, and serialization
of clients is rejected. Low-level fatal transport errors now also use the detached SDK
`TransportException`. Response metadata omits the CMS request header and sender exception
chain. Global Laravel event senders/raw Guzzle telemetry are intentionally bypassed.
Cache identities include a credential fingerprint; old entries are cold. Existing
contact GET429/POST no-retry and other transport retry policies are unchanged.

The SDK fails fast when configured for an unsupported API URL version. CMS and
self-service DTOs retain additive response fields through `extra` bags and unknown
block, dynamic-include and menu-target fallbacks.

| SDK line | Membergy API | CMS | Auth | Self-service | BlockDocument | PHP |
|---|---|---|---|---|---|---|
| current `0.x` development line | `v1` | `cms-v1` | `auth-v1` | `self-service-v1` | schema `1` | 8.3+ |

The authenticated person form remains part of `self-service-v1`.
The obsolete `forms-v1` registration contract has been removed: `registration()`
and `Compatibility::FORMS_CONTRACT` no longer exist, and `compatibility()` no longer
returns a `forms` key. The other matrix keys and contract versions are unchanged.

The provisional `registrationOffers()` / `registrationApplications()` implementation
uses a separately captured registration-v1 OpenAPI/schema and 43 real response files.
It is outside the integrated compatibility matrix above and does not add a machine-readable
matrix key. Registration DTOs expose the captured fields without retaining raw response
bags. Backend review and an exclusive serial backend test gate remain pending; any
resulting contract corrections must be incorporated before this contract is considered
integrated or guaranteed for consumers. Early `0.x` package publication does not
establish backend acceptance. See [registration usage](registration.md) for the
provisional surface and integration gates.

The machine-readable equivalent is returned by:

```php
$matrix = $client->compatibility();
```

Compatibility rules:

- a new URL API version requires a new compatible SDK line;
- additive fields within an integrated contract version do not require a major SDK
  release and are retained in `extra`;
- a changed meaning, removed field or changed field type requires a new contract
  version;
- BlockDocument schema changes are independent from the URL API and require a new
  schema number plus renderer support;
- the copied backend fixtures and BlockRegistry remain subject to separate
  cross-repository byte-for-byte checks for backend integration acceptance.

The current CMS v1 registry contains 17 block types, including `table` and the inert
editorial `member_continuation` marker. Tables preserve header/no-header semantics and
escape plain cells. Page/Post details, summaries and search hits expose server-supplied
`hasMemberContinuation` (also retained in the existing `extra` bag), defaulting to false on older responses. Authorization and the
public/private content projection remain backend-owned; the SDK does not infer access.

Native contact definition retrieval and submission are supported through
`content()->forms()`; see [contact forms](contact-forms.md). Main's original
ContactFormBlock constructor positions and legacy handle/topics hydration remain
supported with native UUID/configuration properties. Supplied malformed UUIDs fail.
The default Blade view stays an inert hook, overridable by the application.

Anchor scopes remain page/following, with omitted scope defaulting to page and inert
optional levels. Immutable render-tree context also supports published columns views
that call renderBlocks with three arguments, without static or per-request worker state.
Testimonials retain optional descriptions; missing media/file selections remain nullable.
Known `raw_html` and rich-text fields retain the existing backend-sanitized rendering
contract; unknown block types and versions remain suppressed.

All 74 current backend CMS JSON fixtures and the separate registry are byte-gated
against the authoritative checkout. The current schema family is mirrored in the existing
AnchorNavigation fixture directory and compared independently. Synthetic anchor examples
are not HTTP captures. Registration response/wire/schema parity is a separate gate and
is not implied by CMS alignment. See the README for published-view upgrade effects.

## Guest website cache

The SDK can use an authenticated server-side guest `GET` of a Pages, Menus or
Boilerplates list or detail when Membergy returns `200` JSON with
`Cache-Control: private, max-age=900, must-revalidate`. The cacheable API response
varies on `Accept`, `Authorization`, `Cookie`, `Origin`, `X-Membergy-Cms-Token`,
`Referer` and `X-Livewire`. The SDK recognizes the last two fields only for eligible
private guest responses whose outgoing requests omit both headers. The SDK skips
responses with unknown or wildcard `Vary`, `Set-Cookie`, `no-store`, `no-cache` or an
incompatible response format. Guest requests use the configured server CMS key and
omit visitor authorization, cookies and `Origin`. The visitor token stays in its
own scope when present. The fresh guest policy requires the SDK's original Guzzle
sender and handler stack. A custom stack, replaced sender, client certificate or
client SSL key bypasses both response caches for guest website reads.
Use the built-in transport to verify guest caching against a real backend. A
kernel-injected sender can still be used for separate HTTP contract tests.

Deployments that still return `private, no-store` do not enable this cache. The SDK
regression tests use separate Laravel HTTP requests with mocked upstream responses
and independent PHP workers sharing a Laravel file store. The worker test observes
a failed lock acquisition before the owner completes. Verify the response headers
and cache behavior against the target deployment before a website pilot.

The local website TTL defaults to 900 seconds. Enabled settings below 300 seconds
are invalid. The remaining API freshness can reduce the TTL below 300 seconds.
The SDK uses `Date`, `Age` and monotonic transit time to calculate the age of a guest
response. Application response middleware can tighten caching policy within the
limits set by the upstream response. A cache fill requires the unchanged upstream
body and representation headers. A store can evict entries earlier. An expired
guest entry requires a full fetch and upstream failures surface to the caller.

Typed resources and direct synchronous sends share the compatible conditional
public and opt-in member cache. Direct sends use the conditional policy exclusively.
When a matching upstream `401`, `403`, `404` or `410` is observed, the SDK evicts
the corresponding entries. If a `304` forbids reuse after the SDK supplied a
validator on a synchronous `GET`, the SDK makes one unconditional fetch. The legacy
`ttl`, `resource_ttls` and PSR-16 equivalents accept shorter values, including zero
to disable the conditional cache for a resource.
Posts, Search, Events and other non-website routes use their existing policies.
Auth, registration, self-service, writes and the interactive contact-form GET bypass
response storage. Form references in page content remain eligible for the guest cache.

When the Laravel service provider uses a shared store that provides atomic locks,
synchronous guest cache misses for the same key share one refresh, including
transport retries. The lease covers the configured transport budget up to 120 seconds.
Budgets outside that range and explicit PSR-16 stores use uncoordinated fetches,
including a Laravel repository passed to `withCache()`. A waiter checks for a usable result
for up to two seconds or its request timeout, whichever is shorter. If the lock is
still held and the response is unavailable, the waiter receives `TransportException`.
The async Saloon promise lifecycle can surface an unprocessed `304` or reject an
HTTP error before cache response middleware runs. Guest caching and the unconditional
follow-up use synchronous sends. Different keys, purges and uncached endpoints still
produce upstream traffic and use API rate limits.

For existing Laravel installations, add `website_enabled` and `website_ttl` under
`cache` in a published `config/membergy.php` to use the new environment settings.
The provider defaults missing options to enabled and 900 seconds. Set
`MEMBERGY_WEBSITE_CACHE_ENABLED=false` to roll back the website policy, or
`MEMBERGY_CACHE_ENABLED=false` to disable SDK response caching. Rebuild cached config
when applicable and run `php artisan membergy:cache-clear` against each affected SDK
store. With PSR-16, call `flush()` on a client configured for that store and namespace.

Purge scopes are the API instance and version, tenant and SDK prefix. A resource
purge such as `flush('pages')` includes lists, details and query variants across CMS
credentials for that scope. A refresh that started before the purge cannot fill
the new generation. Prior cache keys become cold on upgrade. Purging invalidates
SDK lookups and old entries can remain in storage until their TTL elapses.
Purges rely on the shared store retaining their generation markers.
Calling `ResponseCache::invalidate()` directly without a namespace keeps its
prefix-wide scope in the supplied stores. Use `MembergyClient::flush()` for an
API- and tenant-scoped purge.

An edit, unpublish, privacy change or remote CMS credential revocation can leave a
previously eligible guest response visible until expiry or a consumer purge. Dropping
the API opt-in header affects the next upstream fetch. For immediate withdrawal, keep
the affected route out of this policy until the consumer caches can be invalidated
reliably. HTML containing submission tickets should remain `private, no-store`.

## CI and automatic releases

PRs and pushes to `main` run Pest on PHP 8.3 with Testbench 10 and on PHP 8.4,
8.5 and 8.6 with Testbench 11. Each PHP version uses both lowest and stable
dependency resolution. PHP 8.6 uses Pest 5; the other jobs use Pest 4. A separate
job on PHP 8.3 with Testbench 10 and stable dependencies validates the Composer
manifest and runs PHPStan and Pint once. PHPStan reports findings as GitHub Actions
annotations.
Secretless CI uses `composer test -- --exclude-group=backend-fixture-sync`:
only the real CMS fixture, CMS schema and registration cross-repository gates
are excluded; all synthetic drift tests remain. `composer test` without that filter
still requires both backend roots and fails if either is unavailable.

The reusable release workflow starts only on a push to `main` and only after both
the Pest matrix and the separate PHPStan and formatting job pass.
Package releases require no private backend credentials, checkout or attestation.
Independent backend contract review and exclusive serial backend tests remain
pending for provisional registration-v1; accepted corrections must be incorporated
before that contract is integrated or guaranteed for consumers.
The real fixture and schema gates remain available separately with authoritative
backend checkouts. Passing fixture sync does not replace backend review or runtime
acceptance. Package `0.1.0` is early development and is not a DSTG launch.

The release job runs
[`rymndhng/release-on-push-action` v0.28.0](https://github.com/rymndhng/release-on-push-action/tree/aebba2bbce07a9474bf95e8710e5ee8a9e922fe2),
pinned to `aebba2bbce07a9474bf95e8710e5ee8a9e922fe2`, with
`bump_version_scheme: minor` and `use_github_release_notes: true`, matching
laravel-model-filter's versioning behavior. It uses GitHub's `releases/latest`:
with no existing release or tags, the default first version is **`v0.1.0`**, then
**`v0.2.0`** on the next eligible minor bump. Associated PR labels `release:major`,
`release:minor` and `release:patch` override the default (in that priority order).
**`[norelease]` in the tip commit title** or a **`norelease` label on an associated PR**
suppresses publication while validation still runs. GitHub generates the release
notes; no PHP package version string is maintained.

Only publication has `contents: write` and `pull-requests: read`; package quality
has read access. Main runs and publication are serialized; superseded PR checks may
be cancelled. Failed or cancelled quality checks prevent publication. PRs never
release, and there is no manual release trigger. The action targets the validated
push SHA. Re-runs retain the original push SHA, so only re-run the latest main run; older re-runs could publish older code as the next version. GitHub may replace pending runs with newer pushes. If publication is
interrupted, inspect provider state before retrying. No backend deployment occurs.

## Safe high-level HTTP and transport exceptions

Non-registration Resource operations now expose only SDK `MembergyException` subtypes
for Saloon HTTP/transport failures. Generic `HttpRequestException` exposes numeric
`status` as its only server metadata; `TransportException` has no HTTP status or response.
Both use fixed messages. Mapped authentication, two-factor, own-data, validation and
rate-limit types retain their documented fields, including validation `errors` /
`errorCode`, challenge / expiry and `retryAfterSeconds`. All these resource failures
have `getPrevious() === null`. Malformed JSON error bodies retain status-based mappings;
malformed two-factor metadata falls back to the generic HTTP exception.

This is an intentional change from the pre-release high-level Saloon contract, including
`ServiceUnavailableException` on 503. Consumers must catch SDK HTTP/transport exceptions
or `MembergyException` instead. Direct `MembergyClient::connector()->send()` retains the
raw Saloon interface and can expose sensitive request/response objects and vendor chains.
Validation fields and two-factor challenges remain intentionally accessible to callers
but are redacted in PHP's native `var_dump` output. Their public typed values can still
appear in Symfony VarDumper, Laravel `dump` / `dd`, `var_export` or serializers; never log
or serialize their contents. Only parameters marked `#[SensitiveParameter]` (including
Request objects, profile value arrays and opaque newsletter tokens) are masked in default
exception traces, not protected against deliberate introspection.
Registration exceptions, wire contracts, retries and caching are unchanged.

## Additive self-service/form v1 repeater extension (2026-10-08)

The backend adds `type: repeater`, recursive typed `FormField::fields`, and nullable `max`.
`FormDefinition::repeaterRows()` preserves keys and values. `PersonProfile::contactDetails`
and `bankDetails` decode the keyed own contacts and owner-only bank object. Existing scalar
fields and update names remain unchanged. Update accepts keyed arrays or typed `ContactDetail`/
`FormRow` objects and encodes an empty contact set as `{}`. Full own IBAN is sensitive owner data;
all self-service requests remain authenticated and responses private/no-store.

The three `me/person*.json` files are copied byte-for-byte from backend HTTP captures, generated
by `SelfServiceApiTest --update-snapshots`, then verified without that flag. The 64 CMS
fixtures and separate registration fixture family remain independently synchronized.


Joining dates: `RegistrationVersion::joiningDate` is null or a typed
`RegistrationJoiningDate` with mode, default and typed value/label options. Submit optional
`desired_joining_date` using `RegistrationSubmission::fromArray()`. `RegistrationInput::joiningDate()`
checks the transport shape; the server enforces offer mode/window and the valid ticket window.
Off refuses the key including null; enabled omission/null/empty uses the submission-time default.
One wish applies to all participants. Prefill exposes `desiredJoiningDate`.


## Additive password/access self-service-v1 extension (2026-10-08)

`me()->password()->update()` returns `PasswordUpdateResult`. Closed request and success
schemas, strict unknown-field rejection and private/no-store responses are provided by the
backend. Error mappings reuse 422 validation and 429 throttling exceptions. The SDK marks
password arguments sensitive and suppresses Saloon request debugging for this operation.
`TenantAccess::managementUrl` is nullable; missing values from older backends hydrate as null.
The password operation requires the new backend route. Existing tokens are preserved and no
mail is sent. The 64 CMS fixtures (including access-management and password-updated)
remain byte-identical; registration sync is independent.


## Website-login hardening (package D, 2026-10-08)

Auth-v1 adds optional `remember` to credential issuance, `challenge`/`expires_at` to the
confirmed-2FA 409, and `POST /token/two-factor`. Successful token responses add `remember`
and `login_email`. The SDK hydrates older missing metadata as false/null; a consumer requiring
external 2FA must require the updated backend with a usable challenge. SDK and backend should
ship together for the security tightening: unmarked old tokens are now 401 and generic admin
API routes are centrally 403 for all website tokens. No full-scope integration issuer remains.
Legacy raw token responses retain their transport shape but share issuance/expiry/scope rules
and reject confirmed 2FA before issuing anything.

Self-service-v1 adds `POST /me/password/confirm`, typed `AuthResult`, and dedicated 423
`PasswordConfirmationRequiredException` for own-person data/form reads and writes. Login after
2FA, explicit confirmation and password change update the same token timestamp. No token
revocation or mail is added to password changes. Normal lifetime is sliding two hours;
remembered lifetime is absolute 30 days. These constraints are enforced by the backend hook,
not the client. First-party cookie-stateful Membergy remains supported.

64 CMS fixtures and BlockRegistry, plus the independent registration contract/fixture
family, are copied byte-for-byte from the backend. New/changed auth responses use official HTTP snapshot capture,
format-check random credentials and replace only a single scalar as documented in provenance.
The sync suite uses both backend-root environment variables and verifies without regeneration.


## One-time management login (package E, 2026-10-09)

`$client->me()->managementLogin()` returns `ManagementLogin` with a sensitive `url` and typed
`expiresAt`. Its URL and payload parameters are SensitiveParameter and its __debugInfo redacts
the URL. The request uses self-service-v1; 403/401/429 map to the existing forbidden/auth/rate
exceptions. This method needs the additive backend management-login route and ticket migration.
64 CMS fixtures plus the BlockRegistry and the independent registration provenance
are synced byte-for-byte. Capture and canonicalization remain backend-owned.

The server enforces a 60-second single-use ticket bound to user, club and issuing website token.
Global landlords retain website login, but cannot issue/redeem the management bridge and
receive no management_url capability. Ordinary permitted club managers remain eligible.
Real management rights, token lifetime and confirmed 2FA activation are checked again on redeem.
The new web session inherits the token confirmation time, preserving the three-hour password
gate. It replaces any existing Membergy session, including impersonation, and has one fixed club
management target. Website and Membergy logouts stay independent. Treat the URL as a credential;
never print it or enable raw response debugging. Configure upstream access logs to mask ticket paths.

## Optional tenant password-reset presentation

`auth()->requestPasswordResetLink($email, $tenant)` adds an explicit tenant slug. Omitted
or null sends exactly the previous email-only body; the connector tenant is never inferred.
Request and completion return the existing `AuthResult` and keep the anonymous auth-v1
contract, including bearer stripping and sensitive payload diagnostics. No response/schema
fixture is regenerated for this additive request argument.

The backend's new `website_password_reset_url` opt-in requires exclusive account affiliation
with that explicit club. Ordinary exclusive managers qualify; landlords and global/foreign
affiliations fall back centrally. The old setting remains inert. Website URLs contain token
only. The global broker still owns expiry, one-use validation and native reset events;
successful central/API resets now revoke website-scoped user tokens, retaining integrations.
Newsletter DOI version 2 likewise binds the exact pending subscription generation; old v1
links need reissuing and cannot authorize a later resubscription.

## Account invitation request

`auth()->requestAccountInvitation($email)` requires the additive auth-v1 backend route
`POST /api/v1/tenant/{public_slug}/account-invitations` and the configured tenant's CMS
credential. It accepts a 202 only with the closed `invitation_requested` acknowledgement.
The SDK maps `401 cms_client_unauthenticated` to `CmsAuthenticationException` and uses
the existing validation, rate-limit and transport exceptions.

The five backend HTTP response captures for `202`, `401`, `404`, `422` and `429` are mirrored
byte for byte under `tests/Fixtures/Contracts/Cms/v1/auth`. The matching `auth.schema.json`
is mirrored under `tests/Fixtures/Contracts/AnchorNavigation/v1`. The auth resource tests
exercise those response bodies through the SDK. Constructed Saloon and Guzzle responses
exercise the final Guzzle request through an independent Saloon mock.

## Account invitation acceptance

`auth()->acceptAccountInvitation($token, $password, $passwordConfirmation)` requires a
backend with the auth-v1 route `POST /api/v1/tenant/{public_slug}/account-invitations/accept`.
The SDK takes the slug and CMS credential from the client configuration. Both invitation
POSTs use the same header allowlist, send the method's JSON fields, bypass the cache, and
disable automatic retries and redirects. Membergy validates the password and confirmation,
including a server-side limit of 72 UTF-8 bytes per field.

Both operations require HTTPS and server certificate verification. Insecure `verify`
values, request-level handlers, modified Guzzle stacks, and nonempty raw `curl` and
`stream_context` options fail with `UnsafeRequestException` before dispatch. Configure
the PHP trust store or use Guzzle's existing `verify` option with a readable local CA
bundle file for a private CA. Local previews require a trusted TLS endpoint too.

Acceptance requires HTTP 200 and the exact `{"data":{"status":"invitation_accepted"}}`
envelope. The SDK maps 401 and 403 to `CmsAuthenticationException`, 404 to
`ResourceNotFoundException`, 422 to `RequestValidationException`, and 429 to
`RateLimitException`. Both operations use fixed local validation messages for recognized
fields and parse `Retry-After`. Transport failures use `TransportException`.

Low-level Saloon responses retain the upstream response body and headers with the SDK's
existing credential redaction. Their diagnostic PSR request omits the invitation payload
and CMS credential. PHP serialization of the invitation request or its pending request
is blocked. Trusted application code can still inspect the original request and pending
request in process, including their payload, or explicitly create a PSR request for
dispatch. Treat those objects and low-level upstream responses as sensitive.

The SDK exercises the five mirrored backend HTTP response captures (200, 401, 404, 422,
and 429) and checks their byte parity and the auth-v1 schema through `backend-fixture-sync`.
Separate tests use constructed responses to verify the final Guzzle request and retry policy.
