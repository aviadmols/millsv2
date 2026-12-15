<?php

return [
    // App credentials (Partner Dashboard, custom distribution). The offline access
    // token is captured via OAuth and stored encrypted in `shopify_connection`.
    'api_key' => env('SHOPIFY_API_KEY'),
    'api_secret' => env('SHOPIFY_API_SECRET'),

    // Pinned Admin API version — bump deliberately, in this one place.
    'api_version' => env('SHOPIFY_API_VERSION', '2026-07'),

    'app_url' => env('APP_URL'),

    // The single store this app serves (also captured via OAuth). Used for the
    // embedded CSP frame-ancestors allow-list.
    'shop_domain' => env('SHOPIFY_SHOP_DOMAIN'),

    // Embedded admin (opens inside Shopify Admin via App Bridge).
    'embedded' => filter_var(env('SHOPIFY_EMBEDDED', true), FILTER_VALIDATE_BOOL),

    // OAuth scopes requested at install (ARCHITECTURE.md §1b).
    'oauth_scopes' => env(
        'SHOPIFY_SCOPES',
        'read_products,read_orders,write_orders,read_draft_orders,write_draft_orders,read_customers,write_customers'
    ),

    // Webhook verification secret (app secret) + the single receive endpoint.
    'webhook_secret' => env('SHOPIFY_WEBHOOK_SECRET', env('SHOPIFY_API_SECRET')),
    'webhook_address' => rtrim((string) env('APP_URL'), '/').'/shopify/webhooks',
    'webhook_topics' => [
        'orders/paid',
        'orders/create',
        'orders/cancelled',
        // A customer's default address changed in Shopify → back to our DB
        // (CustomerAddressService::fromShopifyCustomer; only a real change is applied).
        'customers/update',
        'app/uninstalled',
        'products/create',
        'products/update',
        'products/delete',
    ],

    // Sales Channel attribution (ARCHITECTURE.md §1b, D17). source_name MUST equal
    // the channel handle for orders to appear under the app's channel.
    'sales_channel_handle' => env('SHOPIFY_SALES_CHANNEL_HANDLE', 'mills-subscriptions'),
    'order_source_name' => env('SHOPIFY_ORDER_SOURCE_NAME', 'mills-subscriptions'),
    'order_tx_gateway' => 'manual',
    'order_tx_source' => 'external',

    // Place paid orders by completing a draft, so the merchant can edit them in Shopify.
    // Needs Shopify to collect Israeli VAT (Settings > Taxes): a draft cannot be given tax
    // lines, and one without VAT falls back to the direct route.
    'order_via_draft' => filter_var(env('SHOPIFY_ORDER_VIA_DRAFT', false), FILTER_VALIDATE_BOOL),

    // The single subscription product whose variants are the recurring flavors.
    'subscription_product_id' => env('SHOPIFY_SUBSCRIPTION_PRODUCT_ID', '8499033800792'),

    // The hidden pricing product the storefront sells subscriptions through. A paid
    // order carrying one of its variants IS a subscription signup (PaidOrderIngestor).
    'subscription_product_handle' => env('SHOPIFY_SUBSCRIPTION_PRODUCT_HANDLE', 'subs-test'),

    // The customer's personal area on the storefront. An admin opens it with a READ-ONLY
    // preview token (StorefrontToken::mintPreview) to see exactly what the customer sees.
    //
    // It points at the PUBLIC preview page, not Shopify's /account: /account demands a Shopify
    // customer session, so an admin following that link lands on a login form instead of the
    // customer's dashboard. The preview page renders the same dashboard with `preview_mode`,
    // which ignores the Liquid `customer` entirely and hydrates from the token in the URL.
    'storefront_url' => env('STOREFRONT_URL', 'https://millsforpets.com/pages/account-preview'),

    // Storefront personal-area token (frozen v1 format; OTP mints the same shape).
    'storefront_token_secret' => env('STOREFRONT_TOKEN_SECRET'),
    /*
     * How long an SMS login lasts. A day meant a customer who logged in on Monday was
     * asked for a fresh code on Tuesday — for a shop whose customers visit their account
     * a few times a year, that is "log in every single time". Thirty days, and the
     * middleware slides it forward on every visit, so an active customer never re-logs.
     */
    'storefront_token_max_age' => (int) env('STOREFRONT_TOKEN_MAX_AGE_SECONDS', 2592000),
];
