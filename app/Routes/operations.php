<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Response;
use App\Core\Router;

return static function (Router $router): void {
    // HR, Karyawan & Smart Payroll
    $router->authRoute('payroll_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->overview($popScope));
    $router->authRoute('employee_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->saveEmployee($actor, $popScope));
    $router->authRoute('employee_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->deleteEmployee(Router::idParam(), $actor, $popScope));
    $router->authRoute('payroll_adj_add', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->addAdjustment($actor, $popScope));
    $router->authRoute('payroll_adj_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->deleteAdjustment(Router::idParam(), $actor, $popScope));
    $router->authRoute('payroll_generate', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->generate($actor, $popScope));
    $router->authRoute('payroll_approve', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->approve($actor, $popScope));
    $router->authRoute('payroll_pay', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->pay($actor, $popScope));
    $router->authRoute('payroll_pay_all', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->payAll($actor, $popScope));
    $router->authRoute('payroll_export_csv', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->exportCsv($popScope));
    $router->authRoute('position_save', fn (Container $c, array $actor) => $c->get('payCtrl')->savePosition($actor));
    $router->authRoute('position_delete', fn (Container $c, array $actor) => $c->get('payCtrl')->deletePosition(Router::idParam(), $actor));

    // Insentif & Potongan (Manual & Auto Engine)
    $router->authRoute('incentives_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->incentivesOverview($popScope));
    $router->authRoute('adjustment_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->saveAdjustment($actor, $popScope));
    $router->authRoute('payroll_rule_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->saveAutoRule($actor, $popScope));
    $router->authRoute('payroll_rule_toggle', fn (Container $c, array $actor) => $c->get('payCtrl')->toggleAutoRule($actor));
    $router->authRoute('payroll_rule_delete', fn (Container $c, array $actor) => $c->get('payCtrl')->deleteAutoRule(Router::idParam(), $actor));
    $router->authRoute('payroll_auto_sync', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->syncAutoRules($actor, $popScope));

    // Vouchers
    $router->authRoute('vouchers', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->listVouchers($popScope));
    $router->authRoute('vouchers_generate', fn (Container $c, array $actor) => $c->get('opsCtrl')->generateVouchers($actor));
    $router->authRoute('voucher_profile_save', fn (Container $c, array $actor) => $c->get('custCtrl')->savePackage($actor));
    $router->authRoute('voucher_kasbon_pay', fn (Container $c, array $actor) => $c->get('opsCtrl')->payKasbonBatch($actor));
    $router->authRoute('voucher_mark_sold', fn (Container $c, array $actor) => $c->get('opsCtrl')->markVoucherSold($actor));
    $router->authRoute('voucher_batch_delete', fn (Container $c, array $actor) => $c->get('opsCtrl')->deleteVoucherBatch($actor));
    $router->authRoute('voucher_finance', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->voucherFinance($popScope));
    $router->authRoute('voucher_finance_reseller_vouchers', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->voucherFinanceResellerVouchers($popScope));
    $router->authRoute('voucher_finance_expense', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->addVoucherExpense($actor, $popScope));
    $router->authRoute('voucher_finance_csv', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->exportVoucherFinanceCsv($popScope));
    $router->authRoute('voucher_monitor', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->voucherMonitor($popScope));
    $router->authRoute('voucher_detail', fn (Container $c) => $c->get('opsCtrl')->voucherDetail());
    $router->authRoute('voucher_kick', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherKick($actor));
    $router->authRoute('voucher_connect', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherConnect($actor));
    $router->authRoute('voucher_block', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherBlock($actor));
    $router->authRoute('voucher_unblock', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherUnblock($actor));
    $router->authRoute('voucher_reset_mac', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherResetMac($actor));
    $router->authRoute('voucher_extend', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherExtend($actor));
    $router->authRoute('voucher_delete', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherDelete($actor));
    $router->authRoute('voucher_cleanup_expired', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherCleanupExpired($actor));
    $router->authRoute('voucher_batch_action', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherBatchAction($actor));
    $router->authRoute('voucher_sales', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->voucherSalesOverview($popScope));
    $router->authRoute('voucher_sales_office', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->voucherSalesOfficeSell($actor, $popScope));
    $router->authRoute('voucher_sales_reseller', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->voucherSalesResellerSell($actor, $popScope));
    $router->authRoute('voucher_sales_confirm', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherSalesConfirm($actor));
    $router->authRoute('voucher_sales_void', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherSalesVoid($actor));
    $router->authRoute('voucher_sales_wa', fn (Container $c, array $actor) => $c->get('opsCtrl')->voucherSalesSendWa($actor));
    $router->authRoute('voucher_sales_batch_detail', fn (Container $c) => $c->get('opsCtrl')->voucherSalesBatchDetail());
    $router->authRoute('voucher_sales_csv', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->voucherSalesCsv($popScope));

    // Pendaftaran Mitra Reseller, Master Biller & Riwayat Isi Saldo
    $router->authRoute('reseller_partners', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->partnersOverview($popScope));
    $router->authRoute('reseller_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->save($actor, $popScope));
    $router->authRoute('reseller_toggle', fn (Container $c, array $actor) => $c->get('resCtrl')->toggleStatus($actor));
    $router->authRoute('biller_master', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->billerMasterOverview($popScope));
    $router->authRoute('biller_package_fee_save', fn (Container $c, array $actor) => $c->get('resCtrl')->saveBillerPackageFee($actor));
    $router->authRoute('reseller_bill_search', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->searchBills($popScope));
    $router->authRoute('reseller_bill_pay', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->payBill($actor, $popScope));
    $router->authRoute('reseller_topups', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->topupHistory($popScope));
    $router->authRoute('reseller_topup', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->topup($actor, $popScope));
    $router->authRoute('reseller_topup_review', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->reviewTopup($actor, $popScope));
    $router->authRoute('reseller_tx_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->deleteTx(Router::idParam(), $actor, $popScope));
    $router->authRoute('reseller_topups_csv', fn (Container $c, array $actor, ?int $popScope) => $c->get('resCtrl')->exportTopupsCsv($popScope));

    // Penagihan & Pelunasan Reseller Voucher (Kasbon & Konsinyasi Collector Hub + Validasi Kas)
    $router->authRoute('reseller_bills', fn (Container $c, array $actor, ?int $popScope) => $c->get('resBillCtrl')->dashboard($popScope));
    $router->authRoute('reseller_bill_create', fn (Container $c, array $actor, ?int $popScope) => $c->get('resBillCtrl')->create($actor, $popScope));
    $router->authRoute('reseller_bill_receive', fn (Container $c, array $actor) => $c->get('resBillCtrl')->receivePayment($actor));
    $router->authRoute('reseller_bill_promise', fn (Container $c, array $actor) => $c->get('resBillCtrl')->setPromise($actor));
    $router->authRoute('reseller_bill_delete', fn (Container $c, array $actor) => $c->get('resBillCtrl')->deleteBill(Router::idParam(), $actor));
    $router->authRoute('reseller_bill_detail', fn (Container $c) => $c->get('resBillCtrl')->detail((int) ($_GET['id'] ?? 0)));
    $router->authRoute('reseller_settlements', fn (Container $c, array $actor, ?int $popScope) => $c->get('resBillCtrl')->settlements($popScope));
    $router->authRoute('reseller_settlement_validate', fn (Container $c, array $actor) => $c->get('resBillCtrl')->validateSettlement($actor));
    $router->authRoute('reseller_settlement_validate_batch', fn (Container $c, array $actor) => $c->get('resBillCtrl')->validateBatchSettlements($actor));
    $router->authRoute('reseller_settlement_cancel', fn (Container $c, array $actor) => $c->get('resBillCtrl')->cancelSettlement($actor));

    // WhatsApp, Settings, Branding & Staff Users
    $router->authRoute('whatsapp', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->whatsappOverview($actor, $popScope));
    $router->authRoute('whatsapp_send', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->sendWhatsapp($actor, $popScope));
    $router->authRoute('whatsapp_template_save', fn (Container $c, array $actor) => $c->get('opsCtrl')->saveWaTemplate($actor));
    $router->authRoute('settings', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->getSettings($actor, $popScope));
    $router->authRoute('settings_save', fn (Container $c, array $actor) => $c->get('opsCtrl')->saveSettings($actor));
    $router->authRoute('system_guide', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->systemGuide($popScope));
    $router->authRoute('branding_get', fn (Container $c) => $c->get('opsCtrl')->getBranding());
    $router->authRoute('branding_save', fn (Container $c, array $actor) => $c->get('opsCtrl')->saveBranding($actor));
    $router->authRoute('branding_upload', fn (Container $c, array $actor) => $c->get('opsCtrl')->uploadBrandingLogo($actor));
    $router->authRoute('branding_delete', fn (Container $c, array $actor) => $c->get('opsCtrl')->deleteBrandingLogo($actor));
    $router->authRoute('branding_copy_to_invoice', fn (Container $c, array $actor) => $c->get('opsCtrl')->copyAppLogoToInvoice($actor));
    $router->authRoute('user_create', fn (Container $c, array $actor) => $c->get('opsCtrl')->createUser($actor));
    $router->authRoute('user_toggle_active', fn (Container $c, array $actor) => $c->get('opsCtrl')->toggleUserActive($actor));

    // Master Data Hub (Wilayah/Area, Tipe ONT/CPE & Referensi Induk)
    $router->authRoute('master_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->overview($popScope));
    $router->authRoute('master_references', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->references($popScope));
    $router->authRoute('master_area_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->saveArea($actor, $popScope));
    $router->authRoute('master_area_delete', fn (Container $c, array $actor) => $c->get('masterCtrl')->deleteArea(Router::idParam(), $actor));
    $router->authRoute('master_ont_save', fn (Container $c, array $actor) => $c->get('masterCtrl')->saveOntModel($actor));
    $router->authRoute('master_ont_delete', fn (Container $c, array $actor) => $c->get('masterCtrl')->deleteOntModel(Router::idParam(), $actor));
    $router->authRoute('master_ont_stock_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->saveOntStock($actor, $popScope));
    $router->authRoute('master_ont_stock_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->deleteOntStock(Router::idParam(), $actor, $popScope));

    // Billing & FreeRADIUS Migration Wizard
    $router->authRoute('migration_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->migrationOverview($popScope));
    $router->authRoute('migration_preview', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->migrationPreview($popScope));
    $router->authRoute('migration_execute', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->migrationExecute($actor, $popScope));
    $router->authRoute('migration_rollback', fn (Container $c, array $actor) => $c->get('masterCtrl')->migrationRollback($actor));
    $router->authRoute('migration_template', fn (Container $c) => $c->get('masterCtrl')->migrationTemplate());

    // Background Queue Monitor & Manual Worker Trigger (VPS observability)
    $router->authRoute('queue_stats', function (Container $c, array $actor): void {
        $c->get('auth')->requireRole($actor, ['superadmin', 'admin', 'noc']);
        $q = $c->get('queue');
        Response::ok(['stats' => $q->stats(), 'recent' => $q->recentJobs(20)]);
    });
    $router->authRoute('queue_run_once', function (Container $c, array $actor): void {
        $c->get('auth')->requireRole($actor, ['superadmin', 'admin']);
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 20)));
        $res = $c->get('queue')->processBatch($limit);
        Response::ok($res, "Diproses {$res['processed']} job (Selesai: {$res['completed']}, Gagal: {$res['failed']}).");
    });
};
