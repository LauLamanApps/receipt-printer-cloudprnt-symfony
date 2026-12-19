<?php

declare(strict_types=1);

use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\ConfirmJobController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\DownloadJobController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\PollController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add('receipt_printer_cloudprnt_poll', '')
        ->controller(PollController::class)
        ->methods(['POST']);

    $routes->add('receipt_printer_cloudprnt_job', '')
        ->controller(DownloadJobController::class)
        ->methods(['GET']);

    $routes->add('receipt_printer_cloudprnt_confirm', '')
        ->controller(ConfirmJobController::class)
        ->methods(['DELETE']);
};
