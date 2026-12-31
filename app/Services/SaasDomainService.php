<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Automatic Subdomain & Domain DNS Provisioner for SaaS Tenants
 * Supports:
 * 1) Wildcard DNS (*.domain.com) - instant zero-API provisioning (recommended)
 * 2) Cloudflare DNS API v4 - automatic per-tenant A/CNAME DNS creation & deletion
 * 3) Custom Domain Webhook - trigger external registrar / cPanel / CyberPanel / PowerDNS automation
 */
class SaasDomainService
{
    private Database $landlord;

    public function __construct(Database $landlord)
    {
        $this->landlord = $landlord;
    }

    public function getConfig(bool $maskSecrets = false): array
    {
        $defaults = [
            'mode' => 'wildcard',
            'root_domain' => '',
            'protocol' => 'https',
            'vps_ip' => '',
            'record_type' => 'A',
            'cname_target' => '',
            'cf_zone_id' => '',
            'cf_api_token' => '',
            'cf_proxied' => true,
            'webhook_url' => '',
            'webhook_secret' => '',
            'auto_delete_dns' => true,
        ];

        try {
            $row = $this->landlord->queryOne("SELECT setting_value FROM saas_settings WHERE setting_key = 'domain_config'");
            if ($row && !empty($row['setting_value'])) {
                $decoded = json_decode((string) $row['setting_value'], true);
                if (is_array($decoded)) {
                    $defaults = array_merge($defaults, $decoded);
                }
            }
        } catch (\Throwable $e) {
            // Fallback gracefully to defaults
        }

        $defaults['cf_proxied'] = !empty($defaults['cf_proxied']);
        $defaults['auto_delete_dns'] = array_key_exists('auto_delete_dns', $defaults) ? !empty($defaults['auto_delete_dns']) : true;
        $rawIp = trim((string) ($defaults['vps_ip'] ?? ''));
        $defaults['vps_ip'] = ($rawIp !== '' && filter_var($rawIp, FILTER_VALIDATE_IP)) ? $rawIp : '';

        if ($maskSecrets) {
            $cfTok = (string) ($defaults['cf_api_token'] ?? '');
            $whSec = (string) ($defaults['webhook_secret'] ?? '');
            $defaults['has_cf_token'] = $cfTok !== '';
            $defaults['cf_api_token_masked'] = $cfTok !== '' ? (substr($cfTok, 0, 4) . '••••••••' . substr($cfTok, -4)) : '';
            $defaults['has_webhook_secret'] = $whSec !== '';
            $defaults['webhook_secret_masked'] = $whSec !== '' ? (substr($whSec, 0, 3) . '••••••' . substr($whSec, -3)) : '';
            $defaults['cf_api_token'] = '';
            $defaults['webhook_secret'] = '';
        }

        return $defaults;
    }

    public function saveConfig(array $in): array
    {
        $cur = $this->getConfig(false);

        $mode = in_array((string) ($in['mode'] ?? $cur['mode']), ['wildcard', 'cloudflare', 'webhook'], true)
            ? (string) ($in['mode'] ?? $cur['mode'])
            : 'wildcard';
        $rootDomain = self::cleanDomain((string) ($in['root_domain'] ?? $cur['root_domain']));
        $protocol = in_array((string) ($in['protocol'] ?? $cur['protocol']), ['https', 'http'], true)
            ? (string) ($in['protocol'] ?? $cur['protocol'])
            : 'https';
        $vpsIp = trim((string) ($in['vps_ip'] ?? $cur['vps_ip']));
        if ($vpsIp !== '' && !filter_var($vpsIp, FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('Format IP Public VPS tidak valid (contoh valid: 103.150.10.20).');
        }
        $recordType = in_array(strtoupper((string) ($in['record_type'] ?? $cur['record_type'])), ['A', 'CNAME'], true)
            ? strtoupper((string) ($in['record_type'] ?? $cur['record_type']))
            : 'A';
        $cnameTarget = self::cleanDomain((string) ($in['cname_target'] ?? $cur['cname_target']));
        $cfZoneId = trim((string) ($in['cf_zone_id'] ?? $cur['cf_zone_id']));
        $webhookUrl = trim((string) ($in['webhook_url'] ?? $cur['webhook_url']));
        if ($webhookUrl !== '' && !filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('URL Webhook DNS tidak valid (harus diawali http:// atau https://).');
        }

        $cfToken = trim((string) ($in['cf_api_token'] ?? ''));
        if (!empty($in['clear_cf_token'])) {
            $cfToken = '';
        } elseif ($cfToken === '') {
            $cfToken = (string) ($cur['cf_api_token'] ?? '');
        }

        $whSecret = trim((string) ($in['webhook_secret'] ?? ''));
        if (!empty($in['clear_webhook_secret'])) {
            $whSecret = '';
        } elseif ($whSecret === '') {
            $whSecret = (string) ($cur['webhook_secret'] ?? '');
        }

        $next = [
            'mode' => $mode,
            'root_domain' => $rootDomain,
            'protocol' => $protocol,
            'vps_ip' => $vpsIp,
            'record_type' => $recordType,
            'cname_target' => $cnameTarget,
            'cf_zone_id' => $cfZoneId,
            'cf_api_token' => $cfToken,
            'cf_proxied' => !empty($in['cf_proxied']),
            'webhook_url' => $webhookUrl,
            'webhook_secret' => $whSecret,
            'auto_delete_dns' => !array_key_exists('auto_delete_dns', $in) || !empty($in['auto_delete_dns']),
        ];

        $now = date('Y-m-d H:i:s');
        $json = json_encode($next);
        $exists = $this->landlord->queryOne("SELECT setting_key FROM saas_settings WHERE setting_key = 'domain_config'");
        if ($exists) {
            $this->landlord->execute(
                "UPDATE saas_settings SET setting_value = :v, updated_at = :u WHERE setting_key = 'domain_config'",
                [':v' => $json, ':u' => $now]
            );
        } else {
            $this->landlord->insert('saas_settings', [
                'setting_key' => 'domain_config',
                'setting_value' => $json,
                'updated_at' => $now,
            ]);
        }

        return $this->getConfig(true);
    }

    public function buildSubdomainInfo(string $slug, ?array $cfg = null): array
    {
        $cfg = $cfg ?? $this->getConfig(false);
        $root = (string) ($cfg['root_domain'] ?? '');
        $proto = ($cfg['protocol'] ?? 'https') === 'http' ? 'http' : 'https';
        $previewUrl = './?tenant=' . urlencode($slug);
        if ($root === '') {
            return [
                'has_domain' => false,
                'fqdn' => '',
                'url' => $previewUrl,
                'preview_url' => $previewUrl,
            ];
        }
        $fqdn = strtolower($slug) . '.' . $root;
        return [
            'has_domain' => true,
            'fqdn' => $fqdn,
            'url' => $proto . '://' . $fqdn,
            'preview_url' => $previewUrl,
        ];
    }

    public function provisionSubdomain(string $slug, array $tenantMeta = []): array
    {
        $cfg = $this->getConfig(false);
        $info = $this->buildSubdomainInfo($slug, $cfg);

        if (!$info['has_domain']) {
            return [
                'dns_provider' => 'local',
                'dns_status' => 'local_preview',
                'dns_record_id' => '',
                'dns_error' => '',
                'fqdn' => '',
                'subdomain_url' => $info['preview_url'],
            ];
        }

        $mode = (string) ($cfg['mode'] ?? 'wildcard');
        $fqdn = $info['fqdn'];
        $url = $info['url'];

        if ($mode === 'wildcard') {
            return [
                'dns_provider' => 'wildcard',
                'dns_status' => 'wildcard_ready',
                'dns_record_id' => '',
                'dns_error' => '',
                'fqdn' => $fqdn,
                'subdomain_url' => $url,
            ];
        }

        if ($mode === 'cloudflare') {
            $zoneId = (string) ($cfg['cf_zone_id'] ?? '');
            $token = (string) ($cfg['cf_api_token'] ?? '');
            $type = (string) ($cfg['record_type'] ?? 'A');
            $content = $type === 'CNAME'
                ? ((string) ($cfg['cname_target'] ?: $cfg['root_domain']))
                : (string) ($cfg['vps_ip'] ?? '');

            if ($zoneId === '' || $token === '' || $content === '') {
                return [
                    'dns_provider' => 'cloudflare',
                    'dns_status' => 'config_incomplete',
                    'dns_record_id' => '',
                    'dns_error' => 'Zone ID, API Token, atau Target IP VPS Cloudflare belum lengkap.',
                    'fqdn' => $fqdn,
                    'subdomain_url' => $url,
                ];
            }

            return $this->upsertCloudflareRecord($zoneId, $token, $type, $fqdn, $content, !empty($cfg['cf_proxied']), $url);
        }

        // Webhook mode (cPanel / CyberPanel / registrar API bridge)
        $whUrl = (string) ($cfg['webhook_url'] ?? '');
        if ($whUrl === '') {
            return [
                'dns_provider' => 'webhook',
                'dns_status' => 'config_incomplete',
                'dns_record_id' => '',
                'dns_error' => 'URL Webhook penyedia domain belum diisi.',
                'fqdn' => $fqdn,
                'subdomain_url' => $url,
            ];
        }

        $target = ($cfg['record_type'] ?? 'A') === 'CNAME'
            ? ((string) ($cfg['cname_target'] ?: $cfg['root_domain']))
            : (string) ($cfg['vps_ip'] ?? '');

        $res = $this->httpJson('POST', $whUrl, [
            'event' => 'subdomain.create',
            'slug' => $slug,
            'fqdn' => $fqdn,
            'root_domain' => $cfg['root_domain'],
            'record_type' => $cfg['record_type'] ?? 'A',
            'target' => $target,
            'company_name' => (string) ($tenantMeta['company_name'] ?? ''),
        ], $this->webhookHeaders((string) ($cfg['webhook_secret'] ?? '')));

        if (!$res['ok']) {
            return [
                'dns_provider' => 'webhook',
                'dns_status' => 'failed',
                'dns_record_id' => '',
                'dns_error' => $res['error'] ?: ('Webhook HTTP ' . $res['status']),
                'fqdn' => $fqdn,
                'subdomain_url' => $url,
            ];
        }

        $recId = (string) ($res['body']['record_id'] ?? $res['body']['id'] ?? '');
        return [
            'dns_provider' => 'webhook',
            'dns_status' => 'provisioned',
            'dns_record_id' => $recId,
            'dns_error' => '',
            'fqdn' => $fqdn,
            'subdomain_url' => $url,
        ];
    }

    public function deleteSubdomain(array $tenantRow): void
    {
        $cfg = $this->getConfig(false);
        if (empty($cfg['auto_delete_dns']) || ($cfg['root_domain'] ?? '') === '') {
            return;
        }
        $provider = (string) ($tenantRow['dns_provider'] ?? '');
        $recId = (string) ($tenantRow['dns_record_id'] ?? '');
        $slug = (string) ($tenantRow['slug'] ?? '');
        $fqdn = $slug !== '' ? ($slug . '.' . $cfg['root_domain']) : '';

        if ($provider === 'cloudflare' && $recId !== '' && !empty($cfg['cf_zone_id']) && !empty($cfg['cf_api_token'])) {
            $url = 'https://api.cloudflare.com/client/v4/zones/' . rawurlencode((string) $cfg['cf_zone_id'])
                . '/dns_records/' . rawurlencode($recId);
            $this->httpJson('DELETE', $url, null, [
                'Authorization: Bearer ' . $cfg['cf_api_token'],
                'Content-Type: application/json',
            ]);
        } elseif ($provider === 'webhook' && !empty($cfg['webhook_url'])) {
            $this->httpJson('POST', (string) $cfg['webhook_url'], [
                'event' => 'subdomain.delete',
                'slug' => $slug,
                'fqdn' => $fqdn,
                'root_domain' => $cfg['root_domain'],
                'record_id' => $recId,
            ], $this->webhookHeaders((string) ($cfg['webhook_secret'] ?? '')));
        }
    }

    public function testConnection(array $override = []): array
    {
        $cur = $this->getConfig(false);
        $cfg = [
            'mode' => (string) ($override['mode'] ?? $cur['mode']),
            'root_domain' => self::cleanDomain((string) ($override['root_domain'] ?? $cur['root_domain'])),
            'vps_ip' => trim((string) ($override['vps_ip'] ?? $cur['vps_ip'])),
            'cf_zone_id' => trim((string) ($override['cf_zone_id'] ?? $cur['cf_zone_id'])),
            'cf_api_token' => trim((string) ($override['cf_api_token'] ?? '')) ?: (string) ($cur['cf_api_token'] ?? ''),
            'webhook_url' => trim((string) ($override['webhook_url'] ?? $cur['webhook_url'])),
            'webhook_secret' => trim((string) ($override['webhook_secret'] ?? '')) ?: (string) ($cur['webhook_secret'] ?? ''),
        ];

        if ($cfg['root_domain'] === '') {
            throw new \InvalidArgumentException('Isi Domain Utama SaaS terlebih dahulu (contoh: ex-radius.com).');
        }
        if ($cfg['vps_ip'] !== '' && !filter_var($cfg['vps_ip'], FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('Format IP Public VPS tidak valid (contoh valid: 103.150.10.20).');
        }

        if ($cfg['mode'] === 'cloudflare') {
            if ($cfg['cf_zone_id'] === '' || $cfg['cf_api_token'] === '') {
                throw new \InvalidArgumentException('Zone ID dan API Token Cloudflare wajib diisi untuk tes koneksi.');
            }
            $url = 'https://api.cloudflare.com/client/v4/zones/' . rawurlencode($cfg['cf_zone_id']);
            $res = $this->httpJson('GET', $url, null, [
                'Authorization: Bearer ' . $cfg['cf_api_token'],
                'Content-Type: application/json',
            ]);
            if (!$res['ok'] || empty($res['body']['success'])) {
                $errMsg = (string) ($res['body']['errors'][0]['message'] ?? $res['error'] ?: ('HTTP ' . $res['status']));
                throw new \RuntimeException('Koneksi Cloudflare gagal: ' . $errMsg);
            }
            $zoneName = (string) ($res['body']['result']['name'] ?? $cfg['root_domain']);
            return [
                'ok' => true,
                'mode' => 'cloudflare',
                'message' => "Terhubung ke Cloudflare Zone '{$zoneName}'! Subdomain otomatis siap dibuat tiap ada pendaftaran.",
            ];
        }

        if ($cfg['mode'] === 'webhook') {
            if ($cfg['webhook_url'] === '') {
                throw new \InvalidArgumentException('URL Webhook DNS wajib diisi untuk tes koneksi.');
            }
            $res = $this->httpJson('POST', $cfg['webhook_url'], [
                'event' => 'ping',
                'root_domain' => $cfg['root_domain'],
            ], $this->webhookHeaders($cfg['webhook_secret']));
            if (!$res['ok']) {
                throw new \RuntimeException('Webhook gagal dijangkau: ' . ($res['error'] ?: 'HTTP ' . $res['status']));
            }
            return [
                'ok' => true,
                'mode' => 'webhook',
                'message' => "Webhook DNS merespons HTTP {$res['status']}. Siap menerima event subdomain.create.",
            ];
        }

        // Wildcard DNS check via DNS lookup on sample probe hostname
        $probeHost = 'probe-check.' . $cfg['root_domain'];
        $records = function_exists('dns_get_record') ? (@dns_get_record($probeHost, DNS_A + DNS_CNAME) ?: []) : [];
        if (empty($records)) {
            $fallbackIp = @gethostbyname($probeHost);
            if ($fallbackIp && $fallbackIp !== $probeHost) {
                $records = [['type' => 'A', 'ip' => $fallbackIp]];
            }
        }
        $resolved = array_values(array_filter(array_map(fn ($r) => (string) ($r['ip'] ?? $r['target'] ?? ''), $records)));
        if (empty($resolved)) {
            return [
                'ok' => false,
                'mode' => 'wildcard',
                'resolved' => [],
                'message' => "Wildcard DNS belum terdeteksi untuk *.{$cfg['root_domain']}. Tambahkan DNS Record A Name '*' → {$cfg['vps_ip']} di panel domain Anda.",
            ];
        }

        $resolvedStr = implode(', ', $resolved);
        $ipNote = ($cfg['vps_ip'] !== '' && in_array($cfg['vps_ip'], $resolved, true))
            ? " (Cocok dengan IP VPS {$cfg['vps_ip']}!)"
            : ($cfg['vps_ip'] !== '' ? " (Catatan: target Anda {$cfg['vps_ip']}; jika pakai Cloudflare Proxy, IP Cloudflare tampil normal)." : '');

        return [
            'ok' => true,
            'mode' => 'wildcard',
            'resolved' => $resolved,
            'message' => "Wildcard DNS *.{$cfg['root_domain']} AKTIF & mengarah ke {$resolvedStr}{$ipNote}",
        ];
    }

    private function upsertCloudflareRecord(string $zoneId, string $token, string $type, string $fqdn, string $content, bool $proxied, string $subUrl): array
    {
        $headers = [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ];
        $base = 'https://api.cloudflare.com/client/v4/zones/' . rawurlencode($zoneId) . '/dns_records';
        $payload = [
            'type' => $type,
            'name' => $fqdn,
            'content' => $content,
            'ttl' => $proxied ? 1 : 300,
            'proxied' => $proxied,
            'comment' => 'Auto-provisioned by VizBill SaaS',
        ];

        $lookup = $this->httpJson('GET', $base . '?name=' . rawurlencode($fqdn), null, $headers);
        $existingId = (string) ($lookup['body']['result'][0]['id'] ?? '');

        $res = $existingId !== ''
            ? $this->httpJson('PATCH', $base . '/' . rawurlencode($existingId), $payload, $headers)
            : $this->httpJson('POST', $base, $payload, $headers);

        if (!$res['ok'] || empty($res['body']['success'])) {
            $errMsg = (string) ($res['body']['errors'][0]['message'] ?? $res['error'] ?: ('Cloudflare HTTP ' . $res['status']));
            return [
                'dns_provider' => 'cloudflare',
                'dns_status' => 'failed',
                'dns_record_id' => $existingId,
                'dns_error' => $errMsg,
                'fqdn' => $fqdn,
                'subdomain_url' => $subUrl,
            ];
        }

        return [
            'dns_provider' => 'cloudflare',
            'dns_status' => 'provisioned',
            'dns_record_id' => (string) ($res['body']['result']['id'] ?? $existingId),
            'dns_error' => '',
            'fqdn' => $fqdn,
            'subdomain_url' => $subUrl,
        ];
    }

    private function webhookHeaders(string $secret): array
    {
        $headers = ['Content-Type: application/json'];
        if ($secret !== '') {
            $headers[] = 'X-Webhook-Secret: ' . $secret;
        }
        return $headers;
    }

    private function httpJson(string $method, string $url, ?array $payload = null, array $headers = []): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'Ekstensi PHP cURL belum aktif di server.'];
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        }
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            return ['ok' => false, 'status' => $status, 'body' => [], 'error' => $err ?: ('cURL error #' . $errno)];
        }
        $decoded = json_decode((string) $raw, true);
        return [
            'ok' => ($status >= 200 && $status < 300),
            'status' => $status,
            'body' => is_array($decoded) ? $decoded : [],
            'error' => ($status >= 200 && $status < 300) ? '' : (string) ($decoded['message'] ?? ('HTTP ' . $status)),
        ];
    }

    public static function cleanDomain(string $raw): string
    {
        $d = strtolower(trim($raw));
        $d = preg_replace('#^https?://#', '', $d) ?? '';
        $d = explode('/', $d)[0];
        $d = ltrim($d, '*.');
        $d = preg_replace('/:\d+$/', '', $d) ?? '';
        $d = preg_replace('/[^a-z0-9.-]/', '', $d) ?? '';
        return substr(trim($d, '.'), 0, 120);
    }
}
