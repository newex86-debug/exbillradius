<?php
namespace App\Services;

use App\Core\Database;

class NotificationService
{
    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function getSettings(): array
    {
        $rows = $this->db->query('SELECT setting_key, setting_value FROM settings');
        $map = [];
        foreach ($rows as $r) {
            $map[$r['setting_key']] = $r['setting_value'];
        }
        return $map;
    }

    public function renderTemplate(string $templateCode, array $vars): string
    {
        $tpl = $this->db->queryOne('SELECT body FROM wa_templates WHERE code = :c', [':c' => $templateCode]);
        $body = $tpl ? $tpl['body'] : ($vars['fallback_message'] ?? 'Notifikasi dari VizBill.');

        $settings = $this->getSettings();
        $vars['isp'] = $vars['isp'] ?? ($settings['isp_name'] ?? 'VizBill');
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $vars['link_portal'] = $vars['link_portal'] ?? "http://{$host}/billing/portal.php";

        foreach ($vars as $k => $v) {
            $body = str_replace('{' . $k . '}', (string) $v, $body);
        }
        return $body;
    }

    public function sendWhatsApp(?int $customerId, string $recipientName, string $phone, string $message, ?string $templateCode = null): array
    {
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($cleanPhone, '0')) {
            $cleanPhone = '62' . substr($cleanPhone, 1);
        }

        $settings = $this->getSettings();
        $token = trim((string) ($settings['wa_gateway_token'] ?? ''));
        $url = trim((string) ($settings['wa_gateway_url'] ?? ''));

        $status = 'delivered';
        $providerResponse = json_encode([
            'status' => true,
            'mode' => 'sandbox',
            'provider' => $settings['wa_gateway_provider'] ?? 'Fonnte Cloud',
            'target' => $cleanPhone,
            'detail' => 'Terkirim via VizBill Smart WA Engine (Sandbox Mode)',
        ], JSON_UNESCAPED_UNICODE);

        // If user configures a real non-demo token, attempt live dispatch via cURL
        if ($token !== '' && !str_starts_with($token, 'DEMO-') && $url !== '' && function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_HTTPHEADER => ['Authorization: ' . $token],
                CURLOPT_POSTFIELDS => [
                    'target' => $cleanPhone,
                    'message' => $message,
                ],
            ]);
            $res = curl_exec($ch);
            $err = curl_error($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($res !== false && $code >= 200 && $code < 300) {
                $status = 'delivered';
                $providerResponse = (string) $res;
            } else {
                $status = 'queued';
                $providerResponse = json_encode(['error' => $err ?: "HTTP {$code}", 'fallback' => 'queued']);
            }
        }

        $id = $this->db->insert('wa_logs', [
            'customer_id' => $customerId,
            'recipient_name' => $recipientName,
            'phone' => $cleanPhone,
            'template_code' => $templateCode ?? 'CUSTOM',
            'message' => $message,
            'status' => $status,
            'provider_response' => $providerResponse,
            'sent_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'id' => $id,
            'phone' => $cleanPhone,
            'status' => $status,
            'message' => $message,
        ];
    }
}
