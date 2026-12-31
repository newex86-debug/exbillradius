<?php
/**
 * VizBill — Authenticated Remote ONT HTTP/HTTPS Reverse Proxy
 * Strictly locked to an authenticated admin/NOC/technician session + signed session token + validated target IP.
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';

use App\Core\Container;
use App\Services\RemoteOntService;

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}

$renderProxyError = static function (int $statusCode, string $title, string $detail, ?array $meta = null): never {
    http_response_code($statusCode);
    header('Content-Type: text/html; charset=UTF-8');
    $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $targetStr = $meta ? "{$meta['scheme']}://{$meta['ip']}:{$meta['port']}" : '-';
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><title>' . $h($title) . '</title>'
        . '<style>body{font-family:Inter,system-ui,sans-serif;background:#f8fafc;color:#0f172a;margin:0;padding:36px 20px;display:flex;justify-content:center;}'
        . '.box{max-width:560px;width:100%;background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:26px;box-shadow:0 6px 24px rgba(15,23,42,.06);}'
        . 'h2{margin:0 0 8px;font-size:18px;color:#0f172a;}p{margin:0 0 12px;font-size:13.5px;color:#475569;line-height:1.55;}'
        . 'code{background:#f1f5f9;padding:2px 7px;border-radius:6px;font-family:monospace;font-size:12.5px;color:#4f46e5;}'
        . '.tips{background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;font-size:12.5px;color:#334155;margin-top:14px;}'
        . '</style></head><body><div class="box">'
        . '<h2>' . $h($title) . '</h2>'
        . '<p>' . $h($detail) . '</p>'
        . ($meta ? '<p>Target ONT: <code>' . $h($targetStr) . '</code></p>' : '')
        . '<div class="tips"><b>Tips Akses ONT ISP:</b><br>'
        . '• Jika IP ONT berada di balik router MikroTik / VPN yang tidak langsung di-route dari server web ini, gunakan fitur <b>Buat Tunnel DST-NAT MikroTik</b> atau pastikan VPN/routing antar server &amp; Router POP aktif.<br>'
        . '• Pastikan fitur <i>Remote WAN Access / HTTP Management</i> pada ONT pelanggan dalam keadaan aktif dan cek port (umumnya <code>80</code>, <code>443</code>, atau <code>8080</code>).</div>'
        . '</div></body></html>';
    exit;
};

$c = Container::bootDefault();
$auth = $c->get('auth');
$actor = $auth->currentUser();
if (!$actor) {
    $renderProxyError(401, 'Sesi Login Berakhir', 'Silakan login kembali ke panel VizBill untuk mengakses Remote ONT.');
}
if (!in_array((string) ($actor['role'] ?? ''), ['superadmin', 'admin', 'noc', 'technician'], true)) {
    $renderProxyError(403, 'Akses Ditolak', 'Role Anda tidak memiliki izin akses modul Remote ONT.');
}

$token = trim((string) ($_GET['token'] ?? $_POST['_ont_token'] ?? ''));
$sessionMap = $_SESSION['ont_proxy_tokens'] ?? [];
if ($token === '' || !isset($sessionMap[$token]) || !is_array($sessionMap[$token])) {
    $renderProxyError(403, 'Token Sesi Proxy Tidak Valid / Kedaluwarsa', 'Silakan klik ulang tombol "Buka via Server Proxy" pada modul Remote ONT.');
}

$meta = $sessionMap[$token];
if ((int) ($meta['actor_id'] ?? 0) !== (int) $actor['id'] || (int) ($meta['expires_at'] ?? 0) < time()) {
    unset($_SESSION['ont_proxy_tokens'][$token]);
    $renderProxyError(403, 'Token Proxy Kedaluwarsa', 'Sesi proxy Remote ONT telah berakhir (batas 30 menit). Silakan buka ulang dari modul Remote ONT.');
}

try {
    $ip = RemoteOntService::validateTargetIp((string) $meta['ip']);
    $port = RemoteOntService::validatePort((int) $meta['port']);
    $scheme = RemoteOntService::validateScheme((string) $meta['scheme']);
} catch (\Throwable $e) {
    $renderProxyError(400, 'Target ONT Tidak Valid', $e->getMessage(), $meta);
}

$reqPath = (string) ($_GET['p'] ?? '/');
if ($reqPath === '' || $reqPath[0] !== '/') {
    $reqPath = '/' . ltrim($reqPath, '/');
}
// Block scheme-relative //host or control chars
if (str_starts_with($reqPath, '//')) {
    $reqPath = '/' . ltrim($reqPath, '/');
}
$extraQs = $_GET;
unset($extraQs['token'], $extraQs['p']);
if (!empty($extraQs)) {
    $sep = str_contains($reqPath, '?') ? '&' : '?';
    $reqPath .= $sep . http_build_query($extraQs);
}

$cookieJar = is_array($meta['cookies'] ?? null) ? $meta['cookies'] : [];
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$rawBody = null;
$contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
if (in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
    $rawBody = file_get_contents('php://input');
    if (($rawBody === false || $rawBody === '') && !empty($_POST)) {
        $postCopy = $_POST;
        unset($postCopy['_ont_token']);
        $rawBody = http_build_query($postCopy);
        if ($contentType === '') {
            $contentType = 'application/x-www-form-urlencoded';
        }
    }
}

/** @var RemoteOntService $ontSvc */
$ontSvc = $c->get('remoteOntSvc');
$resp = $ontSvc->fetchProxyHttp(
    ['ip' => $ip, 'port' => $port, 'scheme' => $scheme],
    $reqPath,
    $method,
    is_string($rawBody) ? $rawBody : null,
    $contentType,
    $cookieJar,
    7
);

// Persist updated cookie jar for this token
$_SESSION['ont_proxy_tokens'][$token]['cookies'] = $cookieJar;
$_SESSION['ont_proxy_tokens'][$token]['expires_at'] = time() + 1800;

if (empty($resp['ok'])) {
    $renderProxyError(
        502,
        'ONT Tidak Merespons dari Server Proxy',
        'Koneksi ke WebUI ONT gagal: ' . (string) ($resp['error'] ?? 'Connection timed out / refused'),
        $meta
    );
}

$resolveRelPath = static function (string $targetUrl, string $basePath) use ($ip, $port): ?string {
    $u = trim($targetUrl);
    if ($u === '' || str_starts_with($u, '#') || str_starts_with(strtolower($u), 'javascript:') || str_starts_with(strtolower($u), 'data:') || str_starts_with(strtolower($u), 'mailto:')) {
        return null;
    }
    if (preg_match('/^https?:\/\/([^\/:]+)(?::(\d+))?(\/.*)?$/i', $u, $m)) {
        $h = $m[1];
        $p = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : (str_starts_with(strtolower($u), 'https://') ? 443 : 80);
        if ($h !== $ip || ($p !== $port && !($p === 80 && $port === 80) && !($p === 443 && $port === 443))) {
            return '__EXTERNAL__';
        }
        return $m[3] ?? '/';
    }
    if (str_starts_with($u, '//')) {
        return '__EXTERNAL__';
    }
    if (str_starts_with($u, '/')) {
        return $u;
    }
    $pathOnly = explode('?', $basePath, 2)[0];
    $dir = rtrim(str_replace('\\', '/', dirname($pathOnly)), '/');
    return ($dir === '' ? '' : $dir) . '/' . ltrim($u, './');
};

$headers = $resp['headers'] ?? [];
$status = (int) ($resp['status'] ?: 200);

// Handle HTTP redirects safely (lock to same IP)
if (in_array($status, [301, 302, 303, 307, 308], true) && !empty($headers['location'])) {
    $rel = $resolveRelPath((string) $headers['location'], $reqPath);
    if ($rel === '__EXTERNAL__') {
        $renderProxyError(403, 'Redirect Eksternal Diblokir', 'ONT mencoba mengarahkan ke host lain di luar target IP (' . $headers['location'] . ').', $meta);
    }
    $nextPath = $rel ?: '/';
    header('Location: ont_proxy.php?token=' . rawurlencode($token) . '&p=' . rawurlencode($nextPath), true, 302);
    exit;
}

http_response_code($status);
$respCt = (string) ($headers['content-type'] ?? 'text/html; charset=UTF-8');
header('Content-Type: ' . $respCt);
header('X-Robots-Tag: noindex, nofollow');

$body = (string) ($resp['body'] ?? '');
$isHtml = stripos($respCt, 'text/html') !== false || (stripos($respCt, 'application/xhtml') !== false);
$isCss = stripos($respCt, 'text/css') !== false;

$proxyPrefix = 'ont_proxy.php?token=' . rawurlencode($token) . '&p=';

if ($isHtml && $body !== '') {
    // Rewrite href / src / action attributes
    $body = preg_replace_callback(
        '/\b(href|src|action)\s*=\s*(["\'])([^"\']*)\2/i',
        static function (array $m) use ($resolveRelPath, $reqPath, $proxyPrefix): string {
            $attr = $m[1];
            $q = $m[2];
            $val = $m[3];
            $rel = $resolveRelPath($val, $reqPath);
            if ($rel === null || $rel === '__EXTERNAL__') {
                return $m[0];
            }
            return $attr . '=' . $q . $proxyPrefix . rawurlencode($rel) . $q;
        },
        $body
    ) ?? $body;

    // Lightweight JS shim so relative XHR / fetch / form calls inside ONT UI also stay proxied cleanly
    $shim = '<script>(function(){var tok=' . json_encode($token) . ',baseP=' . json_encode($reqPath) . ',ip=' . json_encode($ip) . ';'
        . 'function rw(u){if(!u||typeof u!=="string")return u;if(u.indexOf("ont_proxy.php")!==-1||/^(data:|blob:|javascript:|mailto:|#)/i.test(u))return u;'
        . 'if(/^https?:\/\//i.test(u)){try{var x=new URL(u);if(x.hostname!==ip)return u;u=x.pathname+x.search;}catch(_){return u;}}'
        . 'if(u.charAt(0)!=="/"){var d=baseP.split("?")[0].replace(/\/[^\/]*$/,"");u=(d||"")+"/"+u.replace(/^\.\//,"");}'
        . 'return "ont_proxy.php?token="+encodeURIComponent(tok)+"&p="+encodeURIComponent(u);}'
        . 'var oOpen=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){if(arguments.length>1&&typeof arguments[1]==="string")arguments[1]=rw(arguments[1]);return oOpen.apply(this,arguments);};'
        . 'if(window.fetch){var oFetch=window.fetch;window.fetch=function(u,o){if(typeof u==="string")u=rw(u);return oFetch.call(this,u,o);};}'
        . 'var oSubmit=HTMLFormElement.prototype.submit;HTMLFormElement.prototype.submit=function(){try{var act=this.getAttribute("action")||baseP;if(act.indexOf("ont_proxy.php")===-1){this.setAttribute("action",rw(act));}}catch(_){}return oSubmit.apply(this,arguments);};'
        . 'document.addEventListener("submit",function(ev){var f=ev.target;if(!f)return;var m=String(f.method||"get").toLowerCase();var act=f.getAttribute("action")||baseP;if(m!=="get"){if(act.indexOf("ont_proxy.php")===-1){f.setAttribute("action",rw(act));}return;}ev.preventDefault();var qs=new URLSearchParams(new FormData(f)).toString();var url=act;if(act.indexOf("ont_proxy.php")!==-1){try{var pu=new URL(act,window.location.href);url=pu.searchParams.get("p")||"/";}catch(_){url="/";}}window.location.href=rw(url+(qs?(url.indexOf("?")!==-1?"&":"?")+qs:""));},true);'
        . '})();</script>';

    if (stripos($body, '<head') !== false) {
        $body = preg_replace('/(<head[^>]*>)/i', '$1' . $shim, $body, 1) ?? ($shim . $body);
    } else {
        $body = $shim . $body;
    }
} elseif ($isCss && $body !== '') {
    $body = preg_replace_callback(
        '/url\(\s*(["\']?)([^)"\']+)\1\s*\)/i',
        static function (array $m) use ($resolveRelPath, $reqPath, $proxyPrefix): string {
            $rel = $resolveRelPath($m[2], $reqPath);
            if ($rel === null || $rel === '__EXTERNAL__') {
                return $m[0];
            }
            return 'url("' . $proxyPrefix . rawurlencode($rel) . '")';
        },
        $body
    ) ?? $body;
}

echo $body;
