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
        $vars['link_portal'] = $vars['link_portal'] ?? (app_base_url() . '/portal.php');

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
        $prov = strtolower(trim((string) ($settings['wa_gateway_provider'] ?? 'fonnte')));

        $isPlaceholderTok = $token === ''
            || str_starts_with(strtoupper($token), 'DEMO-')
            || str_contains(strtolower($token), 'demo')
            || str_contains(strtolower($token), 'placeholder');

        $status = 'failed';
        $errorDetail = '';
        $providerResponse = '';

        if ($cleanPhone === '') {
            $errorDetail = 'Nomor tujuan WhatsApp tidak valid / kosong.';
            $providerResponse = json_encode(['status' => false, 'error' => $errorDetail], JSON_UNESCAPED_UNICODE);
        } elseif ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            $errorDetail = 'URL API WhatsApp Gateway belum diisi dengan URL HTTP/HTTPS yang valid.';
            $providerResponse = json_encode(['status' => false, 'error' => $errorDetail], JSON_UNESCAPED_UNICODE);
        } elseif ($isPlaceholderTok) {
            $errorDetail = 'Token WhatsApp Gateway belum dikonfigurasi (masih kosong / token demo).';
            $providerResponse = json_encode(['status' => false, 'error' => $errorDetail], JSON_UNESCAPED_UNICODE);
        } elseif (!function_exists('curl_init')) {
            $errorDetail = 'Ekstensi PHP cURL tidak tersedia di server.';
            $providerResponse = json_encode(['status' => false, 'error' => $errorDetail], JSON_UNESCAPED_UNICODE);
        } else {
            $isWablas = str_contains($prov, 'wablas') || str_contains(strtolower($url), 'wablas');
            $ch = curl_init($url);
            $headers = ['Authorization: ' . $token];
            $postFields = $isWablas
                ? ['phone' => $cleanPhone, 'message' => $message]
                : ['target' => $cleanPhone, 'message' => $message];
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POSTFIELDS => $postFields,
            ]);
            $res = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($res !== false && $code >= 200 && $code < 300) {
                $decoded = json_decode((string) $res, true);
                if (is_array($decoded) && array_key_exists('status', $decoded) && $decoded['status'] === false) {
                    $status = 'failed';
                    $errorDetail = (string) ($decoded['reason'] ?? $decoded['message'] ?? 'Ditolak oleh provider WhatsApp Gateway');
                    $providerResponse = (string) $res;
                } else {
                    $status = 'delivered';
                    $providerResponse = (string) $res;
                }
            } else {
                $status = 'failed';
                $errorDetail = $err ?: "HTTP {$code}";
                $providerResponse = json_encode(['status' => false, 'error' => $errorDetail, 'raw' => is_string($res) ? substr($res, 0, 500) : ''], JSON_UNESCAPED_UNICODE);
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
            'error' => $errorDetail,
            'message' => $message,
        ];
    }
}
