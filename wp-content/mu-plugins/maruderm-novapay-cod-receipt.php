<?php
/** Read-only Nova Poshta evidence for NovaPay COD payment confirmation. */
if (! defined('ABSPATH')) { exit; }

final class Maruderm_NovaPay_COD_Receipt
{
    public static function received(array $shipping, $total): bool
    {
        $ttn = trim((string) ($shipping['tracking_code'] ?? ''));
        $history = $shipping['last_history'] ?? $shipping['lastHistory'] ?? [];
        if ($ttn === '' || ($history['tracking_code'] ?? '') !== $ttn) { return false; }
        $status = $history['shipping_status'] ?? $shipping['shipping_status'] ?? '';
        if (in_array($status, ['cash_received', 'cash_recived'], true)) { return true; }
        // Payment control ends at Delivered; ordinary COD still needs cash_received.
        // Verify the actual TTN, never infer payment control from an account-wide setting.
        if ($status !== 'delivered' || (int) ($shipping['delivery_service_id'] ?? 0) !== 1) { return false; }
        $key = get_option('wcus_nova_post_api_key', '');
        if (! is_string($key) || trim($key) === '' || ! function_exists('wp_remote_post')) { return false; }
        $response = wp_remote_post('https://api.novaposhta.ua/v2.0/json/', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode(['apiKey' => trim($key), 'modelName' => 'TrackingDocument',
                'calledMethod' => 'getStatusDocuments',
                'methodProperties' => ['Documents' => [['DocumentNumber' => $ttn]]]]),
        ]);
        if (is_wp_error($response)) { throw new RuntimeException('Nova Poshta COD confirmation request failed.'); }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || ($data['success'] ?? false) !== true
            || ! empty($data['errors']) || ! is_array($data['data'] ?? null) || count($data['data']) !== 1) {
            throw new RuntimeException('Nova Poshta COD confirmation response invalid.');
        }
        return self::paymentControlReceived($data['data'][0], $ttn, $total);
    }

    public static function paymentControlReceived(array $document, string $ttn, $total): bool
    {
        $cents = (int) round((float) $total * 100);
        return $cents > 0 && (string) ($document['Number'] ?? '') === $ttn
            && (string) ($document['StatusCode'] ?? '') === '9'
            && is_numeric($document['AfterpaymentOnGoodsCost'] ?? null)
            && (int) round((float) $document['AfterpaymentOnGoodsCost'] * 100) === $cents;
    }
}
