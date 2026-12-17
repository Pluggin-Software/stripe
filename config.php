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
    "module_machine_name" => "es_stripe",
    // Bump the patch digit for a fix (1.0.0 -> 1.0.1), the minor one only
    // for a feature; never renumber a released version. Keep module.json's
    // "version" the same.
    "version_number" => '1.0.0',
    "module_name" => "Stripe",
    "author" => "Kevin Bruce",

    // The one thing this package is for: an outside service and its
    // secrets. docs/architecture/integrations.md.
    'integrations' => [
        'stripe' => [
            'label' => 'Stripe',
            'kind'  => 'none',
            'secrets' => [
                'secret_key' => [
                    'label'    => 'Secret key (sk_live_… or sk_test_…)',
                    'required' => true,
                ],
                'webhook_secret' => [
                    'label'    => 'Webhook signing secret (whsec_…)',
                    'required' => true,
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
