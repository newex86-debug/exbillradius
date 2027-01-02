<?php
namespace App\Services;

use App\Core\Database;

class BrandingService
{
    private Database $db;
    private string $uploadRelDir = 'assets/uploads/branding';
    private string $uploadAbsDir;

    public const MAX_BYTES = 2097152; // 2 MB

    public const SLOTS = [
        'app_logo'     => 'app_logo_url',
        'invoice_logo' => 'invoice_logo_url',
        'app_favicon'  => 'app_favicon_url',
    ];

    public function __construct(Database $db)
    {
        $this->db = $db;
        $this->uploadAbsDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'branding';
    }

    public const THEMES = ['light'];
    public const INVOICE_TEMPLATES = ['modern', 'corporate', 'minimal', 'executive', 'compact'];
    public const VOUCHER_TEMPLATES = ['modern', 'mikhmon', 'ticket', 'neon', 'thermal_mini'];

    public static function defaults(): array
    {
        return [
            'isp_name'                   => 'VizBill',
            'isp_legal_name'             => 'PT VizBill Telekomunikasi Nusantara',
            'isp_tagline'                => 'Enterprise RADIUS Billing & AI NOC',
            'isp_address'                => '',
            'isp_phone'                  => '',
            'isp_npwp'                   => '',
            'invoice_footer'             => 'Terima kasih telah mempercayakan konektivitas internet Anda kepada kami.',
            'app_default_theme'          => 'light',
            'app_logo_url'               => '',
            'app_favicon_url'            => '',
            'app_logo_mode'              => 'icon_and_text', // icon_and_text | logo_only
            'app_logo_height'            => '36',
            'app_logo_radius'            => '10',
            'app_logo_bg'                => 'transparent',   // transparent | glass | white | dark
            'invoice_logo_url'           => '',
            'invoice_logo_fallback_app'  => '1',
            'invoice_logo_height'        => '56',
            'invoice_logo_position'      => 'left',          // left | top | center
            'invoice_show_name_with_logo'=> '1',
            'invoice_template'           => 'modern',        // modern | corporate | minimal | executive | compact
            'invoice_accent_color'       => '#0284c7',
            'invoice_watermark_enabled'  => '1',
            'invoice_watermark_opacity'  => '6',
            'invoice_stamp_lunas'        => '1',
            'thermal_show_logo'          => '1',
            'voucher_show_logo'          => '1',
            'voucher_template'           => 'modern',        // modern | mikhmon | ticket | neon | thermal_mini
        ];
    }

    public function getConfig(): array
    {
        $rows = $this->db->query('SELECT setting_key, setting_value FROM settings');
        $map = self::defaults();
        foreach ($rows as $r) {
            $map[$r['setting_key']] = (string) $r['setting_value'];
        }

        // Verify local uploaded files still exist on disk
        foreach (self::SLOTS as $key) {
            $val = trim((string) ($map[$key] ?? ''));
            if ($val !== '' && str_starts_with($val, $this->uploadRelDir . '/')) {
                $abs = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $val);
                if (!is_file($abs)) {
                    $map[$key] = '';
                }
            }
        }

        $effectiveInvoiceLogo = $map['invoice_logo_url'];
        if ($effectiveInvoiceLogo === '' && ($map['invoice_logo_fallback_app'] ?? '1') === '1') {
            $effectiveInvoiceLogo = $map['app_logo_url'];
        }

        $effectiveFavicon = $map['app_favicon_url'] !== '' ? $map['app_favicon_url'] : $map['app_logo_url'];

        $map['app_default_theme'] = 'light';
        $map['effective_invoice_logo'] = $effectiveInvoiceLogo;
        $map['effective_favicon'] = $effectiveFavicon;
        $map['app_logo_version'] = $this->fileVersion($map['app_logo_url']);
        $map['invoice_logo_version'] = $this->fileVersion($effectiveInvoiceLogo);
        $map['app_logo_tone'] = $this->detectLogoTone((string) $map['app_logo_url']);
        $map['invoice_logo_tone'] = $this->detectLogoTone((string) $effectiveInvoiceLogo);

        return $map;
    }

    /**
     * Detect dominant ink tone of an uploaded logo ('light', 'dark', or 'balanced')
     * so transparent/glass logos adapt automatically across Light & Dark UI themes.
     */
    public function detectLogoTone(string $relOrUrl): string
    {
        $val = trim($relOrUrl);
        if ($val === '' || !str_starts_with($val, $this->uploadRelDir . '/')) {
            return 'balanced';
        }
        $abs = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $val);
        if (!is_file($abs)) {
            return 'balanced';
        }

        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        if ($ext === 'svg') {
            $svg = @file_get_contents($abs);
            if ($svg === false) {
                return 'balanced';
            }
            $lightHits = preg_match_all('/#fff\b|#ffffff\b|#f8fafc\b|#f1f5f9\b|#e2e8f0\b|fill=["\']white["\']|stroke=["\']white["\']/i', $svg);
            $darkHits = preg_match_all('/#000\b|#000000\b|#0f172a\b|#1e293b\b|#111827\b|fill=["\']black["\']|stroke=["\']black["\']/i', $svg);
            if ($lightHits > 0 && $darkHits === 0) {
                return 'light';
            }
            if ($darkHits > 0 && $lightHits === 0) {
                return 'dark';
            }
            return 'balanced';
        }

        if (!extension_loaded('gd')) {
            return 'balanced';
        }
        $raw = @file_get_contents($abs);
        if ($raw === false) {
            return 'balanced';
        }
        $im = @imagecreatefromstring($raw);
        if (!$im) {
            return 'balanced';
        }

        $w = imagesx($im);
        $h = imagesy($im);
        $stepX = max(1, (int) floor($w / 48));
        $stepY = max(1, (int) floor($h / 48));
        $lumSum = 0.0;
        $samples = 0;
        $lightPx = 0;
        $darkPx = 0;

        for ($y = 0; $y < $h; $y += $stepY) {
            for ($x = 0; $x < $w; $x += $stepX) {
                $rgba = imagecolorat($im, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha > 100) {
                    continue;
                }
                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;
                $lum = 0.299 * $r + 0.587 * $g + 0.114 * $b;
                $lumSum += $lum;
                $samples++;
                if ($lum >= 190) {
                    $lightPx++;
                } elseif ($lum <= 75) {
                    $darkPx++;
                }
            }
        }
        imagedestroy($im);

        if ($samples === 0) {
            return 'balanced';
        }
        $avgLum = $lumSum / $samples;
        $whiteRatio = $lightPx / $samples;
        $darkRatio = $darkPx / $samples;

        if ($avgLum >= 190 || ($whiteRatio >= 0.52 && $darkRatio <= 0.15)) {
            return 'light';
        }
        if ($avgLum <= 75 || ($darkRatio >= 0.58 && $whiteRatio <= 0.15)) {
            return 'dark';
        }
        return 'balanced';
    }

    private function fileVersion(string $relPath): string
    {
        if ($relPath === '' || !str_starts_with($relPath, $this->uploadRelDir . '/')) {
            return '';
        }
        $abs = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
        return is_file($abs) ? (string) filemtime($abs) : '';
    }

    public function saveStyleSettings(array $in): array
    {
        $clean = [];

        if (isset($in['isp_name']) && trim((string) $in['isp_name']) !== '') {
            $clean['isp_name'] = mb_substr(trim((string) $in['isp_name']), 0, 80);
        }
        if (isset($in['isp_tagline'])) {
            $clean['isp_tagline'] = mb_substr(trim((string) $in['isp_tagline']), 0, 120);
        }
        if (isset($in['invoice_footer'])) {
            $clean['invoice_footer'] = mb_substr(trim((string) $in['invoice_footer']), 0, 300);
        }

        if (isset($in['app_default_theme']) && in_array($in['app_default_theme'], self::THEMES, true)) {
            $clean['app_default_theme'] = $in['app_default_theme'];
        }
        if (isset($in['app_logo_mode']) && in_array($in['app_logo_mode'], ['icon_and_text', 'logo_only'], true)) {
            $clean['app_logo_mode'] = $in['app_logo_mode'];
        }
        if (isset($in['app_logo_height'])) {
            $clean['app_logo_height'] = (string) max(14, min(120, (int) $in['app_logo_height']));
        }
        if (isset($in['app_logo_radius'])) {
            $clean['app_logo_radius'] = (string) max(0, min(99, (int) $in['app_logo_radius']));
        }
        if (isset($in['app_logo_bg']) && in_array($in['app_logo_bg'], ['transparent', 'glass', 'white', 'dark'], true)) {
            $clean['app_logo_bg'] = $in['app_logo_bg'];
        }

        if (isset($in['invoice_logo_fallback_app'])) {
            $clean['invoice_logo_fallback_app'] = $this->toFlag($in['invoice_logo_fallback_app']);
        }
        if (isset($in['invoice_logo_height'])) {
            $clean['invoice_logo_height'] = (string) max(16, min(180, (int) $in['invoice_logo_height']));
        }
        if (isset($in['invoice_logo_position']) && in_array($in['invoice_logo_position'], ['left', 'top', 'center'], true)) {
            $clean['invoice_logo_position'] = $in['invoice_logo_position'];
        }
        if (isset($in['invoice_show_name_with_logo'])) {
            $clean['invoice_show_name_with_logo'] = $this->toFlag($in['invoice_show_name_with_logo']);
        }
        if (isset($in['invoice_template']) && in_array($in['invoice_template'], self::INVOICE_TEMPLATES, true)) {
            $clean['invoice_template'] = $in['invoice_template'];
        }
        if (isset($in['invoice_accent_color'])) {
            $hex = trim((string) $in['invoice_accent_color']);
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) {
                $clean['invoice_accent_color'] = strtolower($hex);
            }
        }
        if (isset($in['invoice_watermark_enabled'])) {
            $clean['invoice_watermark_enabled'] = $this->toFlag($in['invoice_watermark_enabled']);
        }
        if (isset($in['invoice_watermark_opacity'])) {
            $clean['invoice_watermark_opacity'] = (string) max(2, min(25, (int) $in['invoice_watermark_opacity']));
        }
        if (isset($in['invoice_stamp_lunas'])) {
            $clean['invoice_stamp_lunas'] = $this->toFlag($in['invoice_stamp_lunas']);
        }
        if (isset($in['thermal_show_logo'])) {
            $clean['thermal_show_logo'] = $this->toFlag($in['thermal_show_logo']);
        }
        if (isset($in['voucher_show_logo'])) {
            $clean['voucher_show_logo'] = $this->toFlag($in['voucher_show_logo']);
        }
        if (isset($in['voucher_template']) && in_array($in['voucher_template'], self::VOUCHER_TEMPLATES, true)) {
            $clean['voucher_template'] = $in['voucher_template'];
        }

        foreach ($clean as $k => $v) {
            $this->upsertSetting($k, $v, 'branding');
        }

        return $this->getConfig();
    }

    public function uploadLogo(string $slot, ?array $file = null, ?string $dataUri = null, ?string $filenameHint = null): array
    {
        if (!isset(self::SLOTS[$slot])) {
            throw new \RuntimeException('Slot logo tidak dikenal. Gunakan app_logo, invoice_logo, atau app_favicon.');
        }

        $binary = '';
        $ext = '';
        $origName = $filenameHint ?: '';

        if ($file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $errCode = (int) ($file['error'] ?? UPLOAD_ERR_OK);
            if ($errCode !== UPLOAD_ERR_OK) {
                throw new \RuntimeException('Gagal mengunggah file gambar (kode error: ' . $errCode . ').');
            }
            if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
                throw new \RuntimeException('File upload sementara tidak valid atau kedaluwarsa.');
            }
            if ((int) ($file['size'] ?? 0) > self::MAX_BYTES) {
                throw new \RuntimeException('Ukuran file melebihi batas maksimal 2 MB.');
            }
            $binary = (string) file_get_contents($file['tmp_name']);
            $origName = (string) ($file['name'] ?? '');
        } elseif ($dataUri !== null && trim($dataUri) !== '') {
            if (!preg_match('#^data:image/([a-zA-Z0-9.+-]+);base64,(.+)$#s', trim($dataUri), $m)) {
                throw new \RuntimeException('Format data gambar Base64 tidak valid.');
            }
            $raw = base64_decode($m[2], true);
            if ($raw === false) {
                throw new \RuntimeException('Dekode gambar Base64 gagal.');
            }
            if (strlen($raw) > self::MAX_BYTES) {
                throw new \RuntimeException('Ukuran file melebihi batas maksimal 2 MB.');
            }
            $binary = $raw;
            $mimeHint = strtolower($m[1]);
            if ($mimeHint === 'svg+xml') {
                $ext = 'svg';
            }
        } else {
            throw new \RuntimeException('Tidak ada file logo yang diterima.');
        }

        if (strlen($binary) < 16) {
            throw new \RuntimeException('File gambar kosong atau rusak.');
        }

        $detected = $this->validateAndNormalizeImage($binary, $ext, $origName, $slot === 'app_favicon');
        $finalBinary = $detected['binary'];
        $finalExt = $detected['ext'];

        $this->ensureUploadDir();

        $oldCfg = $this->getConfig();
        $settingKey = self::SLOTS[$slot];
        $oldRel = (string) ($oldCfg[$settingKey] ?? '');

        $fileName = $slot . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $finalExt;
        $absPath = $this->uploadAbsDir . DIRECTORY_SEPARATOR . $fileName;
        $relPath = $this->uploadRelDir . '/' . $fileName;

        if (file_put_contents($absPath, $finalBinary) === false) {
            throw new \RuntimeException('Gagal menyimpan file logo ke direktori server.');
        }

        $this->upsertSetting($settingKey, $relPath, 'branding');
        $this->cleanupOldFile($oldRel, $settingKey);

        return [
            'slot'     => $slot,
            'url'      => $relPath,
            'size'     => strlen($finalBinary),
            'ext'      => $finalExt,
            'branding' => $this->getConfig(),
        ];
    }

    public function copyAppLogoToInvoice(): array
    {
        $cfg = $this->getConfig();
        $appRel = trim((string) ($cfg['app_logo_url'] ?? ''));
        if ($appRel === '') {
            throw new \RuntimeException('Logo Aplikasi belum diunggah. Unggah Logo Aplikasi terlebih dahulu.');
        }
        $srcAbs = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $appRel);
        if (!is_file($srcAbs)) {
            throw new \RuntimeException('File Logo Aplikasi tidak ditemukan di server.');
        }

        $this->ensureUploadDir();
        $ext = strtolower(pathinfo($srcAbs, PATHINFO_EXTENSION)) ?: 'png';
        $oldRel = (string) ($cfg['invoice_logo_url'] ?? '');
        $newName = 'invoice_logo_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $dstAbs = $this->uploadAbsDir . DIRECTORY_SEPARATOR . $newName;
        $dstRel = $this->uploadRelDir . '/' . $newName;

        if (!copy($srcAbs, $dstAbs)) {
            throw new \RuntimeException('Gagal menyalin Logo Aplikasi ke Logo Invoice.');
        }

        $this->upsertSetting('invoice_logo_url', $dstRel, 'branding');
        $this->cleanupOldFile($oldRel, 'invoice_logo_url');

        return [
            'url'      => $dstRel,
            'branding' => $this->getConfig(),
        ];
    }

    public function deleteLogo(string $slot): array
    {
        if (!isset(self::SLOTS[$slot])) {
            throw new \RuntimeException('Slot logo tidak valid.');
        }
        $cfg = $this->getConfig();
        $settingKey = self::SLOTS[$slot];
        $oldRel = (string) ($cfg[$settingKey] ?? '');

        $this->upsertSetting($settingKey, '', 'branding');
        $this->cleanupOldFile($oldRel, $settingKey);

        return [
            'slot'     => $slot,
            'branding' => $this->getConfig(),
        ];
    }

    private function validateAndNormalizeImage(string $binary, string $extHint, string $origName, bool $allowIco): array
    {
        $trimmed = ltrim($binary);
        $origExt = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        // 1. SVG detection & strict sanitization
        if ($extHint === 'svg' || $origExt === 'svg' || str_starts_with($trimmed, '<svg') || (str_starts_with($trimmed, '<?xml') && stripos($trimmed, '<svg') !== false)) {
            $cleanSvg = $this->sanitizeSvg($binary);
            return ['binary' => $cleanSvg, 'ext' => 'svg'];
        }

        // 2. ICO detection (favicon)
        if ($allowIco && substr($binary, 0, 4) === "\x00\x00\x01\x00") {
            return ['binary' => $binary, 'ext' => 'ico'];
        }

        // 3. Raster image validation via getimagesizefromstring
        $info = @getimagesizefromstring($binary);
        if ($info === false || empty($info['mime'])) {
            throw new \RuntimeException('Format file tidak didukung. Gunakan PNG, SVG, WebP, JPG' . ($allowIco ? ', atau ICO.' : '.'));
        }

        $mimeMap = [
            'image/png'  => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
            'image/x-icon' => 'ico',
            'image/vnd.microsoft.icon' => 'ico',
        ];
        $mime = strtolower((string) $info['mime']);
        if (!isset($mimeMap[$mime])) {
            throw new \RuntimeException("Tipe gambar {$mime} tidak diperbolehkan. Gunakan PNG, SVG, WebP, atau JPG.");
        }
        if ($mimeMap[$mime] === 'ico' && !$allowIco) {
            throw new \RuntimeException('Format ICO hanya untuk slot Favicon.');
        }

        return ['binary' => $binary, 'ext' => $mimeMap[$mime]];
    }

    private function sanitizeSvg(string $svg): string
    {
        if (stripos($svg, '<svg') === false) {
            throw new \RuntimeException('File SVG tidak valid.');
        }
        // Strip dangerous tags and event handlers
        $patterns = [
            '#<\s*(script|iframe|object|embed|foreignObject|audio|video|link|meta)[^>]*>.*?<\s*/\s*\1\s*>#is',
            '#<\s*(script|iframe|object|embed|foreignObject|link|meta)[^>]*/>#is',
            '#\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i',
            '#(?:href|xlink:href)\s*=\s*(?:"\s*(?:javascript:|data:text/html|https?:)[^"]*"|\'\s*(?:javascript:|data:text/html|https?:)[^\']*\')#i',
            '#javascript\s*:#i',
        ];
        $clean = preg_replace($patterns, '', $svg);
        if (!is_string($clean) || stripos($clean, '<svg') === false) {
            throw new \RuntimeException('Konten SVG gagal disanitasi.');
        }
        return trim($clean);
    }

    private function ensureUploadDir(): void
    {
        if (!is_dir($this->uploadAbsDir) && !@mkdir($this->uploadAbsDir, 0775, true) && !is_dir($this->uploadAbsDir)) {
            throw new \RuntimeException('Gagal membuat direktori upload branding (' . $this->uploadRelDir . '). Periksa izin folder server.');
        }
        if (!is_writable($this->uploadAbsDir)) {
            throw new \RuntimeException('Direktori upload (' . $this->uploadRelDir . ') tidak memiliki izin tulis untuk web server.');
        }
        $htaccess = $this->uploadAbsDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            $rules = "Options -Indexes\n<FilesMatch \"\\.(php|phtml|php3|php4|php5|phar|cgi|pl|sh)$\">\n    Require all denied\n</FilesMatch>\n";
            @file_put_contents($htaccess, $rules);
        }
    }

    private function cleanupOldFile(string $oldRel, string $excludeKey): void
    {
        $oldRel = trim($oldRel);
        if ($oldRel === '' || !str_starts_with($oldRel, $this->uploadRelDir . '/')) {
            return;
        }
        // Check if another branding slot still uses the exact same file path
        $others = $this->db->query(
            "SELECT setting_key FROM settings WHERE setting_value = :v AND setting_key != :k",
            [':v' => $oldRel, ':k' => $excludeKey]
        );
        if (!empty($others)) {
            return;
        }
        $abs = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldRel);
        if (is_file($abs)) {
            @unlink($abs);
        }
    }

    private function upsertSetting(string $key, string $value, string $group = 'branding'): void
    {
        $now = date('Y-m-d H:i:s');
        $exists = $this->db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $key]);
        if ($exists) {
            $this->db->update('settings', ['setting_value' => $value, 'updated_at' => $now], 'setting_key = :k', [':k' => $key]);
        } else {
            $this->db->insert('settings', [
                'setting_key'   => $key,
                'setting_value' => $value,
                'setting_group' => $group,
                'updated_at'    => $now,
            ]);
        }
    }

    private function toFlag(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        $s = strtolower(trim((string) $v));
        return in_array($s, ['1', 'true', 'on', 'yes'], true) ? '1' : '0';
    }

    /**
     * Render App Brand Mark HTML for server-rendered pages (index.php, portal.php, pay.php)
     */
    public static function renderAppBrandHtml(array $cfg, string $context = 'sidebar', ?string $subOverride = null): string
    {
        $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $name = $cfg['isp_name'] ?? 'VizBill';
        $sub = $subOverride ?? ($cfg['isp_tagline'] ?? 'Enterprise RADIUS Billing & AI NOC');
        $logoUrl = trim((string) ($cfg['app_logo_url'] ?? ''));
        $mode = $cfg['app_logo_mode'] ?? 'icon_and_text';
        $baseH = max(14, min(120, (int) ($cfg['app_logo_height'] ?? 36)));
        $height = $context === 'auth' ? min(150, (int) round($baseH * 1.25)) : $baseH;
        $radius = max(0, min(99, (int) ($cfg['app_logo_radius'] ?? 10)));
        $bg = $cfg['app_logo_bg'] ?? 'transparent';
        $tone = in_array($cfg['app_logo_tone'] ?? 'balanced', ['light', 'dark', 'balanced'], true)
            ? $cfg['app_logo_tone']
            : 'balanced';

        $bgStyle = match ($bg) {
            'white' => 'background:#ffffff;padding:4px 7px;box-shadow:0 2px 10px rgba(15,23,42,0.12);',
            'dark'  => 'background:#0f172a;padding:4px 7px;border:1px solid rgba(148,163,184,0.22);',
            'glass' => 'padding:4px 7px;',
            default => 'background:transparent;padding:0;',
        };

        $ver = $cfg['app_logo_version'] ?? '';
        $imgSrc = $logoUrl !== '' ? $logoUrl . ($ver !== '' ? '?t=' . $ver : '') : '';

        if ($imgSrc !== '') {
            $maxW = $mode === 'logo_only'
                ? ($context === 'auth' ? min(420, max(220, (int) round($height * 5.5))) : min(236, max(160, (int) round($height * 5.2))))
                : ($context === 'auth' ? min(280, max(180, (int) round($height * 4.5))) : min(185, max(135, (int) round($height * 3.8))));
            $imgHtml = '<div class="brand-logo-wrap" data-logo-bg="' . $h($bg) . '" data-logo-tone="' . $h($tone) . '" style="display:inline-flex;align-items:center;justify-content:center;max-width:100%;border-radius:' . $radius . 'px;' . $bgStyle . 'flex-shrink:0;">'
                . '<img class="brand-logo-img" data-logo-tone="' . $h($tone) . '" onload="window.App&&App.adaptLogoContrast&&App.adaptLogoContrast(this)" src="' . $h($imgSrc) . '" alt="' . $h($name) . '" style="height:' . $height . 'px;max-width:min(100%,' . $maxW . 'px);width:auto;object-fit:contain;display:block;border-radius:' . max(0, $radius - 2) . 'px;">'
                . '</div>';
            if ($mode === 'logo_only') {
                return $imgHtml;
            }
            $titleStyle = $context === 'sidebar' ? 'font-size:15px;' : '';
            $subStyle = $context === 'sidebar' ? 'font-size:9.5px;' : '';
            return $imgHtml . '<div style="min-width:0;"><div class="brand-title" style="' . $titleStyle . '">' . $h($name) . '</div><div class="brand-sub" style="' . $subStyle . '">' . $h($sub) . '</div></div>';
        }

        $initial = mb_strtoupper(mb_substr(trim($name) ?: 'V', 0, 1));
        $iconStyle = $context === 'sidebar' ? 'width:36px;height:36px;font-size:15px;' : '';
        $titleStyle = $context === 'sidebar' ? 'font-size:15px;' : '';
        $subStyle = $context === 'sidebar' ? 'font-size:9.5px;' : '';
        return '<div class="brand-icon" style="' . $iconStyle . 'border-radius:' . $radius . 'px;">' . $h($initial) . '</div>'
            . '<div style="min-width:0;"><div class="brand-title" style="' . $titleStyle . '">' . $h($name) . '</div><div class="brand-sub" style="' . $subStyle . '">' . $h($sub) . '</div></div>';
    }
}
