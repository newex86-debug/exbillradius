<?php
namespace App\Core;

class Schema
{
    public const SCHEMA_VERSION = '2027_01_02_009_real_profiles_no_sim';
    /** @var array<string, bool> */
    private static array $initializedDbs = [];

    public static function ensureInitialized(Database $db): void
    {
        $cacheKey = $db->cacheKey();
        if (!empty(self::$initializedDbs[$cacheKey])) {
            return;
        }
        try {
            $verRow = $db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'vizbill_schema_version'");
            if ($verRow && ($verRow['setting_value'] ?? '') === self::SCHEMA_VERSION) {
                self::$initializedDbs[$cacheKey] = true;
                return;
            }
        } catch (\Throwable $e) {
            // Fresh DB before tables exist -> continue to full schema initialization
        }

        $isMysql = $db->driver() === 'mysql';
        $pk = $isMysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $dt = $isMysql ? 'DATETIME' : 'TEXT';
        $date = $isMysql ? 'DATE' : 'TEXT';
        $dec = $isMysql ? 'DECIMAL(15,2)' : 'REAL';
        $str = fn(int $len = 191) => $isMysql ? "VARCHAR({$len})" : 'TEXT';
        $txt = 'TEXT';
        $int = 'INTEGER';
        $tiny = $isMysql ? 'TINYINT(1)' : 'INTEGER';
        $engine = $isMysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

        $tables = [
            "CREATE TABLE IF NOT EXISTS settings (
                setting_key {$str(100)} PRIMARY KEY,
                setting_value {$txt},
                setting_group {$str(50)} DEFAULT 'general',
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS users (
                id {$pk},
                username {$str(80)} UNIQUE NOT NULL,
                full_name {$str(120)} NOT NULL,
                email {$str(150)} UNIQUE NOT NULL,
                password_hash {$str(255)} NOT NULL,
                role {$str(30)} NOT NULL DEFAULT 'admin',
                phone {$str(30)},
                avatar_color {$str(20)} DEFAULT '#00d4ff',
                is_active {$tiny} DEFAULT 1,
                last_login {$dt},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS routers (
                id {$pk},
                name {$str(120)} NOT NULL,
                host {$str(100)} NOT NULL,
                api_port {$int} DEFAULT 8728,
                username {$str(80)} NOT NULL,
                password {$str(120)} NOT NULL,
                location {$str(150)},
                mode {$str(30)} DEFAULT 'live',
                isolir_profile {$str(80)} DEFAULT 'ISOLIR-EXPIRED',
                status {$str(30)} DEFAULT 'online',
                cpu_load {$int} DEFAULT 18,
                ram_usage {$int} DEFAULT 42,
                uptime {$str(60)} DEFAULT '48d 14h 22m',
                rx_mbps {$dec} DEFAULT 640.50,
                tx_mbps {$dec} DEFAULT 185.20,
                active_sessions {$int} DEFAULT 0,
                last_sync {$dt},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS odp_nodes (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(120)} NOT NULL,
                olt_name {$str(100)},
                odc_code {$str(60)},
                area {$str(100)},
                address {$txt},
                latitude {$dec},
                longitude {$dec},
                map_x {$dec} DEFAULT 50,
                map_y {$dec} DEFAULT 50,
                total_ports {$int} DEFAULT 8,
                used_ports {$int} DEFAULT 0,
                avg_rx_dbm {$dec} DEFAULT -19.50,
                status {$str(30)} DEFAULT 'healthy',
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS olt_devices (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(140)} NOT NULL,
                brand {$str(40)} NOT NULL DEFAULT 'zte',
                model {$str(120)} DEFAULT '',
                pon_tech {$str(20)} NOT NULL DEFAULT 'GPON',
                pon_ports {$int} NOT NULL DEFAULT 8,
                pop_id {$int},
                router_id {$int},
                area_name {$str(120)} DEFAULT '',
                connection_mode {$str(30)} NOT NULL DEFAULT 'vpn_mikrotik_nat',
                host {$str(120)} NOT NULL,
                local_ip {$str(60)} DEFAULT '',
                web_protocol {$str(10)} DEFAULT 'http',
                web_port {$int} DEFAULT 80,
                telnet_port {$int} DEFAULT 23,
                ssh_port {$int} DEFAULT 22,
                snmp_port {$int} DEFAULT 161,
                api_port {$int} DEFAULT 0,
                nat_web_port {$int} DEFAULT 8880,
                nat_telnet_port {$int} DEFAULT 2323,
                nat_ssh_port {$int} DEFAULT 2222,
                username {$str(80)} DEFAULT 'admin',
                password {$str(120)} DEFAULT '',
                enable_password {$str(120)} DEFAULT '',
                snmp_version {$str(10)} DEFAULT 'v2c',
                snmp_community {$str(80)} DEFAULT 'public',
                status {$str(30)} DEFAULT 'online',
                latency_ms {$int} DEFAULT 14,
                board_temp_c {$dec} DEFAULT 42.5,
                cpu_pct {$int} DEFAULT 24,
                ram_pct {$int} DEFAULT 38,
                uptime_str {$str(80)} DEFAULT '32d 08h 15m',
                last_check_at {$dt},
                notes {$txt},
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS olt_remote_logs (
                id {$pk},
                olt_id {$int} NOT NULL,
                action_type {$str(40)} NOT NULL,
                protocol {$str(20)} DEFAULT 'telnet',
                command_text {$txt},
                output_text {$txt},
                status {$str(20)} DEFAULT 'success',
                latency_ms {$int} DEFAULT 0,
                actor_name {$str(120)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS packages (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(120)} NOT NULL,
                category {$str(30)} NOT NULL DEFAULT 'pppoe',
                speed_down_mbps {$int} NOT NULL,
                speed_up_mbps {$int} NOT NULL,
                burst_limit {$str(60)},
                fup_quota_gb {$int} DEFAULT 0,
                price {$dec} NOT NULL,
                ppn_included {$tiny} DEFAULT 0,
                mikrotik_profile {$str(80)},
                validity_days {$int} DEFAULT 30,
                description {$txt},
                is_active {$tiny} DEFAULT 1,
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS customers (
                id {$pk},
                customer_code {$str(40)} UNIQUE NOT NULL,
                full_name {$str(150)} NOT NULL,
                email {$str(150)},
                phone {$str(30)} NOT NULL,
                identity_no {$str(40)},
                address {$txt},
                area {$str(100)},
                latitude {$dec},
                longitude {$dec},
                service_type {$str(30)} DEFAULT 'pppoe',
                package_id {$int},
                router_id {$int},
                odp_id {$int},
                odp_port {$int},
                pppoe_username {$str(80)},
                pppoe_password {$str(80)},
                static_ip {$str(45)},
                ont_serial {$str(80)},
                mac_address {$str(40)},
                rx_power_dbm {$dec} DEFAULT NULL,
                billing_day {$int} DEFAULT 5,
                invoice_issue_day {$int} NULL,
                monthly_discount {$dec} DEFAULT 0,
                status {$str(30)} DEFAULT 'active',
                is_online {$tiny} DEFAULT 0,
                current_rx_mbps {$dec} DEFAULT 0,
                current_tx_mbps {$dec} DEFAULT 0,
                join_date {$str(20)},
                isolated_at {$dt},
                notes {$txt},
                portal_pin {$str(20)} DEFAULT '123456',
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS invoices (
                id {$pk},
                invoice_no {$str(50)} UNIQUE NOT NULL,
                customer_id {$int} NOT NULL,
                package_id {$int},
                billing_period {$str(20)} NOT NULL,
                issue_date {$str(20)} NOT NULL,
                due_date {$str(20)} NOT NULL,
                subtotal {$dec} NOT NULL DEFAULT 0,
                tax_amount {$dec} NOT NULL DEFAULT 0,
                discount_amount {$dec} NOT NULL DEFAULT 0,
                late_fee {$dec} NOT NULL DEFAULT 0,
                unique_code {$int} NOT NULL DEFAULT 0,
                total_amount {$dec} NOT NULL DEFAULT 0,
                paid_amount {$dec} NOT NULL DEFAULT 0,
                status {$str(30)} NOT NULL DEFAULT 'unpaid',
                payment_method {$str(50)},
                payment_ref {$str(100)},
                paid_at {$dt},
                notes {$txt},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payments (
                id {$pk},
                receipt_no {$str(50)} UNIQUE NOT NULL,
                invoice_id {$int} NOT NULL,
                customer_id {$int} NOT NULL,
                amount {$dec} NOT NULL,
                method {$str(50)} NOT NULL,
                channel {$str(60)},
                reference_no {$str(100)},
                received_by {$str(100)},
                notes {$txt},
                paid_at {$dt} NOT NULL,
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS expenses (
                id {$pk},
                expense_no {$str(40)} UNIQUE NOT NULL,
                category {$str(60)} NOT NULL,
                title {$str(150)} NOT NULL,
                amount {$dec} NOT NULL,
                expense_date {$str(20)} NOT NULL,
                vendor {$str(120)},
                payment_method {$str(40)} DEFAULT 'transfer',
                cash_account_id {$int} NULL,
                notes {$txt},
                created_by {$str(100)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payroll_categories (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(160)} NOT NULL,
                adj_type {$str(20)} NOT NULL DEFAULT 'incentive',
                calc_mode {$str(20)} NOT NULL DEFAULT 'manual',
                default_amount {$dec} NOT NULL DEFAULT 0,
                description {$txt},
                is_active {$tiny} NOT NULL DEFAULT 1,
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payroll_disbursement_logs (
                id {$pk},
                batch_ref {$str(80)} NOT NULL,
                provider {$str(30)} NOT NULL DEFAULT 'manual',
                target_type {$str(30)} NOT NULL DEFAULT 'payroll',
                target_id {$int} NOT NULL DEFAULT 0,
                employee_id {$int} NOT NULL,
                bank_name {$str(60)},
                bank_account {$str(80)},
                bank_holder {$str(140)},
                amount {$dec} NOT NULL DEFAULT 0,
                admin_fee {$dec} NOT NULL DEFAULT 0,
                status {$str(30)} NOT NULL DEFAULT 'success',
                external_id {$str(120)} DEFAULT '',
                response_note {$txt},
                expense_id {$int},
                actor_name {$str(120)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS vouchers (
                id {$pk},
                batch_code {$str(40)} NOT NULL,
                code {$str(40)} UNIQUE NOT NULL,
                password {$str(40)} NOT NULL,
                package_id {$int},
                router_id {$int},
                profile_name {$str(80)},
                price {$dec} NOT NULL DEFAULT 0,
                validity_hours {$int} DEFAULT 24,
                status {$str(30)} DEFAULT 'unused',
                used_by_mac {$str(40)},
                used_at {$dt},
                expires_at {$dt},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS tickets (
                id {$pk},
                ticket_no {$str(40)} UNIQUE NOT NULL,
                customer_id {$int} NOT NULL,
                category {$str(60)} NOT NULL,
                subject {$str(180)} NOT NULL,
                description {$txt},
                priority {$str(20)} DEFAULT 'normal',
                status {$str(30)} DEFAULT 'open',
                assigned_to {$str(100)},
                sla_deadline {$dt},
                resolution_notes {$txt},
                resolved_at {$dt},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS wa_templates (
                id {$pk},
                code {$str(50)} UNIQUE NOT NULL,
                name {$str(120)} NOT NULL,
                body {$txt} NOT NULL,
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS wa_logs (
                id {$pk},
                customer_id {$int},
                recipient_name {$str(120)},
                phone {$str(30)} NOT NULL,
                template_code {$str(50)},
                message {$txt} NOT NULL,
                status {$str(30)} DEFAULT 'sent',
                provider_response {$txt},
                sent_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS audit_logs (
                id {$pk},
                user_id {$int},
                actor_name {$str(120)},
                action {$str(80)} NOT NULL,
                entity_type {$str(50)},
                entity_id {$int},
                details {$txt},
                ip_address {$str(45)},
                created_at {$dt}
            ){$engine}",

            // ================= FREERADIUS 3.x STANDARD SQL TABLES =================
            "CREATE TABLE IF NOT EXISTS nas (
                id {$pk},
                nasname {$str(128)} NOT NULL,
                shortname {$str(64)},
                type {$str(30)} DEFAULT 'mikrotik',
                ports {$int} DEFAULT 1812,
                secret {$str(64)} NOT NULL DEFAULT 'NexaRadiusSecret2026',
                server {$str(64)},
                community {$str(50)},
                description {$str(200)} DEFAULT 'RADIUS Client',
                coa_port {$int} DEFAULT 3799,
                router_id {$int},
                mode {$str(20)} DEFAULT 'live',
                status {$str(20)} DEFAULT 'online',
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS radcheck (
                id {$pk},
                username {$str(64)} NOT NULL DEFAULT '',
                attribute {$str(64)} NOT NULL DEFAULT '',
                op {$str(2)} NOT NULL DEFAULT ':=',
                value {$str(253)} NOT NULL DEFAULT ''
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS radreply (
                id {$pk},
                username {$str(64)} NOT NULL DEFAULT '',
                attribute {$str(64)} NOT NULL DEFAULT '',
                op {$str(2)} NOT NULL DEFAULT '=',
                value {$str(253)} NOT NULL DEFAULT ''
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS radgroupcheck (
                id {$pk},
                groupname {$str(64)} NOT NULL DEFAULT '',
                attribute {$str(64)} NOT NULL DEFAULT '',
                op {$str(2)} NOT NULL DEFAULT ':=',
                value {$str(253)} NOT NULL DEFAULT ''
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS radgroupreply (
                id {$pk},
                groupname {$str(64)} NOT NULL DEFAULT '',
                attribute {$str(64)} NOT NULL DEFAULT '',
                op {$str(2)} NOT NULL DEFAULT '=',
                value {$str(253)} NOT NULL DEFAULT ''
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS radusergroup (
                id {$pk},
                username {$str(64)} NOT NULL DEFAULT '',
                groupname {$str(64)} NOT NULL DEFAULT '',
                priority {$int} NOT NULL DEFAULT 1
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS radacct (
                radacctid {$pk},
                acctsessionid {$str(64)} NOT NULL DEFAULT '',
                acctuniqueid {$str(32)} NOT NULL DEFAULT '',
                username {$str(64)} NOT NULL DEFAULT '',
                realm {$str(64)} DEFAULT '',
                nasipaddress {$str(45)} NOT NULL DEFAULT '',
                nasportid {$str(32)} DEFAULT NULL,
                nasporttype {$str(32)} DEFAULT 'Ethernet',
                acctstarttime {$dt},
                acctupdatetime {$dt},
                acctstoptime {$dt},
                acctsessiontime {$int} DEFAULT 0,
                acctauthentic {$str(32)} DEFAULT 'RADIUS',
                acctinputoctets BIGINT DEFAULT 0,
                acctoutputoctets BIGINT DEFAULT 0,
                calledstationid {$str(50)} DEFAULT '',
                callingstationid {$str(50)} DEFAULT '',
                acctterminatecause {$str(32)} DEFAULT '',
                servicetype {$str(32)} DEFAULT 'Framed-User',
                framedprotocol {$str(32)} DEFAULT 'PPP',
                framedipaddress {$str(45)} DEFAULT ''
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS radpostauth (
                id {$pk},
                username {$str(64)} NOT NULL DEFAULT '',
                pass {$str(64)} NOT NULL DEFAULT '',
                reply {$str(32)} NOT NULL DEFAULT 'Access-Accept',
                nasipaddress {$str(45)} DEFAULT '',
                reject_reason {$str(150)} DEFAULT '',
                authdate {$dt}
            ){$engine}",

            // ================= PAYMENT GATEWAY TABLES =================
            "CREATE TABLE IF NOT EXISTS payment_gateway_channels (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(100)} NOT NULL,
                channel_group {$str(40)} NOT NULL DEFAULT 'Virtual Account',
                fee_flat {$dec} DEFAULT 0,
                fee_percent {$dec} DEFAULT 0,
                fee_bearer {$str(20)} DEFAULT 'customer',
                is_active {$tiny} DEFAULT 1,
                sort_order {$int} DEFAULT 10
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payment_gateway_transactions (
                id {$pk},
                reference {$str(80)} UNIQUE NOT NULL,
                merchant_ref {$str(80)} NOT NULL,
                invoice_id {$int} NOT NULL,
                customer_id {$int} NOT NULL,
                provider {$str(30)} NOT NULL DEFAULT 'tripay',
                channel_code {$str(40)} NOT NULL,
                channel_name {$str(100)} NOT NULL,
                amount {$dec} NOT NULL,
                fee_amount {$dec} NOT NULL DEFAULT 0,
                total_pay {$dec} NOT NULL,
                pay_code {$str(120)},
                qr_string {$txt},
                checkout_url {$str(255)},
                status {$str(30)} NOT NULL DEFAULT 'PENDING',
                expired_at {$dt},
                paid_at {$dt},
                callback_payload {$txt},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payment_webhook_logs (
                id {$pk},
                provider {$str(30)} NOT NULL,
                reference {$str(80)},
                event {$str(60)},
                signature_valid {$tiny} DEFAULT 1,
                http_status {$int} DEFAULT 200,
                payload {$txt},
                response {$txt},
                received_at {$dt}
            ){$engine}",

            // ================= MULTI-POP / MULTI-CABANG TABLE =================
            "CREATE TABLE IF NOT EXISTS pops (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(140)} NOT NULL,
                city {$str(80)} NOT NULL,
                address {$txt},
                pic_name {$str(120)},
                pic_phone {$str(30)},
                uplink_provider {$str(150)},
                backbone_gbps {$int} DEFAULT 10,
                status {$str(20)} DEFAULT 'online',
                notes {$txt},
                created_at {$dt}
            ){$engine}",

            // ================= SMART BILLING CYCLE TABLES =================
            "CREATE TABLE IF NOT EXISTS billing_cycle_runs (
                id {$pk},
                run_code {$str(40)} UNIQUE NOT NULL,
                trigger_mode {$str(30)} NOT NULL DEFAULT 'manual',
                is_dry_run {$tiny} DEFAULT 0,
                period {$str(20)} NOT NULL,
                pop_id {$int},
                invoices_generated {$int} DEFAULT 0,
                auto_paid_deposit {$int} DEFAULT 0,
                reminders_sent {$int} DEFAULT 0,
                late_fees_applied {$int} DEFAULT 0,
                customers_isolated {$int} DEFAULT 0,
                skipped_promise_vip {$int} DEFAULT 0,
                customers_suspended {$int} DEFAULT 0,
                actor_name {$str(120)},
                details_json {$txt},
                executed_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS customer_deposit_logs (
                id {$pk},
                customer_id {$int} NOT NULL,
                tx_type {$str(20)} NOT NULL,
                amount {$dec} NOT NULL,
                balance_after {$dec} NOT NULL,
                reference {$str(80)},
                notes {$txt},
                actor_name {$str(120)},
                created_at {$dt}
            ){$engine}",

            // ================= HR, KARYAWAN & SMART PAYROLL TABLES =================
            "CREATE TABLE IF NOT EXISTS job_positions (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(120)} NOT NULL,
                department {$str(80)} NOT NULL,
                level_grade {$str(40)} NOT NULL DEFAULT 'Staff',
                hierarchy_rank {$int} DEFAULT 4,
                default_base_salary {$dec} NOT NULL DEFAULT 5000000,
                default_position_allowance {$dec} DEFAULT 0,
                default_transport_allowance {$dec} DEFAULT 500000,
                default_meal_allowance {$dec} DEFAULT 500000,
                sla_ticket_bonus {$dec} DEFAULT 0,
                psb_install_bonus {$dec} DEFAULT 0,
                overtime_hourly_rate {$dec} DEFAULT 35000,
                pop_uptime_bonus {$dec} DEFAULT 0,
                default_app_role {$str(30)} DEFAULT 'technician',
                kpi_target {$str(200)},
                description {$txt},
                is_active {$tiny} DEFAULT 1,
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS employees (
                id {$pk},
                employee_code {$str(40)} UNIQUE NOT NULL,
                full_name {$str(140)} NOT NULL,
                nik_ktp {$str(40)},
                npwp {$str(40)},
                email {$str(150)},
                phone {$str(30)},
                department {$str(80)} NOT NULL,
                position {$str(100)} NOT NULL,
                employment_type {$str(30)} DEFAULT 'Tetap',
                pop_id {$int},
                bank_name {$str(50)} DEFAULT 'BCA',
                bank_account {$str(60)},
                bank_holder {$str(120)},
                base_salary {$dec} NOT NULL DEFAULT 0,
                position_allowance {$dec} DEFAULT 0,
                transport_allowance {$dec} DEFAULT 0,
                meal_allowance {$dec} DEFAULT 0,
                bpjs_kesehatan_pct {$dec} DEFAULT 1.00,
                bpjs_tk_pct {$dec} DEFAULT 2.00,
                ptkp_status {$str(15)} DEFAULT 'TK/0',
                join_date {$str(20)},
                status {$str(20)} DEFAULT 'active',
                notes {$txt},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payroll_adjustments (
                id {$pk},
                employee_id {$int} NOT NULL,
                period {$str(20)} NOT NULL,
                adj_type {$str(20)} NOT NULL,
                category {$str(80)} NOT NULL,
                title {$str(160)} NOT NULL,
                amount {$dec} NOT NULL,
                notes {$txt},
                created_by {$str(100)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payroll_categories (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(160)} NOT NULL,
                adj_type {$str(20)} NOT NULL DEFAULT 'incentive',
                calc_mode {$str(20)} NOT NULL DEFAULT 'manual',
                default_amount {$dec} NOT NULL DEFAULT 0,
                description {$txt},
                is_active {$tiny} NOT NULL DEFAULT 1,
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payroll_disbursement_logs (
                id {$pk},
                batch_ref {$str(80)} NOT NULL,
                provider {$str(30)} NOT NULL DEFAULT 'manual',
                target_type {$str(30)} NOT NULL DEFAULT 'payroll',
                target_id {$int} NOT NULL DEFAULT 0,
                employee_id {$int} NOT NULL,
                bank_name {$str(60)},
                bank_account {$str(80)},
                bank_holder {$str(140)},
                amount {$dec} NOT NULL DEFAULT 0,
                admin_fee {$dec} NOT NULL DEFAULT 0,
                status {$str(30)} NOT NULL DEFAULT 'success',
                external_id {$str(120)} DEFAULT '',
                response_note {$txt},
                expense_id {$int},
                actor_name {$str(120)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payroll_auto_rules (
                id {$pk},
                rule_code {$str(40)} UNIQUE NOT NULL,
                name {$str(160)} NOT NULL,
                adj_type {$str(20)} NOT NULL,
                category {$str(80)} NOT NULL,
                trigger_mode {$str(40)} NOT NULL DEFAULT 'fixed_monthly',
                calc_type {$str(30)} NOT NULL DEFAULT 'fixed',
                amount_or_rate {$dec} NOT NULL DEFAULT 0,
                threshold_min {$dec} NOT NULL DEFAULT 0,
                target_scope {$str(25)} NOT NULL DEFAULT 'all',
                target_department {$str(80)},
                target_position_id {$int},
                target_employee_id {$int},
                pop_id {$int},
                remaining_cycles {$int},
                is_active {$tiny} NOT NULL DEFAULT 1,
                notes {$txt},
                created_by {$str(100)},
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payrolls (
                id {$pk},
                slip_no {$str(50)} UNIQUE NOT NULL,
                employee_id {$int} NOT NULL,
                pop_id {$int},
                period {$str(20)} NOT NULL,
                working_days {$int} DEFAULT 22,
                present_days {$int} DEFAULT 22,
                overtime_hours {$dec} DEFAULT 0,
                base_salary {$dec} NOT NULL DEFAULT 0,
                allowances_total {$dec} NOT NULL DEFAULT 0,
                smart_isp_incentive {$dec} NOT NULL DEFAULT 0,
                manual_incentives_total {$dec} NOT NULL DEFAULT 0,
                gross_salary {$dec} NOT NULL DEFAULT 0,
                bpjs_deduction {$dec} NOT NULL DEFAULT 0,
                pph21_deduction {$dec} NOT NULL DEFAULT 0,
                manual_deductions_total {$dec} NOT NULL DEFAULT 0,
                total_deductions {$dec} NOT NULL DEFAULT 0,
                net_salary {$dec} NOT NULL DEFAULT 0,
                status {$str(20)} NOT NULL DEFAULT 'draft',
                paid_at {$dt},
                expense_id {$int},
                breakdown_json {$txt},
                notes {$txt},
                created_by {$str(100)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payroll_categories (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(160)} NOT NULL,
                adj_type {$str(20)} NOT NULL DEFAULT 'incentive',
                calc_mode {$str(20)} NOT NULL DEFAULT 'manual',
                default_amount {$dec} NOT NULL DEFAULT 0,
                description {$txt},
                is_active {$tiny} NOT NULL DEFAULT 1,
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS payroll_disbursement_logs (
                id {$pk},
                batch_ref {$str(80)} NOT NULL,
                provider {$str(30)} NOT NULL DEFAULT 'manual',
                target_type {$str(30)} NOT NULL DEFAULT 'payroll',
                target_id {$int} NOT NULL DEFAULT 0,
                employee_id {$int} NOT NULL,
                bank_name {$str(60)},
                bank_account {$str(80)},
                bank_holder {$str(140)},
                amount {$dec} NOT NULL DEFAULT 0,
                admin_fee {$dec} NOT NULL DEFAULT 0,
                status {$str(30)} NOT NULL DEFAULT 'success',
                external_id {$str(120)} DEFAULT '',
                response_note {$txt},
                expense_id {$int},
                actor_name {$str(120)},
                created_at {$dt}
            ){$engine}",

            // ================= PAYMENT PROMISES (SURAT JANJI BAYAR) =================
            "CREATE TABLE IF NOT EXISTS payment_promises (
                id {$pk},
                letter_no {$str(50)} UNIQUE NOT NULL,
                invoice_id {$int} NOT NULL,
                customer_id {$int} NOT NULL,
                promised_date {$str(20)} NOT NULL,
                promised_amount {$dec} NOT NULL DEFAULT 0,
                reason {$txt},
                auto_unisolir {$tiny} DEFAULT 1,
                status {$str(20)} NOT NULL DEFAULT 'active',
                created_by {$str(120)},
                fulfilled_at {$dt},
                created_at {$dt}
            ){$engine}",

            // ================= RESELLER VOUCHER & LOKET BILLER =================
            "CREATE TABLE IF NOT EXISTS resellers (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(140)} NOT NULL,
                owner_name {$str(120)} NOT NULL,
                phone {$str(40)} NOT NULL,
                email {$str(120)},
                address {$txt},
                area {$str(100)},
                pop_id {$int},
                agent_type {$str(20)} NOT NULL DEFAULT 'both',
                tier {$str(20)} NOT NULL DEFAULT 'silver',
                parent_reseller_id {$int},
                is_master_biller {$tiny} NOT NULL DEFAULT 0,
                status {$str(20)} NOT NULL DEFAULT 'active',
                balance {$dec} NOT NULL DEFAULT 0,
                credit_limit {$dec} NOT NULL DEFAULT 0,
                commission_balance {$dec} NOT NULL DEFAULT 0,
                voucher_discount_pct {$dec} NOT NULL DEFAULT 15,
                biller_fee_type {$str(20)} NOT NULL DEFAULT 'flat',
                biller_fee_value {$dec} NOT NULL DEFAULT 2500,
                biller_admin_charge {$dec} NOT NULL DEFAULT 2500,
                pin_hash {$str(255)} NOT NULL,
                bank_info {$str(200)},
                notes {$txt},
                last_tx_at {$dt},
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS reseller_transactions (
                id {$pk},
                tx_no {$str(50)} UNIQUE NOT NULL,
                reseller_id {$int} NOT NULL,
                pop_id {$int},
                tx_type {$str(30)} NOT NULL,
                direction {$str(15)} NOT NULL,
                gross_amount {$dec} NOT NULL DEFAULT 0,
                commission_amount {$dec} NOT NULL DEFAULT 0,
                net_amount {$dec} NOT NULL DEFAULT 0,
                balance_before {$dec} NOT NULL DEFAULT 0,
                balance_after {$dec} NOT NULL DEFAULT 0,
                reference_type {$str(30)},
                reference_id {$int},
                reference_code {$str(80)},
                customer_name {$str(140)},
                payment_method {$str(60)},
                status {$str(20)} NOT NULL DEFAULT 'completed',
                notes {$txt},
                created_by {$str(120)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS reseller_topup_requests (
                id {$pk},
                request_no {$str(50)} UNIQUE NOT NULL,
                reseller_id {$int} NOT NULL,
                amount {$dec} NOT NULL DEFAULT 0,
                bank_channel {$str(120)},
                sender_name {$str(120)},
                transfer_note {$txt},
                proof_url {$str(255)},
                reject_reason {$txt},
                status {$str(20)} NOT NULL DEFAULT 'pending',
                reviewed_by {$str(120)},
                reviewed_at {$dt},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS reseller_bills (
                id {$pk},
                bill_no {$str(50)} UNIQUE NOT NULL,
                reseller_id {$int},
                reseller_name {$str(140)} NOT NULL,
                reseller_phone {$str(40)},
                collector_name {$str(120)},
                area {$str(100)},
                pop_id {$int} DEFAULT 1,
                bill_type {$str(30)} NOT NULL DEFAULT 'kasbon',
                batch_code {$str(60)},
                voucher_count {$int} NOT NULL DEFAULT 0,
                package_name {$str(140)},
                total_amount {$dec} NOT NULL DEFAULT 0,
                paid_amount {$dec} NOT NULL DEFAULT 0,
                due_date {$date} NOT NULL,
                order_date {$date} NOT NULL,
                promised_date {$date},
                promise_note {$txt},
                status {$str(20)} NOT NULL DEFAULT 'unpaid',
                paid_at {$dt},
                notes {$txt},
                created_by {$str(120)},
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS reseller_bill_payments (
                id {$pk},
                payment_no {$str(50)} UNIQUE NOT NULL,
                bill_id {$int} NOT NULL,
                reseller_id {$int},
                pop_id {$int} DEFAULT 1,
                amount {$dec} NOT NULL DEFAULT 0,
                payment_method {$str(50)} NOT NULL DEFAULT 'Tunai',
                collector_name {$str(120)},
                notes {$txt},
                paid_at {$dt} NOT NULL,
                validation_status {$str(20)} NOT NULL DEFAULT 'validated',
                validated_by {$str(120)},
                validated_at {$dt},
                cancelled_by {$str(120)},
                cancelled_at {$dt},
                cancel_reason {$txt},
                created_by {$str(120)},
                created_at {$dt} NOT NULL
            ){$engine}",

            // ================= BOOKING, INSTALASI & AKTIVASI (PSB PIPELINE) =================
            "CREATE TABLE IF NOT EXISTS installation_bookings (
                id {$pk},
                booking_code {$str(40)} UNIQUE NOT NULL,
                tracking_token {$str(30)} UNIQUE NOT NULL,
                full_name {$str(150)} NOT NULL,
                phone {$str(30)} NOT NULL,
                email {$str(150)},
                identity_no {$str(40)},
                address {$txt},
                area {$str(100)},
                latitude {$dec},
                longitude {$dec},
                pop_id {$int} DEFAULT 1,
                service_type {$str(30)} NOT NULL DEFAULT 'pppoe',
                package_id {$int} NOT NULL,
                installation_fee_mode {$str(30)} DEFAULT 'normal',
                installation_fee_enabled {$tiny} DEFAULT 1,
                installation_fee {$dec} DEFAULT 0,
                booking_fee_enabled {$tiny} DEFAULT 0,
                booking_fee {$dec} DEFAULT 0,
                booking_fee_employee_id {$int} NULL,
                booking_fee_payout_mode {$str(20)} DEFAULT 'payroll',
                booking_fee_payout_status {$str(25)} DEFAULT 'none',
                booking_fee_expense_id {$int} NULL,
                booking_fee_payout_method {$str(40)} NULL,
                tech_install_fee_enabled {$tiny} DEFAULT 0,
                tech_install_fee {$dec} DEFAULT 0,
                tech_install_fee_employee_id {$int} NULL,
                tech_install_fee_payout_mode {$str(20)} DEFAULT 'payroll',
                tech_install_fee_payout_status {$str(25)} DEFAULT 'none',
                tech_install_fee_expense_id {$int} NULL,
                tech_install_fee_payout_method {$str(40)} NULL,
                fee_payout_at {$dt} NULL,
                monthly_discount {$dec} DEFAULT 0,
                billing_cycle_type {$str(30)} DEFAULT 'inherit',
                payment_mode {$str(20)} DEFAULT 'inherit',
                due_mode {$str(25)} DEFAULT 'inherit',
                due_days_after {$int} NULL,
                billing_day {$int} NULL,
                invoice_issue_day {$int} NULL,
                isolir_time {$str(10)} NULL,
                prorata_mode {$str(40)} DEFAULT 'inherit',
                default_payment_method {$str(40)} DEFAULT 'inherit',
                is_free {$tiny} DEFAULT 0,
                free_category {$str(60)} DEFAULT '',
                free_reason {$str(255)} DEFAULT '',
                source_channel {$str(30)} DEFAULT 'admin',
                reseller_id {$int},
                sales_employee_id {$int},
                preferred_date {$str(20)},
                preferred_slot {$str(30)} DEFAULT 'pagi',
                scheduled_date {$str(20)},
                scheduled_slot {$str(30)} DEFAULT 'pagi',
                technician_id {$int},
                technician_name {$str(120)},
                router_id {$int},
                odp_id {$int},
                odp_port {$int} DEFAULT 0,
                odp_port_reserved {$tiny} DEFAULT 0,
                distance_meter {$int} DEFAULT 0,
                cable_used_meter {$int} DEFAULT 0,
                ont_serial {$str(80)},
                mac_address {$str(40)},
                rx_power_dbm {$dec} DEFAULT NULL,
                static_ip {$str(45)},
                pppoe_username {$str(80)},
                pppoe_password {$str(80)},
                activation_payment_policy {$str(30)} DEFAULT 'post_install',
                first_invoice_id {$int},
                customer_id {$int},
                status {$str(40)} NOT NULL DEFAULT 'booked',
                survey_result {$str(30)} DEFAULT 'pending',
                survey_notes {$txt},
                checklist_json {$txt},
                notes {$txt},
                sla_deadline {$dt},
                surveyed_at {$dt},
                install_started_at {$dt},
                installed_at {$dt},
                activated_at {$dt},
                cancelled_at {$dt},
                cancel_reason {$str(255)},
                created_by {$str(120)},
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS installation_logs (
                id {$pk},
                booking_id {$int} NOT NULL,
                from_status {$str(40)},
                to_status {$str(40)} NOT NULL,
                action_title {$str(150)} NOT NULL,
                notes {$txt},
                actor_name {$str(120)},
                created_at {$dt}
            ){$engine}",

            // ================= MASTER DATA REFERENSI (WILAYAH & ONT/CPE) =================
            "CREATE TABLE IF NOT EXISTS areas (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(120)} NOT NULL,
                village {$str(120)},
                district {$str(120)},
                pop_id {$int},
                notes {$txt},
                is_active {$tiny} NOT NULL DEFAULT 1,
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS ont_models (
                id {$pk},
                vendor {$str(60)} NOT NULL,
                model_name {$str(120)} UNIQUE NOT NULL,
                category {$str(60)} DEFAULT 'ONT GPON',
                sn_prefix {$str(30)},
                is_active {$tiny} NOT NULL DEFAULT 1,
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS ont_stock_units (
                id {$pk},
                ont_serial {$str(80)} UNIQUE NOT NULL,
                ont_name {$str(120)} DEFAULT '',
                mac_address {$str(40)} DEFAULT '',
                vendor {$str(60)} DEFAULT '',
                condition_grade {$str(30)} NOT NULL DEFAULT 'good',
                status {$str(30)} NOT NULL DEFAULT 'ready',
                source_customer_id {$int},
                source_customer_name {$str(140)} DEFAULT '',
                source_ticket_id {$int},
                deployed_customer_id {$int},
                deployed_customer_name {$str(140)} DEFAULT '',
                pop_id {$int} DEFAULT 1,
                notes {$txt},
                recovered_at {$dt},
                deployed_at {$dt},
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS background_jobs (
                id {$pk},
                queue_name {$str(40)} NOT NULL DEFAULT 'default',
                job_type {$str(80)} NOT NULL,
                payload_json {$txt} NOT NULL,
                status {$str(20)} NOT NULL DEFAULT 'pending',
                attempts {$int} NOT NULL DEFAULT 0,
                max_attempts {$int} NOT NULL DEFAULT 3,
                available_at {$dt} NOT NULL,
                reserved_at {$dt},
                completed_at {$dt},
                last_error {$txt},
                created_at {$dt} NOT NULL
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS cash_accounts (
                id {$pk},
                code {$str(40)} UNIQUE NOT NULL,
                name {$str(120)} NOT NULL,
                account_type {$str(25)} NOT NULL DEFAULT 'cash',
                bank_name {$str(100)},
                account_number {$str(60)},
                opening_balance {$dec} NOT NULL DEFAULT 0,
                pop_id {$int},
                is_active {$tiny} NOT NULL DEFAULT 1,
                is_default {$tiny} NOT NULL DEFAULT 0,
                notes {$txt},
                created_at {$dt},
                updated_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS cashbook_entries (
                id {$pk},
                entry_no {$str(50)} UNIQUE NOT NULL,
                entry_type {$str(20)} NOT NULL,
                account_id {$int} NOT NULL,
                to_account_id {$int},
                category {$str(100)} NOT NULL,
                title {$str(180)} NOT NULL,
                amount {$dec} NOT NULL DEFAULT 0,
                entry_date {$date} NOT NULL,
                payment_method {$str(60)} DEFAULT 'Kas Tunai',
                reference_no {$str(100)},
                pop_id {$int} DEFAULT 1,
                notes {$txt},
                status {$str(20)} NOT NULL DEFAULT 'posted',
                created_by {$str(120)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS ont_remote_sessions (
                id {$pk},
                customer_id {$int},
                router_id {$int},
                target_ip {$str(64)} NOT NULL,
                target_port {$int} NOT NULL DEFAULT 80,
                scheme {$str(10)} NOT NULL DEFAULT 'http',
                ont_vendor {$str(60)},
                ont_model {$str(120)},
                access_mode {$str(30)} NOT NULL DEFAULT 'probe',
                reachable {$tiny} NOT NULL DEFAULT 0,
                latency_ms {$dec} NOT NULL DEFAULT 0,
                http_status {$int} NOT NULL DEFAULT 0,
                detected_title {$str(200)},
                tunnel_router_id {$int},
                tunnel_public_port {$int},
                tunnel_status {$str(20)} NOT NULL DEFAULT 'none',
                tunnel_rule_comment {$str(120)},
                notes {$txt},
                actor_id {$int},
                actor_name {$str(120)},
                created_at {$dt} NOT NULL,
                closed_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS isp_tax_entries (
                id {$pk},
                period {$str(20)} NOT NULL,
                tx_date {$date} NOT NULL,
                entry_type {$str(30)} NOT NULL,
                doc_no {$str(80)} DEFAULT '',
                vendor_name {$str(160)} DEFAULT '',
                vendor_npwp {$str(40)} DEFAULT '',
                dpp_amount {$dec} NOT NULL DEFAULT 0,
                tax_amount {$dec} NOT NULL DEFAULT 0,
                pop_id {$int} DEFAULT 1,
                cashbook_entry_id {$int},
                notes {$txt},
                created_by {$str(120)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS migration_logs (
                id {$pk},
                batch_no {$str(60)} UNIQUE NOT NULL,
                source_system {$str(60)} NOT NULL,
                source_format {$str(30)} NOT NULL,
                entity_type {$str(30)} NOT NULL,
                total_rows {$int} NOT NULL DEFAULT 0,
                inserted_count {$int} NOT NULL DEFAULT 0,
                updated_count {$int} NOT NULL DEFAULT 0,
                skipped_count {$int} NOT NULL DEFAULT 0,
                error_count {$int} NOT NULL DEFAULT 0,
                created_ids_json {$txt},
                created_pkg_ids_json {$txt},
                status {$str(30)} NOT NULL DEFAULT 'completed',
                notes {$txt},
                pop_id {$int} DEFAULT 1,
                created_by {$str(120)},
                created_at {$dt}
            ){$engine}",

            "CREATE TABLE IF NOT EXISTS schema_migrations (
                id {$pk},
                version {$str(80)} UNIQUE NOT NULL,
                description {$str(200)} NOT NULL,
                applied_at {$dt} NOT NULL
            ){$engine}",
        ];

        foreach ($tables as $sql) {
            $db->pdo()->exec($sql);
        }

        // Safely add pop_id columns to existing tables (MySQL & SQLite compatible)
        foreach (['routers', 'odp_nodes', 'customers', 'expenses', 'users', 'nas'] as $tbl) {
            self::ensureColumnExists($db, $tbl, 'pop_id', 'INTEGER NULL');
        }
        self::ensureColumnExists($db, 'odp_nodes', 'vlan_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'odp_nodes', 'olt_pon_port', $isMysql ? "VARCHAR(60) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'odp_nodes', 'splitter_ratio', $isMysql ? "VARCHAR(20) DEFAULT '1:8'" : "TEXT DEFAULT '1:8'");
        self::ensureColumnExists($db, 'odp_nodes', 'area_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'odp_nodes', 'notes', $isMysql ? 'TEXT' : 'TEXT');

        // Safely add Smart Billing Cycle & PSB (Biaya Pasang Baru) columns
        self::ensureColumnExists($db, 'packages', 'installation_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 250000' : 'REAL DEFAULT 250000');
        self::ensureColumnExists($db, 'packages', 'free_installation', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'burst_threshold', $isMysql ? "VARCHAR(60) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'packages', 'burst_time', $isMysql ? "VARCHAR(30) DEFAULT '16/16'" : "TEXT DEFAULT '16/16'");
        self::ensureColumnExists($db, 'packages', 'priority', 'INTEGER DEFAULT 8');
        self::ensureColumnExists($db, 'packages', 'fup_speed_down_mbps', 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'fup_speed_up_mbps', 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'ip_pool', $isMysql ? "VARCHAR(80) DEFAULT 'POOL-PPPOE'" : "TEXT DEFAULT 'POOL-PPPOE'");
        self::ensureColumnExists($db, 'packages', 'shared_users', 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'packages', 'validity_unit', $isMysql ? "VARCHAR(15) DEFAULT 'days'" : "TEXT DEFAULT 'days'");
        self::ensureColumnExists($db, 'packages', 'sla_percent', $isMysql ? 'DECIMAL(5,2) DEFAULT 99.00' : 'REAL DEFAULT 99.0');
        self::ensureColumnExists($db, 'packages', 'ratio_label', $isMysql ? "VARCHAR(25) DEFAULT 'Up to'" : "TEXT DEFAULT 'Up to'");
        self::ensureColumnExists($db, 'packages', 'promo_badge', $isMysql ? "VARCHAR(60) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'packages', 'is_free_customer_profile', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'is_unlimited_free', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'reseller_margin', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'session_duration', $isMysql ? "VARCHAR(20) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'packages', 'rate_limit_str', $isMysql ? "VARCHAR(60) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'packages', 'show_in_portal', $isMysql ? 'TINYINT(1) DEFAULT 1' : 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'packages', 'require_kasbon', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'access_type', $isMysql ? "VARCHAR(30) DEFAULT 'pppoe'" : "TEXT DEFAULT 'pppoe'");
        self::ensureColumnExists($db, 'packages', 'accent_color', $isMysql ? "VARCHAR(20) DEFAULT '#4f46e5'" : "TEXT DEFAULT '#4f46e5'");
        self::ensureColumnExists($db, 'packages', 'address_list', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'packages', 'use_custom_profile', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'use_address_list', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'validity_value', 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'packages', 'biller_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'packages', 'mitra_sales_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        try {
            $castInt = $isMysql ? 'SIGNED' : 'INTEGER';
            $db->execute("UPDATE packages SET access_type = 'static_ip' WHERE category = 'dedicated' AND (access_type IS NULL OR access_type = '' OR access_type = 'pppoe')");
            $db->execute("UPDATE packages SET access_type = CASE WHEN UPPER(code) LIKE 'VCR%' OR reseller_margin > 0 OR LOWER(name) LIKE '%voucher%' THEN 'voucher' ELSE 'hotspot' END WHERE category = 'hotspot' AND (access_type IS NULL OR access_type = '' OR access_type = 'pppoe')");
            $db->execute("UPDATE packages SET validity_unit = 'months', validity_value = CAST(ROUND(validity_days / 30.0) AS {$castInt}) WHERE category != 'hotspot' AND validity_unit = 'days' AND COALESCE(validity_value, 1) <= 1 AND validity_days >= 28");
            $db->execute("UPDATE packages SET validity_value = validity_days WHERE validity_unit = 'days' AND COALESCE(validity_value, 1) <= 1 AND validity_days > 1 AND validity_days < 28");
            $db->execute(
                "UPDATE odp_nodes SET used_ports = (
                    SELECT COUNT(*) FROM (
                        SELECT odp_port AS p FROM customers WHERE odp_id = odp_nodes.id AND status != 'terminated' AND odp_port > 0
                        UNION
                        SELECT odp_port AS p FROM installation_bookings WHERE odp_id = odp_nodes.id AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled') AND odp_port > 0
                    )
                )"
            );
        } catch (\Throwable $e) {
        }
        self::ensureColumnExists($db, 'customers', 'installation_fee_mode', $isMysql ? "VARCHAR(30) DEFAULT 'normal'" : "TEXT DEFAULT 'normal'");
        self::ensureColumnExists($db, 'customers', 'installation_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'customers', 'booking_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'customers', 'installation_paid', $isMysql ? 'TINYINT(1) DEFAULT 1' : 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'customers', 'billing_cycle_type', $isMysql ? "VARCHAR(30) DEFAULT 'fixed_date'" : "TEXT DEFAULT 'fixed_date'");
        self::ensureColumnExists($db, 'customers', 'invoice_issue_day', 'INTEGER NULL');
        self::ensureColumnExists($db, 'customers', 'payment_mode', $isMysql ? "VARCHAR(20) DEFAULT 'inherit'" : "TEXT DEFAULT 'inherit'");
        self::ensureColumnExists($db, 'customers', 'due_mode', $isMysql ? "VARCHAR(25) DEFAULT 'inherit'" : "TEXT DEFAULT 'inherit'");
        self::ensureColumnExists($db, 'customers', 'due_days_after', 'INTEGER NULL');
        self::ensureColumnExists($db, 'customers', 'isolir_time', $isMysql ? 'VARCHAR(10) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'customers', 'default_payment_method', $isMysql ? "VARCHAR(40) DEFAULT 'inherit'" : "TEXT DEFAULT 'inherit'");
        self::ensureColumnExists($db, 'customers', 'prorata_mode', $isMysql ? "VARCHAR(40) DEFAULT 'inherit'" : "TEXT DEFAULT 'inherit'");
        self::ensureColumnExists($db, 'customers', 'credit_balance', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'customers', 'promise_to_pay_until', $isMysql ? 'VARCHAR(20) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'customers', 'auto_isolir_exempt', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'customers', 'bonus_hotspot_enabled', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'customers', 'bonus_hotspot_username', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'customers', 'bonus_hotspot_password', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'customers', 'bonus_hotspot_package_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'customers', 'ont_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'customers', 'ont_mgmt_ip', $isMysql ? "VARCHAR(64) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'customers', 'ont_mgmt_port', 'INTEGER DEFAULT 80');
        self::ensureColumnExists($db, 'customers', 'ont_mgmt_scheme', $isMysql ? "VARCHAR(10) DEFAULT 'http'" : "TEXT DEFAULT 'http'");
        self::ensureColumnExists($db, 'customers', 'ont_serial_enabled', $isMysql ? 'TINYINT(1) DEFAULT 1' : 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'customers', 'mac_address_enabled', $isMysql ? 'TINYINT(1) DEFAULT 1' : 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'customers', 'suspend_reason', $isMysql ? "VARCHAR(255) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'customers', 'suspended_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'customers', 'resume_date', $isMysql ? 'VARCHAR(20) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'customers', 'terminated_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'customers', 'device_return_status', $isMysql ? "VARCHAR(30) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'customers', 'latitude', $isMysql ? 'DECIMAL(10,7) NULL' : 'REAL NULL');
        self::ensureColumnExists($db, 'customers', 'longitude', $isMysql ? 'DECIMAL(10,7) NULL' : 'REAL NULL');
        self::ensureColumnExists($db, 'customers', 'is_free', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'customers', 'free_category', $isMysql ? "VARCHAR(60) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'customers', 'free_reason', $isMysql ? "VARCHAR(255) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'customers', 'free_until', $isMysql ? 'VARCHAR(20) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'customers', 'last_seen_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'customers', 'ppn_mode', $isMysql ? "VARCHAR(20) NOT NULL DEFAULT 'inherit'" : "TEXT NOT NULL DEFAULT 'inherit'");
        self::ensureColumnExists($db, 'customers', 'ppn_rate', $isMysql ? 'DECIMAL(5,2) NULL' : 'REAL NULL');
        self::ensureColumnExists($db, 'customer_deposit_logs', 'payment_method', $isMysql ? "VARCHAR(60) DEFAULT 'Transfer Bank'" : "TEXT DEFAULT 'Transfer Bank'");
        self::ensureColumnExists($db, 'invoices', 'installation_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'invoices', 'booking_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'invoices', 'is_prorata', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'invoices', 'reminder_stage', 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'employees', 'position_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'employees', 'user_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'employees', 'bpjs_ks_active', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'employees', 'bpjs_tk_active', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'employees', 'bpjs_ks_fixed', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'employees', 'area_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'payroll_adjustments', 'source_mode', $isMysql ? "VARCHAR(25) NOT NULL DEFAULT 'manual'" : "TEXT NOT NULL DEFAULT 'manual'");
        self::ensureColumnExists($db, 'payroll_adjustments', 'rule_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'payroll_adjustments', 'rule_key', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'payroll_adjustments', 'qty', $isMysql ? 'DECIMAL(10,2) DEFAULT 1' : 'REAL DEFAULT 1');
        self::ensureColumnExists($db, 'payroll_adjustments', 'unit_rate', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'payroll_adjustments', 'updated_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payroll_adjustments', 'tx_date', $isMysql ? 'DATE NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payroll_adjustments', 'category_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'payroll_adjustments', 'area_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'payroll_adjustments', 'customer_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'payroll_adjustments', 'payout_status', $isMysql ? "VARCHAR(30) NOT NULL DEFAULT 'pending_payroll'" : "TEXT NOT NULL DEFAULT 'pending_payroll'");
        self::ensureColumnExists($db, 'payroll_adjustments', 'disburse_method', $isMysql ? "VARCHAR(40) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'payroll_adjustments', 'disbursed_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payroll_adjustments', 'expense_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'payroll_adjustments', 'payroll_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'payrolls', 'bpjs_ks_employee', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'payrolls', 'bpjs_tk_employee', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'payrolls', 'bpjs_ks_company', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'payrolls', 'bpjs_tk_company', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'payrolls', 'disburse_provider', $isMysql ? "VARCHAR(30) DEFAULT 'manual'" : "TEXT DEFAULT 'manual'");
        self::ensureColumnExists($db, 'payrolls', 'disburse_ref', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'payrolls', 'disburse_fee', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'payrolls', 'disburse_status', $isMysql ? "VARCHAR(30) DEFAULT 'pending'" : "TEXT DEFAULT 'pending'");
        self::ensureColumnExists($db, 'payrolls', 'cash_account_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'pops', 'latitude', $isMysql ? 'DECIMAL(10,7) NULL' : 'REAL NULL');
        self::ensureColumnExists($db, 'pops', 'longitude', $isMysql ? 'DECIMAL(10,7) NULL' : 'REAL NULL');
        self::ensureColumnExists($db, 'olt_devices', 'latitude', $isMysql ? 'DECIMAL(10,7) NULL' : 'REAL NULL');
        self::ensureColumnExists($db, 'olt_devices', 'longitude', $isMysql ? 'DECIMAL(10,7) NULL' : 'REAL NULL');
        self::ensureColumnExists($db, 'odp_nodes', 'olt_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'vouchers', 'reseller_name', $isMysql ? "VARCHAR(100) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'reseller_commission_pct', $isMysql ? 'DECIMAL(5,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'vouchers', 'user_mode', $isMysql ? "VARCHAR(20) DEFAULT 'same'" : "TEXT DEFAULT 'same'");
        self::ensureColumnExists($db, 'vouchers', 'quota_mb', 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'vouchers', 'shared_users', 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'vouchers', 'dns_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'comment', $isMysql ? "VARCHAR(160) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'reseller_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'vouchers', 'reseller_pay_method', $isMysql ? "VARCHAR(25) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'validity_seconds', 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'vouchers', 'session_duration', $isMysql ? "VARCHAR(20) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'rate_limit_str', $isMysql ? "VARCHAR(60) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'is_unlimited', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'vouchers', 'is_kasbon', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'vouchers', 'kasbon_status', $isMysql ? "VARCHAR(25) DEFAULT 'none'" : "TEXT DEFAULT 'none'");
        self::ensureColumnExists($db, 'vouchers', 'kasbon_paid_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'vouchers', 'disabled_reason', $isMysql ? 'VARCHAR(200) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'vouchers', 'last_seen_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'vouchers', 'sale_channel', $isMysql ? "VARCHAR(30) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'sold_by', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'buyer_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'vouchers', 'buyer_phone', $isMysql ? "VARCHAR(40) DEFAULT ''" : "TEXT DEFAULT ''");
        // Idempotent backfill for legacy portal reseller saldo batches missing reseller_pay_method
        $db->execute(
            "UPDATE vouchers SET reseller_pay_method = 'saldo', sale_channel = CASE WHEN COALESCE(sale_channel, '') = '' THEN 'reseller_saldo' ELSE sale_channel END WHERE reseller_id IS NOT NULL AND COALESCE(reseller_pay_method, '') = '' AND COALESCE(is_kasbon, 0) = 0"
        );
        self::ensureColumnExists($db, 'payment_gateway_transactions', 'tx_purpose', $isMysql ? "VARCHAR(30) DEFAULT 'invoice'" : "TEXT DEFAULT 'invoice'");
        self::ensureColumnExists($db, 'payment_gateway_transactions', 'reseller_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'payment_gateway_transactions', 'topup_request_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'installation_fee_enabled', $isMysql ? 'TINYINT(1) DEFAULT 1' : 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'installation_bookings', 'booking_fee_enabled', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'installation_bookings', 'booking_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'installation_bookings', 'booking_fee_employee_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'booking_fee_payout_mode', $isMysql ? "VARCHAR(20) DEFAULT 'payroll'" : "TEXT DEFAULT 'payroll'");
        self::ensureColumnExists($db, 'installation_bookings', 'booking_fee_payout_status', $isMysql ? "VARCHAR(25) DEFAULT 'none'" : "TEXT DEFAULT 'none'");
        self::ensureColumnExists($db, 'installation_bookings', 'booking_fee_expense_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'booking_fee_payout_method', $isMysql ? 'VARCHAR(40) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'tech_install_fee_enabled', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'installation_bookings', 'tech_install_fee', $isMysql ? 'DECIMAL(15,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'installation_bookings', 'tech_install_fee_employee_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'tech_install_fee_payout_mode', $isMysql ? "VARCHAR(20) DEFAULT 'payroll'" : "TEXT DEFAULT 'payroll'");
        self::ensureColumnExists($db, 'installation_bookings', 'tech_install_fee_payout_status', $isMysql ? "VARCHAR(25) DEFAULT 'none'" : "TEXT DEFAULT 'none'");
        self::ensureColumnExists($db, 'installation_bookings', 'tech_install_fee_expense_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'tech_install_fee_payout_method', $isMysql ? 'VARCHAR(40) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'fee_payout_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'payment_mode', $isMysql ? "VARCHAR(20) DEFAULT 'inherit'" : "TEXT DEFAULT 'inherit'");
        self::ensureColumnExists($db, 'installation_bookings', 'due_mode', $isMysql ? "VARCHAR(25) DEFAULT 'inherit'" : "TEXT DEFAULT 'inherit'");
        self::ensureColumnExists($db, 'installation_bookings', 'ppn_mode', $isMysql ? "VARCHAR(20) NOT NULL DEFAULT 'inherit'" : "TEXT NOT NULL DEFAULT 'inherit'");
        self::ensureColumnExists($db, 'installation_bookings', 'ppn_rate', $isMysql ? 'DECIMAL(5,2) NULL' : 'REAL NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'due_days_after', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'billing_day', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'invoice_issue_day', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'isolir_time', $isMysql ? 'VARCHAR(10) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'bonus_hotspot_enabled', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'installation_bookings', 'bonus_hotspot_username', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'installation_bookings', 'bonus_hotspot_password', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'installation_bookings', 'bonus_hotspot_package_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'installation_bookings', 'ont_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'installation_bookings', 'ont_serial_enabled', $isMysql ? 'TINYINT(1) DEFAULT 1' : 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'installation_bookings', 'mac_address_enabled', $isMysql ? 'TINYINT(1) DEFAULT 1' : 'INTEGER DEFAULT 1');
        self::ensureColumnExists($db, 'installation_bookings', 'technician_ids_json', 'TEXT NULL');
        self::ensureColumnExists($db, 'reseller_bill_payments', 'validation_status', $isMysql ? "VARCHAR(20) NOT NULL DEFAULT 'validated'" : "TEXT NOT NULL DEFAULT 'validated'");
        self::ensureColumnExists($db, 'reseller_bill_payments', 'validated_by', $isMysql ? 'VARCHAR(120) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'reseller_bill_payments', 'validated_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'reseller_bill_payments', 'cancelled_by', $isMysql ? 'VARCHAR(120) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'reseller_bill_payments', 'cancelled_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'reseller_bill_payments', 'cancel_reason', $isMysql ? 'TEXT NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'validation_status', $isMysql ? "VARCHAR(20) NOT NULL DEFAULT 'validated'" : "TEXT NOT NULL DEFAULT 'validated'");
        self::ensureColumnExists($db, 'payments', 'source_type', $isMysql ? "VARCHAR(30) NOT NULL DEFAULT 'collector'" : "TEXT NOT NULL DEFAULT 'collector'");
        self::ensureColumnExists($db, 'payments', 'proof_url', $isMysql ? 'VARCHAR(255) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'sender_name', $isMysql ? 'VARCHAR(120) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'transfer_bank', $isMysql ? 'VARCHAR(120) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'validated_by', $isMysql ? 'VARCHAR(120) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'validated_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'cancelled_by', $isMysql ? 'VARCHAR(120) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'cancelled_at', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'cancel_reason', $isMysql ? 'TEXT NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'cash_account_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'expenses', 'cash_account_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'payments', 'service_action', $isMysql ? "VARCHAR(20) NOT NULL DEFAULT 'keep'" : "TEXT NOT NULL DEFAULT 'keep'");
        self::ensureColumnExists($db, 'payments', 'service_shield_until', $isMysql ? 'VARCHAR(20) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payments', 'discount_amount', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'payments', 'discount_reason', $isMysql ? 'VARCHAR(255) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'payment_promises', 'service_action', $isMysql ? "VARCHAR(20) NOT NULL DEFAULT 'on'" : "TEXT NOT NULL DEFAULT 'on'");
        self::ensureColumnExists($db, 'reseller_topup_requests', 'proof_url', $isMysql ? 'VARCHAR(255) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'reseller_topup_requests', 'reject_reason', 'TEXT NULL');
        self::ensureColumnExists($db, 'resellers', 'parent_reseller_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'resellers', 'is_master_biller', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'resellers', 'voucher_payment_scheme', $isMysql ? "VARCHAR(25) NOT NULL DEFAULT 'flexible'" : "TEXT NOT NULL DEFAULT 'flexible'");
        self::ensureColumnExists($db, 'resellers', 'allowed_package_ids', 'TEXT NULL');
        self::ensureColumnExists($db, 'resellers', 'min_first_topup', $isMysql ? 'DECIMAL(15,2) NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'nas', 'connection_type', $isMysql ? "VARCHAR(20) NOT NULL DEFAULT 'public_ip'" : "TEXT NOT NULL DEFAULT 'public_ip'");
        self::ensureColumnExists($db, 'nas', 'vpn_type', $isMysql ? "VARCHAR(30) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'nas', 'vpn_ip', $isMysql ? 'VARCHAR(100) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'nas', 'public_ip', $isMysql ? 'VARCHAR(100) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'nas', 'ros_version', $isMysql ? "VARCHAR(40) DEFAULT 'auto'" : "TEXT DEFAULT 'auto'");
        self::ensureColumnExists($db, 'routers', 'connection_type', $isMysql ? "VARCHAR(20) NOT NULL DEFAULT 'public_ip'" : "TEXT NOT NULL DEFAULT 'public_ip'");
        self::ensureColumnExists($db, 'routers', 'vpn_type', $isMysql ? "VARCHAR(30) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'routers', 'vpn_ip', $isMysql ? 'VARCHAR(100) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'routers', 'vpn_ip_auto', $isMysql ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0');
        self::ensureColumnExists($db, 'routers', 'vpn_account', $isMysql ? 'VARCHAR(120) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'routers', 'public_ip', $isMysql ? 'VARCHAR(100) NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'routers', 'ros_version', $isMysql ? "VARCHAR(40) DEFAULT 'auto'" : "TEXT DEFAULT 'auto'");
        self::ensureColumnExists($db, 'routers', 'winbox_port', $isMysql ? 'INT DEFAULT 8291' : 'INTEGER DEFAULT 8291');
        self::ensureColumnExists($db, 'routers', 'area_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'routers', 'area_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'routers', 'noc_monitor_source', $isMysql ? "VARCHAR(40) DEFAULT 'mikrotik_api'" : "TEXT DEFAULT 'mikrotik_api'");
        self::ensureColumnExists($db, 'routers', 'pic_name', $isMysql ? "VARCHAR(120) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'routers', 'pic_role', $isMysql ? "VARCHAR(80) DEFAULT 'Admin'" : "TEXT DEFAULT 'Admin'");
        self::ensureColumnExists($db, 'routers', 'pic_employee_id', 'INTEGER NULL');
        self::ensureColumnExists($db, 'routers', 'auto_mirror_backup', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'routers', 'auto_failover', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'routers', 'local_failover_active', $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'routers', 'backup_synced_count', 'INTEGER DEFAULT 0');
        self::ensureColumnExists($db, 'routers', 'backup_last_sync', $isMysql ? 'DATETIME NULL' : 'TEXT NULL');
        self::ensureColumnExists($db, 'routers', 'last_status_note', $isMysql ? "VARCHAR(200) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'routers', 'last_latency_ms', $isMysql ? 'DECIMAL(8,2) DEFAULT 0' : 'REAL DEFAULT 0');
        self::ensureColumnExists($db, 'routers', 'wan_mode', $isMysql ? "VARCHAR(40) DEFAULT 'single'" : "TEXT DEFAULT 'single'");
        self::ensureColumnExists($db, 'routers', 'wan_gw_1', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'routers', 'wan_gw_2', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'routers', 'wan_gw_3', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'nas', 'wan_mode', $isMysql ? "VARCHAR(40) DEFAULT 'single'" : "TEXT DEFAULT 'single'");
        self::ensureColumnExists($db, 'nas', 'wan_gw_1', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'nas', 'wan_gw_2', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");
        self::ensureColumnExists($db, 'nas', 'wan_gw_3', $isMysql ? "VARCHAR(80) DEFAULT ''" : "TEXT DEFAULT ''");

        $count = $db->queryOne('SELECT COUNT(*) AS c FROM users');
        if ((int) ($count['c'] ?? 0) === 0) {
            self::seed($db);
        }

        self::ensureRadiusSeeded($db);
        self::ensurePaymentGatewaySeeded($db);
        self::ensureMultiPopSeeded($db);
        self::ensureBillingCycleSeeded($db);
        self::ensurePayrollSeeded($db);
        self::ensureJobPositionsSeeded($db);
        self::ensurePsbSeeded($db);
        self::ensurePromisesAndPartialSeeded($db);
        self::ensureResellersSeeded($db);
        self::ensureDemoResellerVouchersSeeded($db);
        self::ensureRadiusMultiPopSynced($db);
        self::ensureBookingWaTemplates($db);
        self::ensureMasterDataSeeded($db);
        self::ensureBookingsSeeded($db);
        self::ensureResellerBillsSeeded($db);
        self::ensureCleanThemeMigrated($db);
        self::ensureCashAccountsSeeded($db);
        self::ensurePayrollAutoRulesSeeded($db);
        self::ensurePayrollCategoriesAndSettingsSeeded($db);
        self::ensureOltSeeded($db);
        self::ensureTopologyGeoSeeded($db);
        self::ensureStaffUserEmployeeLinks($db);
        self::ensureRealConnectionsMigrated($db);
        self::ensureRealTelemetryAndProfilesMigrated($db);
        self::ensureMigrationsTracked($db);

        // Migrate default demo brand name -> VizBill if still on initial template value
        $curIsp = $db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'isp_name'");
        if ($curIsp && $curIsp['setting_value'] === 'NexaNet Fiber Enterprise') {
            $now = date('Y-m-d H:i:s');
            $rebrand = [
                'isp_name' => 'VizBill',
                'isp_legal_name' => 'PT VizBill Telekomunikasi Nusantara',
                'isp_email' => 'billing@vizbill.id',
                'isp_website' => 'https://vizbill.id',
                'bank_primary' => 'BCA 882-094-1120 a.n PT VizBill Telekomunikasi Nusantara',
                'bank_secondary' => 'Mandiri 124-000-9821-771 a.n PT VizBill Telekomunikasi Nusantara',
                'invoice_footer' => 'Terima kasih telah mempercayakan konektivitas Anda kepada VizBill. Pembayaran otomatis mengaktifkan layanan dalam < 15 detik.',
            ];
            foreach ($rebrand as $k => $v) {
                $db->update('settings', ['setting_value' => $v, 'updated_at' => $now], 'setting_key = :k', [':k' => $k]);
            }
        }

        self::ensurePerformanceIndexes($db);
        $nowVer = date('Y-m-d H:i:s');
        $hasVer = $db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'vizbill_schema_version'");
        if ($hasVer) {
            $db->update('settings', ['setting_value' => self::SCHEMA_VERSION, 'updated_at' => $nowVer], "setting_key = 'vizbill_schema_version'");
        } else {
            $db->insert('settings', [
                'setting_key' => 'vizbill_schema_version',
                'setting_value' => self::SCHEMA_VERSION,
                'setting_group' => 'system',
                'updated_at' => $nowVer,
            ]);
        }
        self::$initializedDbs[$cacheKey] = true;
    }

    private static function ensurePerformanceIndexes(Database $db): void
    {
        $indexes = [
            ['customers', 'idx_customers_status', 'status'],
            ['customers', 'idx_customers_odp', 'odp_id'],
            ['customers', 'idx_customers_pop', 'pop_id'],
            ['customers', 'idx_customers_pkg', 'package_id'],
            ['invoices', 'idx_invoices_cust', 'customer_id'],
            ['invoices', 'idx_invoices_status', 'status'],
            ['invoices', 'idx_invoices_period', 'billing_period'],
            ['payments', 'idx_payments_validation', 'validation_status'],
            ['payments', 'idx_payments_invoice', 'invoice_id'],
            ['vouchers', 'idx_vouchers_status', 'status'],
            ['radacct', 'idx_radacct_user', 'username'],
            ['installation_bookings', 'idx_bookings_odp', 'odp_id'],
            ['installation_bookings', 'idx_bookings_status', 'status'],
            ['audit_logs', 'idx_audit_created', 'created_at'],
        ];
        foreach ($indexes as [$tbl, $idxName, $col]) {
            try {
                if ($db->driver() === 'sqlite') {
                    $db->pdo()->exec("CREATE INDEX IF NOT EXISTS {$idxName} ON {$tbl}({$col})");
                } else {
                    $exists = $db->queryOne("SHOW INDEX FROM `{$tbl}` WHERE Key_name = :kn", [':kn' => $idxName]);
                    if (!$exists) {
                        $db->pdo()->exec("CREATE INDEX `{$idxName}` ON `{$tbl}` (`{$col}`)");
                    }
                }
            } catch (\Throwable $e) {
            }
        }
    }

    private static function ensureResellerBillsSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM reseller_bills')['c'] ?? 0);
        if ($cnt > 0) {
            return;
        }
        $agents = $db->query('SELECT * FROM resellers ORDER BY id ASC LIMIT 4');
        if (empty($agents)) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $ym = date('Ym');
        $seeds = [
            [
                'bill_no' => "INV-{$ym}-1865",
                'ag' => $agents[0] ?? $agents[0],
                'collector' => 'Doni',
                'area' => ($agents[0]['area'] ?? '') ?: 'Desa Sirnajaya',
                'bill_type' => 'kasbon',
                'pkg' => 'Paket 24 Jam (5rb)',
                'cnt' => 5,
                'total' => 20000,
                'paid' => 0,
                'order_date' => $today,
                'due_date' => date('Y-m-d', strtotime('+2 days')),
                'status' => 'unpaid',
                'notes' => 'Order kasbon voucher hotspot 5 lbr',
            ],
            [
                'bill_no' => "INV-{$ym}-1864",
                'ag' => $agents[1] ?? $agents[0],
                'collector' => 'Doni',
                'area' => ($agents[1]['area'] ?? '') ?: 'Blok Timur',
                'bill_type' => 'kasbon',
                'pkg' => 'Paket 12 Jam (3rb)',
                'cnt' => 12,
                'total' => 30000,
                'paid' => 0,
                'order_date' => $today,
                'due_date' => date('Y-m-d', strtotime('+2 days')),
                'status' => 'unpaid',
                'notes' => 'Order kasbon deposit voucher',
            ],
            [
                'bill_no' => "INV-{$ym}-1754",
                'ag' => $agents[2] ?? $agents[0],
                'collector' => 'Hikmah Aprilianti',
                'area' => ($agents[2]['area'] ?? '') ?: 'Pasar Baru',
                'bill_type' => 'konsinyasi',
                'pkg' => 'Paket 24 Jam (5rb)',
                'cnt' => 10,
                'total' => 42500,
                'paid' => 15000,
                'order_date' => date('Y-m-d', strtotime('-3 days')),
                'due_date' => $today,
                'status' => 'partial',
                'notes' => 'Konsinyasi titip jual warung — setor sebagian',
            ],
            [
                'bill_no' => "INV-{$ym}-1710",
                'ag' => $agents[0],
                'collector' => 'Raka Pratama',
                'area' => ($agents[0]['area'] ?? '') ?: 'Desa Sirnajaya',
                'bill_type' => 'kasbon',
                'pkg' => 'Paket 7 Hari (25rb)',
                'cnt' => 4,
                'total' => 85000,
                'paid' => 85000,
                'order_date' => date('Y-m-d', strtotime('-7 days')),
                'due_date' => date('Y-m-d', strtotime('-5 days')),
                'status' => 'paid',
                'notes' => 'Pelunasan kasbon minggu lalu',
            ],
        ];
        foreach ($seeds as $s) {
            $ag = $s['ag'];
            $billId = $db->insert('reseller_bills', [
                'bill_no'        => $s['bill_no'],
                'reseller_id'    => (int) $ag['id'],
                'reseller_name'  => (string) $ag['name'],
                'reseller_phone' => (string) ($ag['phone'] ?? ''),
                'collector_name' => $s['collector'],
                'area'           => $s['area'],
                'pop_id'         => (int) ($ag['pop_id'] ?? 1),
                'bill_type'      => $s['bill_type'],
                'batch_code'     => '',
                'voucher_count'  => $s['cnt'],
                'package_name'   => $s['pkg'],
                'total_amount'   => $s['total'],
                'paid_amount'    => $s['paid'],
                'due_date'       => $s['due_date'],
                'order_date'     => $s['order_date'],
                'promised_date'  => null,
                'promise_note'   => '',
                'status'         => $s['status'],
                'paid_at'        => $s['status'] === 'paid' ? date('Y-m-d H:i:s', strtotime('-5 days')) : null,
                'notes'          => $s['notes'],
                'created_by'     => 'System',
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
            if ($s['paid'] > 0) {
                $db->insert('reseller_bill_payments', [
                    'payment_no'     => 'RBP-' . date('Ymd') . '-' . substr($s['bill_no'], -4),
                    'bill_id'        => $billId,
                    'reseller_id'    => (int) $ag['id'],
                    'pop_id'         => (int) ($ag['pop_id'] ?? 1),
                    'amount'         => $s['paid'],
                    'payment_method' => 'Tunai',
                    'collector_name' => $s['collector'],
                    'notes'          => $s['status'] === 'paid' ? 'Pelunasan penuh' : 'Cicilan pertama kasir',
                    'paid_at'        => $now,
                    'created_by'     => $s['collector'],
                    'created_at'     => $now,
                ]);
            }
        }
    }

    private static function ensureRealConnectionsMigrated(Database $db): void
    {
        $flag = $db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'vizbill_real_connections_v1'");
        if ($flag) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        try {
            $db->execute("UPDATE routers SET mode = 'live' WHERE mode IS NULL OR mode = '' OR mode = 'simulator'");
            $db->execute("UPDATE nas SET mode = 'live' WHERE mode IS NULL OR mode = '' OR mode = 'simulator'");

            // Ensure VPN routers on legacy 10.9.0.x or missing vpn_account are upgraded to real SoftEther/WireGuard pool
            $vpnRouters = $db->query("SELECT * FROM routers WHERE connection_type = 'vpn' ORDER BY id ASC");
            $usedIps = [];
            foreach ($db->query('SELECT host, vpn_ip FROM routers') as $ur) {
                if (!empty($ur['host'])) $usedIps[(string) $ur['host']] = true;
                if (!empty($ur['vpn_ip'])) $usedIps[(string) $ur['vpn_ip']] = true;
            }
            foreach ($db->query('SELECT nasname, vpn_ip FROM nas') as $un) {
                if (!empty($un['nasname'])) $usedIps[(string) $un['nasname']] = true;
                if (!empty($un['vpn_ip'])) $usedIps[(string) $un['vpn_ip']] = true;
            }

            foreach ($vpnRouters as $vr) {
                $rid = (int) $vr['id'];
                $vType = strtolower(trim((string) ($vr['vpn_type'] ?? 'sstp'))) ?: 'sstp';
                $curIp = trim((string) ($vr['vpn_ip'] ?: ($vr['host'] ?? '')));
                $upd = [];

                if (in_array($vType, ['sstp', 'openvpn'], true) && empty($vr['vpn_account'])) {
                    $upd['vpn_account'] = 'exr-' . bin2hex(random_bytes(8));
                    $upd['vpn_ip_auto'] = 1;
                }
                if (str_starts_with($curIp, '10.9.0.') || str_starts_with($curIp, '10.88.0.') || $curIp === '') {
                    $newIp = $curIp;
                    if ($vType === 'wireguard') {
                        for ($i = 11; $i <= 253; $i++) {
                            $cand = "10.218.40.{$i}";
                            if (!isset($usedIps[$cand])) {
                                $newIp = $cand;
                                $usedIps[$cand] = true;
                                break;
                            }
                        }
                    } else {
                        for ($o = 201; $o <= 237; $o += 4) {
                            $cand = "10.218.42.{$o}";
                            if (!isset($usedIps[$cand])) {
                                $newIp = $cand;
                                $usedIps[$cand] = true;
                                break;
                            }
                        }
                    }
                    if ($newIp !== '' && $newIp !== $curIp) {
                        $upd['host'] = $newIp;
                        $upd['vpn_ip'] = $newIp;
                        $upd['vpn_ip_auto'] = 1;
                    }
                }
                if (!empty($upd)) {
                    $db->update('routers', $upd, 'id = :id', [':id' => $rid]);
                    $nasUpd = ['mode' => 'live'];
                    if (!empty($upd['vpn_ip'])) {
                        $nasUpd['nasname'] = $upd['vpn_ip'];
                        $nasUpd['vpn_ip'] = $upd['vpn_ip'];
                    }
                    $db->update('nas', $nasUpd, 'router_id = :rid', [':rid' => $rid]);
                }
            }

            // Ensure NAS secrets meet >= 24 chars if using short legacy default
            foreach ($db->query('SELECT id, secret FROM nas') as $n) {
                if (strlen((string) ($n['secret'] ?? '')) < 24) {
                    $db->update('nas', ['secret' => bin2hex(random_bytes(16))], 'id = :id', [':id' => (int) $n['id']]);
                }
            }

            // Upgrade legacy 10.88.0.1 VPN setting to real 10.218.40.1 WireGuard interface IP
            $db->execute("UPDATE settings SET setting_value = '10.218.40.1', updated_at = :u WHERE setting_key = 'radius_vpn_ip' AND setting_value = '10.88.0.1'", [':u' => $now]);
            $db->execute("UPDATE settings SET setting_value = '10.218.40.0/24', updated_at = :u WHERE setting_key = 'radius_vpn_subnet' AND setting_value = '10.88.0.0/24'", [':u' => $now]);
        } catch (\Throwable $e) {
            // Safe skip if partial schema
        }

        $exFlag = $db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'vizbill_real_connections_v1'");
        if (!$exFlag) {
            $db->insert('settings', [
                'setting_key'   => 'vizbill_real_connections_v1',
                'setting_value' => '1',
                'setting_group' => 'system',
                'updated_at'    => $now,
            ]);
        }
    }

    private static function ensureRealTelemetryAndProfilesMigrated(Database $db): void
    {
        $flag = $db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'vizbill_real_telemetry_profiles_v1'");
        if ($flag) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        try {
            // 1. Clear fabricated is_online=1 / synthetic Mbps on customers without a genuine open FreeRADIUS accounting session
            $db->execute(
                "UPDATE customers
                 SET is_online = 0, current_rx_mbps = 0, current_tx_mbps = 0
                 WHERE is_online = 1
                   AND NOT EXISTS (
                       SELECT 1 FROM radacct ra
                       WHERE LOWER(ra.username) = LOWER(customers.pppoe_username)
                         AND ra.acctstoptime IS NULL
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM radacct rb
                       WHERE customers.bonus_hotspot_username != ''
                         AND LOWER(rb.username) = LOWER(customers.bonus_hotspot_username)
                         AND rb.acctstoptime IS NULL
                   )"
            );

            // 2. Clear unmeasured legacy booking default (-19.50 / -19.80) when activated without OLT telemetry
            $db->execute(
                "UPDATE customers
                 SET rx_power_dbm = NULL
                 WHERE rx_power_dbm IN (-19.5, -19.50, -19.8, -19.80)
                   AND notes LIKE 'Diaktivasi dari Booking%'"
            );
            $db->execute(
                "UPDATE installation_bookings
                 SET rx_power_dbm = NULL
                 WHERE rx_power_dbm IN (-19.5, -19.50)
                   AND status NOT IN ('installed', 'activated')"
            );

            // 3. Synchronize ALL Internet & Hotspot/Voucher packages into FreeRADIUS SQL (radgroupreply + radgroupcheck)
            if (class_exists('\\App\\Services\\ProfileSyncService')) {
                (new \App\Services\ProfileSyncService($db))->syncAllPackages(null, false);
            }
        } catch (\Throwable $e) {
            // Safe skip if partial schema
        }

        $exFlag = $db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'vizbill_real_telemetry_profiles_v1'");
        if (!$exFlag) {
            $db->insert('settings', [
                'setting_key'   => 'vizbill_real_telemetry_profiles_v1',
                'setting_value' => '1',
                'setting_group' => 'system',
                'updated_at'    => $now,
            ]);
        }
    }

    private static function ensureCleanThemeMigrated(Database $db): void
    {
        $flag = $db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'vizbill_single_clean_theme_v1'");
        if ($flag) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $cur = $db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'app_default_theme'");
        if (!$cur) {
            $db->insert('settings', [
                'setting_key'   => 'app_default_theme',
                'setting_value' => 'light',
                'setting_group' => 'branding',
                'updated_at'    => $now,
            ]);
        } elseif ($cur['setting_value'] !== 'light') {
            $db->update('settings', [
                'setting_value' => 'light',
                'updated_at'    => $now,
            ], "setting_key = 'app_default_theme'");
        }
        $db->insert('settings', [
            'setting_key'   => 'vizbill_single_clean_theme_v1',
            'setting_value' => '1',
            'setting_group' => 'system',
            'updated_at'    => $now,
        ]);
    }

    private static function ensureMigrationsTracked(Database $db): void
    {
        $now = date('Y-m-d H:i:s');
        $milestones = [
            ['2026_12_20_001_core_isp_schema', 'Core tables for POP, Customers, Invoices, Voucher, Radius, Booking & Payroll'],
            ['2026_12_24_002_voucher_profiles_and_portal', 'Hotspot voucher profiles, margin mitra & public hotspot portal'],
            ['2026_12_25_003_reseller_pay_methods_and_queue', 'Reseller payment methods (saldo/tunai/kasbon/konsinyasi) & DB background_jobs queue'],
            ['2026_12_25_004_reseller_billing', 'Penagihan Reseller bills & installment payments tables'],
            ['2026_12_25_005_clean_professional_theme', 'Clean Professional light corporate default theme migration'],
            ['2026_12_26_006_modern_teal_template', 'Modern Teal gradient-sidebar SaaS executive template migration'],
            ['2027_01_02_002_real_telemetry_and_profiles', 'Real RADIUS/RouterOS package profile sync & removal of synthetic online/optical telemetry'],
        ];
        foreach ($milestones as [$ver, $desc]) {
            $exists = $db->queryOne('SELECT id FROM schema_migrations WHERE version = :v', [':v' => $ver]);
            if (!$exists) {
                $db->insert('schema_migrations', [
                    'version'     => $ver,
                    'description' => $desc,
                    'applied_at'  => $now,
                ]);
            }
        }
    }

    private static function seed(Database $db): void
    {
        $now = date('Y-m-d H:i:s');
        $db->beginTransaction();

        try {
            // 1. Settings
            $settings = [
                ['isp_name', 'VizBill', 'company'],
                ['isp_tagline', 'Ultra-Low Latency FTTH & Dedicated Connectivity', 'company'],
                ['isp_legal_name', 'PT VizBill Telekomunikasi Nusantara', 'company'],
                ['isp_npwp', '09.482.117.3-402.000', 'company'],
                ['isp_address', 'Menara Cyber 2 Lt. 18, Jl. H.R. Rasuna Said Blok X-5, Jakarta Selatan 12950', 'company'],
                ['isp_phone', '021-5099-8820', 'company'],
                ['isp_whatsapp', '6281188009922', 'company'],
                ['isp_email', 'billing@vizbill.id', 'company'],
                ['isp_website', 'https://vizbill.id', 'company'],
                ['bank_primary', 'BCA 882-094-1120 a.n PT VizBill Telekomunikasi Nusantara', 'billing'],
                ['bank_secondary', 'Mandiri 124-000-9821-771 a.n PT VizBill Telekomunikasi Nusantara', 'billing'],
                ['ppn_rate', '11', 'billing'],
                ['default_due_day', '10', 'billing'],
                ['auto_isolir_enabled', '1', 'billing'],
                ['auto_isolir_grace_days', '3', 'billing'],
                ['late_fee_amount', '15000', 'billing'],
                ['payment_gateway_provider', 'Tripay / Midtrans QRIS & VA', 'gateway'],
                ['payment_gateway_mode', 'sandbox', 'gateway'],
                ['payment_gateway_api_key', 'NXB-LIVE-DEMO-9928172635', 'gateway'],
                ['wa_gateway_provider', 'Fonnte / Wablas Cloud', 'whatsapp'],
                ['wa_gateway_url', 'https://api.fonnte.com/send', 'whatsapp'],
                ['wa_gateway_token', 'DEMO-TOKEN-NEXABILL-WA', 'whatsapp'],
                ['wa_auto_reminder', '1', 'whatsapp'],
                ['invoice_footer', 'Terima kasih telah mempercayakan konektivitas Anda kepada VizBill. Pembayaran otomatis mengaktifkan layanan dalam < 15 detik.', 'billing'],
            ];
            foreach ($settings as [$k, $v, $g]) {
                $db->insert('settings', [
                    'setting_key' => $k,
                    'setting_value' => $v,
                    'setting_group' => $g,
                    'updated_at' => $now,
                ]);
            }

            // 2. Staff Users
            $users = [
                ['admin', 'Raka Pratama', 'admin@nexanet.id', 'admin123', 'superadmin', '081188001001', '#00d4ff'],
                ['noc', 'Dimas Aditya', 'noc@nexanet.id', 'noc123', 'noc', '081188001002', '#a855f7'],
                ['finance', 'Siti Rahmawati', 'finance@nexanet.id', 'finance123', 'finance', '081188001003', '#10b981'],
                ['teknisi', 'Budi Santoso', 'teknisi@nexanet.id', 'teknisi123', 'technician', '081188001004', '#f59e0b'],
            ];
            foreach ($users as [$u, $name, $email, $pass, $role, $phone, $color]) {
                $db->insert('users', [
                    'username' => $u,
                    'full_name' => $name,
                    'email' => $email,
                    'password_hash' => password_hash($pass, PASSWORD_BCRYPT),
                    'role' => $role,
                    'phone' => $phone,
                    'avatar_color' => $color,
                    'is_active' => 1,
                    'last_login' => $now,
                    'created_at' => $now,
                ]);
            }

            // 3. MikroTik Routers
            $routers = [
                ['CCR2216-CORE-JKT01', '103.145.22.1', 8728, 'api_nexabill', 'Nxb#Core2026!', 'POP Cyber 2 Jakarta Selatan', 'live', 'ISOLIR-EXPIRED', 'offline', 0, 0, '0d', 0, 0, 0],
                ['CCR2004-DIST-BDG01', '103.145.23.1', 8728, 'api_nexabill', 'Nxb#Dist2026!', 'POP Dago Bandung Utara', 'live', 'ISOLIR-EXPIRED', 'offline', 0, 0, '0d', 0, 0, 0],
                ['RB5009-HOTSPOT-BSD', '103.145.24.1', 8728, 'api_nexabill', 'Nxb#Hot2026!', 'POP BSD City Tangerang', 'live', 'ISOLIR-EXPIRED', 'offline', 0, 0, '0d', 0, 0, 0],
            ];
            $routerIds = [];
            foreach ($routers as $r) {
                $routerIds[] = $db->insert('routers', [
                    'name' => $r[0], 'host' => $r[1], 'api_port' => $r[2], 'username' => $r[3],
                    'password' => $r[4], 'location' => $r[5], 'mode' => $r[6], 'isolir_profile' => $r[7],
                    'status' => $r[8], 'cpu_load' => $r[9], 'ram_usage' => $r[10], 'uptime' => $r[11],
                    'rx_mbps' => $r[12], 'tx_mbps' => $r[13], 'active_sessions' => $r[14],
                    'last_sync' => $now, 'created_at' => $now,
                ]);
            }

            // 4. FTTH ODP Nodes
            $odps = [
                ['ODP-JKS-01', 'ODP Kemang Timur A1', 'OLT-ZTE-C600-01', 'ODC-KMG-01', 'Kemang', 'Jl. Kemang Timur Raya No. 14', -6.2615, 106.8195, 22, 28, 8, 6, -18.4, 'healthy', 110, '0/1/1'],
                ['ODP-JKS-02', 'ODP Cipete Selatan B2', 'OLT-ZTE-C600-01', 'ODC-KMG-01', 'Cipete', 'Jl. Cipete Raya Blok B2', -6.2788, 106.8072, 34, 62, 8, 7, -19.8, 'warning', 110, '0/1/2'],
                ['ODP-JKS-03', 'ODP SCBD Senopati C1', 'OLT-ZTE-C600-01', 'ODC-SCB-02', 'Senopati', 'Jl. Suryo No. 28 Kebayoran Baru', -6.2351, 106.8115, 48, 22, 16, 5, -17.2, 'healthy', 112, '0/2/1'],
                ['ODP-JKS-04', 'ODP Pondok Indah D4', 'OLT-ZTE-C600-01', 'ODC-PIK-03', 'Pondok Indah', 'Jl. Metro Pondok Indah Sektor 2', -6.2654, 106.7832, 18, 72, 8, 4, -20.1, 'healthy', 114, '0/2/4'],
                ['ODP-BDG-01', 'ODP Dago Pakar E1', 'OLT-HUAWEI-MA5800', 'ODC-DAG-01', 'Dago', 'Jl. Ir. H. Juanda No. 180', -6.8852, 107.6138, 72, 26, 8, 6, -21.5, 'healthy', 210, '0/1/1'],
                ['ODP-BDG-02', 'ODP Setiabudi Regency E2', 'OLT-HUAWEI-MA5800', 'ODC-DAG-01', 'Setiabudi', 'Jl. Dr. Setiabudi Kav. 45', -6.8634, 107.5941, 82, 54, 8, 7, -25.8, 'warning', 210, '0/1/2'],
                ['ODP-BSD-01', 'ODP BSD The Zora F1', 'OLT-ZTE-C320-BSD', 'ODC-BSD-01', 'BSD City', 'Cluster Kiyomi The Zora BSD', -6.2921, 106.6412, 62, 76, 8, 4, -18.9, 'healthy', 310, '0/1/1'],
                ['ODP-BSD-02', 'ODP Alam Sutera G1', 'OLT-ZTE-C320-BSD', 'ODC-BSD-02', 'Alam Sutera', 'Jl. Jalur Sutera Barat Kav. 12', -6.2242, 106.6540, 86, 78, 8, 3, -19.2, 'healthy', 312, '0/1/2'],
            ];
            $odpIds = [];
            foreach ($odps as $o) {
                $odpIds[] = $db->insert('odp_nodes', [
                    'code' => $o[0], 'name' => $o[1], 'olt_name' => $o[2], 'odc_code' => $o[3],
                    'area' => $o[4], 'address' => $o[5], 'latitude' => $o[6], 'longitude' => $o[7],
                    'map_x' => $o[8], 'map_y' => $o[9], 'total_ports' => $o[10], 'used_ports' => $o[11],
                    'avg_rx_dbm' => $o[12], 'status' => $o[13], 'vlan_id' => $o[14], 'olt_pon_port' => $o[15],
                    'created_at' => $now,
                ]);
            }

            // 5. Packages
            $packages = [
                ['HOME-30', 'NexaHome Fiber 30 Mbps', 'pppoe', 30, 15, '40M/20M', 0, 245000, 0, 'PROF-HOME-30M', 30, 'Ideal untuk keluarga, streaming 4K & WFH stabil tanpa FUP.'],
                ['HOME-50', 'NexaHome Ultra 50 Mbps', 'pppoe', 50, 25, '70M/35M', 0, 345000, 0, 'PROF-HOME-50M', 30, 'Kecepatan tinggi untuk smart home & gaming low latency.'],
                ['HOME-100', 'NexaHome Signature 100 Mbps', 'pppoe', 100, 50, '130M/65M', 0, 525000, 0, 'PROF-HOME-100M', 30, 'Prioritas routing internasional & ONT Dual-Band WiFi 6.'],
                ['BIZ-200', 'NexaBiz Pro 200 Mbps (1:1)', 'pppoe', 200, 200, '250M/250M', 0, 1450000, 0, 'PROF-BIZ-200M', 30, 'Simetris 1:1 + 1 IP Public Static + SLA 99.5%.'],
                ['CORP-500', 'NexaCorp Dedicated 500 Mbps', 'dedicated', 500, 500, '500M/500M', 0, 4850000, 0, 'PROF-CORP-500M', 30, 'Dedicated Fiber SLA 99.9%, BGP ready, 24/7 VIP NOC.'],
                ['VCR-24H', 'Hotspot WiFi Express 24 Jam', 'hotspot', 20, 10, '25M/12M', 0, 10000, 1, 'PROF-HS-24H', 1, 'Voucher akses WiFi publik 24 jam kecepatan hingga 20 Mbps.'],
                ['VCR-7D', 'Hotspot WiFi Weekly 7 Hari', 'hotspot', 25, 12, '30M/15M', 0, 45000, 1, 'PROF-HS-7D', 7, 'Voucher akses WiFi publik 7 hari nonstop.'],
            ];
            $pkgIds = [];
            foreach ($packages as $p) {
                $pkgIds[] = $db->insert('packages', [
                    'code' => $p[0], 'name' => $p[1], 'category' => $p[2], 'speed_down_mbps' => $p[3],
                    'speed_up_mbps' => $p[4], 'burst_limit' => $p[5], 'fup_quota_gb' => $p[6],
                    'price' => $p[7], 'ppn_included' => $p[8], 'mikrotik_profile' => $p[9],
                    'validity_days' => $p[10], 'description' => $p[11], 'is_active' => 1, 'created_at' => $now,
                ]);
            }

            // 6. Customers (26 realistic subscribers across Residential, Business, Dedicated)
            $customersSeed = [
                ['NXB-2026-0001', 'PT Astra Digital Kreatif', 'it@astradigital.co.id', '6281210001101', '3174010011220001', 'Gedung Menara Karya Lt. 12, Senopati', 'Senopati', 'dedicated', 4, 0, 2, 1, 'corp.astradigital', 'ADk#9921', '103.145.22.41', 'ZTEGC901A101', '4C:5E:0C:11:22:01', -16.8, 5, 0, 'active', 1, 312.5, 198.4, '2025-02-10'],
                ['NXB-2026-0002', 'Klinik Estetika Lumina', 'ops@luminaesthetic.id', '6281210001102', '3174010011220002', 'Jl. Kemang Raya No. 88A, Jakarta Selatan', 'Kemang', 'pppoe', 3, 0, 0, 1, 'biz.lumina88', 'Lum#8822', '103.145.22.42', 'ZTEGC901A102', '4C:5E:0C:11:22:02', -18.2, 5, 0, 'active', 1, 118.4, 64.2, '2025-03-14'],
                ['NXB-2026-0003', 'dr. Hendra Wijaya, Sp.JP', 'hendra.wijaya@gmail.com', '6281210001103', '3174010011220003', 'Jl. Metro Pondok Indah Blok UA-12', 'Pondok Indah', 'pppoe', 2, 0, 3, 1, 'home.hendraw', 'Hnd#3310', '', 'ZTEGC901A103', '4C:5E:0C:11:22:03', -19.1, 5, 0, 'active', 1, 68.2, 22.1, '2025-04-02'],
                ['NXB-2026-0004', 'Kopi Kenangan Senopati Hub', 'store.senopati@kopihub.id', '6281210001104', '3174010011220004', 'Jl. Suryo No. 32, Kebayoran Baru', 'Senopati', 'pppoe', 3, 0, 2, 2, 'biz.kopihub', 'Kpi#4411', '103.145.22.44', 'ZTEGC901A104', '4C:5E:0C:11:22:04', -17.5, 10, 0, 'active', 1, 142.0, 48.6, '2025-04-18'],
                ['NXB-2026-0005', 'Ayu Lestari Kusuma', 'ayu.lestari@yahoo.com', '6281210001105', '3174010011220005', 'Jl. Cipete Dalam No. 19 RT 04/03', 'Cipete', 'pppoe', 1, 0, 1, 1, 'home.ayulestari', 'Ayu#5501', '', 'ZTEGC901A105', '4C:5E:0C:11:22:05', -20.4, 10, 0, 'active', 1, 29.5, 8.2, '2025-05-05'],
                ['NXB-2026-0006', 'Reza Mahendra', 'reza.mahendra@outlook.com', '6281210001106', '3174010011220006', 'Jl. Kemang Timur VI No. 7', 'Kemang', 'pppoe', 2, 0, 0, 2, 'home.rezam', 'Rez#6612', '', 'ZTEGC901A106', '4C:5E:0C:11:22:06', -18.7, 5, 0, 'active', 1, 54.3, 14.9, '2025-05-20'],
                ['NXB-2026-0007', 'CV Nusantara Logistics', 'admin@nusantaralog.co.id', '6281210001107', '3174010011220007', 'Komp. Ruko Cipete Indah Blok C5', 'Cipete', 'pppoe', 3, 0, 1, 2, 'biz.nusantaralog', 'Nus#7710', '103.145.22.47', 'ZTEGC901A107', '4C:5E:0C:11:22:07', -21.9, 10, 50000, 'isolated', 0, 0.0, 0.0, '2025-06-01'],
                ['NXB-2026-0008', 'Fajar Nugroho', 'fajar.nugroho@gmail.com', '6281210001108', '3174010011220008', 'Jl. Kemang Selatan XII No. 21', 'Kemang', 'pppoe', 0, 0, 0, 3, 'home.fajarn', 'Fjr#8801', '', 'ZTEGC901A108', '4C:5E:0C:11:22:08', -26.4, 10, 0, 'active', 1, 18.4, 4.1, '2025-06-15'],
                ['NXB-2026-0009', 'Studio Arsitek Ruang Hijau', 'studio@ruanghijau.id', '6281210001109', '3273010011220009', 'Jl. Ir. H. Juanda No. 192, Dago', 'Dago', 'pppoe', 3, 1, 4, 1, 'biz.ruanghijau', 'Rng#9901', '103.145.23.19', 'HWTC8812B201', 'E4:8D:8C:22:33:01', -19.5, 5, 0, 'active', 1, 134.2, 82.4, '2025-06-22'],
                ['NXB-2026-0010', 'Nadia Putri Siregar', 'nadia.siregar@gmail.com', '6281210001110', '3273010011220010', 'Villa Dago Pakar Resor No. 11', 'Dago', 'pppoe', 2, 1, 4, 2, 'home.nadias', 'Nad#1010', '', 'HWTC8812B202', 'E4:8D:8C:22:33:02', -20.2, 5, 0, 'active', 1, 72.8, 19.6, '2025-07-03'],
                ['NXB-2026-0011', 'Hotel Boutique Parahyangan', 'it@parahyanganhotel.com', '6281210001111', '3273010011220011', 'Jl. Dr. Setiabudi No. 54, Bandung', 'Setiabudi', 'dedicated', 4, 1, 5, 1, 'corp.parahyangan', 'Prh#1122', '103.145.23.21', 'HWTC8812B203', 'E4:8D:8C:22:33:03', -17.9, 5, 250000, 'active', 1, 384.1, 145.0, '2025-07-11'],
                ['NXB-2026-0012', 'Bagus Setiawan', 'bagus.setiawan@gmail.com', '6281210001112', '3273010011220012', 'Setiabudi Regency Wing B No. 9', 'Setiabudi', 'pppoe', 1, 1, 5, 2, 'home.baguss', 'Bgs#1212', '', 'HWTC8812B204', 'E4:8D:8C:22:33:04', -27.8, 10, 0, 'isolated', 0, 0.0, 0.0, '2025-07-24'],
                ['NXB-2026-0013', 'Rina Kartika Dewi', 'rina.kartika@gmail.com', '6281210001113', '3273010011220013', 'Jl. Dago Asri II No. 4', 'Dago', 'pppoe', 0, 1, 4, 3, 'home.rinakd', 'Rin#1313', '', 'HWTC8812B205', 'E4:8D:8C:22:33:05', -21.0, 10, 0, 'active', 1, 24.6, 6.8, '2025-08-05'],
                ['NXB-2026-0014', 'PT Sinar Tech Solutions', 'noc@sinartech.co.id', '6281210001114', '3674010011220014', 'Green Office Park 9, BSD City', 'BSD City', 'dedicated', 4, 2, 6, 1, 'corp.sinartech', 'Snr#1414', '103.145.24.10', 'ZTEGC770C301', '74:4D:28:33:44:01', -17.1, 5, 0, 'active', 1, 421.7, 290.3, '2025-08-14'],
                ['NXB-2026-0015', 'Kevin Tanuwijaya', 'kevin.tanu@gmail.com', '6281210001115', '3674010011220015', 'The Zora Cluster Kiyomi Blok K-18', 'BSD City', 'pppoe', 2, 2, 6, 2, 'home.kevint', 'Kvn#1515', '', 'ZTEGC770C302', '74:4D:28:33:44:02', -18.8, 5, 0, 'active', 1, 84.5, 31.2, '2025-08-29'],
                ['NXB-2026-0016', 'Melissa Gunawan', 'melissa.g@gmail.com', '6281210001116', '3674010011220016', 'Cluster Sutera Narada No. 22, Alam Sutera', 'Alam Sutera', 'pppoe', 2, 2, 7, 1, 'home.melissag', 'Mls#1616', '', 'ZTEGC770C303', '74:4D:28:33:44:03', -19.4, 10, 0, 'active', 1, 61.2, 18.0, '2025-09-08'],
                ['NXB-2026-0017', 'Taufik Hidayatullah', 'taufik.h@gmail.com', '6281210001117', '3174010011220017', 'Jl. Cipete Utara No. 41', 'Cipete', 'pppoe', 0, 0, 1, 3, 'home.taufikh', 'Tfk#1717', '', 'ZTEGC901A117', '4C:5E:0C:11:22:17', -22.3, 10, 0, 'isolated', 0, 0.0, 0.0, '2025-09-19'],
                ['NXB-2026-0018', 'Agung Prawira', 'agung.prawira@gmail.com', '6281210001118', '3174010011220018', 'Pondok Indah Townhouse No. 6', 'Pondok Indah', 'pppoe', 2, 0, 3, 2, 'home.agungp', 'Agp#1818', '', 'ZTEGC901A118', '4C:5E:0C:11:22:18', -19.9, 5, 0, 'active', 1, 77.1, 25.4, '2025-10-01'],
                ['NXB-2026-0019', 'Sekolah Coding Nusantara', 'infra@codingnusantara.id', '6281210001119', '3674010011220019', 'Ruko Prominence Blok 38G, Alam Sutera', 'Alam Sutera', 'pppoe', 3, 2, 7, 2, 'biz.codingnus', 'Cdn#1919', '103.145.24.22', 'ZTEGC770C304', '74:4D:28:33:44:04', -18.5, 5, 0, 'active', 1, 165.8, 74.1, '2025-10-12'],
                ['NXB-2026-0020', 'Dian Purnamasari', 'dian.purnama@gmail.com', '6281210001120', '3273010011220020', 'Jl. Setiabudi Tengah No. 14', 'Setiabudi', 'pppoe', 1, 1, 5, 3, 'home.dianp', 'Din#2020', '', 'HWTC8812B206', 'E4:8D:8C:22:33:06', -26.9, 10, 0, 'active', 1, 31.2, 9.5, '2025-10-25'],
                ['NXB-2026-0021', 'Haryanto Kusumo', 'haryanto.k@gmail.com', '6281210001121', '3174010011220021', 'Jl. Kemang Barat No. 102', 'Kemang', 'pppoe', 1, 0, 0, 4, 'home.haryantok', 'Hry#2121', '', 'ZTEGC901A121', '4C:5E:0C:11:22:21', -20.8, 10, 0, 'suspended', 0, 0.0, 0.0, '2025-11-04'],
                ['NXB-2026-0022', 'Bistro & Roastery Senja', 'finance@senjabistro.id', '6281210001122', '3174010011220022', 'Jl. Senopati No. 79, Jakarta Selatan', 'Senopati', 'pppoe', 3, 0, 2, 3, 'biz.senjabistro', 'Snj#2222', '103.145.22.52', 'ZTEGC901A122', '4C:5E:0C:11:22:22', -18.0, 5, 0, 'active', 1, 128.9, 44.3, '2025-11-18'],
                ['NXB-2026-0023', 'Yusuf Ramadhan', 'yusuf.ramadhan@gmail.com', '6281210001123', '3273010011220023', 'Komplek Dago Giri Kav. 8', 'Dago', 'pppoe', 1, 1, 4, 4, 'home.yusufr', 'Ysf#2323', '', 'HWTC8812B207', 'E4:8D:8C:22:33:07', -21.2, 10, 0, 'active', 1, 41.0, 12.8, '2025-12-03'],
                ['NXB-2026-0024', 'Clara Wijaya', 'clara.wijaya@gmail.com', '6281210001124', '3674010011220024', 'BSD City Cluster Mozia Blok M-7', 'BSD City', 'pppoe', 1, 2, 6, 3, 'home.claraw', 'Clr#2424', '', 'ZTEGC770C305', '74:4D:28:33:44:05', -19.6, 5, 0, 'active', 1, 38.7, 11.4, '2026-01-12'],
            ];

            $customerRows = [];
            foreach ($customersSeed as $idx => $c) {
                $pkgId = $pkgIds[$c[8]];
                $cid = $db->insert('customers', [
                    'customer_code' => $c[0], 'full_name' => $c[1], 'email' => $c[2], 'phone' => $c[3],
                    'identity_no' => $c[4], 'address' => $c[5], 'area' => $c[6], 'service_type' => $c[7],
                    'package_id' => $pkgId, 'router_id' => $routerIds[$c[9]], 'odp_id' => $odpIds[$c[10]],
                    'odp_port' => $c[11], 'pppoe_username' => $c[12], 'pppoe_password' => $c[13],
                    'static_ip' => $c[14], 'ont_serial' => $c[15], 'mac_address' => $c[16],
                    'rx_power_dbm' => $c[17], 'billing_day' => $c[18], 'monthly_discount' => $c[19],
                    'status' => $c[20], 'is_online' => $c[21], 'current_rx_mbps' => $c[22],
                    'current_tx_mbps' => $c[23], 'join_date' => $c[24],
                    'isolated_at' => $c[20] === 'isolated' ? date('Y-m-d H:i:s', strtotime('-3 days')) : null,
                    'notes' => 'Pelanggan terdaftar via FTTH Provisioning.',
                    'portal_pin' => '123456',
                    'created_at' => $c[24] . ' 09:00:00',
                ]);
                $customerRows[] = ['id' => $cid, 'pkg_idx' => $c[8], 'pkg_id' => $pkgId, 'status' => $c[20], 'discount' => $c[19], 'billing_day' => $c[18], 'name' => $c[1], 'phone' => $c[3]];
            }

            // 7. Invoices & Payments for the last 6 months (including current month)
            $methods = ['QRIS Otomatis', 'BCA Virtual Account', 'Mandiri Virtual Account', 'Transfer Bank', 'Tunai Loket'];
            $invSeq = 1000;
            $paySeq = 5000;

            for ($m = 5; $m >= 0; $m--) {
                $periodTs = strtotime("first day of -{$m} months");
                $period = date('Y-m', $periodTs);
                $ymCompact = date('Ym', $periodTs);

                foreach ($customerRows as $idx => $cr) {
                    if ($cr['status'] === 'suspended' && $m === 0) {
                        continue;
                    }
                    $pkgPrice = $packages[$cr['pkg_idx']][7];
                    $discount = $cr['discount'];
                    $subtotal = max(0, $pkgPrice - $discount);
                    $tax = round($subtotal * 0.11);
                    $uniqueCode = (($idx * 37 + $m * 13) % 450) + 111;
                    $lateFee = 0;

                    $issueDate = "{$period}-01";
                    $dueDay = str_pad((string) $cr['billing_day'], 2, '0', STR_PAD_LEFT);
                    $dueDate = "{$period}-{$dueDay}";

                    // Determine status: past months mostly paid, isolated customers have overdue unpaid invoices, current month mixed paid/unpaid/overdue
                    $status = 'paid';
                    if ($m === 0) {
                        if ($cr['status'] === 'isolated') {
                            $status = 'overdue';
                            $dueDate = date('Y-m-d', strtotime('-5 days'));
                            $lateFee = 15000;
                        } elseif ($idx % 3 === 0) {
                            $status = 'unpaid';
                            $dueDate = date('Y-m-d', strtotime('+6 days'));
                        } elseif ($idx === 7 || $idx === 19) {
                            $status = 'overdue';
                            $dueDate = date('Y-m-d', strtotime('-4 days'));
                            $lateFee = 15000;
                        }
                    } elseif ($m === 1 && $cr['status'] === 'isolated') {
                        $status = 'overdue';
                        $lateFee = 15000;
                    }

                    $total = $subtotal + $tax + $lateFee + $uniqueCode;
                    $invSeq++;
                    $invNo = "INV/{$ymCompact}/" . str_pad((string) $invSeq, 4, '0', STR_PAD_LEFT);
                    $method = $methods[($idx + $m) % count($methods)];
                    $paidAt = $status === 'paid' ? date('Y-m-d H:i:s', strtotime($issueDate . ' +' . (($idx % 8) + 1) . ' days ' . (9 + ($idx % 9)) . ':15:00')) : null;
                    if ($paidAt && strtotime($paidAt) > time()) {
                        $paidAt = date('Y-m-d H:i:s', strtotime('-' . (($idx % 5) + 1) . ' hours'));
                    }

                    $invId = $db->insert('invoices', [
                        'invoice_no' => $invNo,
                        'customer_id' => $cr['id'],
                        'package_id' => $cr['pkg_id'],
                        'billing_period' => $period,
                        'issue_date' => $issueDate,
                        'due_date' => $dueDate,
                        'subtotal' => $subtotal,
                        'tax_amount' => $tax,
                        'discount_amount' => $discount,
                        'late_fee' => $lateFee,
                        'unique_code' => $uniqueCode,
                        'total_amount' => $total,
                        'paid_amount' => $status === 'paid' ? $total : 0,
                        'status' => $status,
                        'payment_method' => $status === 'paid' ? $method : null,
                        'payment_ref' => $status === 'paid' ? 'TRX' . strtoupper(substr(md5($invNo), 0, 10)) : null,
                        'paid_at' => $paidAt,
                        'notes' => "Tagihan Internet Periode {$period}",
                        'created_at' => $issueDate . ' 00:05:00',
                    ]);

                    if ($status === 'paid') {
                        $paySeq++;
                        $db->insert('payments', [
                            'receipt_no' => "RCP/{$ymCompact}/" . str_pad((string) $paySeq, 4, '0', STR_PAD_LEFT),
                            'invoice_id' => $invId,
                            'customer_id' => $cr['id'],
                            'amount' => $total,
                            'method' => $method,
                            'channel' => str_contains($method, 'QRIS') ? 'Tripay QRIS' : (str_contains($method, 'VA') ? 'Midtrans VA' : 'Manual Finance'),
                            'reference_no' => 'PAY-' . strtoupper(substr(md5($invNo . 'p'), 0, 10)),
                            'received_by' => str_contains($method, 'Tunai') ? 'Siti Rahmawati' : 'Auto Payment Gateway',
                            'notes' => "Pelunasan {$invNo}",
                            'paid_at' => $paidAt,
                            'created_at' => $paidAt,
                        ]);
                    }
                }
            }

            // 8. Operational Expenses (last 6 months)
            $expSeq = 100;
            for ($m = 5; $m >= 0; $m--) {
                $pDate = date('Y-m', strtotime("first day of -{$m} months"));
                $monthlyExp = [
                    ['Bandwidth Upstream', 'Langganan IP Transit 10 Gbps + IIX/OpenIXP', 6500000, 'PT Indosat Fiber / Moratel'],
                    ['Sewa Colocation & POP', 'Colocation Rack Cyber 2 & POP Dago', 2800000, 'Cyber 2 Data Center'],
                    ['Operasional & Teknisi', 'Gaji Tim NOC, Teknisi & BBM Armada', 4200000, 'Internal Payroll'],
                    ['Perangkat & Kabel FO', 'Restock ONT Dual Band, Patchcord & Splitter', 1450000 + ($m * 180000), 'PT FiberTech Indonesia'],
                ];
                foreach ($monthlyExp as $i => $ex) {
                    $expSeq++;
                    $db->insert('expenses', [
                        'expense_no' => 'EXP-' . date('Ym', strtotime($pDate . '-01')) . '-' . $expSeq,
                        'category' => $ex[0],
                        'title' => $ex[1],
                        'amount' => $ex[2],
                        'expense_date' => $pDate . '-' . str_pad((string) (($i + 1) * 4), 2, '0', STR_PAD_LEFT),
                        'vendor' => $ex[3],
                        'payment_method' => 'Transfer Bank',
                        'notes' => 'Pengeluaran rutin bulanan ISP',
                        'created_by' => 'Siti Rahmawati',
                        'created_at' => $pDate . '-05 10:00:00',
                    ]);
                }
            }

            // 9. Hotspot Vouchers
            $vStatuses = ['unused', 'unused', 'unused', 'active', 'active', 'used', 'unused', 'unused', 'used', 'expired'];
            foreach ($vStatuses as $i => $vs) {
                $isWeekly = $i % 3 === 0;
                $code = 'NXB' . strtoupper(substr(md5('voucher_seed_' . $i), 0, 6));
                $db->insert('vouchers', [
                    'batch_code' => 'BATCH-' . date('Ym') . '-01',
                    'code' => $code,
                    'password' => $code,
                    'package_id' => $isWeekly ? $pkgIds[6] : $pkgIds[5],
                    'router_id' => $routerIds[2],
                    'profile_name' => $isWeekly ? 'PROF-HS-7D' : 'PROF-HS-24H',
                    'price' => $isWeekly ? 45000 : 10000,
                    'validity_hours' => $isWeekly ? 168 : 24,
                    'status' => $vs,
                    'used_by_mac' => in_array($vs, ['active', 'used', 'expired'], true) ? 'A4:83:E7:10:20:' . str_pad((string) ($i + 10), 2, '0', STR_PAD_LEFT) : null,
                    'used_at' => in_array($vs, ['active', 'used', 'expired'], true) ? date('Y-m-d H:i:s', strtotime('-' . ($i + 2) . ' hours')) : null,
                    'expires_at' => $vs === 'active' ? date('Y-m-d H:i:s', strtotime('+18 hours')) : null,
                    'created_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
                ]);
            }

            // 10. Support Tickets
            $tickets = [
                [$customerRows[11]['id'], 'LOS Merah / Putus', 'Lampu LOS ONT berkedip merah sejak pagi', 'Redaman tiba-tiba turun di area Setiabudi Regency, mohon pengecekan jalur dropcore.', 'urgent', 'open', 'Budi Santoso', date('Y-m-d H:i:s', strtotime('+3 hours'))],
                [$customerRows[7]['id'], 'Koneksi Lambat / Ping Tinggi', 'Redaman -26.4 dBm menyebabkan packet loss', 'Latency ke server Singapore naik ke 90ms dan streaming buffering.', 'high', 'in_progress', 'Dimas Aditya', date('Y-m-d H:i:s', strtotime('+6 hours'))],
                [$customerRows[19]['id'], 'Redaman Tinggi', 'Sinyal optik melemah pasca hujan lebat', 'Mohon re-splicing konektor SC/APC di ODP-BDG-02.', 'high', 'open', 'Budi Santoso', date('Y-m-d H:i:s', strtotime('+5 hours'))],
                [$customerRows[2]['id'], 'Upgrade Paket', 'Request upgrade ke NexaBiz 200 Mbps', 'Pelanggan ingin tambah bandwidth untuk kebutuhan telemedicine.', 'normal', 'in_progress', 'Raka Pratama', date('Y-m-d H:i:s', strtotime('+24 hours'))],
                [$customerRows[0]['id'], 'Konfigurasi IP Static', 'Permintaan tambahan PTR record & BGP session', 'Sudah dikonfigurasi di CCR2216-CORE-JKT01 dan terverifikasi.', 'normal', 'resolved', 'Dimas Aditya', date('Y-m-d H:i:s', strtotime('-12 hours'))],
            ];
            foreach ($tickets as $i => $t) {
                $db->insert('tickets', [
                    'ticket_no' => 'TKT-' . date('Ymd') . '-' . str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT),
                    'customer_id' => $t[0],
                    'category' => $t[1],
                    'subject' => $t[2],
                    'description' => $t[3],
                    'priority' => $t[4],
                    'status' => $t[5],
                    'assigned_to' => $t[6],
                    'sla_deadline' => $t[7],
                    'resolution_notes' => $t[5] === 'resolved' ? 'Selesai diverifikasi bersama tim IT pelanggan.' : null,
                    'resolved_at' => $t[5] === 'resolved' ? date('Y-m-d H:i:s', strtotime('-14 hours')) : null,
                    'created_at' => date('Y-m-d H:i:s', strtotime('-' . (20 - $i * 3) . ' hours')),
                ]);
            }

            // 11. WhatsApp Templates & Sample Logs
            $templates = [
                ['INVOICE_NEW', 'Tagihan Bulanan Baru', "Halo *{nama}*,\n\nTagihan internet *{isp}* periode *{periode}* telah terbit:\n• No Invoice: {invoice_no}\n• Paket: {paket}\n• Total Bayar: *Rp {total}*\n• Jatuh Tempo: {jatuh_tempo}\n\nBayar cepat via QRIS / VA di Portal Pelanggan:\n{link_portal}\n\nTerima kasih."],
                ['REMINDER_DUE', 'Pengingat Jatuh Tempo', "Yth. *{nama}*,\n\nMengingatkan tagihan internet *{invoice_no}* sebesar *Rp {total}* akan jatuh tempo pada *{jatuh_tempo}*. Mohon segera lakukan pembayaran agar layanan tidak terisolir otomatis."],
                ['ISOLIR_NOTICE', 'Pemberitahuan Isolir Otomatis', "Halo *{nama}*,\n\nLayanan internet Anda ({paket}) saat ini *TERISOLIR SEMENTARA* karena tagihan *{invoice_no}* (Rp {total}) melewati jatuh tempo.\n\nLayanan akan aktif kembali secara otomatis dalam 15 detik setelah pembayaran diterima."],
                ['PAYMENT_SUCCESS', 'Konfirmasi Pembayaran Lunas', "Terima kasih *{nama}*! Pembayaran tagihan *{invoice_no}* sebesar *Rp {total}* telah *LUNAS*.\nStatus layanan: *AKTIF*. Kuitansi digital tersedia di {link_portal}."],
            ];
            foreach ($templates as [$code, $name, $body]) {
                $db->insert('wa_templates', [
                    'code' => $code, 'name' => $name, 'body' => $body, 'updated_at' => $now,
                ]);
            }

            $db->insert('wa_logs', [
                'customer_id' => $customerRows[6]['id'],
                'recipient_name' => $customerRows[6]['name'],
                'phone' => $customerRows[6]['phone'],
                'template_code' => 'ISOLIR_NOTICE',
                'message' => 'Notifikasi Auto-Isolir dikirim untuk tagihan melewati jatuh tempo.',
                'status' => 'delivered',
                'provider_response' => '{"status":true,"detail":"delivered via WA Cloud"}',
                'sent_at' => date('Y-m-d H:i:s', strtotime('-3 hours')),
            ]);
            $db->insert('wa_logs', [
                'customer_id' => $customerRows[0]['id'],
                'recipient_name' => $customerRows[0]['name'],
                'phone' => $customerRows[0]['phone'],
                'template_code' => 'PAYMENT_SUCCESS',
                'message' => 'Konfirmasi pelunasan invoice periode berjalan.',
                'status' => 'delivered',
                'provider_response' => '{"status":true,"detail":"delivered via WA Cloud"}',
                'sent_at' => date('Y-m-d H:i:s', strtotime('-6 hours')),
            ]);

            // 12. Initial Audit Logs
            $db->insert('audit_logs', [
                'user_id' => 1, 'actor_name' => 'NexaBill AutoEngine', 'action' => 'SYSTEM_INIT',
                'entity_type' => 'system', 'entity_id' => null,
                'details' => 'Inisialisasi NexaBill ISP Pro Enterprise berhasil dengan 24 pelanggan, 3 Router MikroTik, dan 8 Node ODP FTTH.',
                'ip_address' => '127.0.0.1', 'created_at' => $now,
            ]);

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    private static function ensureRadiusSeeded(Database $db): void
    {
        $now = date('Y-m-d H:i:s');

        // Ensure RADIUS settings exist
        $existingRadIpRow = $db->queryOne("SELECT setting_value FROM settings WHERE setting_key = 'radius_server_ip'");
        $defaultPubIp = $existingRadIpRow ? trim((string) $existingRadIpRow['setting_value']) : '103.145.22.10';
        $radSettings = [
            ['radius_enabled', '1', 'radius'],
            ['radius_server_ip', $defaultPubIp, 'radius'],
            ['radius_connection_mode', 'both', 'radius'],
            ['radius_public_ip', $defaultPubIp, 'radius'],
            ['radius_vpn_ip', '10.218.40.1', 'radius'],
            ['radius_vpn_type', 'sstp', 'radius'],
            ['radius_vpn_subnet', '10.218.40.0/24', 'radius'],
            ['radius_vpn_port', '51820', 'radius'],
            ['radius_auth_port', '1812', 'radius'],
            ['radius_acct_port', '1813', 'radius'],
            ['radius_coa_port', '3799', 'radius'],
            ['radius_default_secret', 'EXRadiusSecret2026!EXRadius', 'radius'],
            ['radius_isolir_pool', 'POOL-ISOLIR', 'radius'],
            ['radius_isolir_rate', '128k/128k', 'radius'],
            ['radius_interim_interval', '300', 'radius'],
        ];
        foreach ($radSettings as [$k, $v, $g]) {
            $ex = $db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $k]);
            if (!$ex) {
                $db->insert('settings', [
                    'setting_key' => $k, 'setting_value' => $v, 'setting_group' => $g, 'updated_at' => $now,
                ]);
            }
        }

        $nasCnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM nas')['c'] ?? 0);
        if ($nasCnt > 0) {
            return;
        }

        $db->beginTransaction();
        try {
            // 1. Sync Routers -> NAS table
            $routers = $db->query('SELECT * FROM routers ORDER BY id ASC');
            $routerIpMap = [];
            foreach ($routers as $r) {
                $routerIpMap[$r['id']] = $r['host'];
                $db->insert('nas', [
                    'nasname' => $r['host'],
                    'shortname' => $r['name'],
                    'type' => 'mikrotik',
                    'ports' => 1812,
                    'secret' => 'EXRadiusSecret2026!EXRadius',
                    'server' => 'default',
                    'community' => 'public',
                    'description' => $r['location'] ?: 'MikroTik Core NAS',
                    'coa_port' => 3799,
                    'router_id' => $r['id'],
                    'mode' => 'live',
                    'status' => $r['status'] ?? 'offline',
                    'created_at' => $now,
                ]);
            }

            // 2. Sync Packages -> radgroupcheck & radgroupreply + ISOLIR-EXPIRED group
            $packages = $db->query('SELECT * FROM packages ORDER BY id ASC');
            foreach ($packages as $p) {
                $grp = $p['mikrotik_profile'] ?: ('PROF-' . $p['code']);
                $rate = "{$p['speed_up_mbps']}M/{$p['speed_down_mbps']}M";
                if (!empty($p['burst_limit'])) {
                    $rate .= " {$p['burst_limit']} 0/0 10/10 8";
                }
                $db->insert('radgroupcheck', ['groupname' => $grp, 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => '1']);
                $db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => $rate]);
                $db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Framed-Pool', 'op' => ':=', 'value' => $p['category'] === 'hotspot' ? 'POOL-HOTSPOT' : 'POOL-PPPOE']);
                $db->insert('radgroupreply', ['groupname' => $grp, 'attribute' => 'Acct-Interim-Interval', 'op' => ':=', 'value' => '300']);
            }
            // ISOLIR-EXPIRED Group
            $db->insert('radgroupcheck', ['groupname' => 'ISOLIR-EXPIRED', 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => '1']);
            $db->insert('radgroupreply', ['groupname' => 'ISOLIR-EXPIRED', 'attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '128k/128k']);
            $db->insert('radgroupreply', ['groupname' => 'ISOLIR-EXPIRED', 'attribute' => 'Framed-Pool', 'op' => ':=', 'value' => 'POOL-ISOLIR']);
            $db->insert('radgroupreply', ['groupname' => 'ISOLIR-EXPIRED', 'attribute' => 'Mikrotik-Address-List', 'op' => ':=', 'value' => 'ISOLIR']);

            // 3. Sync Customers -> radcheck, radreply, radusergroup + initial radacct & radpostauth
            $customers = $db->query(
                'SELECT c.*, p.mikrotik_profile FROM customers c LEFT JOIN packages p ON p.id = c.package_id ORDER BY c.id ASC'
            );
            foreach ($customers as $idx => $c) {
                if (empty($c['pppoe_username'])) {
                    continue;
                }
                $u = $c['pppoe_username'];
                $db->insert('radcheck', ['username' => $u, 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => $c['pppoe_password'] ?: 'Nxb#1234']);
                $db->insert('radcheck', ['username' => $u, 'attribute' => 'Simultaneous-Use', 'op' => ':=', 'value' => '1']);
                if ($c['status'] === 'suspended' || $c['status'] === 'terminated') {
                    $db->insert('radcheck', ['username' => $u, 'attribute' => 'Auth-Type', 'op' => ':=', 'value' => 'Reject']);
                }
                if (!empty($c['static_ip'])) {
                    $db->insert('radreply', ['username' => $u, 'attribute' => 'Framed-IP-Address', 'op' => ':=', 'value' => $c['static_ip']]);
                }
                $grp = $c['status'] === 'isolated' ? 'ISOLIR-EXPIRED' : ($c['mikrotik_profile'] ?: 'PROF-HOME-50M');
                $db->insert('radusergroup', ['username' => $u, 'groupname' => $grp, 'priority' => 1]);

                $nasIp = $routerIpMap[$c['router_id']] ?? '103.145.22.1';
                $framedIp = !empty($c['static_ip']) ? $c['static_ip'] : ('10.200.' . (($idx % 4) + 1) . '.' . (10 + $idx));

                // Active / Recent radacct session
                $sessionSecs = ($idx + 2) * 14200 + rand(300, 3500);
                $dlBytes = (int) (($idx + 3) * 18500000000 + rand(100000000, 900000000)); // ~18GB - 450GB
                $ulBytes = (int) ($dlBytes * 0.24);
                $isOnline = (int) $c['is_online'] === 1;

                $db->insert('radacct', [
                    'acctsessionid' => strtoupper(substr(md5('sess_' . $u), 0, 12)),
                    'acctuniqueid' => md5('uniq_' . $u . '_' . date('Ym')),
                    'username' => $u,
                    'realm' => 'nexanet.id',
                    'nasipaddress' => $nasIp,
                    'nasportid' => 'ether' . (($idx % 4) + 1) . '-vlan' . (100 + ($idx % 10)),
                    'nasporttype' => 'Ethernet',
                    'acctstarttime' => date('Y-m-d H:i:s', time() - $sessionSecs),
                    'acctupdatetime' => $isOnline ? date('Y-m-d H:i:s', time() - rand(15, 240)) : date('Y-m-d H:i:s', time() - 7200),
                    'acctstoptime' => $isOnline ? null : date('Y-m-d H:i:s', time() - 7200),
                    'acctsessiontime' => $sessionSecs,
                    'acctauthentic' => 'RADIUS',
                    'acctinputoctets' => $ulBytes,
                    'acctoutputoctets' => $dlBytes,
                    'calledstationid' => 'PPPOE-SRV-' . (($idx % 3) + 1),
                    'callingstationid' => $c['mac_address'] ?: '4C:5E:0C:11:22:01',
                    'acctterminatecause' => $isOnline ? '' : ($c['status'] === 'isolated' ? 'Admin-Reset (CoA Isolir)' : 'User-Request'),
                    'servicetype' => 'Framed-User',
                    'framedprotocol' => 'PPP',
                    'framedipaddress' => $framedIp,
                ]);

                // Auth Log (radpostauth)
                $reply = ($c['status'] === 'suspended') ? 'Access-Reject' : 'Access-Accept';
                $reason = $c['status'] === 'suspended' ? 'Account Suspended (Auth-Type Reject)' : ($c['status'] === 'isolated' ? 'Assigned Group ISOLIR-EXPIRED' : 'OK — Group ' . $grp);
                $db->insert('radpostauth', [
                    'username' => $u,
                    'pass' => '********',
                    'reply' => $reply,
                    'nasipaddress' => $nasIp,
                    'reject_reason' => $reason,
                    'authdate' => date('Y-m-d H:i:s', time() - (($idx + 1) * 420)),
                ]);
            }

            // Sample extra Access-Reject events for realism
            $db->insert('radpostauth', [
                'username' => 'home.unknown99', 'pass' => '********', 'reply' => 'Access-Reject',
                'nasipaddress' => '103.145.22.1', 'reject_reason' => 'User Not Found in radcheck',
                'authdate' => date('Y-m-d H:i:s', time() - 900),
            ]);
            $db->insert('radpostauth', [
                'username' => 'home.rezam', 'pass' => '********', 'reply' => 'Access-Reject',
                'nasipaddress' => '103.145.22.1', 'reject_reason' => 'Simultaneous-Use Limit (1) Exceeded',
                'authdate' => date('Y-m-d H:i:s', time() - 1800),
            ]);

            // 4. Sync Vouchers -> radcheck, radreply, radusergroup
            $vouchers = $db->query('SELECT * FROM vouchers');
            foreach ($vouchers as $v) {
                $db->insert('radcheck', ['username' => $v['code'], 'attribute' => 'Cleartext-Password', 'op' => ':=', 'value' => $v['password']]);
                $db->insert('radreply', ['username' => $v['code'], 'attribute' => 'Session-Timeout', 'op' => ':=', 'value' => (string) (((int) $v['validity_hours']) * 3600)]);
                $db->insert('radusergroup', ['username' => $v['code'], 'groupname' => $v['profile_name'] ?: 'PROF-HS-24H', 'priority' => 1]);
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    private static function ensurePaymentGatewaySeeded(Database $db): void
    {
        $now = date('Y-m-d H:i:s');

        $pgSettings = [
            ['pg_active_provider', 'tripay', 'gateway'],
            ['pg_mode', 'sandbox', 'gateway'],
            ['pg_expiry_hours', '24', 'gateway'],
            ['pg_fee_bearer', 'customer', 'gateway'],
            ['pg_tripay_merchant_code', 'T99881', 'gateway'],
            ['pg_tripay_api_key', 'DEV-NXB-TRIPAY-APIKEY-2026', 'gateway'],
            ['pg_tripay_private_key', 'NXB-PRIVATE-SECRET-2026', 'gateway'],
            ['pg_midtrans_merchant_id', 'G882910221', 'gateway'],
            ['pg_midtrans_client_key', 'SB-Mid-client-NexaBill2026', 'gateway'],
            ['pg_midtrans_server_key', 'SB-Mid-server-NexaBill2026', 'gateway'],
            ['pg_xendit_secret_key', 'xnd_development_nexabill_2026', 'gateway'],
            ['pg_xendit_callback_token', 'xnd_cb_nexabill_token_2026', 'gateway'],
            ['pg_duitku_merchant_code', 'DS99201', 'gateway'],
            ['pg_duitku_api_key', 'DUITKU-DEMO-KEY-2026', 'gateway'],
        ];
        foreach ($pgSettings as [$k, $v, $g]) {
            $ex = $db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $k]);
            if (!$ex) {
                $db->insert('settings', [
                    'setting_key' => $k, 'setting_value' => $v, 'setting_group' => $g, 'updated_at' => $now,
                ]);
            }
        }

        $chCnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM payment_gateway_channels')['c'] ?? 0);
        if ($chCnt > 0) {
            return;
        }

        $channels = [
            ['QRIS',      'QRIS Instan (All Bank & E-Wallet)', 'QRIS',            750,  0.70, 'customer', 1, 1],
            ['BCAVA',     'BCA Virtual Account',               'Virtual Account', 4000, 0.00, 'customer', 1, 2],
            ['MANDIRIVA', 'Mandiri Virtual Account',           'Virtual Account', 4000, 0.00, 'customer', 1, 3],
            ['BRIVA',     'BRI Virtual Account',               'Virtual Account', 4000, 0.00, 'customer', 1, 4],
            ['BNIVA',     'BNI Virtual Account',               'Virtual Account', 4000, 0.00, 'customer', 1, 5],
            ['PERMATAVA', 'Permata Virtual Account',           'Virtual Account', 4000, 0.00, 'customer', 1, 6],
            ['DANA',      'DANA E-Wallet',                     'E-Wallet',        0,    1.50, 'customer', 1, 7],
            ['OVO',       'OVO E-Wallet',                      'E-Wallet',        0,    2.00, 'customer', 1, 8],
            ['SHOPEEPAY', 'ShopeePay',                         'E-Wallet',        0,    2.00, 'customer', 1, 9],
            ['ALFAMART',  'Alfamart / Alfamidi',               'Retail',          5000, 0.00, 'customer', 1, 10],
            ['INDOMARET', 'Indomaret',                         'Retail',          5000, 0.00, 'customer', 1, 11],
        ];
        foreach ($channels as $ch) {
            $db->insert('payment_gateway_channels', [
                'code' => $ch[0], 'name' => $ch[1], 'channel_group' => $ch[2],
                'fee_flat' => $ch[3], 'fee_percent' => $ch[4], 'fee_bearer' => $ch[5],
                'is_active' => $ch[6], 'sort_order' => $ch[7],
            ]);
        }

        // Seed 3 sample transactions (2 PAID + 1 PENDING ready to test webhook!)
        $samplePaid = $db->query("SELECT id, invoice_no, customer_id, total_amount, paid_at FROM invoices WHERE status = 'paid' ORDER BY id DESC LIMIT 2");
        foreach ($samplePaid as $idx => $inv) {
            $ref = 'NXPG-' . date('Ymd') . '-' . strtoupper(substr(md5('pg_paid_' . $inv['id']), 0, 6));
            $chCode = $idx === 0 ? 'QRIS' : 'BCAVA';
            $chName = $idx === 0 ? 'QRIS Instan (All Bank & E-Wallet)' : 'BCA Virtual Account';
            $fee = $idx === 0 ? round(750 + ($inv['total_amount'] * 0.007)) : 4000;
            $payCode = $idx === 0 ? 'QRIS-DYNAMIC' : ('88209' . str_pad((string) ($inv['customer_id'] * 123456), 11, '0', STR_PAD_LEFT));
            $db->insert('payment_gateway_transactions', [
                'reference' => $ref,
                'merchant_ref' => $inv['invoice_no'],
                'invoice_id' => $inv['id'],
                'customer_id' => $inv['customer_id'],
                'provider' => 'tripay',
                'channel_code' => $chCode,
                'channel_name' => $chName,
                'amount' => $inv['total_amount'],
                'fee_amount' => $fee,
                'total_pay' => $inv['total_amount'] + $fee,
                'pay_code' => $payCode,
                'qr_string' => $idx === 0 ? "00020101021226610014ID.CO.NEXANET.WWW0118936009143{$ref}5204481453033605802ID5914NEXANET FIBER6007JAKARTA6304A1B2" : null,
                'checkout_url' => "pay.php?ref={$ref}",
                'status' => 'PAID',
                'expired_at' => date('Y-m-d H:i:s', strtotime('+24 hours')),
                'paid_at' => $inv['paid_at'] ?: $now,
                'callback_payload' => json_encode(['reference' => $ref, 'status' => 'PAID', 'payment_method' => $chCode]),
                'created_at' => $inv['paid_at'] ?: $now,
            ]);
            $db->insert('payment_webhook_logs', [
                'provider' => 'tripay',
                'reference' => $ref,
                'event' => 'payment_status.PAID',
                'signature_valid' => 1,
                'http_status' => 200,
                'payload' => json_encode(['reference' => $ref, 'merchant_ref' => $inv['invoice_no'], 'status' => 'PAID', 'total_amount' => $inv['total_amount'] + $fee]),
                'response' => json_encode(['success' => true, 'message' => 'Invoice settled & synced']),
                'received_at' => $inv['paid_at'] ?: $now,
            ]);
        }

        $sampleUnpaid = $db->queryOne("SELECT id, invoice_no, customer_id, total_amount FROM invoices WHERE status IN ('overdue','unpaid') ORDER BY CASE WHEN status='overdue' THEN 0 ELSE 1 END, id DESC LIMIT 1");
        if ($sampleUnpaid) {
            $ref = 'NXPG-' . date('Ymd') . '-LIVE01';
            $fee = 4000;
            $db->insert('payment_gateway_transactions', [
                'reference' => $ref,
                'merchant_ref' => $sampleUnpaid['invoice_no'],
                'invoice_id' => $sampleUnpaid['id'],
                'customer_id' => $sampleUnpaid['customer_id'],
                'provider' => 'tripay',
                'channel_code' => 'BCAVA',
                'channel_name' => 'BCA Virtual Account',
                'amount' => $sampleUnpaid['total_amount'],
                'fee_amount' => $fee,
                'total_pay' => $sampleUnpaid['total_amount'] + $fee,
                'pay_code' => '8820900074519822',
                'qr_string' => null,
                'checkout_url' => "pay.php?ref={$ref}",
                'status' => 'PENDING',
                'expired_at' => date('Y-m-d H:i:s', strtotime('+24 hours')),
                'paid_at' => null,
                'callback_payload' => null,
                'created_at' => $now,
            ]);
        }
    }

    public static function ensureColumnExists(Database $db, string $table, string $column, string $definition): void
    {
        if ($db->driver() === 'mysql') {
            $exists = $db->queryOne(
                'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                [':t' => $table, ':c' => $column]
            );
            if (!$exists) {
                $db->pdo()->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            }
        } else {
            $cols = $db->query("PRAGMA table_info({$table})");
            $names = array_column($cols, 'name');
            if (!in_array($column, $names, true)) {
                $db->pdo()->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
            }
        }
    }

    private static function ensureMultiPopSeeded(Database $db): void
    {
        $now = date('Y-m-d H:i:s');
        $popCnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM pops')['c'] ?? 0);

        if ($popCnt === 0) {
            $seedPops = [
                ['POP-JKT01', 'POP Cyber 2 Jakarta Selatan', 'Jakarta Selatan', 'Menara Cyber 2 Lt. 18, Jl. H.R. Rasuna Said, Kuningan', 'Raka Pratama', '081188001001', 'Indosat Fiber + OpenIXP / IIX', 10, 'online', 'Core POP Nasional & Data Center Utama'],
                ['POP-BDG01', 'POP Dago Bandung Utara', 'Bandung', 'Jl. Ir. H. Juanda No. 180, Dago, Bandung', 'Dedi Kurniawan', '081188002002', 'Moratelindo Metro-E + Backup Telkom', 5, 'online', 'POP Distribusi Regional Jawa Barat'],
                ['POP-BSD01', 'POP BSD City Tangerang', 'Tangerang Selatan', 'Green Office Park 9, BSD City, Tangerang', 'Andi Wijaya', '081188003003', 'Biznet Metro + Link Redundant JKT01', 5, 'online', 'POP Cluster Premium BSD & Alam Sutera'],
            ];
            foreach ($seedPops as $p) {
                $db->insert('pops', [
                    'code' => $p[0], 'name' => $p[1], 'city' => $p[2], 'address' => $p[3],
                    'pic_name' => $p[4], 'pic_phone' => $p[5], 'uplink_provider' => $p[6],
                    'backbone_gbps' => $p[7], 'status' => $p[8], 'notes' => $p[9], 'created_at' => $now,
                ]);
            }
        }

        $jkt = $db->queryOne("SELECT id FROM pops WHERE code = 'POP-JKT01'");
        $bdg = $db->queryOne("SELECT id FROM pops WHERE code = 'POP-BDG01'");
        $bsd = $db->queryOne("SELECT id FROM pops WHERE code = 'POP-BSD01'");
        $jktId = (int) ($jkt['id'] ?? 1);
        $bdgId = (int) ($bdg['id'] ?? 2);
        $bsdId = (int) ($bsd['id'] ?? 3);

        // Backfill Routers -> POP
        $db->execute("UPDATE routers SET pop_id = :pid WHERE pop_id IS NULL AND (name LIKE '%JKT%' OR location LIKE '%Jakarta%')", [':pid' => $jktId]);
        $db->execute("UPDATE routers SET pop_id = :pid WHERE pop_id IS NULL AND (name LIKE '%BDG%' OR location LIKE '%Bandung%')", [':pid' => $bdgId]);
        $db->execute("UPDATE routers SET pop_id = :pid WHERE pop_id IS NULL AND (name LIKE '%BSD%' OR location LIKE '%BSD%' OR location LIKE '%Tangerang%')", [':pid' => $bsdId]);
        $db->execute("UPDATE routers SET pop_id = :pid WHERE pop_id IS NULL", [':pid' => $jktId]);

        // Backfill ODP Nodes -> POP
        $db->execute("UPDATE odp_nodes SET pop_id = :pid WHERE pop_id IS NULL AND code LIKE '%JKS%'", [':pid' => $jktId]);
        $db->execute("UPDATE odp_nodes SET pop_id = :pid WHERE pop_id IS NULL AND code LIKE '%BDG%'", [':pid' => $bdgId]);
        $db->execute("UPDATE odp_nodes SET pop_id = :pid WHERE pop_id IS NULL AND code LIKE '%BSD%'", [':pid' => $bsdId]);
        $db->execute("UPDATE odp_nodes SET pop_id = :pid WHERE pop_id IS NULL", [':pid' => $jktId]);

        // Backfill Customers -> inherit POP from router
        $routers = $db->query('SELECT id, pop_id FROM routers');
        foreach ($routers as $r) {
            if (!empty($r['pop_id'])) {
                $db->execute('UPDATE customers SET pop_id = :pid WHERE pop_id IS NULL AND router_id = :rid', [':pid' => $r['pop_id'], ':rid' => $r['id']]);
            }
        }
        $db->execute('UPDATE customers SET pop_id = :pid WHERE pop_id IS NULL', [':pid' => $jktId]);

        // Backfill Expenses across POPs so Per-POP P&L is realistic
        $nullExp = $db->query('SELECT id FROM expenses WHERE pop_id IS NULL ORDER BY id ASC');
        $popCycle = [$jktId, $bdgId, $bsdId, $jktId];
        foreach ($nullExp as $idx => $ex) {
            $db->update('expenses', ['pop_id' => $popCycle[$idx % count($popCycle)]], 'id = :id', [':id' => $ex['id']]);
        }

        // Seed demo branch admin locked to POP-BDG01 if not present
        $branchUser = $db->queryOne("SELECT id FROM users WHERE username = 'cabang_bdg'");
        if (!$branchUser) {
            $db->insert('users', [
                'username' => 'cabang_bdg',
                'full_name' => 'Dedi Kurniawan (Cabang Bandung)',
                'email' => 'bandung@vizbill.id',
                'password_hash' => password_hash('cabang123', PASSWORD_BCRYPT),
                'role' => 'admin',
                'phone' => '081188002002',
                'avatar_color' => '#f59e0b',
                'pop_id' => $bdgId,
                'is_active' => 1,
                'created_at' => $now,
            ]);
        }
    }

    private static function ensureBillingCycleSeeded(Database $db): void
    {
        $now = date('Y-m-d H:i:s');
        $cycleSettings = [
            ['cycle_default_type', 'fixed_date', 'cycle'],
            ['cycle_default_payment_mode', 'prepaid', 'cycle'],
            ['cycle_default_payment_method', 'gateway_qris', 'cycle'],
            ['cycle_prorata_mode', 'daily_exact', 'cycle'],
            ['cycle_prorata_cutoff_day', '25', 'cycle'],
            ['cycle_prorata_rounding', '0', 'cycle'],
            ['cycle_issue_day', '1', 'cycle'],
            ['cycle_due_day', '10', 'cycle'],
            ['cycle_reminder_h3', '3', 'cycle'],
            ['cycle_grace_days', '3', 'cycle'],
            ['cycle_late_fee_type', 'flat', 'cycle'],
            ['cycle_late_fee_value', '15000', 'cycle'],
            ['cycle_suspend_after_days', '30', 'cycle'],
            ['cycle_prorata_enabled', '1', 'cycle'],
            ['cycle_auto_deposit_enabled', '1', 'cycle'],
            ['cycle_auto_reminder_enabled', '1', 'cycle'],
            ['cycle_auto_isolir_enabled', '1', 'cycle'],
            ['cycle_auto_suspend_enabled', '1', 'cycle'],
            ['cycle_cron_time', '06:00', 'cycle'],
        ];
        foreach ($cycleSettings as [$k, $v, $g]) {
            $ex = $db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $k]);
            if (!$ex) {
                $db->insert('settings', [
                    'setting_key' => $k, 'setting_value' => $v, 'setting_group' => $g, 'updated_at' => $now,
                ]);
            }
        }

        $runCnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM billing_cycle_runs')['c'] ?? 0);
        if ($runCnt > 0) {
            return;
        }

        // Mark VIP corporate customer (#1) as auto_isolir_exempt + give sample deposits
        $db->execute("UPDATE customers SET auto_isolir_exempt = 1, credit_balance = 1500000 WHERE id = 1");
        $db->execute("UPDATE customers SET credit_balance = 650000, billing_cycle_type = 'anniversary' WHERE id = 3");
        $db->execute("UPDATE customers SET promise_to_pay_until = :d WHERE id = 8", [':d' => date('Y-m-d', strtotime('+4 days'))]);

        $db->insert('customer_deposit_logs', [
            'customer_id' => 1, 'tx_type' => 'topup', 'amount' => 1500000, 'balance_after' => 1500000,
            'reference' => 'DEP-INIT-001', 'notes' => 'Deposit saldo retainer korporat VIP',
            'actor_name' => 'Siti Rahmawati', 'created_at' => date('Y-m-d H:i:s', strtotime('-5 days')),
        ]);
        $db->insert('customer_deposit_logs', [
            'customer_id' => 3, 'tx_type' => 'topup', 'amount' => 650000, 'balance_after' => 650000,
            'reference' => 'DEP-INIT-002', 'notes' => 'Saldo deposit otomatis bulanan',
            'actor_name' => 'Siti Rahmawati', 'created_at' => date('Y-m-d H:i:s', strtotime('-3 days')),
        ]);

        $db->insert('billing_cycle_runs', [
            'run_code' => 'CYC-' . date('Ymd') . '-AUTO01',
            'trigger_mode' => 'cron',
            'is_dry_run' => 0,
            'period' => date('Y-m'),
            'pop_id' => null,
            'invoices_generated' => 23,
            'auto_paid_deposit' => 2,
            'reminders_sent' => 7,
            'late_fees_applied' => 3,
            'customers_isolated' => 3,
            'skipped_promise_vip' => 2,
            'customers_suspended' => 0,
            'actor_name' => 'VizBill Cron Scheduler',
            'details_json' => json_encode([
                ['stage' => 'INVOICE_GEN', 'msg' => '23 invoice periode berjalan diterbitkan otomatis'],
                ['stage' => 'AUTO_DEPOSIT', 'msg' => '2 tagihan dilunasi otomatis dari saldo deposit pelanggan'],
                ['stage' => 'REMINDER_H3', 'msg' => '7 pengingat H-3 & H-0 terkirim via WhatsApp dengan link QRIS'],
                ['stage' => 'PROMISE_VIP', 'msg' => '2 pelanggan dilewati isolir (1 VIP Exempt, 1 Janji Bayar aktif)'],
            ], JSON_UNESCAPED_UNICODE),
            'executed_at' => date('Y-m-d 06:00:00'),
        ]);
    }

    private static function ensurePayrollSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM employees')['c'] ?? 0);
        if ($cnt > 0) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $period = date('Y-m');
        $jktId = (int) (($db->queryOne("SELECT id FROM pops WHERE code = 'POP-JKT01'")['id'] ?? 1));
        $bdgId = (int) (($db->queryOne("SELECT id FROM pops WHERE code = 'POP-BDG01'")['id'] ?? 2));
        $bsdId = (int) (($db->queryOne("SELECT id FROM pops WHERE code = 'POP-BSD01'")['id'] ?? 3));

        $seedEmps = [
            ['EMP-2026-001', 'Raka Pratama', '3174011002900001', '09.111.222.3-402.000', 'raka@vizbill.id', '6281188001001', 'Manajemen', 'Head of ISP Operations', 'Tetap', $jktId, 'BCA', '8820112201', 'Raka Pratama', 12500000, 2500000, 1000000, 750000, 1.0, 2.0, 'K/1', '2024-01-10'],
            ['EMP-2026-002', 'Dimas Aditya', '3174011505940002', '09.111.222.4-402.000', 'dimas@vizbill.id', '6281188001002', 'NOC & Jaringan', 'Senior NOC & BGP Engineer', 'Tetap', $jktId, 'Mandiri', '124000991102', 'Dimas Aditya', 8500000, 1500000, 750000, 650000, 1.0, 2.0, 'TK/0', '2024-03-01'],
            ['EMP-2026-003', 'Siti Rahmawati', '3174012208950003', '09.111.222.5-402.000', 'siti@vizbill.id', '6281188001003', 'Finance & Billing', 'Finance & Billing Supervisor', 'Tetap', $jktId, 'BCA', '8820112203', 'Siti Rahmawati', 7200000, 1000000, 600000, 600000, 1.0, 2.0, 'K/0', '2024-04-15'],
            ['EMP-2026-004', 'Budi Santoso', '3273010904960004', '09.111.222.6-402.000', 'budi@vizbill.id', '6281188001004', 'Teknisi Lapangan', 'Lead FTTH & Splicing Technician', 'Tetap', $bdgId, 'BRI', '002901004412', 'Budi Santoso', 5600000, 650000, 900000, 600000, 1.0, 2.0, 'K/2', '2024-06-01'],
            ['EMP-2026-005', 'Dedi Kurniawan', '3273011807920005', '09.111.222.7-402.000', 'dedi@vizbill.id', '6281188002002', 'Manajemen', 'Branch Manager POP Bandung', 'Tetap', $bdgId, 'BCA', '8820112205', 'Dedi Kurniawan', 8800000, 1500000, 800000, 650000, 1.0, 2.0, 'K/1', '2024-07-10'],
            ['EMP-2026-006', 'Andi Wijaya', '3674012503970006', '09.111.222.8-402.000', 'andi@vizbill.id', '6281188003003', 'Sales & Marketing', 'Account Executive & Kolektor BSD', 'Kontrak', $bsdId, 'BNI', '0412889906', 'Andi Wijaya', 5200000, 500000, 850000, 550000, 1.0, 2.0, 'TK/0', '2025-01-15'],
        ];

        $empIds = [];
        foreach ($seedEmps as $e) {
            $empIds[] = $db->insert('employees', [
                'employee_code' => $e[0], 'full_name' => $e[1], 'nik_ktp' => $e[2], 'npwp' => $e[3],
                'email' => $e[4], 'phone' => $e[5], 'department' => $e[6], 'position' => $e[7],
                'employment_type' => $e[8], 'pop_id' => $e[9], 'bank_name' => $e[10], 'bank_account' => $e[11],
                'bank_holder' => $e[12], 'base_salary' => $e[13], 'position_allowance' => $e[14],
                'transport_allowance' => $e[15], 'meal_allowance' => $e[16], 'bpjs_kesehatan_pct' => $e[17],
                'bpjs_tk_pct' => $e[18], 'ptkp_status' => $e[19], 'join_date' => $e[20],
                'status' => 'active', 'created_at' => $now,
            ]);
        }

        // Seed realistic Incentives & Deductions for current period
        $adjs = [
            [$empIds[1], $period, 'incentive', 'Bonus SLA Tiket NOC', 'Bonus Zero-Downtime Core Backbone 99.98%', 750000, 'Target SLA bulanan tercapai'],
            [$empIds[1], $period, 'incentive', 'Uang Lembur / Standby', 'Standby Maintenance BGP & Upgrade Firmware CCR (6 Jam)', 450000, 'Lembur akhir pekan'],
            [$empIds[3], $period, 'incentive', 'Insentif Pasang Baru (PSB)', 'Insentif 8 Instalasi Baru FTTH + Splicing ODP', 800000, '8 x Rp 100.000'],
            [$empIds[3], $period, 'deduction', 'Potongan Kasbon / Pinjaman', 'Cicilan Kasbon Karyawan (Ke-2 dari 4)', 500000, 'Potongan rutin kasbon'],
            [$empIds[5], $period, 'incentive', 'Komisi Kolektor / Sales', 'Komisi Akuisisi 3 Pelanggan Corporate/Biz BSD', 950000, 'Closing paket Biz & Dedicated'],
            [$empIds[5], $period, 'deduction', 'Potongan Telat / Absensi', 'Keterlambatan Absensi (2 Hari)', 100000, '2 x Rp 50.000'],
            [$empIds[2], $period, 'incentive', 'Bonus Target Koleksi', 'Collection Rate > 90% Periode Berjalan', 500000, 'Apresiasi tim Finance'],
        ];
        foreach ($adjs as $a) {
            $db->insert('payroll_adjustments', [
                'employee_id' => $a[0], 'period' => $a[1], 'adj_type' => $a[2], 'category' => $a[3],
                'title' => $a[4], 'amount' => $a[5], 'notes' => $a[6], 'created_by' => 'Raka Pratama', 'created_at' => $now,
            ]);
        }
    }

    private static function ensurePsbSeeded(Database $db): void
    {
        $now = date('Y-m-d H:i:s');
        if (!$db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'default_tech_install_fee'")) {
            $db->insert('settings', ['setting_key' => 'default_tech_install_fee', 'setting_value' => '100000', 'setting_group' => 'payroll', 'updated_at' => $now]);
        }
        $flag = $db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'psb_seeded_v1'");
        if ($flag) {
            return;
        }
        // Realistic default PSB fees per package tier (with Home 100M & Corp 500M featuring Free Installation Promo!)
        $db->execute("UPDATE packages SET installation_fee = 250000, free_installation = 0 WHERE code IN ('HOME-30', 'HOME-50')");
        $db->execute("UPDATE packages SET installation_fee = 0, free_installation = 1 WHERE code IN ('HOME-100')");
        $db->execute("UPDATE packages SET installation_fee = 500000, free_installation = 0 WHERE code IN ('BIZ-200')");
        $db->execute("UPDATE packages SET installation_fee = 0, free_installation = 1 WHERE code IN ('CORP-500')");
        $db->execute("UPDATE packages SET installation_fee = 0, free_installation = 1 WHERE category = 'hotspot'");

        $db->insert('settings', ['setting_key' => 'default_installation_fee', 'setting_value' => '250000', 'setting_group' => 'billing', 'updated_at' => $now]);
        $db->insert('settings', ['setting_key' => 'default_booking_fee', 'setting_value' => '100000', 'setting_group' => 'payroll', 'updated_at' => $now]);
        $db->insert('settings', ['setting_key' => 'psb_seeded_v1', 'setting_value' => '1', 'setting_group' => 'system', 'updated_at' => $now]);
    }

    private static function ensureJobPositionsSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM job_positions')['c'] ?? 0);
        $now = date('Y-m-d H:i:s');

        if ($cnt === 0) {
            $seedPositions = [
                ['POS-HEAD',   'Head of ISP Operations',         'Manajemen',         'Executive',   1, 12500000, 2500000, 1000000, 750000, 0,     0,      85000, 250000, 'superadmin', 'MRR Growth >= 8%/bln & Uptime Nasional >= 99.9%', 'Pimpinan operasional seluruh POP, NOC, dan keuangan ISP.'],
                ['POS-BM',     'Branch Manager POP',             'Manajemen',         'Manager',     2, 8800000,  1500000, 800000,  650000, 0,     50000,  65000, 200000, 'admin',      'Collection Rate POP >= 95% & Churn < 2%',         'Kepala cabang POP bertanggung jawab atas pertumbuhan & SLA wilayah.'],
                ['POS-NOC-SR', 'Senior NOC & BGP Engineer',      'NOC & Jaringan',    'Senior Staff',3, 8500000,  1500000, 750000,  650000, 75000, 0,      60000, 200000, 'noc',        'Uptime Backbone >= 99.95% & MTTR < 1 Jam',        'Mengelola Core Router CCR, BGP, FreeRADIUS, dan OLT.'],
                ['POS-FIN-SPV','Finance & Billing Supervisor',   'Finance & Billing', 'Supervisor',  3, 7200000,  1000000, 600000,  600000, 0,     0,      50000, 100000, 'finance',    'Collection Rate >= 93% & Laporan P&L Tepat Waktu','Mengelola penagihan, rekonsiliasi Payment Gateway & Payroll.'],
                ['POS-TEK-LD', 'Lead FTTH & Splicing Technician','Teknisi Lapangan',  'Supervisor',  3, 5600000,  650000,  900000,  600000, 50000, 100000, 45000, 150000, 'technician', 'SLA Gangguan < 4 Jam & Redaman <= -22 dBm',       'Koordinator instalasi ODP/ONT, splicing FO & penanganan LOS.'],
                ['POS-SLS-AE', 'Account Executive & Sales',      'Sales & Marketing', 'Staff',       4, 5200000,  500000,  850000,  550000, 0,     150000, 40000, 0,      'sales',      'Min. 10 Pelanggan Baru/bln & Follow-Up Prospek', 'Akuisisi pelanggan Home/Biz/Dedicated, prospek & booking PSB.'],
                ['POS-CS-HD',  'Customer Support & Helpdesk',    'NOC & Jaringan',    'Staff',       4, 4600000,  400000,  500000,  500000, 25000, 0,      35000, 75000,  'noc',        'First Response Time < 5 Menit & CSAT >= 95%',     'Menangani tiket pelanggan via WhatsApp & Portal Mandiri.'],
                ['POS-TEK-JR', 'Junior FTTH Technician',         'Teknisi Lapangan',  'Junior',      5, 4200000,  300000,  750000,  500000, 35000, 75000,  35000, 100000, 'technician', 'Pemasangan Baru Rapi & Zero Re-Visit',            'Teknisi pemasangan dropcore, aktivasi ONT & pengecekan jalur.'],
            ];
            foreach ($seedPositions as $p) {
                $db->insert('job_positions', [
                    'code' => $p[0], 'name' => $p[1], 'department' => $p[2], 'level_grade' => $p[3],
                    'hierarchy_rank' => $p[4], 'default_base_salary' => $p[5], 'default_position_allowance' => $p[6],
                    'default_transport_allowance' => $p[7], 'default_meal_allowance' => $p[8],
                    'sla_ticket_bonus' => $p[9], 'psb_install_bonus' => $p[10], 'overtime_hourly_rate' => $p[11],
                    'pop_uptime_bonus' => $p[12], 'default_app_role' => $p[13], 'kpi_target' => $p[14],
                    'description' => $p[15], 'is_active' => 1, 'created_at' => $now,
                ]);
            }
        }

        // Backfill existing employees.position_id by matching position name or department
        $unlinked = $db->query('SELECT id, position, department FROM employees WHERE position_id IS NULL');
        if (!empty($unlinked)) {
            $allPos = $db->query('SELECT id, name, department FROM job_positions');
            foreach ($unlinked as $emp) {
                $matchedId = null;
                foreach ($allPos as $pos) {
                    if (stripos($emp['position'], $pos['name']) !== false || stripos($pos['name'], $emp['position']) !== false) {
                        $matchedId = (int) $pos['id'];
                        break;
                    }
                }
                if (!$matchedId) {
                    foreach ($allPos as $pos) {
                        if ($pos['department'] === $emp['department']) {
                            $matchedId = (int) $pos['id'];
                            break;
                        }
                    }
                }
                if ($matchedId) {
                    $db->update('employees', ['position_id' => $matchedId], 'id = :id', [':id' => $emp['id']]);
                }
            }
        }
    }

    private static function ensurePromisesAndPartialSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM payment_promises')['c'] ?? 0);
        if ($cnt > 0) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $ym = date('Ym');

        // 1. Seed 1 active Surat Janji Bayar for Fajar Nugroho (customer #8)
        $invFajar = $db->queryOne("SELECT * FROM invoices WHERE customer_id = 8 AND status IN ('unpaid','overdue') ORDER BY id DESC LIMIT 1");
        if ($invFajar) {
            $pDate = date('Y-m-d', strtotime('+4 days'));
            $db->insert('payment_promises', [
                'letter_no' => "SPB/{$ym}/0001",
                'invoice_id' => $invFajar['id'],
                'customer_id' => 8,
                'promised_date' => $pDate,
                'promised_amount' => $invFajar['total_amount'],
                'reason' => 'Menunggu pencairan gaji bulanan, berkomitmen melunasi penuh sesuai tanggal janji.',
                'auto_unisolir' => 1,
                'status' => 'active',
                'created_by' => 'Siti Rahmawati',
                'created_at' => $now,
            ]);
            $db->update('customers', ['promise_to_pay_until' => $pDate], 'id = :id', [':id' => 8]);
        }

        // 2. Seed 1 realistic Partial Payment (Bayar Sebagian) on an unpaid invoice (e.g. customer #19 Sekolah Coding Nusantara)
        $invPart = $db->queryOne("SELECT * FROM invoices WHERE status = 'unpaid' AND customer_id != 8 ORDER BY total_amount DESC LIMIT 1");
        if ($invPart && (float) $invPart['paid_amount'] <= 0) {
            $half = round(((float) $invPart['total_amount']) * 0.5, -3);
            if ($half > 0 && $half < (float) $invPart['total_amount']) {
                $db->update('invoices', [
                    'paid_amount' => $half,
                    'status' => 'partial',
                    'payment_method' => 'Transfer Bank (Cicilan 1)',
                ], 'id = :id', [':id' => $invPart['id']]);
                $paySeq = ((int) ($db->queryOne('SELECT COUNT(*) AS c FROM payments')['c'] ?? 0)) + 5001;
                $db->insert('payments', [
                    'receipt_no' => "RCP/{$ym}/" . str_pad((string) $paySeq, 4, '0', STR_PAD_LEFT),
                    'invoice_id' => $invPart['id'],
                    'customer_id' => $invPart['customer_id'],
                    'amount' => $half,
                    'method' => 'Transfer Bank',
                    'channel' => 'Cicilan / Bayar Sebagian',
                    'reference_no' => 'PART-' . strtoupper(substr(md5('part_' . $invPart['id']), 0, 8)),
                    'received_by' => 'Siti Rahmawati',
                    'notes' => "Pembayaran sebagian (Termin 1) untuk {$invPart['invoice_no']}",
                    'paid_at' => date('Y-m-d H:i:s', strtotime('-2 hours')),
                    'created_at' => date('Y-m-d H:i:s', strtotime('-2 hours')),
                ]);
            }
        }
    }

    private static function ensureResellersSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM resellers')['c'] ?? 0);
        if ($cnt > 0) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $ym = date('Ym');
        $pinHash = password_hash('123456', PASSWORD_BCRYPT);

        $pops = $db->query('SELECT id, code FROM pops ORDER BY id ASC');
        $pop1 = (int) ($pops[0]['id'] ?? 1);
        $pop2 = (int) ($pops[1]['id'] ?? $pop1);
        $pop3 = (int) ($pops[2]['id'] ?? $pop1);

        $seedAgents = [
            [
                'code' => 'AGN-JKT-001',
                'name' => 'Warung Kopi Barokah',
                'owner_name' => 'H. Ahmad Fauzi',
                'phone' => '081288110011',
                'email' => 'barokah.agen@vizbill.id',
                'address' => 'Jl. Kemang Raya No. 45, Jakarta Selatan',
                'area' => 'Kemang',
                'pop_id' => $pop1,
                'agent_type' => 'both',
                'tier' => 'gold',
                'status' => 'active',
                'balance' => 1425000,
                'credit_limit' => 500000,
                'commission_balance' => 247500,
                'voucher_discount_pct' => 15.0,
                'biller_fee_type' => 'flat',
                'biller_fee_value' => 2500,
                'biller_admin_charge' => 2500,
                'pin_hash' => $pinHash,
                'bank_info' => 'BCA 5210-8812-33 a.n Ahmad Fauzi',
                'notes' => 'Mitra strategis area Kemang — penjualan voucher & loket bayar aktif.',
                'last_tx_at' => date('Y-m-d H:i:s', strtotime('-3 hours')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-45 days')),
                'updated_at' => $now,
            ],
            [
                'code' => 'AGN-JKT-002',
                'name' => 'Konter Jaya Cell & PPOB',
                'owner_name' => 'Rina Marlina',
                'phone' => '081399220022',
                'email' => 'jayacell@vizbill.id',
                'address' => 'Jl. Cipete Selatan No. 12, Jakarta Selatan',
                'area' => 'Cipete',
                'pop_id' => $pop1,
                'agent_type' => 'both',
                'tier' => 'platinum',
                'status' => 'active',
                'balance' => 3180000,
                'credit_limit' => 1000000,
                'commission_balance' => 582000,
                'voucher_discount_pct' => 18.0,
                'biller_fee_type' => 'flat',
                'biller_fee_value' => 3000,
                'biller_admin_charge' => 3000,
                'pin_hash' => $pinHash,
                'bank_info' => 'Mandiri 124-008-9912 a.n Rina Marlina',
                'notes' => 'Top Mitra Platinum — omzet loket biller tertinggi POP Jakarta.',
                'last_tx_at' => date('Y-m-d H:i:s', strtotime('-1 hours')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-60 days')),
                'updated_at' => $now,
            ],
            [
                'code' => 'AGN-BDG-001',
                'name' => 'Loket PPOB Dago Express',
                'owner_name' => 'Dedi Kurniawan',
                'phone' => '081222330033',
                'email' => 'dago.biller@vizbill.id',
                'address' => 'Jl. Ir. H. Juanda No. 118, Dago, Bandung',
                'area' => 'Dago',
                'pop_id' => $pop2,
                'agent_type' => 'biller',
                'tier' => 'silver',
                'status' => 'active',
                'balance' => 960000,
                'credit_limit' => 300000,
                'commission_balance' => 115000,
                'voucher_discount_pct' => 12.0,
                'biller_fee_type' => 'flat',
                'biller_fee_value' => 2500,
                'biller_admin_charge' => 2500,
                'pin_hash' => $pinHash,
                'bank_info' => 'BRI 0401-01-008231 a.n Dedi Kurniawan',
                'notes' => 'Fokus loket pembayaran tagihan bulanan FTTH pelanggan Dago.',
                'last_tx_at' => date('Y-m-d H:i:s', strtotime('-6 hours')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-30 days')),
                'updated_at' => $now,
            ],
            [
                'code' => 'AGN-BDG-002',
                'name' => 'Kios WiFi Cihampelas',
                'owner_name' => 'Yusuf Pratama',
                'phone' => '085611440044',
                'email' => 'kioswifi.bdg@vizbill.id',
                'address' => 'Jl. Cihampelas No. 78, Bandung',
                'area' => 'Cihampelas',
                'pop_id' => $pop2,
                'agent_type' => 'voucher',
                'tier' => 'silver',
                'status' => 'active',
                'balance' => 415000,
                'credit_limit' => 200000,
                'commission_balance' => 132000,
                'voucher_discount_pct' => 15.0,
                'biller_fee_type' => 'flat',
                'biller_fee_value' => 2000,
                'biller_admin_charge' => 2500,
                'pin_hash' => $pinHash,
                'bank_info' => 'BNI 0881-224-901 a.n Yusuf Pratama',
                'notes' => 'Reseller khusus voucher hotspot area kos & kampus Cihampelas.',
                'last_tx_at' => date('Y-m-d H:i:s', strtotime('-12 hours')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-25 days')),
                'updated_at' => $now,
            ],
            [
                'code' => 'AGN-SBY-001',
                'name' => 'Minimarket Berkah Mart',
                'owner_name' => 'Siti Aminah',
                'phone' => '081333550055',
                'email' => 'berkah.sby@vizbill.id',
                'address' => 'Jl. Ahmad Yani No. 201, Surabaya',
                'area' => 'Wonokromo',
                'pop_id' => $pop3,
                'agent_type' => 'both',
                'tier' => 'gold',
                'status' => 'active',
                'balance' => 1850000,
                'credit_limit' => 750000,
                'commission_balance' => 310000,
                'voucher_discount_pct' => 16.0,
                'biller_fee_type' => 'percent',
                'biller_fee_value' => 1.5,
                'biller_admin_charge' => 3000,
                'pin_hash' => $pinHash,
                'bank_info' => 'BCA 0880-5541-99 a.n Siti Aminah',
                'notes' => 'Mitra Gold Surabaya — fee biller berbasis persentase 1.5%.',
                'last_tx_at' => date('Y-m-d H:i:s', strtotime('-4 hours')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-40 days')),
                'updated_at' => $now,
            ],
        ];

        $ids = [];
        foreach ($seedAgents as $a) {
            $ids[$a['code']] = $db->insert('resellers', $a);
        }

        // Seed realistic ledger history for demo analytics
        $ledgerRows = [
            [
                'tx_no' => "MTX/{$ym}/0001",
                'reseller_id' => $ids['AGN-JKT-001'],
                'pop_id' => $pop1,
                'tx_type' => 'topup',
                'direction' => 'credit',
                'gross_amount' => 2000000,
                'commission_amount' => 0,
                'net_amount' => 2000000,
                'balance_before' => 0,
                'balance_after' => 2000000,
                'reference_type' => 'topup',
                'reference_code' => 'TRF-BCA-8821',
                'payment_method' => 'Transfer BCA',
                'status' => 'completed',
                'notes' => 'Top-up saldo deposit awal Mitra Warung Kopi Barokah',
                'created_by' => 'Admin Finance',
                'created_at' => date('Y-m-d H:i:s', strtotime('-5 days')),
            ],
            [
                'tx_no' => "MTX/{$ym}/0002",
                'reseller_id' => $ids['AGN-JKT-001'],
                'pop_id' => $pop1,
                'tx_type' => 'voucher_purchase',
                'direction' => 'debit',
                'gross_amount' => 300000,
                'commission_amount' => 45000,
                'net_amount' => 255000,
                'balance_before' => 2000000,
                'balance_after' => 1745000,
                'reference_type' => 'voucher_batch',
                'reference_code' => 'BATCH-DEMO-01',
                'payment_method' => 'Saldo Deposit',
                'status' => 'completed',
                'notes' => 'Order 60 voucher Hotspot 24 Jam (Diskon Mitra 15%)',
                'created_by' => 'H. Ahmad Fauzi',
                'created_at' => date('Y-m-d H:i:s', strtotime('-3 days')),
            ],
            [
                'tx_no' => "MTX/{$ym}/0003",
                'reseller_id' => $ids['AGN-JKT-001'],
                'pop_id' => $pop1,
                'tx_type' => 'bill_payment',
                'direction' => 'debit',
                'gross_amount' => 322500,
                'commission_amount' => 2500,
                'net_amount' => 320000,
                'balance_before' => 1745000,
                'balance_after' => 1425000,
                'reference_type' => 'invoice',
                'reference_code' => "INV/{$ym}/1001",
                'customer_name' => 'Budi Santoso',
                'payment_method' => 'Loket Biller Tunai',
                'status' => 'completed',
                'notes' => 'Pembayaran tagihan pelanggan via Loket Warung Kopi Barokah',
                'created_by' => 'H. Ahmad Fauzi',
                'created_at' => date('Y-m-d H:i:s', strtotime('-3 hours')),
            ],
            [
                'tx_no' => "MTX/{$ym}/0004",
                'reseller_id' => $ids['AGN-JKT-002'],
                'pop_id' => $pop1,
                'tx_type' => 'topup',
                'direction' => 'credit',
                'gross_amount' => 4000000,
                'commission_amount' => 0,
                'net_amount' => 4000000,
                'balance_before' => 0,
                'balance_after' => 4000000,
                'reference_type' => 'topup',
                'reference_code' => 'TRF-MDR-4402',
                'payment_method' => 'Transfer Mandiri',
                'status' => 'completed',
                'notes' => 'Top-up deposit Platinum Konter Jaya Cell',
                'created_by' => 'Admin Finance',
                'created_at' => date('Y-m-d H:i:s', strtotime('-4 days')),
            ],
            [
                'tx_no' => "MTX/{$ym}/0005",
                'reseller_id' => $ids['AGN-JKT-002'],
                'pop_id' => $pop1,
                'tx_type' => 'voucher_purchase',
                'direction' => 'debit',
                'gross_amount' => 1000000,
                'commission_amount' => 180000,
                'net_amount' => 820000,
                'balance_before' => 4000000,
                'balance_after' => 3180000,
                'reference_type' => 'voucher_batch',
                'reference_code' => 'BATCH-DEMO-02',
                'payment_method' => 'Saldo Deposit',
                'status' => 'completed',
                'notes' => 'Order 200 voucher Hotspot Express (Diskon Platinum 18%)',
                'created_by' => 'Rina Marlina',
                'created_at' => date('Y-m-d H:i:s', strtotime('-1 hours')),
            ],
            [
                'tx_no' => "MTX/{$ym}/0006",
                'reseller_id' => $ids['AGN-BDG-001'],
                'pop_id' => $pop2,
                'tx_type' => 'topup',
                'direction' => 'credit',
                'gross_amount' => 960000,
                'commission_amount' => 0,
                'net_amount' => 960000,
                'balance_before' => 0,
                'balance_after' => 960000,
                'reference_type' => 'topup',
                'reference_code' => 'TRF-BRI-9021',
                'payment_method' => 'Transfer BRI',
                'status' => 'completed',
                'notes' => 'Deposit operasional Loket PPOB Dago Express',
                'created_by' => 'Admin Finance',
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
            ],
        ];
        foreach ($ledgerRows as $lr) {
            $db->insert('reseller_transactions', $lr);
        }

        // Seed 1 pending top-up request so Admin can test 1-click Approval right away
        $db->insert('reseller_topup_requests', [
            'request_no' => "TOP/{$ym}/0001",
            'reseller_id' => $ids['AGN-BDG-002'],
            'amount' => 1000000,
            'bank_channel' => 'BCA 882-094-1120',
            'sender_name' => 'Yusuf Pratama',
            'transfer_note' => 'Top-up stok voucher weekend area kampus Cihampelas',
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s', strtotime('-25 minutes')),
        ]);
    }

    private static function ensureDemoResellerVouchersSeeded(Database $db): void
    {
        $demoBatches = [
            ['batch' => 'BATCH-DEMO-01', 'code' => 'AGN-JKT-001', 'disc' => 15.0, 'prefix' => 'VB1'],
            ['batch' => 'BATCH-DEMO-02', 'code' => 'AGN-JKT-002', 'disc' => 18.0, 'prefix' => 'VB2'],
        ];
        $pkg = $db->queryOne("SELECT * FROM packages WHERE category = 'hotspot' LIMIT 1") ?: $db->queryOne('SELECT * FROM packages LIMIT 1');
        $rt = $db->queryOne('SELECT id FROM routers LIMIT 1');
        if (!$pkg || !$rt) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        foreach ($demoBatches as $dm) {
            $hasTx = $db->queryOne('SELECT id FROM reseller_transactions WHERE reference_code = :b LIMIT 1', [':b' => $dm['batch']]);
            if (!$hasTx) {
                continue;
            }
            $hasV = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM vouchers WHERE batch_code = :b', [':b' => $dm['batch']])['c'] ?? 0);
            if ($hasV > 0) {
                continue;
            }
            $ag = $db->queryOne('SELECT id, name FROM resellers WHERE code = :c LIMIT 1', [':c' => $dm['code']]);
            if (!$ag) {
                continue;
            }
            for ($i = 1; $i <= 6; $i++) {
                $vCode = $dm['prefix'] . str_pad((string) (200 + $i * 13), 5, '7', STR_PAD_LEFT);
                if ($db->queryOne('SELECT id FROM vouchers WHERE code = :c', [':c' => $vCode])) {
                    continue;
                }
                $db->insert('vouchers', [
                    'batch_code' => $dm['batch'],
                    'code' => $vCode,
                    'password' => $vCode,
                    'package_id' => $pkg['id'],
                    'router_id' => $rt['id'],
                    'profile_name' => $pkg['mikrotik_profile'] ?: 'PROF-HS-24H',
                    'price' => 5000,
                    'validity_hours' => 24,
                    'quota_mb' => 0,
                    'shared_users' => 1,
                    'user_mode' => 'same',
                    'reseller_id' => $ag['id'],
                    'reseller_name' => $ag['name'],
                    'reseller_commission_pct' => $dm['disc'],
                    'dns_name' => 'wifi.vizbill.net',
                    'comment' => 'Batch demo siap cetak',
                    'status' => $i <= 2 ? 'active' : 'unused',
                    'used_at' => $i <= 2 ? date('Y-m-d H:i:s', strtotime('-2 hours')) : null,
                    'expires_at' => $i <= 2 ? date('Y-m-d H:i:s', strtotime('+22 hours')) : null,
                    'created_at' => $now,
                ]);
            }
        }
    }

    private static function ensureRadiusMultiPopSynced(Database $db): void
    {
        $firstPop = $db->queryOne('SELECT id FROM pops ORDER BY id ASC LIMIT 1');
        $fallbackPopId = (int) ($firstPop['id'] ?? 1);
        $nasRows = $db->query('SELECT id, nasname, router_id, pop_id FROM nas');
        foreach ($nasRows as $n) {
            if (!empty($n['pop_id'])) {
                continue;
            }
            $popId = null;
            if (!empty($n['router_id'])) {
                $r = $db->queryOne('SELECT pop_id FROM routers WHERE id = :id', [':id' => $n['router_id']]);
                if ($r && !empty($r['pop_id'])) {
                    $popId = (int) $r['pop_id'];
                }
            }
            if (!$popId && !empty($n['nasname'])) {
                $r = $db->queryOne('SELECT pop_id, id FROM routers WHERE host = :h LIMIT 1', [':h' => $n['nasname']]);
                if ($r && !empty($r['pop_id'])) {
                    $popId = (int) $r['pop_id'];
                }
            }
            $db->update('nas', ['pop_id' => $popId ?: $fallbackPopId], 'id = :id', [':id' => $n['id']]);
        }

        // Ensure radius_pop_lock_mode setting exists (roaming | lock_pop)
        $lockSet = $db->queryOne("SELECT setting_key FROM settings WHERE setting_key = 'radius_pop_lock_mode'");
        if (!$lockSet) {
            $db->insert('settings', [
                'setting_key' => 'radius_pop_lock_mode',
                'setting_value' => 'roaming',
                'setting_group' => 'radius',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    private static function ensureBookingWaTemplates(Database $db): void
    {
        $now = date('Y-m-d H:i:s');
        $tpls = [
            [
                'BOOKING_CREATED',
                'Konfirmasi Booking Pasang Baru (PSB)',
                "Halo *{nama}*,\n\nTerima kasih telah melakukan booking pasang baru *{isp}*!\n• Kode Booking: *{booking_code}*\n• Token Lacak: *{tracking_token}*\n• Paket Dipilih: {paket}\n• Estimasi Jadwal: {jadwal}\n\nPantau progres survey & teknisi Anda kapan saja di:\n{link_portal}\n\nTim kami akan segera mengonfirmasi jadwal kedatangan teknisi.",
            ],
            [
                'BOOKING_SCHEDULED',
                'Jadwal Survey & Penugasan Teknisi PSB',
                "Halo *{nama}*,\n\nTeknisi kami telah dijadwalkan untuk pemasangan internet *{isp}* ({booking_code}):\n• Teknisi: *{teknisi}*\n• Jadwal: *{jadwal}*\n• Paket: {paket}\n\nMohon pastikan ada perwakilan di lokasi saat teknisi tiba. Lacak progres di {link_portal}.",
            ],
            [
                'BOOKING_ACTIVATED',
                'Aktivasi Layanan & Kredensial Pelanggan Baru',
                "Selamat *{nama}*! Layanan internet *{isp}* Anda telah *AKTIF* 🎉\n• ID Pelanggan: *{customer_code}*\n• Kode Booking: {booking_code}\n• Paket: {paket}\n• Username: `{username}`\n• Password: `{password}`\n• PIN Portal: `{portal_pin}`\n\n{info_tagihan}\nKelola tagihan & cek redaman di Portal Pelanggan:\n{link_portal}",
            ],
        ];
        foreach ($tpls as [$code, $name, $body]) {
            $exists = $db->queryOne('SELECT id FROM wa_templates WHERE code = :c LIMIT 1', [':c' => $code]);
            if (!$exists) {
                $db->insert('wa_templates', [
                    'code' => $code,
                    'name' => $name,
                    'body' => $body,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    private static function ensureBookingsSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM installation_bookings')['c'] ?? 0);
        if ($cnt > 0) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $ym = date('Ym');
        $pops = $db->query('SELECT id, code, city FROM pops ORDER BY id ASC');
        $pop1 = (int) ($pops[0]['id'] ?? 1);
        $pop2 = (int) ($pops[1]['id'] ?? $pop1);
        $pop3 = (int) ($pops[2]['id'] ?? $pop1);

        $pkgHome50 = $db->queryOne("SELECT id, installation_fee FROM packages WHERE code = 'HOME-50' LIMIT 1")
            ?: $db->queryOne("SELECT id, installation_fee FROM packages WHERE category = 'pppoe' LIMIT 1");
        $pkgHome100 = $db->queryOne("SELECT id, installation_fee FROM packages WHERE code = 'HOME-100' LIMIT 1") ?: $pkgHome50;
        $pkgBiz = $db->queryOne("SELECT id, installation_fee FROM packages WHERE code = 'BIZ-200' LIMIT 1") ?: $pkgHome50;
        if (!$pkgHome50) {
            return;
        }

        $rt1 = $db->queryOne('SELECT id FROM routers WHERE pop_id = :pid ORDER BY id ASC LIMIT 1', [':pid' => $pop1]) ?: $db->queryOne('SELECT id FROM routers ORDER BY id ASC LIMIT 1');
        $rt2 = $db->queryOne('SELECT id FROM routers WHERE pop_id = :pid ORDER BY id ASC LIMIT 1', [':pid' => $pop2]) ?: $rt1;
        $rt3 = $db->queryOne('SELECT id FROM routers WHERE pop_id = :pid ORDER BY id ASC LIMIT 1', [':pid' => $pop3]) ?: $rt1;

        $techEmp = $db->queryOne("SELECT id, full_name FROM employees WHERE department = 'Teknisi Lapangan' AND status = 'active' ORDER BY id ASC LIMIT 1")
            ?: $db->queryOne("SELECT id, full_name FROM employees WHERE status = 'active' ORDER BY id ASC LIMIT 1");
        $techId = $techEmp ? (int) $techEmp['id'] : null;
        $techName = $techEmp ? (string) $techEmp['full_name'] : 'Budi Santoso';

        // Pick ODPs with available ports for clean port reservation on demo bookings
        $findFreeOdp = function (int $pid) use ($db): ?array {
            $odps = $db->query('SELECT * FROM odp_nodes WHERE pop_id = :pid AND used_ports < total_ports ORDER BY id ASC', [':pid' => $pid]);
            if (empty($odps)) {
                $odps = $db->query('SELECT * FROM odp_nodes WHERE used_ports < total_ports ORDER BY id ASC');
            }
            if (empty($odps)) {
                return null;
            }
            $odp = $odps[0];
            $usedNums = array_map(
                fn($r) => (int) $r['odp_port'],
                $db->query("SELECT odp_port FROM customers WHERE odp_id = :oid AND status != 'terminated' AND odp_port > 0", [':oid' => $odp['id']])
            );
            $resNums = array_map(
                fn($r) => (int) $r['odp_port'],
                $db->query("SELECT odp_port FROM installation_bookings WHERE odp_id = :oid AND odp_port_reserved = 1 AND status NOT IN ('activated','cancelled') AND odp_port > 0", [':oid' => $odp['id']])
            );
            $taken = array_flip(array_merge($usedNums, $resNums));
            $freePort = 1;
            for ($p = 1; $p <= (int) $odp['total_ports']; $p++) {
                if (!isset($taken[$p])) {
                    $freePort = $p;
                    break;
                }
            }
            return ['odp_id' => (int) $odp['id'], 'port' => $freePort];
        };

        $seedList = [
            [
                'booking_code' => "PSB/{$ym}/0001",
                'tracking_token' => 'TRK-' . strtoupper(substr(md5('psb_demo_1'), 0, 8)),
                'full_name' => 'Nadia Kusuma',
                'phone' => '6281290011223',
                'email' => 'nadia.kusuma@gmail.com',
                'identity_no' => '3174015508950011',
                'address' => 'Jl. Kemang Timur No. 28B, Jakarta Selatan',
                'area' => 'Kemang',
                'pop_id' => $pop1,
                'service_type' => 'pppoe',
                'package_id' => (int) $pkgHome100['id'],
                'installation_fee_mode' => 'free_promo',
                'installation_fee' => 0,
                'source_channel' => 'portal_web',
                'preferred_date' => date('Y-m-d', strtotime('+1 day')),
                'preferred_slot' => 'pagi',
                'status' => 'booked',
                'survey_result' => 'pending',
                'activation_payment_policy' => 'post_install',
                'notes' => 'Booking mandiri via Portal Web — minta pemasangan pagi hari sebelum jam 11.',
                'sla_deadline' => date('Y-m-d H:i:s', strtotime('+24 hours')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 hours')),
            ],
            [
                'booking_code' => "PSB/{$ym}/0002",
                'tracking_token' => 'TRK-' . strtoupper(substr(md5('psb_demo_2'), 0, 8)),
                'full_name' => 'Hendra Wijaya',
                'phone' => '6281322445566',
                'email' => 'hendra.w@yahoo.com',
                'identity_no' => '3273011203890007',
                'address' => 'Jl. Tubagus Ismail No. 14, Dago, Bandung',
                'area' => 'Dago',
                'pop_id' => $pop2,
                'service_type' => 'pppoe',
                'package_id' => (int) $pkgHome50['id'],
                'installation_fee_mode' => 'normal',
                'installation_fee' => (float) ($pkgHome50['installation_fee'] ?? 250000),
                'source_channel' => 'whatsapp',
                'preferred_date' => date('Y-m-d'),
                'preferred_slot' => 'siang',
                'scheduled_date' => date('Y-m-d'),
                'scheduled_slot' => 'siang',
                'technician_id' => $techId,
                'technician_name' => $techName,
                'router_id' => $rt2 ? (int) $rt2['id'] : null,
                'reserve_odp_pop' => $pop2,
                'distance_meter' => 85,
                'status' => 'survey_scheduled',
                'survey_result' => 'feasible',
                'survey_notes' => 'Jarak ke ODP ±85m, tiang listrik tersedia, aman tarik dropcore 1 core.',
                'activation_payment_policy' => 'post_install',
                'notes' => 'Sudah konfirmasi jadwal siang dengan pelanggan via WhatsApp.',
                'sla_deadline' => date('Y-m-d H:i:s', strtotime('+12 hours')),
                'surveyed_at' => date('Y-m-d H:i:s', strtotime('-3 hours')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            ],
            [
                'booking_code' => "PSB/{$ym}/0003",
                'tracking_token' => 'TRK-' . strtoupper(substr(md5('psb_demo_3'), 0, 8)),
                'full_name' => 'Klinik Sehat Sentosa',
                'phone' => '6281199887744',
                'email' => 'it@kliniksentosa.id',
                'identity_no' => '3674011907850003',
                'address' => 'Ruko Golden Boulevard Blok C-12, BSD City',
                'area' => 'BSD City',
                'pop_id' => $pop3,
                'service_type' => 'dedicated',
                'package_id' => (int) $pkgBiz['id'],
                'installation_fee_mode' => 'normal',
                'installation_fee' => (float) ($pkgBiz['installation_fee'] ?? 500000),
                'source_channel' => 'sales',
                'preferred_date' => date('Y-m-d'),
                'preferred_slot' => 'pagi',
                'scheduled_date' => date('Y-m-d'),
                'scheduled_slot' => 'pagi',
                'technician_id' => $techId,
                'technician_name' => $techName,
                'router_id' => $rt3 ? (int) $rt3['id'] : null,
                'reserve_odp_pop' => $pop3,
                'distance_meter' => 110,
                'cable_used_meter' => 115,
                'status' => 'installing',
                'survey_result' => 'feasible',
                'survey_notes' => 'Ruko 2 lantai, butuh jalur masuk dari rooftop ke ruang server lantai 2.',
                'activation_payment_policy' => 'post_install',
                'notes' => 'Teknisi sedang penarikan dropcore & splicing pigtail di ODP.',
                'sla_deadline' => date('Y-m-d H:i:s', strtotime('+6 hours')),
                'surveyed_at' => date('Y-m-d H:i:s', strtotime('-5 hours')),
                'install_started_at' => date('Y-m-d H:i:s', strtotime('-1 hours')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
            ],
            [
                'booking_code' => "PSB/{$ym}/0004",
                'tracking_token' => 'TRK-' . strtoupper(substr(md5('psb_demo_4'), 0, 8)),
                'full_name' => 'Bagus Saputra',
                'phone' => '6285712349876',
                'email' => 'bagus.saputra@gmail.com',
                'identity_no' => '3174012804930019',
                'address' => 'Jl. Cipete Raya No. 71, Jakarta Selatan',
                'area' => 'Cipete',
                'pop_id' => $pop1,
                'service_type' => 'pppoe',
                'package_id' => (int) $pkgHome50['id'],
                'installation_fee_mode' => 'normal',
                'installation_fee' => (float) ($pkgHome50['installation_fee'] ?? 250000),
                'source_channel' => 'admin',
                'preferred_date' => date('Y-m-d'),
                'preferred_slot' => 'sore',
                'scheduled_date' => date('Y-m-d'),
                'scheduled_slot' => 'sore',
                'technician_id' => $techId,
                'technician_name' => $techName,
                'router_id' => $rt1 ? (int) $rt1['id'] : null,
                'reserve_odp_pop' => $pop1,
                'distance_meter' => 65,
                'cable_used_meter' => 70,
                'ont_serial' => 'ZTEGC98A421F',
                'mac_address' => 'B4:A5:EF:11:22:33',
                'rx_power_dbm' => -18.4,
                'status' => 'installed_pending_activation',
                'survey_result' => 'feasible',
                'survey_notes' => 'Jalur rapi via tiang eksisting, redaman sangat baik -18.4 dBm.',
                'checklist_json' => json_encode([
                    'survey_ok' => true,
                    'odp_port_ok' => true,
                    'dropcore_ok' => true,
                    'ont_registered' => true,
                    'optical_power_ok' => true,
                    'speedtest_ok' => true,
                    'bast_signed' => true,
                    'speedtest_down_mbps' => 52.4,
                    'speedtest_up_mbps' => 21.8,
                    'technician_notes' => 'ONT terpasang di ruang tamu, WiFi 5GHz aktif & BAST ditandatangani.',
                ], JSON_UNESCAPED_UNICODE),
                'activation_payment_policy' => 'post_install',
                'notes' => 'Instalasi fisik & QA selesai 100%, siap 1-klik Aktivasi & Provisioning RADIUS!',
                'sla_deadline' => date('Y-m-d H:i:s', strtotime('+4 hours')),
                'surveyed_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
                'install_started_at' => date('Y-m-d H:i:s', strtotime('-4 hours')),
                'installed_at' => date('Y-m-d H:i:s', strtotime('-30 minutes')),
                'created_at' => date('Y-m-d H:i:s', strtotime('-3 days')),
            ],
        ];

        foreach ($seedList as $item) {
            $odpPop = $item['reserve_odp_pop'] ?? null;
            unset($item['reserve_odp_pop']);
            if ($odpPop) {
                $slot = $findFreeOdp((int) $odpPop);
                if ($slot) {
                    $item['odp_id'] = $slot['odp_id'];
                    $item['odp_port'] = $slot['port'];
                    $item['odp_port_reserved'] = 1;
                    $db->execute('UPDATE odp_nodes SET used_ports = used_ports + 1 WHERE id = :oid AND used_ports < total_ports', [':oid' => $slot['odp_id']]);
                }
            }
            $item['created_by'] = 'Raka Pratama';
            $item['updated_at'] = $now;
            $bid = $db->insert('installation_bookings', $item);
            $db->insert('installation_logs', [
                'booking_id' => $bid,
                'from_status' => null,
                'to_status' => $item['status'],
                'action_title' => 'Inisialisasi Booking PSB',
                'notes' => $item['notes'] ?? 'Booking dibuat',
                'actor_name' => 'VizBill System',
                'created_at' => $item['created_at'],
            ]);
        }
    }

    private static function ensureMasterDataSeeded(Database $db): void
    {
        $now = date('Y-m-d H:i:s');
        $areaCnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM areas')['c'] ?? 0);
        if ($areaCnt === 0) {
            $pops = $db->query('SELECT id, city FROM pops ORDER BY id ASC');
            $popByCity = [];
            foreach ($pops as $p) {
                if (!empty($p['city'])) {
                    $popByCity[strtolower(trim((string) $p['city']))] = (int) $p['id'];
                }
            }
            $defaultPopId = !empty($pops[0]['id']) ? (int) $pops[0]['id'] : 1;

            $seen = [];
            $candRows = $db->query(
                "SELECT DISTINCT TRIM(area) AS area_name, pop_id FROM customers WHERE COALESCE(TRIM(area), '') != ''
                 UNION
                 SELECT DISTINCT TRIM(area) AS area_name, pop_id FROM odp_nodes WHERE COALESCE(TRIM(area), '') != ''"
            );
            $seq = 1;
            foreach ($candRows as $cr) {
                $nm = trim((string) ($cr['area_name'] ?? ''));
                $key = strtolower($nm);
                if ($nm === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $pid = !empty($cr['pop_id']) ? (int) $cr['pop_id'] : ($popByCity[$key] ?? $defaultPopId);
                $db->insert('areas', [
                    'code' => 'AREA-' . str_pad((string) $seq++, 3, '0', STR_PAD_LEFT),
                    'name' => $nm,
                    'village' => '',
                    'district' => '',
                    'pop_id' => $pid,
                    'notes' => 'Auto-sinkronisasi dari data pelanggan/ODP',
                    'is_active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            foreach ($pops as $p) {
                $city = trim((string) ($p['city'] ?? ''));
                $key = strtolower($city);
                if ($city !== '' && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $db->insert('areas', [
                        'code' => 'AREA-' . str_pad((string) $seq++, 3, '0', STR_PAD_LEFT),
                        'name' => $city,
                        'village' => '',
                        'district' => '',
                        'pop_id' => (int) $p['id'],
                        'notes' => 'Wilayah utama POP ' . ($p['city'] ?? ''),
                        'is_active' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        $ontCnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM ont_models')['c'] ?? 0);
        if ($ontCnt === 0) {
            $models = [
                ['ZTE', 'ZTE F609 v3', 'ONT GPON Single-Band', 'ZTEG'],
                ['ZTE', 'ZTE F670L Dual-Band', 'ONT GPON WiFi 5', 'ZTEG'],
                ['ZTE', 'ZTE F663N v3a', 'ONT GPON', 'ZTEG'],
                ['Huawei', 'Huawei EchoLife HG8245H5', 'ONT GPON', 'HWTC'],
                ['Huawei', 'Huawei OptiXstar EG8145V5', 'ONT GPON WiFi 6', 'HWTC'],
                ['FiberHome', 'FiberHome HG6145D2', 'ONT GPON Dual-Band', 'FHTT'],
                ['TP-Link', 'TP-Link XX230v', 'Router/ONT WiFi 6', 'TPLG'],
                ['MikroTik', 'MikroTik hAP ac2 / AP', 'Router / Hotspot AP', 'MK'],
            ];
            foreach ($models as [$vendor, $model, $cat, $pfx]) {
                $db->insert('ont_models', [
                    'vendor' => $vendor,
                    'model_name' => $model,
                    'category' => $cat,
                    'sn_prefix' => $pfx,
                    'is_active' => 1,
                    'created_at' => $now,
                ]);
            }
        }
    }

    private static function ensureCashAccountsSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM cash_accounts')['c'] ?? 0);
        if ($cnt > 0) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $defaults = [
            ['KAS-TUNAI', 'Kas Tunai Kantor (Pusat)', 'cash', 'Tunai Kasir', '', 0, null, 1, 1, 'Kas operasional harian penerimaan tunai pelanggan & kolektor'],
            ['BANK-UTAMA', 'Rekening Bank Operasional ISP', 'bank', 'BCA / Mandiri', '', 0, null, 1, 0, 'Rekening bank perusahaan untuk transfer pelanggan & settlement'],
            ['DOMPET-PG', 'Dompet Payment Gateway / QRIS', 'gateway', 'QRIS / Virtual Account', '', 0, null, 1, 0, 'Penerimaan otomatis QRIS & Virtual Account portal pelanggan'],
        ];
        foreach ($defaults as [$code, $name, $type, $bank, $accNo, $openBal, $popId, $isAct, $isDef, $notes]) {
            $db->insert('cash_accounts', [
                'code'            => $code,
                'name'            => $name,
                'account_type'    => $type,
                'bank_name'       => $bank,
                'account_number'  => $accNo,
                'opening_balance' => $openBal,
                'pop_id'          => $popId,
                'is_active'       => $isAct,
                'is_default'      => $isDef,
                'notes'           => $notes,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
        }
    }

    private static function ensurePayrollAutoRulesSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM payroll_auto_rules')['c'] ?? 0);
        if ($cnt > 0) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $rules = [
            [
                'rule_code' => 'RULE-INC-COL',
                'name' => 'Komisi Kolektor 1,5% Setoran Pelanggan Tervalidasi',
                'adj_type' => 'incentive',
                'category' => 'Komisi Kolektor / Sales',
                'trigger_mode' => 'collector_pct',
                'calc_type' => 'percent_metric',
                'amount_or_rate' => 1.5,
                'threshold_min' => 0,
                'target_scope' => 'all',
                'target_department' => '',
                'is_active' => 1,
                'notes' => 'Otomatis menghitung 1,5% dari total setoran tagihan pelanggan tervalidasi atas nama karyawan pada periode berjalan.',
            ],
            [
                'rule_code' => 'RULE-INC-SLA',
                'name' => 'Bonus Penyelesaian Tiket Gangguan SLA',
                'adj_type' => 'incentive',
                'category' => 'Bonus SLA Tiket NOC',
                'trigger_mode' => 'per_sla_ticket',
                'calc_type' => 'per_unit',
                'amount_or_rate' => 35000,
                'threshold_min' => 0,
                'target_scope' => 'department',
                'target_department' => 'NOC & Jaringan',
                'is_active' => 1,
                'notes' => 'Rp 35.000 per tiket gangguan berstatus resolved yang ditangani karyawan.',
            ],
            [
                'rule_code' => 'RULE-INC-PSB',
                'name' => 'Insentif Aktivasi Pasang Baru (PSB)',
                'adj_type' => 'incentive',
                'category' => 'Insentif Pasang Baru (PSB)',
                'trigger_mode' => 'per_psb',
                'calc_type' => 'per_unit',
                'amount_or_rate' => 50000,
                'threshold_min' => 0,
                'target_scope' => 'department',
                'target_department' => 'Teknisi Lapangan',
                'is_active' => 1,
                'notes' => 'Rp 50.000 per booking PSB yang berhasil diaktifkan oleh teknisi di periode berjalan.',
            ],
            [
                'rule_code' => 'RULE-DED-KOP',
                'name' => 'Iuran Koperasi & Dana Sosial Karyawan (Bulanan)',
                'adj_type' => 'deduction',
                'category' => 'Potongan Koperasi / Sosial',
                'trigger_mode' => 'fixed_monthly',
                'calc_type' => 'fixed',
                'amount_or_rate' => 25000,
                'threshold_min' => 0,
                'target_scope' => 'all',
                'target_department' => '',
                'is_active' => 0,
                'notes' => 'Contoh potongan otomatis rutin bulanan. Aktifkan bila diterapkan pada seluruh staf.',
            ],
        ];
        foreach ($rules as $r) {
            $db->insert('payroll_auto_rules', array_merge($r, [
                'target_position_id' => null,
                'target_employee_id' => null,
                'pop_id' => null,
                'remaining_cycles' => null,
                'created_by' => 'System Auto-Seed',
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }
    }

    private static function ensurePayrollCategoriesAndSettingsSeeded(Database $db): void
    {
        $now = date('Y-m-d H:i:s');
        $catCnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM payroll_categories')['c'] ?? 0);
        if ($catCnt === 0) {
            $cats = [
                ['CAT-INC-LEMBUR', 'Insentif Lembur', 'incentive', 'manual', 50000, 'Lembur pekerjaan lapangan atau NOC di luar jam kerja reguler'],
                ['CAT-INC-ONCALL', 'Insentif On-Call', 'incentive', 'manual', 75000, 'Siaga penanganan gangguan kritikal / backbone'],
                ['CAT-INC-BONUS', 'Bonus Target Bulanan', 'incentive', 'manual', 250000, 'Bonus pencapaian target KPI bulanan tim/individu'],
                ['CAT-INC-KHUSUS', 'Tunjangan Khusus', 'incentive', 'manual', 100000, 'Tunjangan operasional atau penugasan khusus'],
                ['CAT-INC-WK1', 'UANG MINGGUAN 1', 'incentive', 'manual', 30000, 'Uang saku operasional mingguan level 1'],
                ['CAT-INC-WK2', 'UANG MINGGUAN 2', 'incentive', 'manual', 50000, 'Uang saku operasional mingguan level 2'],
                ['CAT-INC-PSB', 'Insentif Pasang Baru (PSB)', 'incentive', 'auto', 100000, 'Otomatis tercatat saat booking instalasi PSB diaktifkan'],
                ['CAT-INC-FEEBK', 'Fee Booking PSB', 'incentive', 'auto', 50000, 'Fee pemasaran/booking pelanggan baru dari modul PSB'],
                ['CAT-INC-SLA', 'Bonus SLA Tiket NOC', 'incentive', 'auto', 35000, 'Otomatis dari penyelesaian tiket gangguan berstatus resolved'],
                ['CAT-INC-COL', 'Komisi Kolektor / Sales', 'incentive', 'auto', 0, 'Otomatis 1,5% dari setoran tagihan pelanggan tervalidasi'],
                ['CAT-DED-KASBON', 'Kasbon Karyawan', 'deduction', 'manual', 0, 'Pinjaman / kasbon gaji karyawan yang dipotong pada penggajian'],
                ['CAT-DED-TELAT', 'Potongan Telat / Absensi', 'deduction', 'manual', 50000, 'Potongan keterlambatan atau ketidakhadiran manual'],
                ['CAT-DED-ALAT', 'Potongan Kerusakan Alat', 'deduction', 'manual', 0, 'Penggantian kerusakan/kehilangan tools atau perangkat kerja'],
                ['CAT-DED-AUTO', 'Potongan Absensi Otomatis', 'deduction', 'auto', 0, 'Dihitung otomatis oleh sistem absensi & jadwal roster'],
            ];
            foreach ($cats as $c) {
                $db->insert('payroll_categories', [
                    'code' => $c[0],
                    'name' => $c[1],
                    'adj_type' => $c[2],
                    'calc_mode' => $c[3],
                    'default_amount' => $c[4],
                    'description' => $c[5],
                    'is_active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // Backfill missing tx_date on existing payroll_adjustments rows cleanly
        $db->execute("UPDATE payroll_adjustments SET tx_date = substr(created_at, 1, 10) WHERE (tx_date IS NULL OR tx_date = '') AND created_at IS NOT NULL");

        $defaults = [
            'payroll_disburse_provider' => 'manual',
            'payroll_flip_secret_key' => '',
            'payroll_flip_env' => 'sandbox',
            'payroll_flip_validation_token' => '',
            'payroll_flip_auto_disburse' => '0',
            'payroll_xendit_secret_key' => '',
            'payroll_xendit_env' => 'sandbox',
            'payroll_xendit_callback_token' => '',
            'payroll_xendit_auto_disburse' => '0',
            'payroll_duitku_merchant_code' => '',
            'payroll_duitku_api_key' => '',
            'payroll_duitku_env' => 'sandbox',
            'payroll_duitku_auto_disburse' => '0',
            'payroll_cutoff_day' => '1',
            'payroll_pay_day' => '13',
            'payroll_incentive_payout_mode' => 'monthly_payroll',
            'payroll_default_slip_memo' => 'Terima kasih atas dedikasi dan kerja keras Anda.',
            'payroll_auto_attendance_deduction' => '1',
            'payroll_roster_mode' => 'strict',
            'bpjs_ks_emp_pct' => '1.0',
            'bpjs_ks_comp_pct' => '4.0',
            'bpjs_tk_emp_pct' => '2.0',
            'bpjs_tk_comp_pct' => '3.7',
            'bpjs_salary_cap_ks' => '12000000',
        ];
        foreach ($defaults as $k => $v) {
            if (!$db->queryOne('SELECT setting_key FROM settings WHERE setting_key = :k', [':k' => $k])) {
                $db->insert('settings', [
                    'setting_key' => $k,
                    'setting_value' => $v,
                    'setting_group' => 'payroll',
                    'updated_at' => $now,
                ]);
            }
        }
    }

    private static function ensureOltSeeded(Database $db): void
    {
        $cnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM olt_devices')['c'] ?? 0);
        if ($cnt > 0) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $rtr = $db->queryOne('SELECT id, pop_id, vpn_ip, host FROM routers ORDER BY id ASC LIMIT 1');
        $rtrId = $rtr ? (int) $rtr['id'] : null;
        $popId = $rtr && !empty($rtr['pop_id']) ? (int) $rtr['pop_id'] : 1;
        $rtrHost = $rtr ? (string) ($rtr['vpn_ip'] ?: $rtr['host']) : '10.218.42.201';

        $seeds = [
            [
                'code' => 'OLT-01',
                'name' => 'OLT ZTE C320 Pusat',
                'brand' => 'zte',
                'model' => 'ZXA10 C320 (GTGH 16-Port)',
                'pon_tech' => 'GPON',
                'pon_ports' => 16,
                'pop_id' => $popId,
                'router_id' => $rtrId,
                'area_name' => 'Pusat / DC',
                'connection_mode' => 'vpn_mikrotik_nat',
                'host' => $rtrHost,
                'local_ip' => '192.168.100.2',
                'web_protocol' => 'https',
                'web_port' => 443,
                'telnet_port' => 23,
                'ssh_port' => 22,
                'snmp_port' => 161,
                'nat_web_port' => 8443,
                'nat_telnet_port' => 2301,
                'nat_ssh_port' => 2201,
                'username' => 'zte',
                'password' => 'zte',
                'snmp_version' => 'v2c',
                'snmp_community' => 'exradius-ro',
                'status' => 'online',
                'latency_ms' => 12,
                'board_temp_c' => 41.2,
                'cpu_pct' => 22,
                'ram_pct' => 44,
                'uptime_str' => '48d 11h 20m',
            ],
            [
                'code' => 'OLT-02',
                'name' => 'OLT HSGQ-E08 BC 1',
                'brand' => 'hsgq',
                'model' => 'HSGQ-E08 EPON 8-Port',
                'pon_tech' => 'EPON',
                'pon_ports' => 8,
                'pop_id' => $popId,
                'router_id' => $rtrId,
                'area_name' => 'BC 1',
                'connection_mode' => 'vpn_mikrotik_nat',
                'host' => $rtrHost,
                'local_ip' => '192.168.100.10',
                'web_protocol' => 'http',
                'web_port' => 80,
                'telnet_port' => 23,
                'ssh_port' => 22,
                'snmp_port' => 161,
                'nat_web_port' => 8882,
                'nat_telnet_port' => 2302,
                'nat_ssh_port' => 2202,
                'username' => 'admin',
                'password' => 'admin',
                'snmp_version' => 'v2c',
                'snmp_community' => 'public',
                'status' => 'online',
                'latency_ms' => 18,
                'board_temp_c' => 46.8,
                'cpu_pct' => 31,
                'ram_pct' => 52,
                'uptime_str' => '19d 04h 09m',
            ],
            [
                'code' => 'OLT-03',
                'name' => 'OLT C-Data FD1608S GPON',
                'brand' => 'cdata',
                'model' => 'FD1608S-B0 8-Port GPON',
                'pon_tech' => 'GPON',
                'pon_ports' => 8,
                'pop_id' => $popId,
                'router_id' => $rtrId,
                'area_name' => 'BC 2',
                'connection_mode' => 'direct_public',
                'host' => '103.180.55.12',
                'local_ip' => '192.168.88.200',
                'web_protocol' => 'http',
                'web_port' => 8080,
                'telnet_port' => 23,
                'ssh_port' => 22,
                'snmp_port' => 161,
                'nat_web_port' => 8080,
                'nat_telnet_port' => 23,
                'nat_ssh_port' => 22,
                'username' => 'root',
                'password' => 'admin',
                'snmp_version' => 'v2c',
                'snmp_community' => 'public',
                'status' => 'online',
                'latency_ms' => 15,
                'board_temp_c' => 43.0,
                'cpu_pct' => 19,
                'ram_pct' => 39,
                'uptime_str' => '62d 18h 45m',
            ],
        ];
        foreach ($seeds as $s) {
            $db->insert('olt_devices', array_merge($s, [
                'api_port' => 0,
                'enable_password' => '',
                'last_check_at' => $now,
                'notes' => 'Auto-seeded OLT multi-brand profile',
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }
    }

    private static function ensureTopologyGeoSeeded(Database $db): void
    {
        // Backfill missing POP coordinates from linked ODP centroids or defaults
        $pops = $db->query('SELECT id, code, city, latitude, longitude FROM pops ORDER BY id ASC');
        foreach ($pops as $idx => $p) {
            if ($p['latitude'] !== null && $p['longitude'] !== null) continue;
            $odpAvg = $db->queryOne(
                'SELECT AVG(latitude) AS la, AVG(longitude) AS lo FROM odp_nodes WHERE pop_id = :pid AND latitude IS NOT NULL AND longitude IS NOT NULL',
                [':pid' => (int) $p['id']]
            );
            $lat = ($odpAvg && $odpAvg['la'] !== null) ? round((float) $odpAvg['la'] + 0.0022, 6) : round(-6.2600 - ($idx * 0.025), 6);
            $lng = ($odpAvg && $odpAvg['lo'] !== null) ? round((float) $odpAvg['lo'] - 0.0018, 6) : round(106.8180 + ($idx * 0.028), 6);
            $db->update('pops', ['latitude' => $lat, 'longitude' => $lng], 'id = :id', [':id' => (int) $p['id']]);
        }

        // Backfill missing OLT coordinates positioned near parent POP / ODPs
        $olts = $db->query(
            'SELECT o.id, o.pop_id, o.name, o.brand, o.latitude, o.longitude, p.latitude AS pop_lat, p.longitude AS pop_lng
             FROM olt_devices o LEFT JOIN pops p ON p.id = o.pop_id ORDER BY o.id ASC'
        );
        foreach ($olts as $idx => $o) {
            if ($o['latitude'] !== null && $o['longitude'] !== null) continue;
            $baseLat = $o['pop_lat'] !== null ? (float) $o['pop_lat'] : -6.2610;
            $baseLng = $o['pop_lng'] !== null ? (float) $o['pop_lng'] : 106.8190;
            $angle = ($idx * 1.15);
            $lat = round($baseLat + sin($angle) * 0.0016, 6);
            $lng = round($baseLng + cos($angle) * 0.0018, 6);
            $db->update('olt_devices', ['latitude' => $lat, 'longitude' => $lng], 'id = :id', [':id' => (int) $o['id']]);
        }

        // Auto-link ODP nodes to matching OLT device (by olt_name match or same POP fallback) when olt_id is null
        $allOlts = $db->query('SELECT id, pop_id, name, brand FROM olt_devices ORDER BY id ASC');
        if (!empty($allOlts)) {
            $odpsUnlinked = $db->query('SELECT id, pop_id, olt_name FROM odp_nodes WHERE olt_id IS NULL OR olt_id = 0');
            foreach ($odpsUnlinked as $odp) {
                $matchedId = null;
                $onLow = strtolower(trim((string) ($odp['olt_name'] ?? '')));
                foreach ($allOlts as $ao) {
                    if ($onLow !== '' && (str_contains(strtolower($ao['name']), $onLow) || str_contains($onLow, strtolower($ao['brand'])))) {
                        $matchedId = (int) $ao['id'];
                        break;
                    }
                }
                if (!$matchedId) {
                    foreach ($allOlts as $ao) {
                        if ((int) ($ao['pop_id'] ?: 1) === (int) ($odp['pop_id'] ?: 1)) {
                            $matchedId = (int) $ao['id'];
                            break;
                        }
                    }
                }
                if (!$matchedId) $matchedId = (int) $allOlts[0]['id'];
                $db->update('odp_nodes', ['olt_id' => $matchedId], 'id = :id', [':id' => (int) $odp['id']]);
            }
        }

        // If no customers have GPS coordinates yet, gently distribute ODP-linked customers around their parent ODP
        $mappedCustCnt = (int) ($db->queryOne('SELECT COUNT(*) AS c FROM customers WHERE latitude IS NOT NULL AND longitude IS NOT NULL')['c'] ?? 0);
        if ($mappedCustCnt === 0) {
            $custs = $db->query(
                'SELECT c.id, c.odp_id, c.odp_port, o.latitude AS odp_lat, o.longitude AS odp_lng
                 FROM customers c
                 JOIN odp_nodes o ON o.id = c.odp_id
                 WHERE o.latitude IS NOT NULL AND o.longitude IS NOT NULL
                 ORDER BY c.odp_id ASC, c.odp_port ASC, c.id ASC'
            );
            foreach ($custs as $idx => $c) {
                $port = max(1, (int) ($c['odp_port'] ?: ($idx + 1)));
                $angle = (($port * 2.39996) + ((int) $c['id'] * 0.45));
                $distDeg = 0.00045 + (($port % 5) * 0.00022);
                $lat = round((float) $c['odp_lat'] + sin($angle) * $distDeg, 6);
                $lng = round((float) $c['odp_lng'] + cos($angle) * $distDeg, 6);
                $db->update('customers', ['latitude' => $lat, 'longitude' => $lng], 'id = :id', [':id' => (int) $c['id']]);
            }
        }
    }

    private static function ensureStaffUserEmployeeLinks(Database $db): void
    {
        $unlinkedEmps = $db->query('SELECT id, full_name, email FROM employees WHERE user_id IS NULL OR user_id = 0 ORDER BY id ASC');
        if (empty($unlinkedEmps)) return;

        $linkedUserIds = [];
        foreach ($db->query('SELECT user_id FROM employees WHERE user_id IS NOT NULL AND user_id > 0') as $r) {
            $linkedUserIds[(int) $r['user_id']] = true;
        }
        $users = $db->query('SELECT id, full_name, email FROM users ORDER BY id ASC');
        foreach ($unlinkedEmps as $emp) {
            $empEmail = strtolower(trim((string) ($emp['email'] ?? '')));
            $empName = strtolower(trim((string) ($emp['full_name'] ?? '')));
            $matchedUserId = null;
            foreach ($users as $u) {
                $uid = (int) $u['id'];
                if (isset($linkedUserIds[$uid])) continue;
                $uEmail = strtolower(trim((string) ($u['email'] ?? '')));
                $uName = strtolower(trim((string) ($u['full_name'] ?? '')));
                if (($empEmail !== '' && $uEmail === $empEmail) || ($empName !== '' && $uName === $empName)) {
                    $matchedUserId = $uid;
                    break;
                }
            }
            if ($matchedUserId) {
                $db->update('employees', ['user_id' => $matchedUserId], 'id = :id', [':id' => (int) $emp['id']]);
                $linkedUserIds[$matchedUserId] = true;
            }
        }
    }
}
