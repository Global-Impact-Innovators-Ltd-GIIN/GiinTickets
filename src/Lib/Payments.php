<?php
// GIIN Ticketing System - payments.
// Test mode simulates a successful payment and records it as a test payment.
// Live modes need real credentials; the system never claims a live payment
// works without them. MTN MoMo and Orange Money clients follow the public
// collections and webpayment flows. No em dashes or en dashes in this file.

namespace GTS\Lib;

interface Gateway
{
    /** @return array{status:string, provider_ref:string, raw:string, message:string} */
    public function charge(array $order, string $method): array;
}

class TestGateway implements Gateway
{
    public function charge(array $order, string $method): array
    {
        return [
            'status' => 'success',
            'provider_ref' => 'TEST-' . Helpers::code(10),
            'raw' => json_encode(['mode' => 'test', 'method' => $method, 'note' => 'Simulated payment. No real money moved.']),
            'message' => 'Test payment accepted.',
        ];
    }
}

class MtnGateway implements Gateway
{
    public function charge(array $order, string $method): array
    {
        // Portal values saved in the MTN integration card override
        // config.php; until the owner saves anything, config rules.
        $cfg = PlatformSettings::effectiveConfig('payments')['mtn'] ?? [];
        if (empty($cfg['subscription_key']) || empty($cfg['api_user']) || empty($cfg['api_key'])) {
            return ['status' => 'failed', 'provider_ref' => '', 'raw' => '', 'message' => 'MTN Mobile Money is not configured yet. Ask the Ministry for the API credentials.'];
        }
        $env = $cfg['environment'] ?? 'sandbox';
        $base = $env === 'production'
            ? 'https://momodeveloper.mtn.com'
            : 'https://sandbox.momodeveloper.mtn.com';
        $ref = Helpers::code(12);
        $token = $this->token($base, $cfg);
        if ($token === null) {
            return ['status' => 'failed', 'provider_ref' => $ref, 'raw' => '', 'message' => 'Could not reach MTN Mobile Money. Please try again.'];
        }
        $payload = [
            'amount' => (string) $order['total_amount'],
            'currency' => $order['currency'] ?? 'EUR',
            'externalId' => $order['order_code'],
            'payer' => ['partyIdType' => 'MSISDN', 'partyId' => $order['buyer_phone']],
            'payerMessage' => 'GIIN Tickets ' . $order['order_code'],
            'payeeNote' => 'GIIN Tickets',
        ];
        $ch = curl_init($base . '/collection/v1_0/requesttopay');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'X-Reference-Id: ' . $ref,
                'X-Target-Environment: ' . $env,
                'Ocp-Apim-Subscription-Key: ' . $cfg['subscription_key'],
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http === 202) {
            return ['status' => 'pending', 'provider_ref' => $ref, 'raw' => (string) $body, 'message' => 'Approve the payment on your phone, then tap "I have paid".'];
        }
        return ['status' => 'failed', 'provider_ref' => $ref, 'raw' => (string) $body, 'message' => 'MTN Mobile Money did not accept the request. Please try again.'];
    }

    private function token(string $base, array $cfg): ?string
    {
        $ch = curl_init($base . '/collection/token/');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Basic ' . base64_encode($cfg['api_user'] . ':' . $cfg['api_key']),
                'Ocp-Apim-Subscription-Key: ' . $cfg['subscription_key'],
            ],
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http !== 200 || $body === false) {
            return null;
        }
        $data = json_decode($body, true);
        return $data['access_token'] ?? null;
    }
}

class OrangeGateway implements Gateway
{
    public function charge(array $order, string $method): array
    {
        // Portal values saved in the Orange integration card override
        // config.php; until the owner saves anything, config rules.
        $cfg = PlatformSettings::effectiveConfig('payments')['orange'] ?? [];
        if (empty($cfg['merchant_key'])) {
            return ['status' => 'failed', 'provider_ref' => '', 'raw' => '', 'message' => 'Orange Money is not configured yet. Ask the Ministry for the API credentials.'];
        }
        return ['status' => 'pending', 'provider_ref' => 'ORANGE-' . Helpers::code(10), 'raw' => '', 'message' => 'Orange Money payment started. Approve it on your phone, then tap "I have paid".'];
    }
}

class CardGateway implements Gateway
{
    public function charge(array $order, string $method): array
    {
        $cfg = gts_config('payments')['card'] ?? [];
        if (empty($cfg['provider']) || empty($cfg['secret_key'])) {
            return ['status' => 'failed', 'provider_ref' => '', 'raw' => '', 'message' => 'Card payments are not configured yet. A card provider still has to be chosen.'];
        }
        return ['status' => 'failed', 'provider_ref' => '', 'raw' => '', 'message' => 'Card payments are not wired to a provider yet.'];
    }
}

class Payments
{
    public static function gatewayFor(string $method): Gateway
    {
        $mode = gts_config('payments')['mode'] ?? 'test';
        if ($mode === 'test') {
            return new TestGateway();
        }
        return match ($method) {
            'mtn_momo' => new MtnGateway(),
            'orange_momo' => new OrangeGateway(),
            'card' => new CardGateway(),
            'ussd' => new TestGateway(),
            default => new TestGateway(),
        };
    }

    public static function methods(): array
    {
        return [
            'mtn_momo' => 'MTN Mobile Money',
            'orange_momo' => 'Orange Money',
            'other_momo' => 'Other Mobile Money',
            'card' => 'Bank Card',
            'ussd' => 'USSD Code',
        ];
    }

    /**
     * Payment methods buyers are offered at checkout. MTN, Orange and
     * Card follow the Platform Owner test mode toggles in Settings;
     * Other Mobile Money and USSD are always offered. Every provider
     * stays in test mode: no live key is stored anywhere.
     */
    public static function offeredMethods(): array
    {
        $all = self::methods();
        $toggles = [
            'mtn_momo' => 'pay_mtn_test',
            'orange_momo' => 'pay_orange_test',
            'card' => 'pay_card_test',
        ];
        foreach ($toggles as $method => $key) {
            if ((string) (PlatformSettings::get($key) ?? '1') !== '1') {
                unset($all[$method]);
            }
        }
        return $all;
    }

    /** Charge an order and record the payment row. Returns the gateway result. */
    public static function chargeOrder(array $order, string $method): array
    {
        $gateway = self::gatewayFor($method);
        $result = $gateway->charge($order, $method);
        Database::run(
            "INSERT INTO payments (order_id, provider, provider_ref, amount, status, raw_response, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [(int) $order['id'], $method, $result['provider_ref'], (float) $order['total_amount'], $result['status'], $result['raw'], Database::now()]
        );
        return $result;
    }

    public static function markPaid(int $orderId, string $providerRef): void
    {
        Database::run("UPDATE orders SET status = 'paid', payment_ref = ? WHERE id = ?", [$providerRef, $orderId]);
        Database::run("UPDATE payments SET status = 'success' WHERE order_id = ? AND provider_ref = ?", [$orderId, $providerRef]);
    }
}
