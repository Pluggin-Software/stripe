<?php
declare(strict_types=0);

namespace estuaries_modules\Stripe;

use estuaries\Core;
use estuaries\Integrations;
use estuaries\Modules;
use estuaries\ModulesInterface;

/**
 * Stripe: a connector (core 2.109.0, module.json "type": "integration") — a
 * client class (StripeAPI) and its declaration (config.php), nothing a
 * person can open. No pages, no admin screen, no widget: it is added from
 * the store (Add Module -> kind=integration) and managed from Admin ->
 * Integrations, where its "secret_key" and "webhook_secret" are entered.
 * Gather is its first user (docs/architecture/integrations.md).
 *
 * The signatures below are copied from web/modules/_moduletemplate, with
 * its rout_ methods and page-building helpers removed: a connector has
 * none of either.
 */
class Stripe extends Modules implements ModulesInterface
{
    /** A connector answers no requests of its own (ModulePackage::integration_problems()). */
    public const REQUEST_METHODS = [];

    function __construct(Core $core, $get = [], $post = [], $session = [], $module_name = __CLASS__, $attachment_id = null, $alternate_url_up_to_module = null, $module_page_vars = null)
    {
        parent::__construct($core, $get, $post, $session, $module_name, $attachment_id, $alternate_url_up_to_module, $module_page_vars);

        $this->module_links(__CLASS__);
        $this->base_url  = $this->url_up_to_module;
        $this->url_array = $this->core->module_url_array;

        $this->loader();

        $this->module_page_vars = is_array($module_page_vars)
            ? $module_page_vars
            : (json_decode((string) $module_page_vars, true) ?? []);
    }

    public function process($get = [], $post = [])
    {
        return null;
    }

    public function add($get = [], $post = []) {}

    public function edit($id, $get = [], $post = []) {}

    public function delete($id, $get = [], $post = []) {}

    public function form_prep(array $vars_array)
    {
        return $vars_array;
    }

    /**
     * Admin -> Integrations' connection test.
     *
     * Integrations::probe()'s probe_static protocol: a static
     * ClassName::method($core, $entry) — $entry is unused here, everything
     * needed comes from the secret() seam, the same shape as
     * LinkedAccounts::probe() and Turnstile::probe(). Returns
     * [bool|null, string]: true connected, false failed, null not finished
     * setting up yet — which is not a failure (Integrations::badge() and
     * ApiCredentials' test renderer show null as an info box, not a warning).
     *
     * Nothing here names a module: the secret is read unscoped (the shared
     * set every caller gets unless a module asked for its own,
     * Integrations::secret($core, …, for:)).
     */
    public static function probe(Core $core, array $entry = []): array
    {
        $key = Integrations::secret($core, 'stripe', 'secret_key');

        if ($key === null || trim($key) === '') {
            return [null, 'No secret key yet'];
        }

        return self::probe_with(StripeAPI::for_core($core));
    }

    /** The test itself, given a client (1.0.2) — so a test can hand it one with a fake transport. */
    public static function probe_with(StripeAPI $api): array
    {
        try {
            $account = $api->account();
        } catch (\Throwable $e) {
            return [false, $e->getMessage()];
        }

        $name = (string) ($account['business_profile']['name'] ?? $account['email'] ?? $account['id'] ?? 'Stripe');

        return [true, "Connected to {$name}."];
    }
}
