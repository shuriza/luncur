<?php

use App\Billing\ManualCheckoutProvider;

$verification = env('LUNCUR_REQUIRE_EMAIL_VERIFICATION');

return [
    // How long an owner-only preview capability link stays valid, in seconds.
    'preview_ttl' => 900,

    // Per-account ceiling across every stored revision, including trashed ones.
    'account_storage_bytes' => (int) env('LUNCUR_ACCOUNT_STORAGE_BYTES', 10737418240),

    'plans' => [
        'legacy' => ['label' => 'Legacy', 'projects' => 10000, 'storage_bytes' => 10737418240, 'collaboration' => false],
        'starter' => ['label' => 'Starter', 'projects' => 5, 'storage_bytes' => 1073741824, 'collaboration' => false],
        'studio' => ['label' => 'Studio', 'projects' => 25, 'storage_bytes' => 5368709120, 'collaboration' => true],
    ],

    /*
    | Grace window after a subscription payment fails, in days.
    |
    | During this window a `past_due` account keeps its entitlement, so a slow
    | retry from the payment provider does not lock a paying customer out. After
    | it lapses the account falls back to its assigned plan.
    */
    'subscription_grace_days' => (int) env('LUNCUR_SUBSCRIPTION_GRACE_DAYS', 7),

    /*
    | Shared secret for verifying billing webhook signatures.
    |
    | The endpoint verifies `X-Luncur-Signature: sha256=<hmac>` over the raw
    | request body. When empty the endpoint refuses every request rather than
    | accepting unsigned events: an unauthenticated caller could otherwise grant
    | itself any plan.
    */
    'billing_webhook_secret' => (string) env('LUNCUR_BILLING_WEBHOOK_SECRET', ''),

    // How long a trashed project keeps its files before `luncur:purge-trash`.
    'trash_days' => (int) env('LUNCUR_TRASH_DAYS', 7),

    'default_configuration' => ['routing' => 'static', 'not_found' => null],
    // Normalised to lower case: account emails are stored verbatim, so the
    // allowlist must not depend on how an operator typed the address.
    'operator_emails' => array_values(array_filter(array_map(
        fn ($email): string => mb_strtolower(trim((string) $email)),
        explode(',', (string) env('LUNCUR_OPERATOR_EMAILS', '')),
    ))),

    /*
    | Require a verified email address before a user can manage projects.
    |
    | Enabled by default in production. It stays off locally because the local
    | mailer writes to the log, so a verification link cannot actually be
    | delivered — enforcing it there would lock every account out.
    */
    'require_email_verification' => blank($verification)
        ? env('APP_ENV', 'production') === 'production'
        : filter_var($verification, FILTER_VALIDATE_BOOL),

    /*
    | Separate origin for published content. When empty, content is served from
    | the application origin. Setting this is an operational decision that also
    | requires DNS, TLS, and a reverse proxy.
    */
    'content_origin' => rtrim((string) env('LUNCUR_CONTENT_URL', ''), '/'),

    // Free space below which the readiness probe reports storage as `degraded`.
    // It is an operator warning, not an outage: the disk still serves requests,
    // so this does not take the instance out of rotation.
    'storage_free_floor_bytes' => (int) env('LUNCUR_STORAGE_FREE_FLOOR_MB', 1024) * 1048576,

    /*
    | Which filesystem disk holds durable tenant content.
    |
    | Immutable revision snapshots under `sites/` and parked queue uploads under
    | `deployments/incoming/` use this disk. ZIP extraction, mutation workspaces,
    | and temporary export/backup archives always stay on the local private
    | workspace because they require seekable operating-system paths.
    |
    | `local` keeps a single-instance installation simple; an S3-compatible disk
    | lets multiple instances share the same durable bytes.
    */
    'content_disk' => (string) (env('LUNCUR_CONTENT_DISK') ?: env('FILESYSTEM_DISK', 'local')),

    'custom_domain_target' => rtrim((string) env('LUNCUR_CUSTOM_DOMAIN_TARGET', ''), '.'),

    /*
    | Prepare uploads on a queue worker instead of on the request thread.
    |
    | Off by default: a queued upload only finishes while `php artisan queue:work`
    | is running, so enabling this without a worker would leave every revision
    | stuck in `processing`. Turn it on once a worker is supervised.
    */
    'queue_deployments' => filter_var(
        env('LUNCUR_QUEUE_DEPLOYMENTS', false),
        FILTER_VALIDATE_BOOL,
    ),

    /*
    | Checkout provider.
    |
    | The class that turns a plan change into a checkout. The default records an
    | upgrade request for an operator instead of charging anything, so the plan
    | page is usable on an installation with no payment provider. A real
    | integration registers its own {@see \App\Contracts\CheckoutProvider} here
    | and configures its credentials; no other code changes.
    */
    'checkout_provider' => env('LUNCUR_CHECKOUT_PROVIDER', ManualCheckoutProvider::class),

    /*
    | Price of each plan in whole Rupiah, as charged by the payment provider.
    |
    | A plan without a price cannot be bought: the provider would have nothing
    | to charge, so `isConfigured()` stays false until every purchasable plan
    | has one. `legacy` is deliberately absent — it is a grandfather tier.
    */
    'plan_prices' => [
        'starter' => (int) env('LUNCUR_PRICE_STARTER', 0),
        'studio' => (int) env('LUNCUR_PRICE_STUDIO', 0),
    ],

    /*
    | WijayaPay credentials.
    |
    | `api_key` is used to sign requests (`md5(code_merchant.api_key.ref_id)`),
    | so it must stay server-side and is never sent to the browser. The callback
    | uses the same secret to verify the provider's `X-Signature`.
    */
    'wijayapay' => [
        'code_merchant' => (string) env('WJPAY_CODE_MERCHANT', ''),
        'api_key' => (string) env('WJPAY_API_KEY', ''),
        'code_payment' => (string) env('WJPAY_CODE_PAYMENT', 'QRIS'),
        'base_url' => rtrim((string) env('WJPAY_BASE_URL', 'https://gateway.wijayapay.com'), '/'),
    ],

    /*
    | How long aggregated public traffic is kept, in days.
    |
    | Analytics only ever reads 7, 30, or 90 days, so older rows are dead
    | weight that grows forever. `luncur:prune-traffic` removes rows older than
    | this; the default of 400 days keeps a full year of history with margin.
    */
    'traffic_retention_days' => (int) env('LUNCUR_TRAFFIC_RETENTION_DAYS', 400),
];
