<?php

/**
 * Stripe (core 2.109.0): a connector, not a module with pages — it holds
 * nothing but a client class (StripeAPI) and this declaration. No roles,
 * widget, nav_links, quick_actions or admin_link; no rout_ methods; its
 * REQUEST_METHODS (Stripe.php) is empty. It is added and managed from
 * Admin -> Integrations, never from Modules Admin
 * (docs/architecture/integrations.md, "Connectors").
 */
$config = [
    // Bump the patch digit for a fix (1.0.0 -> 1.0.1), the minor one only
    // for a feature; never renumber a released version. Keep module.json's
    // "version" the same.
    "version_number" => '1.0.1',
    "module_name" => "Stripe",
    "author" => "Kevin Bruce",

    // The one thing this package is for: an outside service and its
    // secrets. docs/architecture/integrations.md.
    'integrations' => [
        'stripe' => [
            'label' => 'Stripe',
            'kind'  => 'none',
            'secrets' => [
                // refuse_prefixes (core 2.110.0; an older core ignores it):
                // the keys people paste by mistake, each refused with where
                // the right one is. 1.0.1, after a publishable key went in
                // as the secret key on gatheryeround.com.
                'secret_key' => [
                    'label'    => 'Secret key (sk_live_… or sk_test_…)',
                    'required' => true,
                    'refuse_prefixes' => [
                        'pk_'    => "That's your publishable key (it starts pk_), not the secret key. In Stripe, go to Developers → API keys and copy the Secret key, which starts sk_. If there isn't one, click Create secret key; Stripe shows it only once.",
                        'whsec_' => "That's a webhook signing secret (it starts whsec_); it goes in Webhook signing secret. The secret key is in Stripe under Developers → API keys and starts sk_.",
                    ],
                ],
                'webhook_secret' => [
                    'label'    => 'Webhook signing secret (whsec_…)',
                    'required' => true,
                    'refuse_prefixes' => [
                        'pk_' => "That's an API key, not the webhook signing secret. In Stripe, go to Developers → Webhooks, open this site's endpoint and reveal its Signing secret, which starts whsec_.",
                        'sk_' => "That's an API key, not the webhook signing secret. In Stripe, go to Developers → Webhooks, open this site's endpoint and reveal its Signing secret, which starts whsec_.",
                        'rk_' => "That's an API key, not the webhook signing secret. In Stripe, go to Developers → Webhooks, open this site's endpoint and reveal its Signing secret, which starts whsec_.",
                    ],
                ],
            ],
            // Resolves to estuaries_modules\Stripe\Stripe (Integrations::provider_class()).
            'provider'     => 'Stripe',
            'probe'        => 'probe',
            'probe_static' => true,
            'roles'        => [1, 2],
        ],
    ],
];
