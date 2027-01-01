<?php
/**
 * VizBill / EXRadius SaaS — Commercial ISP Billing Rental & Instant Tenant Provisioning Portal
 */
require_once file_exists(__DIR__ . '/app/Core/Bootstrap.php')
    ? __DIR__ . '/app/Core/Bootstrap.php'
    : __DIR__ . '/../app/Core/Bootstrap.php';

$viewPath = file_exists(__DIR__ . '/app/Views/saas_website.php')
    ? __DIR__ . '/app/Views/saas_website.php'
    : __DIR__ . '/../app/Views/saas_website.php';

require $viewPath;
