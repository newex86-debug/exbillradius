<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $router): void {
    // Billing, Invoices, Finance & Export
    $router->authRoute('invoices', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->listInvoices($popScope));
    $router->authRoute('customer_billing', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->customerBilling($popScope, $actor));
    $router->authRoute('customer_settlements', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->customerSettlements($popScope, $actor));
    $router->authRoute('customer_settlement_validate', fn (Container $c, array $actor) => $c->get('billCtrl')->validateCustomerSettlement($actor));
    $router->authRoute('customer_settlement_validate_batch', fn (Container $c, array $actor) => $c->get('billCtrl')->validateBatchCustomerSettlements($actor));
    $router->authRoute('customer_settlement_cancel', fn (Container $c, array $actor) => $c->get('billCtrl')->cancelCustomerSettlement($actor));
    $router->authRoute('customer_settlement_revise', fn (Container $c, array $actor) => $c->get('billCtrl')->reviseCustomerSettlement($actor));
    $router->authRoute('invoice_rollback_info', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->getInvoiceRollbackInfo($actor, $popScope));
    $router->authRoute('invoices_generate', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->generateInvoices($actor, $popScope));
    $router->authRoute('invoice_pay', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->payInvoice($actor, $popScope));
    $router->authRoute('promise_create', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->createPromise($actor, $popScope));
    $router->authRoute('promise_cancel', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->cancelPromise($actor, $popScope));
    $router->authRoute('auto_isolir_run', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->runAutoIsolir($actor, $popScope));
    $router->authRoute('billing_stop_preview', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->stopPreview($popScope));
    $router->authRoute('billing_stop_execute', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->executeStopPermanen($actor, $popScope));
    $router->authRoute('finance', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->financeOverview($popScope));
    $router->authRoute('global_cashbook', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->globalCashbook($popScope));
    $router->authRoute('cash_account_save', fn (Container $c, array $actor) => $c->get('billCtrl')->saveCashAccount($actor));
    $router->authRoute('cashbook_entry_create', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->createCashbookEntry($actor, $popScope));
    $router->authRoute('cashbook_entry_void', fn (Container $c, array $actor) => $c->get('billCtrl')->voidCashbookEntry($actor));
    $router->authRoute('global_cashbook_csv', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->exportGlobalCashbookCsv($popScope));
    $router->authRoute('tax_report', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->taxReport($popScope));
    $router->authRoute('tax_config_save', fn (Container $c, array $actor) => $c->get('billCtrl')->taxConfigSave($actor));
    $router->authRoute('tax_entry_add', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->taxEntryAdd($actor, $popScope));
    $router->authRoute('tax_entry_delete', fn (Container $c, array $actor) => $c->get('billCtrl')->taxEntryDelete($actor));
    $router->authRoute('tax_report_csv', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->exportTaxReportCsv($popScope));
    $router->authRoute('expense_add', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->addExpense($actor, $popScope));
    $router->authRoute('export_csv', fn (Container $c, array $actor, ?int $popScope) => $c->get('billCtrl')->exportCsv(trim((string) ($_GET['type'] ?? 'payments')), $popScope));

    // Payment Gateway Admin Console
    $router->authRoute('pg_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('pgCtrl')->overview($popScope));
    $router->authRoute('pg_create_tx', fn (Container $c, array $actor, ?int $popScope) => $c->get('pgCtrl')->createTransaction($actor, $popScope));
    $router->authRoute('pg_simulate_paid', fn (Container $c, array $actor, ?int $popScope) => $c->get('pgCtrl')->simulateWebhookPaid($actor, $popScope));
    $router->authRoute('pg_check_status', fn (Container $c, array $actor, ?int $popScope) => $c->get('pgCtrl')->checkStatus($actor, $popScope));
    $router->authRoute('pg_channel_save', fn (Container $c, array $actor) => $c->get('pgCtrl')->saveChannel($actor));
    $router->authRoute('pg_config_save', fn (Container $c, array $actor) => $c->get('pgCtrl')->saveConfig($actor));
    $router->authRoute('pg_test_config', fn (Container $c) => $c->get('pgCtrl')->testConfig());

    // Smart Billing Cycle Engine
    $router->authRoute('cycle_overview', fn (Container $c, array $actor, ?int $popScope) => $c->get('cycCtrl')->overview($popScope));
    $router->authRoute('cycle_run', fn (Container $c, array $actor, ?int $popScope) => $c->get('cycCtrl')->runCycle($actor, $popScope));
    $router->authRoute('cycle_rules_save', fn (Container $c, array $actor) => $c->get('cycCtrl')->saveRules($actor));
    $router->authRoute('cycle_prorata_calc', fn (Container $c) => $c->get('cycCtrl')->calcProrata());
    $router->authRoute('cycle_deposit_topup', fn (Container $c, array $actor) => $c->get('cycCtrl')->topupDeposit($actor));
    $router->authRoute('cycle_promise_set', fn (Container $c, array $actor) => $c->get('cycCtrl')->setPromise($actor));
    $router->authRoute('cycle_vip_toggle', fn (Container $c, array $actor) => $c->get('cycCtrl')->toggleVip($actor));
};
