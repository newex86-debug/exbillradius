<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Response;
use App\Core\Router;

return static function (Router $router): void {
    // Vouchers
    $router->authRoute('vouchers', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->listVouchers($popScope));
    $router->authRoute('vouchers_generate', fn (Container $c, array $actor) => $c->get('opsCtrl')->generateVouchers($actor));
    $router->authRoute('voucher_profile_save', fn (Container $c, array $actor) => $c->get('custCtrl')->savePackage($actor));
    $router->authRoute('voucher_profile_sync', fn (Container $c, array $actor, ?int $popScope) => $c->get('custCtrl')->syncPackageNetwork($actor, $popScope));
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

    // WhatsApp Helper, Settings, Branding & Staff Users
    $router->authRoute('whatsapp_send', fn (Container $c, array $actor, ?int $popScope) => $c->get('opsCtrl')->sendWhatsapp($actor, $popScope));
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
    $router->authRoute('user_update_role', fn (Container $c, array $actor) => $c->get('opsCtrl')->updateUserRole($actor));
    $router->authRoute('roles_matrix', fn (Container $c) => $c->get('opsCtrl')->getRolesMatrix());
    $router->authRoute('roles_matrix_save', fn (Container $c, array $actor) => $c->get('opsCtrl')->saveRolesMatrix($actor));

    // Master Data Hub (Wilayah/Area, Tipe ONT/CPE & Referensi Induk)
    $router->authRoute('master_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->overview($popScope));
    $router->authRoute('master_references', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->references($popScope));
    $router->authRoute('master_area_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->saveArea($actor, $popScope));
    $router->authRoute('master_area_delete', fn (Container $c, array $actor) => $c->get('masterCtrl')->deleteArea(Router::idParam(), $actor));
    $router->authRoute('master_ont_save', fn (Container $c, array $actor) => $c->get('masterCtrl')->saveOntModel($actor));
    $router->authRoute('master_ont_delete', fn (Container $c, array $actor) => $c->get('masterCtrl')->deleteOntModel(Router::idParam(), $actor));
    $router->authRoute('master_ont_stock_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->saveOntStock($actor, $popScope));
    $router->authRoute('master_ont_stock_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('masterCtrl')->deleteOntStock(Router::idParam(), $actor, $popScope));

    // SDM, Penggajian, BPJS, Insentif/Potongan & Auto-Transfer Disbursement
    $router->authRoute('payroll_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->overview($popScope));
    $router->authRoute('payroll_employee_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->saveEmployeeConfig($actor, $popScope));
    $router->authRoute('payroll_salary_quick', fn (Container $c, array $actor) => $c->get('payCtrl')->saveQuickBaseSalary($actor));
    $router->authRoute('payroll_slip_detail', fn (Container $c) => $c->get('payCtrl')->slipDetail());
    $router->authRoute('payroll_cleanup_orphan', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->cleanupOrphanIncentives($actor, $popScope));
    $router->authRoute('payroll_disburse', fn (Container $c, array $actor) => $c->get('payCtrl')->disburseEmployee($actor));
    $router->authRoute('payroll_disburse_batch', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->disburseBatch($actor, $popScope));
    $router->authRoute('payroll_adjustments', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->adjustmentsOverview($popScope));
    $router->authRoute('payroll_adjustment_save', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->saveAdjustment($actor, $popScope));
    $router->authRoute('payroll_adjustment_disburse', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->disburseAdjustments($actor, $popScope));
    $router->authRoute('payroll_adjustment_delete', fn (Container $c, array $actor, ?int $popScope) => $c->get('payCtrl')->deleteAdjustments($actor, $popScope));
    $router->authRoute('payroll_categories', fn (Container $c) => $c->get('payCtrl')->categories());
    $router->authRoute('payroll_category_save', fn (Container $c, array $actor) => $c->get('payCtrl')->saveCategory($actor));
    $router->authRoute('payroll_category_toggle', fn (Container $c, array $actor) => $c->get('payCtrl')->toggleCategory($actor));
    $router->authRoute('payroll_category_delete', fn (Container $c, array $actor) => $c->get('payCtrl')->deleteCategory(Router::idParam(), $actor));
    $router->authRoute('payroll_settings_get', fn (Container $c, array $actor) => $c->get('payCtrl')->getSettings($actor));
    $router->authRoute('payroll_settings_save', fn (Container $c, array $actor) => $c->get('payCtrl')->saveSettings($actor));
    $router->authRoute('payroll_provider_test', fn (Container $c, array $actor) => $c->get('payCtrl')->testProvider($actor));
    $router->publicRoute('payroll_disburse_webhook', fn (Container $c) => $c->get('payCtrl')->disburseWebhook());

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
