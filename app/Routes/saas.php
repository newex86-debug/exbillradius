<?php
declare(strict_types=1);

use App\Core\Container;
use App\Core\Router;

return static function (Router $router): void {
    // Public SaaS Pricing, Pre-Registration & Approved Tenant Provisioning
    $router->publicRoute('saas_public_plans', fn (Container $c) => $c->get('saasCtrl')->publicPlans());
    $router->publicRoute('saas_registration_submit', fn (Container $c) => $c->get('saasCtrl')->submitRegistration());
    $router->publicRoute('saas_registration_status', fn (Container $c) => $c->get('saasCtrl')->registrationStatus());
    $router->publicRoute('saas_public_register', fn (Container $c) => $c->get('saasCtrl')->publicRegister());
    $router->publicRoute('saas_subscription_status', fn (Container $c) => $c->get('saasCtrl')->subscriptionStatus());
    $router->publicRoute('saas_pg_webhook', fn (Container $c) => $c->get('saasCtrl')->pgWebhook());

    // Landlord Registration Approval Queue (Superadmin)
    $router->authRoute('saas_registration_approve', fn (Container $c, array $actor) => $c->get('saasCtrl')->approveRegistration($actor));
    $router->authRoute('saas_registration_reject', fn (Container $c, array $actor) => $c->get('saasCtrl')->rejectRegistration($actor));
    $router->authRoute('saas_registration_delete', fn (Container $c, array $actor) => $c->get('saasCtrl')->deleteRegistration(Router::idParam(), $actor));

    // Tenant Self-Service Upgrade, Downgrade & Payment (PG + Manual Transfer)
    $router->authRoute('saas_tenant_plan_change', fn (Container $c, array $actor) => $c->get('saasCtrl')->tenantPlanChange($actor));
    $router->authRoute('saas_tenant_pg_create', fn (Container $c, array $actor) => $c->get('saasCtrl')->tenantPgCreate($actor));
    $router->authRoute('saas_tenant_pg_confirm', fn (Container $c, array $actor) => $c->get('saasCtrl')->tenantPgConfirm($actor));
    $router->authRoute('saas_tenant_manual_transfer', fn (Container $c, array $actor) => $c->get('saasCtrl')->tenantManualTransfer($actor));

    // Landlord / SaaS Owner Management Console (Superadmin)
    $router->authRoute('saas_overview', fn (Container $c, array $actor) => $c->get('saasCtrl')->overview($actor));
    $router->authRoute('saas_tenant_save', fn (Container $c, array $actor) => $c->get('saasCtrl')->saveTenant($actor));
    $router->authRoute('saas_tenant_status', fn (Container $c, array $actor) => $c->get('saasCtrl')->setTenantStatus($actor));
    $router->authRoute('saas_tenant_delete', fn (Container $c, array $actor) => $c->get('saasCtrl')->deleteTenant(Router::idParam(), $actor));
    $router->authRoute('saas_plan_save', fn (Container $c, array $actor) => $c->get('saasCtrl')->savePlan($actor));
    $router->authRoute('saas_plan_delete', fn (Container $c, array $actor) => $c->get('saasCtrl')->deletePlan($actor));
    $router->authRoute('saas_invoice_create', fn (Container $c, array $actor) => $c->get('saasCtrl')->createInvoice($actor));
    $router->authRoute('saas_invoice_pay', fn (Container $c, array $actor) => $c->get('saasCtrl')->payInvoice($actor));
    $router->authRoute('saas_invoice_reject', fn (Container $c, array $actor) => $c->get('saasCtrl')->rejectInvoice($actor));
    $router->authRoute('saas_invoice_cancel', fn (Container $c, array $actor) => $c->get('saasCtrl')->cancelInvoice($actor));
    $router->authRoute('saas_infra_guide', fn (Container $c, array $actor) => $c->get('saasCtrl')->infraGuide(Router::idParam(), $actor));
    $router->authRoute('saas_calc_save', fn (Container $c, array $actor) => $c->get('saasCtrl')->saveCalculatorConfig($actor));
    $router->authRoute('saas_domain_save', fn (Container $c, array $actor) => $c->get('saasCtrl')->saveDomainConfig($actor));
    $router->authRoute('saas_domain_test', fn (Container $c, array $actor) => $c->get('saasCtrl')->testDomainConnection($actor));
    $router->authRoute('saas_tenant_dns_sync', fn (Container $c, array $actor) => $c->get('saasCtrl')->syncTenantDns(Router::idParam(), $actor));
    $router->authRoute('saas_finance_overview', fn (Container $c, array $actor) => $c->get('saasCtrl')->financeOverview($actor));
    $router->authRoute('saas_finance_entry_add', fn (Container $c, array $actor) => $c->get('saasCtrl')->addFinanceEntry($actor));
    $router->authRoute('saas_finance_entry_void', fn (Container $c, array $actor) => $c->get('saasCtrl')->voidFinanceEntry($actor));
    $router->authRoute('saas_finance_csv', fn (Container $c, array $actor) => $c->get('saasCtrl')->exportFinanceCsv($actor));
    $router->authRoute('saas_billing_cycle_save', fn (Container $c, array $actor) => $c->get('saasCtrl')->saveBillingCycleConfig($actor));
    $router->authRoute('saas_billing_cycle_run', fn (Container $c, array $actor) => $c->get('saasCtrl')->runBillingCycleAutomation($actor));
    $router->authRoute('saas_pg_save', fn (Container $c, array $actor) => $c->get('saasCtrl')->savePaymentGatewayConfig($actor));
    $router->authRoute('saas_pg_test', fn (Container $c, array $actor) => $c->get('saasCtrl')->testPaymentGatewayConfig($actor));
};
