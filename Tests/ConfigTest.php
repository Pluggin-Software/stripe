<?php
declare(strict_types=1);

namespace estuaries_modules\Stripe\Tests;

use PHPUnit\Framework\TestCase;

/**
 * 1.0.1: the keys people paste by mistake are refused on save (core
 * 2.110.0's refuse_prefixes), each with where the right one is.
 */
final class ConfigTest extends TestCase
{
    private static function secrets(): array
    {
        $config = [];
        include dirname(__DIR__) . '/config.php';

        return $config['integrations']['stripe']['secrets'];
    }

    public function testThePublishableKeyIsRefusedAsTheSecretKeyAndSaysWhereTheSecretKeyIs(): void
    {
        $why = self::secrets()['secret_key']['refuse_prefixes']['pk_'] ?? '';

        self::assertStringContainsString('publishable key', $why);
        self::assertStringContainsString('Developers → API keys', $why);
    }

    public function testAnApiKeyIsRefusedAsTheWebhookSecret(): void
    {
        $refused = self::secrets()['webhook_secret']['refuse_prefixes'] ?? [];

        foreach (['pk_', 'sk_', 'rk_'] as $prefix) {
            self::assertStringContainsString('Developers → Webhooks', $refused[$prefix] ?? '', $prefix);
        }
    }

    public function testNoRealKeyShapeIsRefusedWhereItBelongs(): void
    {
        $secrets = self::secrets();

        self::assertArrayNotHasKey('sk_', $secrets['secret_key']['refuse_prefixes']);
        self::assertArrayNotHasKey('rk_', $secrets['secret_key']['refuse_prefixes']);
        self::assertArrayNotHasKey('whsec_', $secrets['webhook_secret']['refuse_prefixes']);
    }
}
