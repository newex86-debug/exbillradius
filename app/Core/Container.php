<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Lightweight lazy Dependency Injection container.
 * Instantiates only the services/controllers needed by the matched HTTP or CLI route.
 */
class Container
{
    /** @var array<string, callable(self): mixed> */
    private array $factories = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /**
     * Register a shared singleton factory.
     *
     * @param callable(self): mixed $factory
     */
    public function singleton(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]) || isset($this->instances[$id]);
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }
        if (!isset($this->factories[$id])) {
            throw new \RuntimeException("Service tidak terdaftar di container: {$id}");
        }
        $this->instances[$id] = ($this->factories[$id])($this);
        return $this->instances[$id];
    }

    /**
     * Build standard application container with lazy service & controller factories.
     */
    public static function bootDefault(?Database $dbInstance = null): self
    {
        $c = new self();

        $c->singleton('db', fn (): Database => $dbInstance ?? Database::getInstance());
        $c->singleton('auth', fn (self $c): Auth => new Auth($c->get('db')));
        $c->singleton('mikrotik', fn (self $c): \App\Services\MikroTikService => new \App\Services\MikroTikService($c->get('db')));
        $c->singleton('notifier', fn (self $c): \App\Services\NotificationService => new \App\Services\NotificationService($c->get('db')));
        $c->singleton('radius', fn (self $c): \App\Services\RadiusService => new \App\Services\RadiusService($c->get('db')));
        $c->singleton('brandingSvc', fn (self $c): \App\Services\BrandingService => new \App\Services\BrandingService($c->get('db')));
        $c->singleton('ai', fn (self $c): \App\Services\SmartIntelligenceService => new \App\Services\SmartIntelligenceService($c->get('db')));
        $c->singleton('ontStockSvc', fn (self $c): \App\Services\OntStockService => new \App\Services\OntStockService($c->get('db'), $c->get('auth')));
        $c->singleton('billing', fn (self $c): \App\Services\BillingService => new \App\Services\BillingService(
            $c->get('db'),
            $c->get('mikrotik'),
            $c->get('notifier'),
            $c->get('auth'),
            $c->get('radius')
        ));
        $c->singleton('resellerSvc', fn (self $c): \App\Services\ResellerService => new \App\Services\ResellerService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('billing'),
            $c->get('radius')
        ));
        $c->singleton('resellerBillingSvc', fn (self $c): \App\Services\ResellerBillingService => new \App\Services\ResellerBillingService(
            $c->get('db'),
            $c->get('auth')
        ));
        $c->singleton('voucherFinanceSvc', fn (self $c): \App\Services\VoucherFinanceService => new \App\Services\VoucherFinanceService(
            $c->get('db'),
            $c->get('auth')
        ));
        $c->singleton('cashbookSvc', fn (self $c): \App\Services\GlobalCashbookService => new \App\Services\GlobalCashbookService(
            $c->get('db'),
            $c->get('auth')
        ));
        $c->singleton('taxSvc', fn (self $c): \App\Services\TaxComplianceService => new \App\Services\TaxComplianceService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('voucherFinanceSvc'),
            $c->get('cashbookSvc')
        ));
        $c->singleton('voucherMonitorSvc', fn (self $c): \App\Services\VoucherMonitorService => new \App\Services\VoucherMonitorService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('radius')
        ));
        $c->singleton('voucherSalesSvc', fn (self $c): \App\Services\VoucherSalesService => new \App\Services\VoucherSalesService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('notifier'),
            $c->get('radius')
        ));
        $c->singleton('customerMonitorSvc', fn (self $c): \App\Services\CustomerMonitorService => new \App\Services\CustomerMonitorService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('billing'),
            $c->get('mikrotik'),
            $c->get('radius')
        ));
        $c->singleton('pg', function (self $c): \App\Services\PaymentGatewayService {
            $pg = new \App\Services\PaymentGatewayService($c->get('db'), $c->get('billing'), $c->get('auth'));
            $pg->setResellerService($c->get('resellerSvc'));
            return $pg;
        });
        $c->singleton('cycleSvc', fn (self $c): \App\Services\SmartBillingCycleService => new \App\Services\SmartBillingCycleService(
            $c->get('db'),
            $c->get('billing'),
            $c->get('notifier'),
            $c->get('radius'),
            $c->get('auth')
        ));
        $c->singleton('payrollSvc', fn (self $c): \App\Services\PayrollService => new \App\Services\PayrollService(
            $c->get('db'),
            $c->get('notifier'),
            $c->get('auth')
        ));
        $c->singleton('incentiveSvc', fn (self $c): \App\Services\IncentiveDeductionService => new \App\Services\IncentiveDeductionService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('payrollSvc')
        ));
        $c->singleton('bookingSvc', fn (self $c): \App\Services\BookingService => new \App\Services\BookingService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('billing'),
            $c->get('mikrotik'),
            $c->get('notifier'),
            $c->get('radius'),
            $c->get('cycleSvc')
        ));
        $c->singleton('remoteOntSvc', fn (self $c): \App\Services\RemoteOntService => new \App\Services\RemoteOntService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('mikrotik')
        ));
        $c->singleton('migrationSvc', fn (self $c): \App\Services\MigrationService => new \App\Services\MigrationService(
            $c->get('db'),
            $c->get('auth'),
            $c->get('mikrotik'),
            $c->get('radius')
        ));
        $c->singleton('saasSvc', fn (): \App\Services\SaasService => new \App\Services\SaasService());
        $c->singleton('queue', fn (self $c): QueueService => new QueueService($c));

        // Controllers
        $c->singleton('dashCtrl', fn (self $c): \App\Controllers\DashboardController => new \App\Controllers\DashboardController(
            $c->get('db'),
            $c->get('mikrotik'),
            $c->get('ai')
        ));
        $c->singleton('custCtrl', fn (self $c): \App\Controllers\CustomerController => new \App\Controllers\CustomerController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('billing'),
            $c->get('radius'),
            $c->get('cycleSvc'),
            $c->get('customerMonitorSvc')
        ));
        $c->singleton('billCtrl', fn (self $c): \App\Controllers\BillingController => new \App\Controllers\BillingController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('billing'),
            $c->get('cashbookSvc'),
            $c->get('taxSvc')
        ));
        $c->singleton('netCtrl', fn (self $c): \App\Controllers\NetworkController => new \App\Controllers\NetworkController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('mikrotik'),
            $c->get('radius'),
            $c->get('remoteOntSvc')
        ));
        $c->singleton('opsCtrl', fn (self $c): \App\Controllers\OperationsController => new \App\Controllers\OperationsController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('notifier'),
            $c->get('billing'),
            $c->get('radius'),
            $c->get('brandingSvc'),
            $c->get('voucherFinanceSvc'),
            $c->get('voucherMonitorSvc'),
            $c->get('voucherSalesSvc')
        ));
        $c->singleton('radCtrl', fn (self $c): \App\Controllers\RadiusController => new \App\Controllers\RadiusController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('radius')
        ));
        $c->singleton('pgCtrl', fn (self $c): \App\Controllers\PaymentGatewayController => new \App\Controllers\PaymentGatewayController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('pg')
        ));
        $c->singleton('popCtrl', fn (self $c): \App\Controllers\PopController => new \App\Controllers\PopController(
            $c->get('db'),
            $c->get('auth')
        ));
        $c->singleton('cycCtrl', fn (self $c): \App\Controllers\BillingCycleController => new \App\Controllers\BillingCycleController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('cycleSvc')
        ));
        $c->singleton('payCtrl', fn (self $c): \App\Controllers\PayrollController => new \App\Controllers\PayrollController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('payrollSvc'),
            $c->get('incentiveSvc')
        ));
        $c->singleton('resCtrl', fn (self $c): \App\Controllers\ResellerController => new \App\Controllers\ResellerController(
            $c->get('resellerSvc'),
            $c->get('resellerBillingSvc')
        ));
        $c->singleton('resBillCtrl', fn (self $c): \App\Controllers\ResellerBillingController => new \App\Controllers\ResellerBillingController(
            $c->get('resellerBillingSvc'),
            $c->get('auth')
        ));
        $c->singleton('bookCtrl', fn (self $c): \App\Controllers\BookingController => new \App\Controllers\BookingController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('bookingSvc')
        ));
        $c->singleton('masterCtrl', fn (self $c): \App\Controllers\MasterDataController => new \App\Controllers\MasterDataController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('migrationSvc')
        ));
        $c->singleton('saasCtrl', fn (self $c): \App\Controllers\SaasController => new \App\Controllers\SaasController(
            $c->get('db'),
            $c->get('auth'),
            $c->get('saasSvc')
        ));

        return $c;
    }
}
