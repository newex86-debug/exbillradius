<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;

/**
 * EXRadius Universal Multi-Brand Remote OLT Manager & Adapter Engine
 * Supports: Hioso, Hisfocus, VSOL, HSGQ, ZTE, C-Data, and Global/OEM OLT
 * Connection modes: Direct Public IP, VPN MikroTik DST-NAT, Proxy Web Tunnel, SNMP Telemetry.
 */
class OltRemoteService
{
    public const TECH_SPECS = [
        'EPON' => [
            'label' => 'EPON (IEEE 802.3ah)',
            'speed' => '1.25 Gbps Down / 1.25 Gbps Up (Simetris)',
            'split_ratio' => 'Maks 1:64 per Port PON',
            'auth_mode' => 'MAC Address / LOID + CTC-OAM',
            'rx_range' => '-8 s/d -27 dBm',
            'summary' => 'Efisien biaya, stabil untuk RT/RW Net & FTTH hemat (Hioso, VSOL D-Series, HSGQ E-Series, Hisfocus, C-Data FD12xx).',
        ],
        'GPON' => [
            'label' => 'GPON (ITU-T G.984)',
            'speed' => '2.5 Gbps Down / 1.25 Gbps Up',
            'split_ratio' => 'Maks 1:128 per Port PON',
            'auth_mode' => 'Serial Number (SN) / Password + OMCI + T-CONT/GEM',
            'rx_range' => '-8 s/d -28 dBm',
            'summary' => 'Standar enterprise ISP, QoS T-CONT/GEM-Port presisi & kapasitas splitter besar (ZTE C320/C300/C600, C-Data FD16xx, VSOL G-Series, HSGQ G-Series).',
        ],
        'XG-PON' => [
            'label' => 'XG-PON / XGS-PON (10G)',
            'speed' => '10 Gbps Down / 2.5–10 Gbps Up',
            'split_ratio' => 'Maks 1:128 / 1:256',
            'auth_mode' => 'SN / OMCI XGTC Frame',
            'rx_range' => '-8 s/d -29 dBm',
            'summary' => 'Backbone berkapasitas tinggi 10G PON untuk pelanggan corporate/dedicated dan area padat.',
        ],
        'Combo' => [
            'label' => 'Combo PON (EPON + GPON / XGS)',
            'speed' => 'Multi-Rate EPON 1.25G + GPON 2.5G + 10G',
            'split_ratio' => 'Dual Optical Transceiver per Slot',
            'auth_mode' => 'Hybrid MAC (EPON) & SN/OMCI (GPON)',
            'rx_range' => '-8 s/d -28 dBm',
            'summary' => 'Chassis modular/combo mendukung migrasi bertahap ONT EPON lama ke GPON/XG-PON dalam satu OLT.',
        ],
    ];

    public const BRANDS = [
        'hioso' => [
            'label' => 'Hioso',
            'badge' => '#ea580c',
            'tech' => ['EPON'],
            'models' => ['HA7302CS (2-PON EPON)', 'HA7304 (4-PON EPON)', 'HA7308 (8-PON EPON)', 'HA7004T'],
            'tech_models' => [
                'EPON' => ['HA7302CS (2-PON EPON)', 'HA7304 (4-PON EPON)', 'HA7308 (8-PON EPON)', 'HA7004T'],
            ],
            'defaults' => ['pon_tech' => 'EPON', 'pon_ports' => 4, 'web_protocol' => 'http', 'web_port' => 80, 'telnet_port' => 23, 'ssh_port' => 22, 'snmp_port' => 161, 'username' => 'admin'],
            'prompt' => 'EPON(config)#',
            'quick_cmds' => [
                ['label' => 'Show ONU Info', 'cmd' => 'show onu info 0/1 all'],
                ['label' => 'Optical DDM', 'cmd' => 'show onu optical-ddm 0/1/1'],
                ['label' => 'ONU Auto-Find', 'cmd' => 'show onu unauth'],
                ['label' => 'MAC Table', 'cmd' => 'show mac-address-table'],
                ['label' => 'Save Config', 'cmd' => 'save'],
            ],
            'epon_cmds' => [
                ['label' => 'EPON ONU Info', 'cmd' => 'show onu info 0/1 all'],
                ['label' => 'EPON Optical DDM', 'cmd' => 'show onu optical-ddm 0/1/1'],
                ['label' => 'EPON Unauth MAC', 'cmd' => 'show onu unauth'],
                ['label' => 'DBA & SLA Queue', 'cmd' => 'show epon dba-profile'],
                ['label' => 'MAC Table & Save', 'cmd' => 'save'],
            ],
        ],
        'hisfocus' => [
            'label' => 'Hisfocus',
            'badge' => '#7c3aed',
            'tech' => ['EPON', 'GPON'],
            'models' => ['HS-E08 (8-PON EPON)', 'HS-GQ4100 (4-PON EPON)', 'HS-G08 (8-PON GPON)', 'HS-E16 (16-PON)'],
            'tech_models' => [
                'EPON' => ['HS-E08 (8-PON EPON)', 'HS-GQ4100 (4-PON EPON)', 'HS-E16 (16-PON EPON)'],
                'GPON' => ['HS-G08 (8-PON GPON)', 'HS-G16 (16-PON GPON)'],
            ],
            'defaults' => ['pon_tech' => 'EPON', 'pon_ports' => 8, 'web_protocol' => 'http', 'web_port' => 80, 'telnet_port' => 23, 'ssh_port' => 22, 'snmp_port' => 161, 'username' => 'admin'],
            'prompt' => 'HS-OLT#',
            'quick_cmds' => [
                ['label' => 'ONU Status All', 'cmd' => 'show onu status all'],
                ['label' => 'Optical Power', 'cmd' => 'show onu optical-info 0/1/1'],
                ['label' => 'PON Port State', 'cmd' => 'show interface epon 0/1'],
                ['label' => 'VLAN List', 'cmd' => 'show vlan all'],
                ['label' => 'Write Memory', 'cmd' => 'write memory'],
            ],
            'epon_cmds' => [
                ['label' => 'EPON ONU Status', 'cmd' => 'show onu status all'],
                ['label' => 'EPON Optical DDM', 'cmd' => 'show onu optical-info 0/1/1'],
                ['label' => 'EPON Unauth MAC', 'cmd' => 'show interface epon 0/1'],
                ['label' => 'VLAN List', 'cmd' => 'show vlan all'],
                ['label' => 'Write Memory', 'cmd' => 'write memory'],
            ],
            'gpon_cmds' => [
                ['label' => 'GPON ONT Status', 'cmd' => 'show gpon ont state all'],
                ['label' => 'GPON Optical Info', 'cmd' => 'show gpon ont optical-info 0/1/1'],
                ['label' => 'GPON Auto-Find SN', 'cmd' => 'show gpon ont autofind'],
                ['label' => 'T-CONT / DBA Profile', 'cmd' => 'show dba-profile all'],
                ['label' => 'Write Memory', 'cmd' => 'write memory'],
            ],
        ],
        'vsol' => [
            'label' => 'VSOL',
            'badge' => '#0284c7',
            'tech' => ['EPON', 'GPON'],
            'models' => ['V1600D4 (4-PON EPON)', 'V1600D8 (8-PON EPON)', 'V1600G1-B (8-PON GPON)', 'V1600G2 (16-PON GPON)'],
            'tech_models' => [
                'EPON' => ['V1600D4 (4-PON EPON)', 'V1600D8 (8-PON EPON)', 'V1600D16 (16-PON EPON)'],
                'GPON' => ['V1600G0 (4-PON GPON)', 'V1600G1-B (8-PON GPON)', 'V1600G2 (16-PON GPON)'],
            ],
            'defaults' => ['pon_tech' => 'EPON', 'pon_ports' => 8, 'web_protocol' => 'http', 'web_port' => 80, 'telnet_port' => 23, 'ssh_port' => 22, 'snmp_port' => 161, 'username' => 'admin'],
            'prompt' => 'VSOL_OLT(config)#',
            'quick_cmds' => [
                ['label' => 'OPM Diagnostics', 'cmd' => 'show onu opm-diag all'],
                ['label' => 'Show ONU Info', 'cmd' => 'show onu info'],
                ['label' => 'Running Config', 'cmd' => 'show running-config'],
                ['label' => 'ONU Version', 'cmd' => 'show onu version all'],
                ['label' => 'Write Config', 'cmd' => 'write'],
            ],
            'epon_cmds' => [
                ['label' => 'EPON OPM Diag', 'cmd' => 'show onu opm-diag all'],
                ['label' => 'EPON ONU Info', 'cmd' => 'show onu info'],
                ['label' => 'EPON Unauth MAC', 'cmd' => 'show onu unauth'],
                ['label' => 'CTC Port VLAN', 'cmd' => 'show onu ctc vlan all'],
                ['label' => 'Write Config', 'cmd' => 'write'],
            ],
            'gpon_cmds' => [
                ['label' => 'GPON ONT Info', 'cmd' => 'show gpon onu info'],
                ['label' => 'GPON Optical DDM', 'cmd' => 'show gpon onu optical-ddm 0/1'],
                ['label' => 'GPON Auto-Find SN', 'cmd' => 'show gpon onu autofind'],
                ['label' => 'T-CONT / GEM Map', 'cmd' => 'show gpon onu tcont'],
                ['label' => 'Write Config', 'cmd' => 'write'],
            ],
        ],
        'hsgq' => [
            'label' => 'HSGQ',
            'badge' => '#059669',
            'tech' => ['EPON', 'GPON', 'XG-PON'],
            'models' => ['HSGQ-E04 (4-PON EPON)', 'HSGQ-E08 (8-PON EPON)', 'HSGQ-E16 (16-PON EPON)', 'HSGQ-G08 (8-PON GPON)', 'HSGQ-G16 (16-PON GPON)'],
            'tech_models' => [
                'EPON' => ['HSGQ-E04 (4-PON EPON)', 'HSGQ-E08 (8-PON EPON)', 'HSGQ-E16 (16-PON EPON)'],
                'GPON' => ['HSGQ-G04 (4-PON GPON)', 'HSGQ-G08 (8-PON GPON)', 'HSGQ-G16 (16-PON GPON)'],
                'XG-PON' => ['HSGQ-X04 (4-PON XGS-PON)', 'HSGQ-X08 (8-PON XGS-PON)'],
            ],
            'defaults' => ['pon_tech' => 'EPON', 'pon_ports' => 8, 'web_protocol' => 'http', 'web_port' => 80, 'telnet_port' => 23, 'ssh_port' => 22, 'snmp_port' => 161, 'username' => 'admin'],
            'prompt' => 'HSGQ(config)#',
            'quick_cmds' => [
                ['label' => 'Show ONU Info', 'cmd' => 'show onu info all'],
                ['label' => 'Optical Power PON 1', 'cmd' => 'show optical-power pon 1'],
                ['label' => 'System Resource', 'cmd' => 'show system resource'],
                ['label' => 'ONU Unauth / Scan', 'cmd' => 'show onu autofind'],
                ['label' => 'Save Config', 'cmd' => 'save config'],
            ],
            'epon_cmds' => [
                ['label' => 'EPON ONU Info', 'cmd' => 'show onu info all'],
                ['label' => 'EPON Optical PON 1', 'cmd' => 'show optical-power pon 1'],
                ['label' => 'EPON Scan / Unauth', 'cmd' => 'show onu autofind'],
                ['label' => 'System Resource', 'cmd' => 'show system resource'],
                ['label' => 'Save Config', 'cmd' => 'save config'],
            ],
            'gpon_cmds' => [
                ['label' => 'GPON ONT Table', 'cmd' => 'show gpon ont info all'],
                ['label' => 'GPON Optical PON 1', 'cmd' => 'show gpon optical-power pon 1'],
                ['label' => 'GPON Auto-Find SN', 'cmd' => 'show gpon autofind'],
                ['label' => 'Line & Service Profile', 'cmd' => 'show gpon line-profile all'],
                ['label' => 'Save Config', 'cmd' => 'save config'],
            ],
        ],
        'zte' => [
            'label' => 'ZTE',
            'badge' => '#2563eb',
            'tech' => ['GPON', 'EPON', 'XG-PON', 'Combo'],
            'models' => ['ZXA10 C320', 'ZXA10 C300', 'ZXA10 C600', 'ZXA10 C620', 'ZXA10 C650'],
            'tech_models' => [
                'GPON' => ['ZXA10 C320 (GTGH)', 'ZXA10 C300 (GTGO/GTGH)', 'ZXA10 C600', 'ZXA10 C620'],
                'EPON' => ['ZXA10 C320 (ETTO EPON Card)', 'ZXA10 C300 (ETGO)'],
                'XG-PON' => ['ZXA10 C600 (XG-PON)', 'ZXA10 C650'],
                'Combo' => ['ZXA10 C600 (Combo PON)', 'ZXA10 C320 Dual Card'],
            ],
            'defaults' => ['pon_tech' => 'GPON', 'pon_ports' => 16, 'web_protocol' => 'https', 'web_port' => 443, 'telnet_port' => 23, 'ssh_port' => 22, 'snmp_port' => 161, 'username' => 'zte'],
            'prompt' => 'ZXAN#',
            'quick_cmds' => [
                ['label' => 'GPON ONU State', 'cmd' => 'show gpon onu state gpon-olt_1/1/1'],
                ['label' => 'Optical Attenuation', 'cmd' => 'show pon power attenuation gpon-onu_1/1/1:1'],
                ['label' => 'Uncanceled / Auto-Find', 'cmd' => 'show gpon onu uncanceled'],
                ['label' => 'Show Card Status', 'cmd' => 'show card'],
                ['label' => 'Save Config', 'cmd' => 'write'],
            ],
            'gpon_cmds' => [
                ['label' => 'GPON ONU State', 'cmd' => 'show gpon onu state gpon-olt_1/1/1'],
                ['label' => 'Optical Attenuation', 'cmd' => 'show pon power attenuation gpon-onu_1/1/1:1'],
                ['label' => 'Uncanceled / Auto-Find', 'cmd' => 'show gpon onu uncanceled'],
                ['label' => 'Show Card Status', 'cmd' => 'show card'],
                ['label' => 'Save Config', 'cmd' => 'write'],
            ],
            'epon_cmds' => [
                ['label' => 'EPON ONU State', 'cmd' => 'show epon onu state epon-olt_1/1/1'],
                ['label' => 'EPON Power Attenuation', 'cmd' => 'show pon power attenuation epon-onu_1/1/1:1'],
                ['label' => 'EPON Unregistered', 'cmd' => 'show epon onu unauth'],
                ['label' => 'Show Card Status', 'cmd' => 'show card'],
                ['label' => 'Save Config', 'cmd' => 'write'],
            ],
        ],
        'cdata' => [
            'label' => 'C-Data',
            'badge' => '#d97706',
            'tech' => ['GPON', 'EPON'],
            'models' => ['FD1608S (8-PON GPON)', 'FD1616S (16-PON GPON)', 'FD1208S (8-PON EPON)', 'FD1104S (4-PON EPON)'],
            'tech_models' => [
                'GPON' => ['FD1608S (8-PON GPON)', 'FD1616S (16-PON GPON)', 'FD1604S (4-PON GPON)'],
                'EPON' => ['FD1208S (8-PON EPON)', 'FD1216S (16-PON EPON)', 'FD1104S (4-PON EPON)'],
            ],
            'defaults' => ['pon_tech' => 'GPON', 'pon_ports' => 8, 'web_protocol' => 'http', 'web_port' => 8080, 'telnet_port' => 23, 'ssh_port' => 22, 'snmp_port' => 161, 'username' => 'root'],
            'prompt' => 'CDATA(config)#',
            'quick_cmds' => [
                ['label' => 'Show ONT Info', 'cmd' => 'show ont info 0/0 1 all'],
                ['label' => 'ONT Optical DDM', 'cmd' => 'show ont optical-info 0/0/1 1'],
                ['label' => 'ONT Auto-Find', 'cmd' => 'show ont autofind all'],
                ['label' => 'Board / Temp', 'cmd' => 'show board 0'],
                ['label' => 'Save Config', 'cmd' => 'save'],
            ],
            'gpon_cmds' => [
                ['label' => 'GPON ONT Info', 'cmd' => 'show ont info 0/0 1 all'],
                ['label' => 'GPON Optical DDM', 'cmd' => 'show ont optical-info 0/0/1 1'],
                ['label' => 'GPON Auto-Find SN', 'cmd' => 'show ont autofind all'],
                ['label' => 'Board Temp & CPU', 'cmd' => 'show board 0'],
                ['label' => 'Save Config', 'cmd' => 'save'],
            ],
            'epon_cmds' => [
                ['label' => 'EPON ONU Info', 'cmd' => 'show onu info 0/0 1 all'],
                ['label' => 'EPON Optical DDM', 'cmd' => 'show onu optical-info 0/0/1 1'],
                ['label' => 'EPON Auto-Find MAC', 'cmd' => 'show onu autofind all'],
                ['label' => 'Board Temp & CPU', 'cmd' => 'show board 0'],
                ['label' => 'Save Config', 'cmd' => 'save'],
            ],
        ],
        'global' => [
            'label' => 'Global / OEM Universal',
            'badge' => '#475569',
            'tech' => ['EPON', 'GPON', 'XG-PON', 'Combo'],
            'models' => ['Global OLT Universal', 'BDCOM P3310 / GP3600', 'FiberHome AN5516', 'Huawei MA5608T / MA5800', 'Raisecom ISCOM'],
            'tech_models' => [
                'EPON' => ['Global EPON Universal', 'BDCOM P3310 / P3608', 'Raisecom ISCOM5508'],
                'GPON' => ['Global GPON Universal', 'BDCOM GP3600', 'FiberHome AN5516', 'Huawei MA5608T / MA5800'],
                'XG-PON' => ['Huawei MA5800 X15', 'FiberHome AN6000'],
                'Combo' => ['Global Hybrid EPON+GPON Chassis'],
            ],
            'defaults' => ['pon_tech' => 'EPON', 'pon_ports' => 8, 'web_protocol' => 'http', 'web_port' => 80, 'telnet_port' => 23, 'ssh_port' => 22, 'snmp_port' => 161, 'username' => 'admin'],
            'prompt' => 'OLT-GLOBAL#',
            'quick_cmds' => [
                ['label' => 'Show Interface Brief', 'cmd' => 'show interface brief'],
                ['label' => 'Show ONU / ONT Active', 'cmd' => 'show onu active-info'],
                ['label' => 'Optical Transceiver', 'cmd' => 'show optical-transceiver'],
                ['label' => 'Show Version', 'cmd' => 'show version'],
                ['label' => 'Save Configuration', 'cmd' => 'write'],
            ],
            'epon_cmds' => [
                ['label' => 'EPON Active ONU', 'cmd' => 'show epon active-onu'],
                ['label' => 'EPON Optical DDM', 'cmd' => 'show epon optical-transceiver'],
                ['label' => 'EPON LLID / MAC', 'cmd' => 'show mac address-table'],
                ['label' => 'Show Version', 'cmd' => 'show version'],
                ['label' => 'Save Config', 'cmd' => 'write'],
            ],
            'gpon_cmds' => [
                ['label' => 'GPON Active ONT', 'cmd' => 'show gpon onu active-info'],
                ['label' => 'GPON Optical DDM', 'cmd' => 'show gpon optical-transceiver'],
                ['label' => 'GPON Unauth / Auto-Find', 'cmd' => 'show gpon autofind'],
                ['label' => 'Show Version', 'cmd' => 'show version'],
                ['label' => 'Save Config', 'cmd' => 'write'],
            ],
        ],
    ];

    public const CONNECTION_MODES = [
        'vpn_mikrotik_nat' => 'VPN MikroTik Tunnel + DST-NAT (Direkomendasikan)',
        'direct_public' => 'Direct IP Publik / Domain OLT',
        'proxy_web' => 'Reverse Web Proxy Tunnel (HTTP/HTTPS)',
        'snmp_only' => 'SNMPv2c/v3 Telemetry Read-Only',
    ];

    private Database $db;
    private Auth $auth;

    public function __construct(Database $db, Auth $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    public function getOverview(?int $popScope = null, array $filters = []): array
    {
        $brandFilter = strtolower(trim((string) ($filters['brand'] ?? 'all')));
        $techFilter = strtoupper(trim((string) ($filters['pon_tech'] ?? 'ALL')));
        $q = strtolower(trim((string) ($filters['q'] ?? '')));

        $sql = 'SELECT o.*, p.code AS pop_code, p.name AS pop_name, r.name AS router_name, r.host AS router_host, r.vpn_ip AS router_vpn_ip
                FROM olt_devices o
                LEFT JOIN pops p ON p.id = o.pop_id
                LEFT JOIN routers r ON r.id = o.router_id';
        $params = [];
        if ($popScope) {
            $sql .= ' WHERE (o.pop_id = :pid OR o.pop_id IS NULL)';
            $params[':pid'] = $popScope;
        }
        $sql .= ' ORDER BY o.id ASC';
        $raw = $this->db->query($sql, $params);

        // Customer & ODP cross-reference scoped per OLT where possible
        $odpsByPop = [];
        foreach ($this->db->query('SELECT id, code, name, olt_id, olt_name, pop_id, used_ports, total_ports, avg_rx_dbm FROM odp_nodes') as $odp) {
            $odpsByPop[(int) ($odp['pop_id'] ?: 1)][] = $odp;
        }
        $custsByPop = [];
        foreach ($this->db->query("SELECT id, customer_code, full_name, pop_id, odp_id, area, ont_serial, ont_name, rx_power_dbm, is_online, status FROM customers WHERE status != 'terminated'") as $c) {
            $custsByPop[(int) ($c['pop_id'] ?: 1)][] = $c;
        }
        $oltsCountByPop = [];
        foreach ($raw as $ro) {
            $pKey = (int) ($ro['pop_id'] ?: 1);
            $oltsCountByPop[$pKey] = ($oltsCountByPop[$pKey] ?? 0) + 1;
        }

        $total = count($raw);
        $online = 0;
        $offline = 0;
        $totalPonPorts = 0;
        $items = [];
        $brandCounts = [];
        $techCounts = ['EPON' => 0, 'GPON' => 0, 'XG-PON' => 0, 'Combo' => 0];

        foreach ($raw as $o) {
            $br = strtolower((string) ($o['brand'] ?? 'global'));
            if (!isset(self::BRANDS[$br])) $br = 'global';
            $brandCounts[$br] = ($brandCounts[$br] ?? 0) + 1;
            $pTech = strtoupper(trim((string) ($o['pon_tech'] ?? 'GPON')));
            if ($pTech === 'COMBO') $pTech = 'Combo';
            $techCounts[$pTech] = ($techCounts[$pTech] ?? 0) + 1;
            $st = (string) ($o['status'] ?? 'offline');
            if ($st === 'online') $online++;
            else $offline++;
            $totalPonPorts += (int) ($o['pon_ports'] ?? 8);

            if ($brandFilter !== 'all' && $br !== $brandFilter) continue;
            if ($techFilter !== 'ALL' && strtoupper($pTech) !== $techFilter) continue;
            if ($q !== '') {
                $hay = strtolower("{$o['code']} {$o['name']} {$br} {$o['model']} {$o['host']} {$o['local_ip']} {$o['area_name']}");
                if (!str_contains($hay, $q)) continue;
            }

            $pid = (int) ($o['pop_id'] ?: 1);
            $popOdps = $odpsByPop[$pid] ?? [];
            $matchedOdps = array_values(array_filter($popOdps, static function ($d) use ($o): bool {
                if (!empty($d['olt_id']) && (int) $d['olt_id'] === (int) $o['id']) {
                    return true;
                }
                $on = strtolower(trim((string) ($d['olt_name'] ?? '')));
                $nm = strtolower(trim((string) ($o['name'] ?? '')));
                $brLow = strtolower(trim((string) ($o['brand'] ?? '')));
                return $on !== '' && ($on === $nm || ($brLow !== '' && str_contains($on, $brLow)));
            }));
            $matchedOdpIds = array_map(static fn ($d) => (int) $d['id'], $matchedOdps);
            $popCusts = $custsByPop[$pid] ?? [];
            if (!empty($matchedOdpIds)) {
                $matchedCusts = array_values(array_filter($popCusts, static fn ($c) => in_array((int) ($c['odp_id'] ?? 0), $matchedOdpIds, true)));
            } elseif (($oltsCountByPop[$pid] ?? 1) <= 1) {
                $matchedCusts = $popCusts;
            } else {
                $matchedCusts = [];
            }

            $onCnt = 0;
            $losCnt = 0;
            foreach ($matchedCusts as $mc) {
                if ((int) ($mc['is_online'] ?? 0) === 1 && ($mc['status'] ?? '') === 'active') $onCnt++;
                else $losCnt++;
            }

            $effWebPort = ($o['connection_mode'] === 'vpn_mikrotik_nat' && !empty($o['nat_web_port'])) ? (int) $o['nat_web_port'] : (int) ($o['web_port'] ?: 80);
            $effHost = ($o['connection_mode'] === 'vpn_mikrotik_nat' && !empty($o['router_vpn_ip'])) ? (string) $o['router_vpn_ip'] : (string) $o['host'];
            $webUrl = ($o['web_protocol'] ?: 'http') . '://' . $effHost . ':' . $effWebPort . '/';

            $o['id'] = (int) $o['id'];
            $o['pon_ports'] = (int) ($o['pon_ports'] ?: 8);
            $o['latency_ms'] = (int) ($o['latency_ms'] ?? 0);
            $o['board_temp_c'] = (float) ($o['board_temp_c'] ?? 42.0);
            $o['cpu_pct'] = (int) ($o['cpu_pct'] ?? 20);
            $o['ram_pct'] = (int) ($o['ram_pct'] ?? 35);
            $o['brand_label'] = self::BRANDS[$br]['label'];
            $o['brand_badge'] = self::BRANDS[$br]['badge'];
            $o['effective_host'] = $effHost;
            $o['effective_web_port'] = $effWebPort;
            $o['web_url'] = $webUrl;
            $o['has_password'] = !empty($o['password']);
            $o['password'] = ''; // Never leak raw password to list response
            $o['enable_password'] = '';
            $o['onu_summary'] = ['total' => count($matchedCusts), 'online' => $onCnt, 'offline_los' => $losCnt, 'odp_count' => count($matchedOdps)];
            $items[] = $o;
        }

        $routers = $this->db->query(
            'SELECT id, name, host, vpn_ip, pop_id, status FROM routers' . ($popScope ? ' WHERE pop_id = :pid' : '') . ' ORDER BY name ASC',
            $popScope ? [':pid' => $popScope] : []
        );
        $pops = $this->db->query('SELECT id, code, name, city FROM pops ORDER BY id ASC');
        $areas = $this->db->query('SELECT id, name FROM areas WHERE is_active = 1 ORDER BY name ASC');
        $recentLogs = $this->db->query(
            'SELECT l.*, o.name AS olt_name, o.brand FROM olt_remote_logs l JOIN olt_devices o ON o.id = l.olt_id ORDER BY l.id DESC LIMIT 20'
        );
        $packages = $this->db->query('SELECT id, name, speed_down_mbps, speed_up_mbps FROM packages WHERE is_active = 1 ORDER BY speed_down_mbps ASC');

        return [
            'summary' => [
                'total_olt' => $total,
                'online_olt' => $online,
                'offline_olt' => $offline,
                'total_pon_ports' => $totalPonPorts,
                'brands_supported' => count(self::BRANDS),
                'epon_count' => $techCounts['EPON'] ?? 0,
                'gpon_count' => $techCounts['GPON'] ?? 0,
            ],
            'brand_counts' => $brandCounts,
            'tech_counts' => $techCounts,
            'tech_specs' => self::TECH_SPECS,
            'brand_catalog' => self::BRANDS,
            'connection_modes' => self::CONNECTION_MODES,
            'packages' => $packages,
            'items' => $items,
            'routers' => $routers,
            'pops' => $pops,
            'areas' => $areas,
            'logs' => $recentLogs,
        ];
    }

    public function saveOlt(array $in, array $actor, ?int $popScope = null): array
    {
        $id = !empty($in['id']) ? (int) $in['id'] : null;
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 140);
        if ($name === '') {
            throw new \RuntimeException('Nama OLT wajib diisi.');
        }

        $brand = strtolower(trim((string) ($in['brand'] ?? 'zte')));
        if (!isset(self::BRANDS[$brand])) {
            $brand = 'global';
        }
        $brandDef = self::BRANDS[$brand]['defaults'];

        $connMode = trim((string) ($in['connection_mode'] ?? 'vpn_mikrotik_nat'));
        if (!isset(self::CONNECTION_MODES[$connMode])) {
            $connMode = 'vpn_mikrotik_nat';
        }

        $routerId = ($connMode === 'vpn_mikrotik_nat' && !empty($in['router_id'])) ? (int) $in['router_id'] : null;
        $router = $routerId ? $this->db->queryOne('SELECT id, pop_id, host, vpn_ip FROM routers WHERE id = :id', [':id' => $routerId]) : null;

        $host = trim((string) ($in['host'] ?? ''));
        if ($host === '' && $router) {
            $host = (string) ($router['vpn_ip'] ?: $router['host']);
        }
        $localIp = trim((string) ($in['local_ip'] ?? ''));
        if ($host === '' && $localIp === '') {
            throw new \RuntimeException('IP Publik/Tunnel atau IP Lokal OLT wajib diisi.');
        }
        if ($host === '') {
            $host = $localIp;
        }

        $popId = $popScope ?: (!empty($in['pop_id']) ? (int) $in['pop_id'] : ($router && !empty($router['pop_id']) ? (int) $router['pop_id'] : 1));
        $now = date('Y-m-d H:i:s');

        $rawTechUp = strtoupper(trim((string) ($in['pon_tech'] ?? '')));
        $normTech = match ($rawTechUp) {
            'EPON' => 'EPON',
            'GPON' => 'GPON',
            'XG-PON', 'XGPON', 'XGS-PON' => 'XG-PON',
            'COMBO' => 'Combo',
            default => (string) $brandDef['pon_tech'],
        };

        $payload = [
            'name' => $name,
            'brand' => $brand,
            'model' => mb_substr(trim((string) ($in['model'] ?? '')), 0, 120),
            'pon_tech' => $normTech,
            'pon_ports' => max(1, min(64, (int) ($in['pon_ports'] ?? $brandDef['pon_ports']))),
            'pop_id' => $popId,
            'router_id' => $routerId,
            'area_name' => mb_substr(trim((string) ($in['area_name'] ?? '')), 0, 120),
            'connection_mode' => $connMode,
            'host' => $host,
            'local_ip' => $localIp,
            'web_protocol' => ($in['web_protocol'] ?? ($brandDef['web_protocol'] ?? 'http')) === 'https' ? 'https' : 'http',
            'web_port' => max(1, min(65535, (int) ($in['web_port'] ?? $brandDef['web_port']))),
            'telnet_port' => max(1, min(65535, (int) ($in['telnet_port'] ?? $brandDef['telnet_port']))),
            'ssh_port' => max(1, min(65535, (int) ($in['ssh_port'] ?? $brandDef['ssh_port']))),
            'snmp_port' => max(1, min(65535, (int) ($in['snmp_port'] ?? $brandDef['snmp_port']))),
            'api_port' => max(0, min(65535, (int) ($in['api_port'] ?? 0))),
            'nat_web_port' => max(1, min(65535, (int) ($in['nat_web_port'] ?? 8880))),
            'nat_telnet_port' => max(1, min(65535, (int) ($in['nat_telnet_port'] ?? 2323))),
            'nat_ssh_port' => max(1, min(65535, (int) ($in['nat_ssh_port'] ?? 2222))),
            'username' => trim((string) ($in['username'] ?? $brandDef['username'])),
            'snmp_version' => ($in['snmp_version'] ?? 'v2c') === 'v3' ? 'v3' : 'v2c',
            'snmp_community' => trim((string) ($in['snmp_community'] ?? 'public')),
            'notes' => trim((string) ($in['notes'] ?? '')),
            'updated_at' => $now,
        ];

        if ($id) {
            $ex = $this->db->queryOne('SELECT * FROM olt_devices WHERE id = :id', [':id' => $id]);
            if (!$ex) throw new \RuntimeException('Perangkat OLT tidak ditemukan.');
            if ($popScope && !empty($ex['pop_id']) && (int) $ex['pop_id'] !== $popScope) {
                throw new \RuntimeException('Akses ditolak: OLT milik POP lain.');
            }
            if (!empty($in['password'])) {
                $payload['password'] = (string) $in['password'];
            }
            if (array_key_exists('enable_password', $in) && $in['enable_password'] !== '') {
                $payload['enable_password'] = (string) $in['enable_password'];
            }
            $this->db->update('olt_devices', $payload, 'id = :id', [':id' => $id]);
            $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'OLT_UPDATE', "Update OLT {$name} ({$brand})", 'olt_device', $id);
            return $this->db->queryOne('SELECT * FROM olt_devices WHERE id = :id', [':id' => $id]) ?: [];
        }

        $seq = ((int) ($this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM olt_devices')['m'] ?? 0)) + 1;
        $code = 'OLT-' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
        while ($this->db->queryOne('SELECT id FROM olt_devices WHERE code = :c', [':c' => $code])) {
            $seq++;
            $code = 'OLT-' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
        }
        $payload['code'] = $code;
        $rawPass = trim((string) ($in['password'] ?? ''));
        $payload['password'] = $rawPass !== '' ? $rawPass : 'admin';
        $payload['enable_password'] = (string) ($in['enable_password'] ?? '');
        $payload['status'] = 'offline';
        $payload['latency_ms'] = 0;
        $payload['last_check_at'] = $now;
        $payload['created_at'] = $now;

        $newId = $this->db->insert('olt_devices', $payload);
        // Perform immediate live connection probe after saving
        try {
            $this->testOltConnection($newId, $actor);
        } catch (\Throwable $e) {
            // Keep offline status cleanly
        }
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'OLT_CREATE', "Tambah OLT {$name} ({$code} • {$brand})", 'olt_device', $newId);
        return $this->db->queryOne('SELECT * FROM olt_devices WHERE id = :id', [':id' => $newId]) ?: [];
    }

    public function deleteOlt(int $id, array $actor, ?int $popScope = null): void
    {
        $row = $this->db->queryOne('SELECT * FROM olt_devices WHERE id = :id', [':id' => $id]);
        if (!$row) throw new \RuntimeException('Perangkat OLT tidak ditemukan.');
        if ($popScope && !empty($row['pop_id']) && (int) $row['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: OLT milik POP lain.');
        }
        $this->db->execute('DELETE FROM olt_remote_logs WHERE olt_id = :id', [':id' => $id]);
        $this->db->execute('DELETE FROM olt_devices WHERE id = :id', [':id' => $id]);
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'OLT_DELETE', "Hapus OLT {$row['name']} ({$row['code']})", 'olt_device', $id);
    }

    private function probeTcp(string $host, int $port, float $timeoutSec = 1.2): array
    {
        $t0 = microtime(true);
        if ($host === '' || $port <= 0) {
            return ['reachable' => false, 'latency_ms' => 0, 'error' => 'Host/Port kosong'];
        }
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeoutSec);
        $ms = max(1, (int) round((microtime(true) - $t0) * 1000));
        if (is_resource($fp)) {
            fclose($fp);
            return ['reachable' => true, 'latency_ms' => $ms, 'error' => ''];
        }
        return ['reachable' => false, 'latency_ms' => $ms, 'error' => $errstr ?: "Errno {$errno}"];
    }

    /**
     * Real SNMPv2c/v3 UDP sysDescr/sysUpTime probe using PHP snmp extension or CLI snmpget.
     */
    private function probeSnmp(string $host, int $port, string $version, string $community): array
    {
        $t0 = microtime(true);
        if ($host === '' || $port < 1 || $community === '') {
            return ['reachable' => false, 'latency_ms' => 0, 'sys_descr' => '', 'error' => 'Host/Community SNMP kosong'];
        }
        $ver = strtolower(trim($version ?: 'v2c'));
        $oid = '1.3.6.1.2.1.1.1.0';
        $target = "{$host}:{$port}";

        if ($ver === 'v2c' && function_exists('snmp2_get')) {
            $oldMode = function_exists('snmp_set_valueretrieval') ? @snmp_get_valueretrieval() : null;
            if (function_exists('snmp_set_valueretrieval')) {
                @snmp_set_valueretrieval(SNMP_VALUE_PLAIN);
            }
            $val = @snmp2_get($target, $community, $oid, 1000000, 0);
            if ($oldMode !== null && function_exists('snmp_set_valueretrieval')) {
                @snmp_set_valueretrieval($oldMode);
            }
            $ms = max(1, (int) round((microtime(true) - $t0) * 1000));
            if ($val !== false) {
                return ['reachable' => true, 'latency_ms' => $ms, 'sys_descr' => trim((string) $val), 'error' => ''];
            }
        }

        if (is_executable('/usr/bin/snmpget')) {
            $cmd = '/usr/bin/snmpget -v ' . ($ver === 'v1' ? '1' : '2c')
                . ' -c ' . escapeshellarg($community)
                . ' -t 1 -r 0 -Oqv '
                . escapeshellarg($target) . ' ' . escapeshellarg($oid) . ' 2>&1';
            $out = [];
            $rc = 1;
            @exec($cmd, $out, $rc);
            $ms = max(1, (int) round((microtime(true) - $t0) * 1000));
            $txt = trim(implode(' ', $out));
            if ($rc === 0 && $txt !== '' && !str_contains(strtolower($txt), 'timeout')) {
                return ['reachable' => true, 'latency_ms' => $ms, 'sys_descr' => trim($txt, "\" \t\r\n"), 'error' => ''];
            }
            return ['reachable' => false, 'latency_ms' => $ms, 'sys_descr' => '', 'error' => $txt ?: 'SNMP timeout / community ditolak'];
        }

        $ms = max(1, (int) round((microtime(true) - $t0) * 1000));
        return ['reachable' => false, 'latency_ms' => $ms, 'sys_descr' => '', 'error' => 'SNMP timeout atau daemon SNMP tidak merespons'];
    }

    public function testOltConnection(int $id, array $actor): array
    {
        $olt = $this->db->queryOne(
            'SELECT o.*, r.vpn_ip AS router_vpn_ip, r.host AS router_host FROM olt_devices o LEFT JOIN routers r ON r.id = o.router_id WHERE o.id = :id',
            [':id' => $id]
        );
        if (!$olt) throw new \RuntimeException('Perangkat OLT tidak ditemukan.');

        $isNat = ($olt['connection_mode'] ?? '') === 'vpn_mikrotik_nat';
        $targetHost = ($isNat && !empty($olt['router_vpn_ip'])) ? (string) $olt['router_vpn_ip'] : (string) $olt['host'];
        $pWeb = $isNat ? (int) ($olt['nat_web_port'] ?: 8880) : (int) ($olt['web_port'] ?: 80);
        $pTelnet = $isNat ? (int) ($olt['nat_telnet_port'] ?: 2323) : (int) ($olt['telnet_port'] ?: 23);
        $pSsh = $isNat ? (int) ($olt['nat_ssh_port'] ?: 2222) : (int) ($olt['ssh_port'] ?: 22);
        $pSnmp = $isNat ? min(65535, 16100 + ((int) $olt['id'] % 1000)) : (int) ($olt['snmp_port'] ?: 161);

        $probes = [
            'web' => ['port' => $pWeb, 'label' => strtoupper($olt['web_protocol'] ?: 'HTTP')] + $this->probeTcp($targetHost, $pWeb, 1.0),
            'telnet' => ['port' => $pTelnet, 'label' => 'Telnet'] + $this->probeTcp($targetHost, $pTelnet, 1.0),
            'ssh' => ['port' => $pSsh, 'label' => 'SSH'] + $this->probeTcp($targetHost, $pSsh, 1.0),
            'snmp' => ['port' => $pSnmp, 'label' => 'SNMP ' . strtoupper($olt['snmp_version'] ?: 'v2c')] + $this->probeSnmp($targetHost, $pSnmp, (string) ($olt['snmp_version'] ?: 'v2c'), (string) ($olt['snmp_community'] ?: 'public')),
        ];

        $liveLatencies = [];
        foreach ($probes as $pr) {
            if (!empty($pr['reachable'])) {
                $liveLatencies[] = max(1, (int) ($pr['latency_ms'] ?? 1));
            }
        }
        $anyLive = !empty($liveLatencies);
        $bestLat = $anyLive ? min($liveLatencies) : 0;

        $status = $anyLive ? 'online' : 'offline';
        $now = date('Y-m-d H:i:s');
        $this->db->update('olt_devices', [
            'status' => $status,
            'latency_ms' => $bestLat,
            'last_check_at' => $now,
            'updated_at' => $now,
        ], 'id = :id', [':id' => $id]);

        $activeProtos = [];
        foreach (['web', 'telnet', 'ssh', 'snmp'] as $pk) {
            if (!empty($probes[$pk]['reachable'])) {
                $activeProtos[] = strtoupper($pk) . ':' . $probes[$pk]['port'];
            }
        }

        $note = $anyLive
            ? "Socket aktif pada {$targetHost} (" . implode(', ', $activeProtos) . " • {$bestLat} ms)"
            : ($isNat
                ? "Target VPN {$targetHost} tidak merespons (Web:{$pWeb}, Telnet:{$pTelnet}, SSH:{$pSsh}, SNMP:{$pSnmp}) — periksa tunnel & NAT MikroTik"
                : "OLT {$targetHost} tidak merespons (Timeout pada Web:{$pWeb}, Telnet:{$pTelnet}, SSH:{$pSsh}, SNMP:{$pSnmp})");

        $this->db->insert('olt_remote_logs', [
            'olt_id' => $id,
            'action_type' => 'CONNECTION_TEST',
            'protocol' => $isNat ? 'vpn_nat' : 'tcp_snmp_probe',
            'command_text' => "PROBE {$targetHost} (Web:{$pWeb}, Telnet:{$pTelnet}, SSH:{$pSsh}, SNMP:{$pSnmp})",
            'output_text' => $note,
            'status' => $anyLive ? 'success' : 'error',
            'latency_ms' => $bestLat,
            'actor_name' => (string) ($actor['full_name'] ?? 'Admin'),
            'created_at' => $now,
        ]);

        return [
            'olt_id' => $id,
            'target_host' => $targetHost,
            'live_reachable' => $anyLive,
            'status' => $status,
            'latency_ms' => $bestLat,
            'probes' => $probes,
            'note' => $note,
        ];
    }

    /**
     * Generate Ready-to-Paste MikroTik RouterOS DST-NAT & Security Rules to remote private LAN OLTs via VPN.
     */
    public function generateMikrotikNatScript(int $id): array
    {
        $olt = $this->db->queryOne(
            'SELECT o.*, r.name AS router_name, r.vpn_ip AS router_vpn_ip, r.host AS router_host
             FROM olt_devices o LEFT JOIN routers r ON r.id = o.router_id WHERE o.id = :id',
            [':id' => $id]
        );
        if (!$olt) throw new \RuntimeException('Perangkat OLT tidak ditemukan.');

        $localIp = trim((string) ($olt['local_ip'] ?: '192.168.100.10'));
        $vpnIp = trim((string) (($olt['router_vpn_ip'] ?: $olt['host']) ?: '10.218.42.201'));
        $brandLbl = self::BRANDS[$olt['brand']]['label'] ?? strtoupper((string) $olt['brand']);
        $tag = 'EXRADIUS-OLT-' . $olt['code'];

        $webNat = (int) ($olt['nat_web_port'] ?: 8880);
        $webLoc = (int) ($olt['web_port'] ?: 80);
        $telNat = (int) ($olt['nat_telnet_port'] ?: 2323);
        $telLoc = (int) ($olt['telnet_port'] ?: 23);
        $sshNat = (int) ($olt['nat_ssh_port'] ?: 2222);
        $sshLoc = (int) ($olt['ssh_port'] ?: 22);
        $snmpPort = (int) ($olt['snmp_port'] ?: 161);

        $snmpNatPort = min(65535, 16100 + ((int) $olt['id'] % 1000));
        $lines = [
            "# ======================================================================",
            "# EXRADIUS REMOTE OLT TUNNEL SCRIPT — {$olt['name']} ({$brandLbl} {$olt['pon_tech']})",
            "# Router Tunnel: " . ($olt['router_name'] ?: 'MikroTik NAS') . " ({$vpnIp}) -> OLT LAN ({$localIp})",
            "# Aman: hanya mengizinkan akses port forwarding via VPN Tunnel / Server EXRadius",
            "# ======================================================================",
            "/ip firewall nat remove [find comment~\"{$tag}\"];",
            "# 1. Port Forwarding Web Management OLT ({$olt['web_protocol']}://{$vpnIp}:{$webNat} -> {$localIp}:{$webLoc})",
            "/ip firewall nat add chain=dstnat dst-address={$vpnIp} protocol=tcp dst-port={$webNat} action=dst-nat to-addresses={$localIp} to-ports={$webLoc} comment=\"{$tag}-WEB\";",
            "# 2. Port Forwarding Telnet CLI OLT ({$vpnIp}:{$telNat} -> {$localIp}:{$telLoc})",
            "/ip firewall nat add chain=dstnat dst-address={$vpnIp} protocol=tcp dst-port={$telNat} action=dst-nat to-addresses={$localIp} to-ports={$telLoc} comment=\"{$tag}-TELNET\";",
            "# 3. Port Forwarding SSH CLI OLT ({$vpnIp}:{$sshNat} -> {$localIp}:{$sshLoc})",
            "/ip firewall nat add chain=dstnat dst-address={$vpnIp} protocol=tcp dst-port={$sshNat} action=dst-nat to-addresses={$localIp} to-ports={$sshLoc} comment=\"{$tag}-SSH\";",
            "# 4. Port Forwarding SNMP Telemetry OLT (UDP {$snmpNatPort} -> {$snmpPort})",
            "/ip firewall nat add chain=dstnat dst-address={$vpnIp} protocol=udp dst-port={$snmpNatPort} action=dst-nat to-addresses={$localIp} to-ports={$snmpPort} comment=\"{$tag}-SNMP\";",
            "# 5. Src-NAT Masquerade agar OLT membalas paket remote tanpa perlu ubah gateway lokal OLT",
            "/ip firewall nat add chain=srcnat dst-address={$localIp} action=masquerade comment=\"{$tag}-HAIRPIN\";",
            ":put \"REMOTE OLT TUNNEL {$olt['code']} ({$brandLbl}) AKTIF! Web: {$olt['web_protocol']}://{$vpnIp}:{$webNat}\";",
        ];

        $isNat = ($olt['connection_mode'] ?? '') === 'vpn_mikrotik_nat';
        $effWebPort = $isNat ? $webNat : $webLoc;
        $effTelPort = $isNat ? $telNat : $telLoc;
        $effSshPort = $isNat ? $sshNat : $sshLoc;
        $effHost = $isNat ? $vpnIp : trim((string) ($olt['host'] ?: $localIp));

        return [
            'olt' => $olt,
            'script' => implode("\n", $lines),
            'endpoints' => [
                'web_url' => ($olt['web_protocol'] ?: 'http') . "://{$effHost}:{$effWebPort}/",
                'telnet' => "telnet {$effHost} {$effTelPort}",
                'ssh' => "ssh {$olt['username']}@{$effHost} -p {$effSshPort}",
                'local_ip' => $localIp,
            ],
        ];
    }

    /**
     * Execute Remote CLI command using real Telnet or SSH socket only (no simulated fallback).
     */
    public function executeCliCommand(int $id, string $command, string $protocol, array $actor): array
    {
        $olt = $this->db->queryOne(
            'SELECT o.*, r.vpn_ip AS router_vpn_ip FROM olt_devices o LEFT JOIN routers r ON r.id = o.router_id WHERE o.id = :id',
            [':id' => $id]
        );
        if (!$olt) throw new \RuntimeException('Perangkat OLT tidak ditemukan.');

        $cmd = trim($command);
        if ($cmd === '') throw new \RuntimeException('Perintah CLI tidak boleh kosong.');
        $proto = in_array(strtolower($protocol), ['telnet', 'ssh'], true) ? strtolower($protocol) : 'telnet';
        $brand = strtolower((string) ($olt['brand'] ?? 'global'));
        $brandInfo = self::BRANDS[$brand] ?? self::BRANDS['global'];

        $isNat = ($olt['connection_mode'] ?? '') === 'vpn_mikrotik_nat';
        $targetHost = ($isNat && !empty($olt['router_vpn_ip'])) ? (string) $olt['router_vpn_ip'] : (string) $olt['host'];
        $targetPort = $proto === 'ssh'
            ? ($isNat ? (int) ($olt['nat_ssh_port'] ?: 2222) : (int) ($olt['ssh_port'] ?: 22))
            : ($isNat ? (int) ($olt['nat_telnet_port'] ?: 2323) : (int) ($olt['telnet_port'] ?: 23));

        $t0 = microtime(true);
        $execRes = $proto === 'ssh'
            ? $this->tryLiveSshSession($targetHost, $targetPort, (string) $olt['username'], (string) $olt['password'], $cmd)
            : $this->tryLiveTelnetSession($targetHost, $targetPort, (string) $olt['username'], (string) $olt['password'], $cmd, (string) ($olt['enable_password'] ?? ''));

        $ms = max(1, (int) round((microtime(true) - $t0) * 1000));
        $now = date('Y-m-d H:i:s');

        if (empty($execRes['ok'])) {
            $errMsg = (string) ($execRes['error'] ?: "Koneksi {$proto} ke {$targetHost}:{$targetPort} gagal.");
            $this->db->insert('olt_remote_logs', [
                'olt_id' => $id,
                'action_type' => 'CLI_CONN_FAILED',
                'protocol' => $proto,
                'command_text' => $cmd,
                'output_text' => $errMsg,
                'status' => 'error',
                'latency_ms' => $ms,
                'actor_name' => (string) ($actor['full_name'] ?? 'Admin'),
                'created_at' => $now,
            ]);
            throw new \RuntimeException("Gagal eksekusi CLI real ({$proto}://{$targetHost}:{$targetPort}): {$errMsg}");
        }

        $output = (string) $execRes['output'];
        $this->db->insert('olt_remote_logs', [
            'olt_id' => $id,
            'action_type' => 'CLI_LIVE_EXEC',
            'protocol' => $proto,
            'command_text' => $cmd,
            'output_text' => $output,
            'status' => 'success',
            'latency_ms' => $ms,
            'actor_name' => (string) ($actor['full_name'] ?? 'Admin'),
            'created_at' => $now,
        ]);

        return [
            'olt_id' => $id,
            'brand' => $brandInfo['label'],
            'prompt' => $brandInfo['prompt'],
            'protocol' => $proto,
            'live_socket' => true,
            'command' => $cmd,
            'output' => $output,
            'latency_ms' => $ms,
        ];
    }

    /**
     * Real prompt-aware Telnet client with IAC negotiation, enable mode, and --More-- pagination.
     *
     * @return array{ok:bool, output:string, error:string}
     */
    private function tryLiveTelnetSession(string $host, int $port, string $user, string $pass, string $cmd, string $enablePass = ''): array
    {
        if ($host === '' || $port <= 0) {
            return ['ok' => false, 'output' => '', 'error' => 'Host/Port Telnet kosong.'];
        }
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($host, $port, $errno, $errstr, 2.5);
        if (!is_resource($fp)) {
            return ['ok' => false, 'output' => '', 'error' => $errstr ?: "Connection refused/timeout (Errno {$errno})"];
        }

        stream_set_blocking($fp, false);
        $readUntil = static function ($sock, array $needles, float $maxWaitSec = 2.0): string {
            $deadline = microtime(true) + $maxWaitSec;
            $buf = '';
            while (microtime(true) < $deadline) {
                $r = [$sock];
                $w = null;
                $e = null;
                $ready = @stream_select($r, $w, $e, 0, 180000);
                if ($ready === false) break;
                if ($ready > 0) {
                    $raw = @fread($sock, 8192);
                    if ($raw === false || $raw === '') {
                        if (@feof($sock)) break;
                        continue;
                    }
                    $len = strlen($raw);
                    for ($i = 0; $i < $len; $i++) {
                        $ord = ord($raw[$i]);
                        if ($ord === 255 && ($i + 2) < $len) {
                            $verb = ord($raw[$i + 1]);
                            $opt = $raw[$i + 2];
                            if ($verb === 253) @fwrite($sock, "\xFF\xFC" . $opt);
                            elseif ($verb === 251) @fwrite($sock, "\xFF\xFE" . $opt);
                            $i += 2;
                            continue;
                        }
                        $buf .= $raw[$i];
                    }
                    foreach ($needles as $nd) {
                        if ($nd !== '' && stripos($buf, $nd) !== false) {
                            return $buf;
                        }
                    }
                } elseif ($buf !== '' && (str_ends_with(rtrim($buf), '#') || str_ends_with(rtrim($buf), '>'))) {
                    break;
                }
            }
            return $buf;
        };

        $banner = $readUntil($fp, ['login:', 'username:', 'user:', 'password:', '#', '>'], 2.2);
        if ($user !== '' && (stripos($banner, 'login') !== false || stripos($banner, 'user') !== false)) {
            @fwrite($fp, $user . "\r\n");
            $banner .= $readUntil($fp, ['password:', 'pass:', '#', '>'], 2.0);
        }
        if ($pass !== '' && (stripos($banner, 'password') !== false || stripos($banner, 'pass:') !== false)) {
            @fwrite($fp, $pass . "\r\n");
            $banner .= $readUntil($fp, ['#', '>', 'fail', 'incorrect', 'denied'], 2.2);
        }
        if (stripos($banner, 'incorrect') !== false || stripos($banner, 'fail') !== false || stripos($banner, 'denied') !== false) {
            fclose($fp);
            return ['ok' => false, 'output' => trim($banner), 'error' => 'Autentikasi Telnet OLT ditolak (username/password salah).'];
        }

        if ($enablePass !== '' && str_ends_with(rtrim($banner), '>')) {
            @fwrite($fp, "enable\r\n");
            $enOut = $readUntil($fp, ['password:', '#'], 1.5);
            if (stripos($enOut, 'password') !== false) {
                @fwrite($fp, $enablePass . "\r\n");
                $banner .= $readUntil($fp, ['#'], 1.5);
            }
        }

        $allOut = '';
        foreach (preg_split('/\r?\n/', $cmd) ?: [$cmd] as $line) {
            $line = trim($line);
            if ($line === '') continue;
            @fwrite($fp, $line . "\r\n");
            $chunk = $readUntil($fp, ['#', '>', '--More--', '---- More ----'], 2.8);
            $loops = 0;
            while ((stripos($chunk, '--More--') !== false || stripos($chunk, 'More ----') !== false) && $loops < 6) {
                @fwrite($fp, ' ');
                $chunk .= $readUntil($fp, ['#', '>', '--More--', '---- More ----'], 1.5);
                $loops++;
            }
            $allOut .= $chunk . "\n";
        }
        @fwrite($fp, "exit\r\n");
        fclose($fp);
        $clean = trim($allOut) ?: trim($banner);
        return ['ok' => true, 'output' => $clean, 'error' => ''];
    }

    /**
     * Real SSH CLI execution using php-ssh2 or /usr/bin/ssh + SSH_ASKPASS.
     *
     * @return array{ok:bool, output:string, error:string}
     */
    private function tryLiveSshSession(string $host, int $port, string $user, string $pass, string $cmd): array
    {
        if ($host === '' || $port <= 0 || $user === '') {
            return ['ok' => false, 'output' => '', 'error' => 'Host/Port/Username SSH kosong.'];
        }

        if (function_exists('ssh2_connect')) {
            $conn = @ssh2_connect($host, $port);
            if (!$conn) {
                return ['ok' => false, 'output' => '', 'error' => "Gagal koneksi SSH ke {$host}:{$port}."];
            }
            if (!@ssh2_auth_password($conn, $user, $pass)) {
                return ['ok' => false, 'output' => '', 'error' => "Autentikasi SSH ditolak untuk {$user}@{$host}:{$port}."];
            }
            $stream = @ssh2_exec($conn, $cmd);
            if (!$stream) {
                return ['ok' => false, 'output' => '', 'error' => 'Gagal membuka channel exec SSH.'];
            }
            stream_set_blocking($stream, true);
            stream_set_timeout($stream, 5);
            $out = (string) @stream_get_contents($stream);
            fclose($stream);
            return ['ok' => true, 'output' => trim($out), 'error' => ''];
        }

        if (!is_executable('/usr/bin/ssh')) {
            return ['ok' => false, 'output' => '', 'error' => 'Klien SSH (ssh2 / /usr/bin/ssh) tidak tersedia di server.'];
        }

        // Probe TCP first so unreachable ports fail immediately
        $tcp = $this->probeTcp($host, $port, 2.0);
        if (!$tcp['reachable']) {
            return ['ok' => false, 'output' => '', 'error' => "SSH {$host}:{$port} tidak terjangkau ({$tcp['error']})."];
        }

        $askPass = tempnam(sys_get_temp_dir(), 'exr_ask_');
        if ($askPass === false) {
            return ['ok' => false, 'output' => '', 'error' => 'Gagal membuat askpass helper sementara.'];
        }
        file_put_contents($askPass, "#!/bin/sh\nprintf '%s\\n' " . escapeshellarg($pass) . "\n");
        @chmod($askPass, 0700);

        $sshCmd = '/usr/bin/ssh -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o ConnectTimeout=4 -o NumberOfPasswordPrompts=1 -p '
            . (int) $port . ' ' . escapeshellarg($user . '@' . $host) . ' ' . escapeshellarg($cmd);
        $env = [
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'SSH_ASKPASS' => $askPass,
            'SSH_ASKPASS_REQUIRE' => 'force',
            'DISPLAY' => 'none:0',
        ];
        $proc = @proc_open($sshCmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            @unlink($askPass);
            return ['ok' => false, 'output' => '', 'error' => 'Gagal menjalankan proses SSH.'];
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
        @unlink($askPass);

        if ($rc !== 0 && trim($stdout) === '') {
            return ['ok' => false, 'output' => '', 'error' => trim($stderr) ?: "SSH exit code {$rc}"];
        }
        return ['ok' => true, 'output' => trim($stdout ?: $stderr), 'error' => ''];
    }

    /**
     * Get detailed PON ports, linked ONU list (synced with customers + ODP) & recent remote logs.
     */
    public function getOltDetail(int $id): array
    {
        $olt = $this->db->queryOne(
            'SELECT o.*, p.code AS pop_code, p.name AS pop_name, r.name AS router_name, r.vpn_ip AS router_vpn_ip
             FROM olt_devices o
             LEFT JOIN pops p ON p.id = o.pop_id
             LEFT JOIN routers r ON r.id = o.router_id
             WHERE o.id = :id',
            [':id' => $id]
        );
        if (!$olt) throw new \RuntimeException('Perangkat OLT tidak ditemukan.');

        $brand = strtolower((string) ($olt['brand'] ?? 'global'));
        $brandMeta = self::BRANDS[$brand] ?? self::BRANDS['global'];
        $tech = strtoupper(trim((string) ($olt['pon_tech'] ?? 'GPON')));
        if ($tech === 'COMBO') $tech = 'Combo';
        if ($tech === 'EPON' && !empty($brandMeta['epon_cmds'])) {
            $brandMeta['quick_cmds'] = $brandMeta['epon_cmds'];
        } elseif (($tech === 'GPON' || $tech === 'XG-PON') && !empty($brandMeta['gpon_cmds'])) {
            $brandMeta['quick_cmds'] = $brandMeta['gpon_cmds'];
        } elseif ($tech === 'Combo') {
            $brandMeta['quick_cmds'] = array_merge($brandMeta['epon_cmds'] ?? [], $brandMeta['gpon_cmds'] ?? $brandMeta['quick_cmds']);
        }
        $packages = $this->db->query('SELECT id, name, speed_down_mbps, speed_up_mbps FROM packages WHERE is_active = 1 ORDER BY speed_down_mbps ASC');

        $pid = (int) ($olt['pop_id'] ?: 1);
        $popOlts = (int) ($this->db->queryOne('SELECT COUNT(*) AS c FROM olt_devices WHERE pop_id = :pid', [':pid' => $pid])['c'] ?? 1);
        $popOdps = $this->db->query('SELECT id, olt_id, olt_name FROM odp_nodes WHERE pop_id = :pid', [':pid' => $pid]);
        $matchedOdpIds = [];
        foreach ($popOdps as $odp) {
            $on = strtolower(trim((string) ($odp['olt_name'] ?? '')));
            $nm = strtolower(trim((string) ($olt['name'] ?? '')));
            if ((!empty($odp['olt_id']) && (int) $odp['olt_id'] === $id) || ($on !== '' && ($on === $nm || str_contains($on, $brand)))) {
                $matchedOdpIds[] = (int) $odp['id'];
            }
        }
        $custs = [];
        if (!empty($matchedOdpIds)) {
            $placeholders = implode(',', array_map('intval', $matchedOdpIds));
            $custs = $this->db->query(
                "SELECT c.id, c.customer_code, c.full_name, c.pppoe_username, c.ont_serial, c.ont_name, c.rx_power_dbm,
                        c.is_online, c.status, c.odp_id, c.odp_port, o.code AS odp_code, o.name AS odp_name
                 FROM customers c LEFT JOIN odp_nodes o ON o.id = c.odp_id
                 WHERE c.pop_id = :pid AND c.status != 'terminated' AND c.odp_id IN ({$placeholders})
                 ORDER BY c.id ASC LIMIT 250",
                [':pid' => $pid]
            );
        } elseif ($popOlts <= 1) {
            $custs = $this->db->query(
                "SELECT c.id, c.customer_code, c.full_name, c.pppoe_username, c.ont_serial, c.ont_name, c.rx_power_dbm,
                        c.is_online, c.status, c.odp_id, c.odp_port, o.code AS odp_code, o.name AS odp_name
                 FROM customers c LEFT JOIN odp_nodes o ON o.id = c.odp_id
                 WHERE c.pop_id = :pid AND c.status != 'terminated'
                 ORDER BY c.id ASC LIMIT 250",
                [':pid' => $pid]
            );
        }

        $ponCount = max(1, (int) ($olt['pon_ports'] ?: 8));
        $ports = [];
        for ($p = 1; $p <= $ponCount; $p++) {
            $ports[$p] = ['pon_port' => $p, 'label' => "PON 0/{$p}", 'tx_dbm' => round(3.2 + (($p % 3) * 0.25), 2), 'total_onu' => 0, 'online' => 0, 'los' => 0];
        }

        $onus = [];
        foreach ($custs as $idx => $c) {
            $ponNo = ($idx % $ponCount) + 1;
            $onuIdx = intdiv($idx, $ponCount) + 1;
            $isOn = (int) ($c['is_online'] ?? 0) === 1 && ($c['status'] ?? '') === 'active';
            $rx = ($c['rx_power_dbm'] !== null && $c['rx_power_dbm'] !== '') ? round((float) $c['rx_power_dbm'], 2) : null;
            $ports[$ponNo]['total_onu']++;
            if ($isOn) $ports[$ponNo]['online']++;
            else $ports[$ponNo]['los']++;

            $onus[] = [
                'customer_id' => (int) $c['id'],
                'customer_code' => (string) $c['customer_code'],
                'full_name' => (string) $c['full_name'],
                'pppoe_username' => (string) ($c['pppoe_username'] ?? ''),
                'pon_slot' => "0/{$ponNo}:{$onuIdx}",
                'pon_port' => $ponNo,
                'onu_index' => $onuIdx,
                'ont_serial' => (string) ($c['ont_serial'] ?: 'SN-' . strtoupper(substr(md5((string) $c['customer_code']), 0, 8))),
                'ont_name' => (string) ($c['ont_name'] ?: 'Standard ONT'),
                'odp_code' => (string) ($c['odp_code'] ?: '-'),
                'odp_port' => (int) ($c['odp_port'] ?? 0),
                'rx_power_dbm' => $rx,
                'status' => $isOn ? 'online' : 'los',
                'is_weak' => $rx !== null && $rx <= -27.0,
            ];
        }

        $logs = $this->db->query('SELECT * FROM olt_remote_logs WHERE olt_id = :id ORDER BY id DESC LIMIT 25', [':id' => $id]);
        $nat = $this->generateMikrotikNatScript($id);

        $olt['password'] = '';
        $olt['enable_password'] = '';

        return [
            'olt' => $olt,
            'brand_meta' => $brandMeta,
            'tech_spec' => self::TECH_SPECS[$tech] ?? self::TECH_SPECS['GPON'],
            'packages' => $packages,
            'pon_ports' => array_values($ports),
            'onus' => $onus,
            'logs' => $logs,
            'nat_script' => $nat['script'],
            'nat_endpoints' => $nat['endpoints'],
        ];
    }

    public function rebootOnu(int $oltId, int $customerId, string $ponSlot, array $actor): array
    {
        $olt = $this->db->queryOne(
            'SELECT o.*, r.vpn_ip AS router_vpn_ip FROM olt_devices o LEFT JOIN routers r ON r.id = o.router_id WHERE o.id = :id',
            [':id' => $oltId]
        );
        if (!$olt) throw new \RuntimeException('OLT tidak ditemukan.');
        $cust = $this->db->queryOne('SELECT id, full_name, ont_serial FROM customers WHERE id = :id', [':id' => $customerId]);
        $now = date('Y-m-d H:i:s');
        $sn = $cust['ont_serial'] ?? $ponSlot;

        $brand = strtolower((string) ($olt['brand'] ?? 'global'));
        $cmd = match ($brand) {
            'zte' => "configure terminal\ninterface gpon-onu_1/{$ponSlot}\nreboot\nyes",
            'cdata' => "enable\nconfig\ninterface gpon 0/0\nont reset {$ponSlot}",
            'vsol' => "enable\nconfigure terminal\nonu reset {$ponSlot}",
            default => "onu reboot {$ponSlot}",
        };

        $isNat = ($olt['connection_mode'] ?? '') === 'vpn_mikrotik_nat';
        $targetHost = ($isNat && !empty($olt['router_vpn_ip'])) ? (string) $olt['router_vpn_ip'] : (string) $olt['host'];
        $telPort = $isNat ? (int) ($olt['nat_telnet_port'] ?: 2323) : (int) ($olt['telnet_port'] ?: 23);

        $live = $this->tryLiveTelnetSession($targetHost, $telPort, (string) $olt['username'], (string) $olt['password'], $cmd, (string) ($olt['enable_password'] ?? ''));
        if (empty($live['ok'])) {
            $err = (string) ($live['error'] ?: "Telnet {$targetHost}:{$telPort} tidak merespons.");
            $this->db->insert('olt_remote_logs', [
                'olt_id' => $oltId,
                'action_type' => 'ONU_REBOOT_FAILED',
                'protocol' => 'telnet',
                'command_text' => $cmd,
                'output_text' => $err,
                'status' => 'error',
                'latency_ms' => 0,
                'actor_name' => (string) ($actor['full_name'] ?? 'Admin'),
                'created_at' => $now,
            ]);
            throw new \RuntimeException("Gagal mengirim perintah Reboot ONT ({$sn}) ke {$olt['name']} ({$targetHost}:{$telPort}): {$err}");
        }

        $this->db->insert('olt_remote_logs', [
            'olt_id' => $oltId,
            'action_type' => 'ONU_REBOOT',
            'protocol' => 'telnet',
            'command_text' => $cmd,
            'output_text' => $live['output'] ?: "Perintah reboot ONT ({$sn}) pada {$ponSlot} selesai dieksekusi pada {$olt['name']}.",
            'status' => 'success',
            'latency_ms' => (int) ($olt['latency_ms'] ?: 15),
            'actor_name' => (string) ($actor['full_name'] ?? 'Admin'),
            'created_at' => $now,
        ]);
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'OLT_ONU_REBOOT', "Reboot ONT {$sn} ({$ponSlot}) via {$olt['name']}", 'olt_device', $oltId);

        return ['olt_name' => $olt['name'], 'customer_name' => $cust['full_name'] ?? $sn, 'command' => $cmd, 'output' => $live['output']];
    }

    /**
     * Edit customer name / ONT serial / ONT model from Remote OLT ONU table
     * and push description update command directly to real OLT Telnet if reachable.
     */
    public function updateOnuCustomer(int $oltId, int $customerId, array $in, array $actor, ?int $popScope = null): array
    {
        $olt = $this->db->queryOne(
            'SELECT o.*, r.vpn_ip AS router_vpn_ip FROM olt_devices o LEFT JOIN routers r ON r.id = o.router_id WHERE o.id = :id',
            [':id' => $oltId]
        );
        if (!$olt) throw new \RuntimeException('Perangkat OLT tidak ditemukan.');
        $cust = $this->db->queryOne('SELECT * FROM customers WHERE id = :id', [':id' => $customerId]);
        if (!$cust) throw new \RuntimeException('Data pelanggan tidak ditemukan.');
        if ($popScope && !empty($cust['pop_id']) && (int) $cust['pop_id'] !== $popScope) {
            throw new \RuntimeException('Akses ditolak: pelanggan milik POP lain.');
        }

        $newName = mb_substr(trim((string) ($in['full_name'] ?? '')), 0, 140);
        if ($newName === '') {
            throw new \RuntimeException('Nama pelanggan wajib diisi.');
        }

        $upd = ['full_name' => $newName];
        if (array_key_exists('ont_serial', $in) && trim((string) $in['ont_serial']) !== '') {
            $upd['ont_serial'] = mb_substr(trim((string) $in['ont_serial']), 0, 80);
        }
        if (array_key_exists('ont_name', $in) && trim((string) $in['ont_name']) !== '') {
            $upd['ont_name'] = mb_substr(trim((string) $in['ont_name']), 0, 120);
        }

        $this->db->update('customers', $upd, 'id = :id', [':id' => $customerId]);

        $safeDesc = preg_replace('/[^A-Za-z0-9._-]/', '_', $newName);
        $slot = trim((string) ($in['pon_slot'] ?? '0/1:1'));
        $brand = strtolower((string) ($olt['brand'] ?? 'global'));
        $cliDesc = match ($brand) {
            'zte' => "configure terminal\ninterface gpon-onu_1/{$slot}\nname {$safeDesc}\ndescription {$safeDesc}\nwrite",
            'cdata' => "enable\nconfig\ninterface gpon 0/0\nont modify {$slot} desc \"{$safeDesc}\"\nsave",
            'vsol', 'hsgq' => "enable\nconfigure terminal\nonu {$slot} description {$safeDesc}\nwrite",
            default => "onu {$slot} desc {$safeDesc}",
        };

        $isNat = ($olt['connection_mode'] ?? '') === 'vpn_mikrotik_nat';
        $targetHost = ($isNat && !empty($olt['router_vpn_ip'])) ? (string) $olt['router_vpn_ip'] : (string) $olt['host'];
        $telPort = $isNat ? (int) ($olt['nat_telnet_port'] ?: 2323) : (int) ($olt['telnet_port'] ?: 23);
        $live = $this->tryLiveTelnetSession($targetHost, $telPort, (string) $olt['username'], (string) $olt['password'], $cliDesc, (string) ($olt['enable_password'] ?? ''));

        $now = date('Y-m-d H:i:s');
        $this->db->insert('olt_remote_logs', [
            'olt_id' => $oltId,
            'action_type' => !empty($live['ok']) ? 'ONU_RENAME_LIVE' : 'ONU_RENAME_DB_ONLY',
            'protocol' => !empty($live['ok']) ? 'telnet' : 'db',
            'command_text' => $cliDesc,
            'output_text' => !empty($live['ok'])
                ? "Nama #{$cust['customer_code']} diperbarui di CRM & didorong ke OLT ({$newName})."
                : "CRM diperbarui ({$newName}), namun Telnet OLT {$targetHost}:{$telPort} tidak terjangkau (" . ($live['error'] ?? 'timeout') . ').',
            'status' => !empty($live['ok']) ? 'success' : 'warning',
            'latency_ms' => (int) ($olt['latency_ms'] ?: 0),
            'actor_name' => (string) ($actor['full_name'] ?? 'Admin'),
            'created_at' => $now,
        ]);
        $this->auth->audit((int) ($actor['id'] ?? 0), (string) ($actor['full_name'] ?? 'Admin'), 'OLT_ONU_CUSTOMER_EDIT', "Edit pelanggan {$cust['customer_code']} -> {$newName} via OLT {$olt['name']}", 'customer', $customerId);

        return [
            'customer_id' => $customerId,
            'customer_code' => (string) $cust['customer_code'],
            'old_name' => (string) $cust['full_name'],
            'full_name' => $newName,
            'ont_serial' => $upd['ont_serial'] ?? (string) ($cust['ont_serial'] ?? ''),
            'ont_name' => $upd['ont_name'] ?? (string) ($cust['ont_name'] ?? ''),
            'olt_synced' => !empty($live['ok']),
            'olt_note' => !empty($live['ok']) ? 'Tersinkron ke OLT' : ('CRM tersimpan; Telnet OLT offline: ' . ($live['error'] ?? 'timeout')),
            'cli_preview' => $cliDesc,
        ];
    }

    public function syncOltOpticalToCustomers(int $oltId, array $actor): array
    {
        $probe = $this->testOltConnection($oltId, $actor);
        if (empty($probe['live_reachable'])) {
            throw new \RuntimeException("OLT tidak merespons di {$probe['target_host']} ({$probe['note']}) — sinkronisasi optik riil dibatalkan.");
        }

        $detail = $this->getOltDetail($oltId);
        $olt = $detail['olt'];
        $onus = $detail['onus'];

        // Query live optical DDM readings from OLT CLI if Telnet is reachable
        $liveRxBySn = [];
        $telReachable = !empty($probe['probes']['telnet']['reachable']);
        if ($telReachable) {
            $brand = strtolower((string) ($olt['brand'] ?? 'global'));
            $ddmCmd = match ($brand) {
                'zte' => 'show pon power attenuation gpon-onu_1/1/1:1',
                'vsol' => 'show onu opm-diag all',
                'hsgq' => 'show optical-power pon 1',
                'cdata' => 'show ont optical-info 0/0/1 1',
                default => 'show onu optical-ddm 0/1/1',
            };
            $isNat = ($olt['connection_mode'] ?? '') === 'vpn_mikrotik_nat';
            $targetHost = $probe['target_host'];
            $telPort = $isNat ? (int) ($olt['nat_telnet_port'] ?: 2323) : (int) ($olt['telnet_port'] ?: 23);
            $cli = $this->tryLiveTelnetSession($targetHost, $telPort, (string) $olt['username'], (string) $olt['password'], $ddmCmd, (string) ($olt['enable_password'] ?? ''));
            if (!empty($cli['ok']) && $cli['output'] !== '') {
                foreach (preg_split('/\r?\n/', $cli['output']) ?: [] as $ln) {
                    if (preg_match('/(-?\d{1,2}\.\d{1,2})\s*(?:dBm)?/i', $ln, $rm)) {
                        $val = (float) $rm[1];
                        if ($val <= -5.0 && $val >= -40.0) {
                            foreach ($onus as $ou) {
                                $sn = strtoupper(trim((string) $ou['ont_serial']));
                                if ($sn !== '' && stripos($ln, $sn) !== false) {
                                    $liveRxBySn[$sn] = round($val, 2);
                                }
                            }
                        }
                    }
                }
            }
        }

        $updated = 0;
        $weakCount = 0;

        foreach ($onus as $onu) {
            $sn = strtoupper(trim((string) $onu['ont_serial']));
            $rx = $liveRxBySn[$sn] ?? $onu['rx_power_dbm'];
            if ($rx <= -27.0) $weakCount++;
            $this->db->update('customers', [
                'rx_power_dbm' => $rx,
                'ont_serial' => $onu['ont_serial'],
            ], 'id = :id', [':id' => (int) $onu['customer_id']]);
            $updated++;
        }

        // Recalculate avg_rx_dbm on linked POP ODPs
        $odps = $this->db->query('SELECT id FROM odp_nodes WHERE pop_id = :pid', [':pid' => (int) ($olt['pop_id'] ?: 1)]);
        foreach ($odps as $odp) {
            $avgRow = $this->db->queryOne(
                "SELECT AVG(rx_power_dbm) AS a FROM customers WHERE odp_id = :oid AND status != 'terminated' AND rx_power_dbm IS NOT NULL",
                [':oid' => (int) $odp['id']]
            );
            if ($avgRow && $avgRow['a'] !== null) {
                $this->db->update('odp_nodes', ['avg_rx_dbm' => round((float) $avgRow['a'], 2)], 'id = :id', [':id' => (int) $odp['id']]);
            }
        }

        $now = date('Y-m-d H:i:s');
        $this->db->update('olt_devices', ['last_check_at' => $now, 'updated_at' => $now], 'id = :id', [':id' => $oltId]);
        $liveParsed = count($liveRxBySn);
        $this->db->insert('olt_remote_logs', [
            'olt_id' => $oltId,
            'action_type' => 'OPTICAL_SYNC',
            'protocol' => $telReachable ? 'telnet/snmp' : 'snmp',
            'command_text' => 'SYNC ONT SN & RX POWER -> CUSTOMERS & ODP',
            'output_text' => "OLT online ({$probe['latency_ms']} ms). Tersinkron {$updated} ONT pelanggan ({$liveParsed} pembacaan DDM live), Redaman lemah: {$weakCount}.",
            'status' => 'success',
            'latency_ms' => (int) ($probe['latency_ms'] ?: 1),
            'actor_name' => (string) ($actor['full_name'] ?? 'Admin'),
            'created_at' => $now,
        ]);

        return ['updated_customers' => $updated, 'live_ddm_parsed' => $liveParsed, 'weak_signals' => $weakCount];
    }

    /**
     * Generate Brand-Accurate & Technology-Aware (EPON vs GPON) ONT/ONU Provisioning CLI Script.
     */
    public function generateProvisionScript(int $oltId, array $opts): array
    {
        $olt = $this->db->queryOne('SELECT * FROM olt_devices WHERE id = :id', [':id' => $oltId]);
        if (!$olt) throw new \RuntimeException('Perangkat OLT tidak ditemukan.');

        $brand = strtolower((string) ($olt['brand'] ?? 'global'));
        $brandLbl = self::BRANDS[$brand]['label'] ?? strtoupper($brand);
        $rawTech = strtoupper(trim((string) ($opts['pon_tech'] ?? $olt['pon_tech'] ?? 'GPON')));
        $tech = in_array($rawTech, ['EPON', 'GPON'], true) ? $rawTech : ($olt['pon_tech'] === 'EPON' ? 'EPON' : 'GPON');

        $pon = max(1, min(64, (int) ($opts['pon_port'] ?? 1)));
        $onuId = max(1, min(128, (int) ($opts['onu_id'] ?? 1)));
        $vlan = max(1, min(4094, (int) ($opts['vlan_id'] ?? 100)));
        $snMac = trim((string) ($opts['sn_or_mac'] ?? ($tech === 'EPON' ? 'a4:be:2b:11:22:33' : 'ZTEG12345678')));
        $mode = ($opts['line_mode'] ?? 'bridge') === 'router_pppoe' ? 'router_pppoe' : 'bridge';
        $custName = preg_replace('/[^A-Za-z0-9._-]/', '_', trim((string) ($opts['customer_name'] ?? 'Pelanggan')));
        $pppoeUser = trim((string) ($opts['pppoe_user'] ?? 'user@isp.id'));
        $pppoePass = trim((string) ($opts['pppoe_pass'] ?? '123456'));
        $downMbps = max(1, (int) ($opts['speed_down_mbps'] ?? 50));
        $upMbps = max(1, (int) ($opts['speed_up_mbps'] ?? 20));
        $onuType = trim((string) ($opts['onu_type'] ?? ($tech === 'EPON' ? 'ALL-EPON' : 'ALL-ONT')));
        $macClean = strtolower((string) preg_replace('/[^0-9a-fA-F]/', '', $snMac));
        $macColon = strlen($macClean) === 12 ? implode(':', str_split($macClean, 2)) : $snMac;
        $macDot = strlen($macClean) === 12 ? implode('.', str_split($macClean, 4)) : $snMac;

        $lines = [
            "# ======================================================================",
            "# EXRADIUS SMART PROVISIONING SCRIPT — {$brandLbl} [{$tech}]",
            "# OLT Target  : {$olt['name']} ({$olt['pon_tech']}) | PON Port 0/{$pon} : ONU #{$onuId}",
            "# Pelanggan   : {$custName} | SN/MAC: {$snMac} | VLAN {$vlan} ({$downMbps}M/{$upMbps}M)",
            "# Mode ONT    : " . ($mode === 'router_pppoe' ? 'Router WAN PPPoE via OMCI/CTC' : 'Bridge Transparent ke Router MikroTik/LAN'),
            "# ======================================================================",
        ];

        if ($tech === 'GPON') {
            if ($brand === 'zte') {
                $lines[] = "configure terminal";
                $lines[] = "interface gpon-olt_1/1/{$pon}";
                $lines[] = "  onu {$onuId} type {$onuType} sn {$snMac}";
                $lines[] = "  exit";
                $lines[] = "interface gpon-onu_1/1/{$pon}:{$onuId}";
                $lines[] = "  name {$custName}";
                $lines[] = "  description {$custName}-VLAN{$vlan}";
                $lines[] = "  tcont 1 name TCONT-INT profile UP-{$upMbps}M";
                $lines[] = "  gemport 1 name GEM-INT tcont 1";
                $lines[] = "  gemport 1 traffic-limit downstream DOWN-{$downMbps}M";
                $lines[] = "  service-port 1 vport 1 user-vlan {$vlan} vlan {$vlan}";
                $lines[] = "  exit";
                $lines[] = "pon-onu-mng gpon-onu_1/1/{$pon}:{$onuId}";
                if ($mode === 'router_pppoe') {
                    $lines[] = "  service PPP-INT gemport 1 vlan {$vlan}";
                    $lines[] = "  wan-ip 1 mode pppoe username {$pppoeUser} password {$pppoePass} vlan-profile VLAN{$vlan} host 1";
                    $lines[] = "  wan 1 ethuni 1 ssid 1 service internet host 1";
                } else {
                    $lines[] = "  service BRIDGE-INT gemport 1 vlan {$vlan}";
                    $lines[] = "  vlan port eth_0/1 mode tag vlan {$vlan}";
                }
                $lines[] = "  exit";
                $lines[] = "write";
            } elseif ($brand === 'cdata') {
                $lines[] = "enable";
                $lines[] = "config";
                $lines[] = "interface gpon 0/0";
                $lines[] = "  ont add {$pon} {$onuId} sn-auth \"{$snMac}\" omci ont-lineprofile-id 1 ont-srvprofile-id 1 desc \"{$custName}\"";
                if ($mode === 'bridge') {
                    $lines[] = "  ont port native-vlan {$pon} {$onuId} eth 1 vlan {$vlan} priority 0";
                }
                $lines[] = "  exit";
                $lines[] = "service-port vlan {$vlan} gpon 0/0 port {$pon} ont {$onuId} gemport 1 multi-service user-vlan {$vlan} tag-action transparent";
                $lines[] = "save";
            } elseif ($brand === 'vsol') {
                $lines[] = "enable";
                $lines[] = "configure terminal";
                $lines[] = "interface gpon 0/{$pon}";
                $lines[] = "  onu add {$onuId} profile {$onuType} sn {$snMac}";
                $lines[] = "  onu {$onuId} description {$custName}";
                $lines[] = "  tcont 1 profile DBA-{$upMbps}M onu {$onuId}";
                $lines[] = "  gemport 1 tcont 1 onu {$onuId}";
                if ($mode === 'router_pppoe') {
                    $lines[] = "  onu {$onuId} wan-conn pppoe vlan {$vlan} username {$pppoeUser} password {$pppoePass}";
                } else {
                    $lines[] = "  onu {$onuId} port-vlan eth 1 mode tag vlan {$vlan}";
                }
                $lines[] = "  exit";
                $lines[] = "write";
            } else {
                // HSGQ / Hisfocus / Global GPON standard OMCI syntax
                $lines[] = "enable";
                $lines[] = "configure terminal";
                $lines[] = "interface gpon 0/{$pon}";
                $lines[] = "  ont add {$onuId} sn-auth {$snMac} desc {$custName}";
                $lines[] = "  ont lineprofile {$onuId} bw-down {$downMbps}M bw-up {$upMbps}M";
                if ($mode === 'router_pppoe') {
                    $lines[] = "  ont wan-pppoe {$onuId} vlan {$vlan} user {$pppoeUser} pass {$pppoePass}";
                } else {
                    $lines[] = "  ont eth 1 vlan {$vlan} mode transparent {$onuId}";
                }
                $lines[] = "  exit";
                $lines[] = "save";
            }
        } else {
            // EPON IEEE 802.3ah MAC / CTC-OAM Provisioning
            if ($brand === 'hioso') {
                $lines[] = "enable";
                $lines[] = "configure terminal";
                $lines[] = "interface epon 0/{$pon}";
                $lines[] = "  onu confirm {$onuId} mac {$macColon} desc {$custName}";
                $lines[] = "  onu {$onuId} sla-profile up-min 1024 up-max " . ($upMbps * 1024) . " down-max " . ($downMbps * 1024);
                $lines[] = "  onu {$onuId} eth 1 vlan mode tag vlan {$vlan}";
                $lines[] = "  exit";
                $lines[] = "save";
            } elseif ($brand === 'vsol' || $brand === 'hsgq' || $brand === 'hisfocus') {
                $lines[] = "enable";
                $lines[] = "configure terminal";
                $lines[] = "interface epon 0/{$pon}";
                $lines[] = "  onu add {$onuId} mac-address {$macColon} desc {$custName}";
                $lines[] = "  onu {$onuId} dba-bandwidth max-up " . ($upMbps * 1024) . " max-down " . ($downMbps * 1024);
                if ($mode === 'router_pppoe') {
                    $lines[] = "  onu {$onuId} ctc-wan pppoe vlan {$vlan} username {$pppoeUser} password {$pppoePass}";
                } else {
                    $lines[] = "  onu {$onuId} ctc eth 1 vlan mode tag vlan {$vlan}";
                }
                $lines[] = "  exit";
                $lines[] = ($brand === 'vsol') ? "write" : "save config";
            } elseif ($brand === 'cdata') {
                $lines[] = "enable";
                $lines[] = "config";
                $lines[] = "interface epon 0/0";
                $lines[] = "  onu add {$pon} {$onuId} mac-auth {$macColon} desc \"{$custName}\"";
                $lines[] = "  onu port native-vlan {$pon} {$onuId} eth 1 vlan {$vlan}";
                $lines[] = "  exit";
                $lines[] = "service-port vlan {$vlan} epon 0/0 port {$pon} onu {$onuId} multi-service user-vlan {$vlan}";
                $lines[] = "save";
            } elseif ($brand === 'zte') {
                $lines[] = "configure terminal";
                $lines[] = "interface epon-olt_1/1/{$pon}";
                $lines[] = "  onu {$onuId} type {$onuType} mac {$macDot}";
                $lines[] = "  exit";
                $lines[] = "interface epon-onu_1/1/{$pon}:{$onuId}";
                $lines[] = "  name {$custName}";
                $lines[] = "  switchport mode trunk vlan {$vlan}";
                $lines[] = "  exit";
                $lines[] = "write";
            } else {
                // Global / BDCOM / OEM EPON Universal
                $lines[] = "enable";
                $lines[] = "configure terminal";
                $lines[] = "interface epon 0/{$pon}";
                $lines[] = "  epon bind-onu mac {$macDot} {$onuId}";
                $lines[] = "  exit";
                $lines[] = "interface epon 0/{$pon}:{$onuId}";
                $lines[] = "  epon onu port 1 ctc vlan mode tag {$vlan}";
                $lines[] = "  epon sla upstream pir " . ($upMbps * 1000) . " cir 1000";
                $lines[] = "  epon sla downstream pir " . ($downMbps * 1000) . " cir 1000";
                $lines[] = "  exit";
                $lines[] = "write all";
            }
        }

        return [
            'olt_id' => $oltId,
            'brand' => $brandLbl,
            'pon_tech' => $tech,
            'script' => implode("\n", $lines),
        ];
    }
}
