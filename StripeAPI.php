<?php

declare(strict_types=1);

namespace estuaries_modules\Stripe;

use InvalidArgumentException;

/**
 * Stripe's REST API, the four calls a subscription product needs, the
 * account check Admin -> Integrations tests with, and Stripe's webhook
 * signature check. No SDK: Stripe takes form-encoded POSTs with HTTP Basic
 * auth, which curl does in a dozen lines, and a library would be one more
 * thing to keep patched for five calls.
 *
 * Moved here from core (web/core/classes/StripeAPI.php, built core 2.99.4)
 * in 2.109.0, the Stripe connector package: a connector more than one module
 * can use, added from the store rather than living in core. Gather's plans
 * were the first user and stay the first; nothing here names a module. The
 * secret key is the caller's to fetch (Integrations::secret()), and it
 * never appears in a message, an exception or a log — Stripe's own error
 * message is what a StripeError carries. The transport is a constructor
 * seam, so no test reaches the network (Tests/StripeAPITest.php).
 */
final class StripeAPI
{
    public const BASE = 'https://api.stripe.com/v1/';

    /** Pinned so a change on Stripe's side never changes what we receive. */
    public const VERSION = '2024-06-20';

    /** Seconds a webhook's timestamp may be from now, either way (Stripe's default). */
    public const TOLERANCE = 300;

    private string $key;

    /** @var callable(string,string,array,array):array{status:int,body:string} */
    private $transport;

    public function __construct(string $secret_key, ?callable $transport = null)
    {
        if (trim($secret_key) === '') {
            throw new InvalidArgumentException('A Stripe secret key is required.');
        }

        $this->key       = trim($secret_key);
        $this->transport = $transport ?? $this->curl(...);
    }

    /**
     * The client for this site's stored Stripe key (1.0.2, the connector
     * shape): Integrations::secret('stripe', 'secret_key'), a module's own
     * key first when $for names one (core 2.109.0), else the shared one.
     * Throws InvalidArgumentException when no key is stored, as the
     * constructor does for an empty one — ask probe() for "set up yet?".
     */
    public static function for_core(\estuaries\Core $core, ?string $for = null): static
    {
        return new static((string) (\estuaries\Integrations::secret($core, 'stripe', 'secret_key', for: $for) ?? ''));
    }

    /** POST /v1/checkout/sessions. @return array the session (its `url` is where to send the buyer) */
    public function checkout_session(array $params): array
    {
        return $this->call('POST', 'checkout/sessions', $params);
    }

    /** POST /v1/billing_portal/sessions. @return array the session (its `url` is the portal) */
    public function portal_session(string $customer, string $return_url): array
    {
        return $this->call('POST', 'billing_portal/sessions', ['customer' => self::id($customer), 'return_url' => $return_url]);
    }

    /** DELETE /v1/subscriptions/{id}: ends it now, with no further charge. */
    public function cancel_subscription(string $subscription_id): array
    {
        return $this->call('DELETE', 'subscriptions/' . self::id($subscription_id), []);
    }

    /**
     * GET /v1/account: the connected account's own details. Nothing writes
     * or charges anything, which is what makes it Stripe::probe()'s
     * connection test — a secret key that cannot read this is not a
     * working key.
     */
    public function account(): array
    {
        return $this->call('GET', 'account', []);
    }

    /**
     * The event a webhook delivered, or null unless Stripe signed it.
     *
     * Stripe-Signature is "t={unix},v1={hex}[,v1=…]": an HMAC-SHA256 of
     * "{t}.{raw body}" with the endpoint's secret. Every v1 is tried (Stripe
     * sends one per active secret while a secret is being rolled), compared
     * in constant time, and t must be within $tolerance of $now either way.
     */
    public static function verify_webhook(string $payload, ?string $header, string $secret, int $now, int $tolerance = self::TOLERANCE): ?array
    {
        if ($header === null || trim($secret) === '') {
            return null;
        }

        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't' && ctype_digit($value)) {
                $t = (int) $value;
            } elseif ($name === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($t === null || !$signatures || abs($now - $t) > $tolerance) {
            return null;
        }

        $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
        $matched  = false;
        foreach ($signatures as $signature) {
            $matched = hash_equals($expected, $signature) || $matched;
        }
        if (!$matched) {
            return null;
        }

        $event = json_decode($payload, true);

        return is_array($event) ? $event : null;
    }

    /**
     * Nested parameters flattened the way Stripe reads a form:
     * ['line_items' => [['price' => 'p']]] → ['line_items[0][price]' => 'p'].
     * Booleans become 'true'/'false', everything else a string.
     */
    public static function form(array $params, string $prefix = ''): array
    {
        $out = [];
        foreach ($params as $name => $value) {
            $key = $prefix === '' ? (string) $name : $prefix . '[' . $name . ']';
            if (is_array($value)) {
                $out += self::form($value, $key);
            } elseif (is_bool($value)) {
                $out[$key] = $value ? 'true' : 'false';
            } elseif ($value !== null) {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    /** An id goes into a URL path, so it is a Stripe id and nothing else. */
    private static function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_]{3,255}$/', $id)) {
            throw new InvalidArgumentException('That is not a Stripe id.');
        }

        return $id;
    }

    private function call(string $method, string $path, array $params): array
    {
        $answer = ($this->transport)($method, self::BASE . $path, self::form($params), [
            'Stripe-Version' => self::VERSION,
        ]);

        $status = (int) ($answer['status'] ?? 0);
        $data   = json_decode((string) ($answer['body'] ?? ''), true);

        if ($status >= 200 && $status < 300 && is_array($data)) {
            return $data;
        }

        $message = is_array($data) ? (string) ($data['error']['message'] ?? '') : '';

        throw new StripeError($message !== '' ? $message : "Stripe answered {$status}.", $status);
    }

    /** @return array{status:int, body:string} */
    private function curl(string $method, string $url, array $form, array $headers): array
    {
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_USERPWD        => $this->key . ':',
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        ]);
        if ($method !== 'GET' && $form) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }

        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            //curl's own words name the host, never the key
            throw new StripeError('Could not reach Stripe: ' . $error, 0);
        }

        return ['status' => $status, 'body' => (string) $body];
    }
}
