<?php

declare(strict_types=1);

use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\CloudPrntController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add('receipt_printer_cloudprnt_poll', '')
        ->controller([CloudPrntController::class, 'poll'])
        ->methods(['POST']);

    $routes->add('receipt_printer_cloudprnt_job', '')
        ->controller([CloudPrntController::class, 'getJob'])
        ->methods(['GET']);

    $routes->add('receipt_printer_cloudprnt_confirm', '')
        ->controller([CloudPrntController::class, 'confirmJob'])
        ->methods(['DELETE']);
};
