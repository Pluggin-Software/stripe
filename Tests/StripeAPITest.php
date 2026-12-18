<?php
declare(strict_types=1);

namespace estuaries_modules\Stripe\Tests;

use estuaries\Core;
use estuaries\DB;
use estuaries\Integrations;
use estuaries\Secrets;
use estuaries_modules\Stripe\Stripe;
use estuaries_modules\Stripe\StripeAPI;
use estuaries_modules\Stripe\StripeError;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * estuaries_modules\Stripe\StripeAPI (moved from core's StripeAPITest in
 * 2.109.0, the Stripe connector package; built core 2.99.4): the calls over
 * Stripe's REST API and the webhook signature check, with no SDK. Nothing
 * here reaches the network: every call goes through the transport seam.
 *
 * Also covers Stripe::probe(), the Integrations connection test — only the
 * "no key yet" branch, which is the one path that never reaches StripeAPI's
 * own (real, curl) transport; a working key would need the network, which
 * no test here may touch (core's NoRealCoreInTestsTest neighbor, the same
 * rule this package follows).
 */
final class StripeAPITest extends TestCase
{
    private const KEY    = 'sk_test_not_a_real_key_0000';
    private const SECRET = 'whsec_test_secret';
    private const NOW    = 1_700_000_000;

    /** @var list<array{method:string,url:string,form:array,headers:array}> */
    private array $sent = [];

    protected function setUp(): void
    {
        Secrets::reset();
        Integrations::reset();
    }

    protected function tearDown(): void
    {
        Secrets::reset();
        Integrations::reset();
    }

    private function api(int $status = 200, string $body = '{"id":"x","url":"https://checkout.stripe.com/c/x"}'): StripeAPI
    {
        return new StripeAPI(self::KEY, function (string $method, string $url, array $form, array $headers) use ($status, $body): array {
            $this->sent[] = compact('method', 'url', 'form', 'headers');

            return ['status' => $status, 'body' => $body];
        });
    }

    private static function header(string $payload, int $t, string $secret = self::SECRET): string
    {
        return 't=' . $t . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $secret);
    }

    /* ── webhook signatures ───────────────────────────────────────────── */

    public function testAGoodSignatureAnswersTheEvent(): void
    {
        $payload = '{"id":"evt_1","type":"customer.subscription.updated"}';

        $event = StripeAPI::verify_webhook($payload, self::header($payload, self::NOW), self::SECRET, self::NOW);

        self::assertSame('evt_1', $event['id']);
    }

    public function testAWrongSecretATamperedBodyOrNoHeaderIsRefused(): void
    {
        $payload = '{"id":"evt_1"}';

        self::assertNull(StripeAPI::verify_webhook($payload, self::header($payload, self::NOW, 'whsec_other'), self::SECRET, self::NOW));
        self::assertNull(StripeAPI::verify_webhook('{"id":"evt_2"}', self::header($payload, self::NOW), self::SECRET, self::NOW));
        self::assertNull(StripeAPI::verify_webhook($payload, null, self::SECRET, self::NOW));
        self::assertNull(StripeAPI::verify_webhook($payload, 'garbage', self::SECRET, self::NOW));
        self::assertNull(StripeAPI::verify_webhook($payload, self::header($payload, self::NOW), '', self::NOW));
    }

    public function testAnOldOrFutureTimestampIsRefused(): void
    {
        $payload = '{"id":"evt_1"}';

        self::assertNull(StripeAPI::verify_webhook($payload, self::header($payload, self::NOW - 301), self::SECRET, self::NOW));
        self::assertNull(StripeAPI::verify_webhook($payload, self::header($payload, self::NOW + 301), self::SECRET, self::NOW));
        self::assertNotNull(StripeAPI::verify_webhook($payload, self::header($payload, self::NOW - 299), self::SECRET, self::NOW));
    }

    /** Stripe sends a v1 per active secret while one is being rolled; any match will do. */
    public function testAnyOfSeveralSignaturesMayMatch(): void
    {
        $payload = '{"id":"evt_1"}';
        $good    = hash_hmac('sha256', self::NOW . '.' . $payload, self::SECRET);

        $header = 't=' . self::NOW . ',v1=' . str_repeat('0', 64) . ',v1=' . $good . ',v0=ignored';

        self::assertNotNull(StripeAPI::verify_webhook($payload, $header, self::SECRET, self::NOW));
    }

    public function testASignedBodyThatIsNotJsonIsRefused(): void
    {
        self::assertNull(StripeAPI::verify_webhook('not json', self::header('not json', self::NOW), self::SECRET, self::NOW));
    }

    /* ── the calls ───────────────────────────────────────────────────── */

    public function testNestedParametersAreFlattenedTheWayStripeReadsThem(): void
    {
        self::assertSame([
            'mode'                                => 'subscription',
            'line_items[0][price]'                => 'price_1',
            'line_items[0][quantity]'             => '1',
            'subscription_data[metadata][user_id]' => '28',
            'allow_promotion_codes'               => 'true',
        ], StripeAPI::form([
            'mode'                  => 'subscription',
            'line_items'            => [['price' => 'price_1', 'quantity' => 1]],
            'subscription_data'     => ['metadata' => ['user_id' => 28]],
            'allow_promotion_codes' => true,
        ]));
    }

    public function testACheckoutSessionIsAPostOfItsParameters(): void
    {
        $session = $this->api()->checkout_session(['mode' => 'subscription', 'customer_email' => 'a@example.org']);

        self::assertSame('https://checkout.stripe.com/c/x', $session['url']);
        self::assertSame('POST', $this->sent[0]['method']);
        self::assertSame('https://api.stripe.com/v1/checkout/sessions', $this->sent[0]['url']);
        self::assertSame(['mode' => 'subscription', 'customer_email' => 'a@example.org'], $this->sent[0]['form']);
        self::assertSame(StripeAPI::VERSION, $this->sent[0]['headers']['Stripe-Version']);
    }

    public function testAPortalSessionNamesTheCustomerAndTheWayBack(): void
    {
        $this->api()->portal_session('cus_1', 'https://gather.test/plan');

        self::assertSame('https://api.stripe.com/v1/billing_portal/sessions', $this->sent[0]['url']);
        self::assertSame(['customer' => 'cus_1', 'return_url' => 'https://gather.test/plan'], $this->sent[0]['form']);
    }

    public function testCancellingIsADeleteOfThatSubscription(): void
    {
        $this->api(200, '{"id":"sub_1","status":"canceled"}')->cancel_subscription('sub_1');

        self::assertSame('DELETE', $this->sent[0]['method']);
        self::assertSame('https://api.stripe.com/v1/subscriptions/sub_1', $this->sent[0]['url']);
    }

    public function testAccountIsAGetWithNoBody(): void
    {
        $account = $this->api(200, '{"id":"acct_1","email":"owner@example.org"}')->account();

        self::assertSame('acct_1', $account['id']);
        self::assertSame('GET', $this->sent[0]['method']);
        self::assertSame('https://api.stripe.com/v1/account', $this->sent[0]['url']);
        self::assertSame([], $this->sent[0]['form']);
    }

    public function testAnIdThatIsNotAnIdIsRefusedBeforeAnythingIsSent(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            $this->api()->cancel_subscription('sub_1/../../charges');
        } finally {
            self::assertSame([], $this->sent);
        }
    }

    public function testStripesOwnErrorMessageIsThrownWithoutTheKey(): void
    {
        $api = $this->api(400, '{"error":{"message":"No such price: price_x","type":"invalid_request_error"}}');

        try {
            $api->checkout_session(['mode' => 'subscription']);
            self::fail('no exception');
        } catch (StripeError $e) {
            self::assertSame('No such price: price_x', $e->getMessage());
            self::assertSame(400, $e->status);
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testAnUnreadableAnswerIsAnErrorToo(): void
    {
        $this->expectException(StripeError::class);

        $this->api(502, '<html>bad gateway</html>')->checkout_session([]);
    }

    public function testAKeyIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StripeAPI('   ');
    }

    /* ── Stripe::probe() ──────────────────────────────────────────────── */

    /**
     * No secret key saved anywhere (the shared store answers nothing, and
     * there is no legacy_config fallback declared for this key): probe()
     * never reaches StripeAPI or the network, and answers null — "not
     * finished setting up", not "broken" — with the exact message the
     * Integrations screen shows.
     */
    public function testProbeWithNoSecretKeyIsNotYetReady(): void
    {
        $db = $this->createStub(DB::class);
        $db->method('column_exists')->willReturn(true);
        $db->method('select')->willReturn([]);

        $core               = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->db           = $db;
        $core->config_root  = sys_get_temp_dir();
        $core->app_root     = sys_get_temp_dir();
        $core->session      = [];
        $core->config       = [];

        self::assertSame([null, 'No secret key yet'], Stripe::probe($core));
    }

    /** 1.0.2: for_core() reads the stored key — with none stored it refuses as the constructor does. */
    public function testForCoreWithNoStoredKeyRefuses(): void
    {
        $db = $this->createStub(DB::class);
        $db->method('column_exists')->willReturn(true);
        $db->method('select')->willReturn([]);

        $core               = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->db           = $db;
        $core->config_root  = sys_get_temp_dir();
        $core->app_root     = sys_get_temp_dir();
        $core->session      = [];
        $core->config       = [];

        $this->expectException(InvalidArgumentException::class);
        StripeAPI::for_core($core);
    }

    /** 1.0.2: probe_with() names the account when Stripe answers. */
    public function testProbeWithAWorkingKeyNamesTheAccount(): void
    {
        $api = $this->api(200, '{"id":"acct_1","business_profile":{"name":"Pluggin Software, LLC"}}');

        self::assertSame([true, 'Connected to Pluggin Software, LLC.'], Stripe::probe_with($api));
        self::assertStringEndsWith('/v1/account', $this->sent[0]['url']);
    }

    /** 1.0.2: probe_with() carries Stripe's own words when the key is refused. */
    public function testProbeWithARefusedKeySaysWhy(): void
    {
        $api = $this->api(401, '{"error":{"message":"Invalid API Key provided"}}');

        [$ok, $why] = Stripe::probe_with($api);

        self::assertFalse($ok);
        self::assertStringContainsString('Invalid API Key provided', $why);
        self::assertStringNotContainsString(self::KEY, $why);
    }
}
