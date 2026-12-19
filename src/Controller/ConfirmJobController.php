<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\JobConfirmation;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * DELETE: a printer reports whether the job it downloaded was printed.
 */
final readonly class ConfirmJobController
{
    public function __construct(
        private CloudPrntServer $server,
        private PrinterAuthentication $authentication,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $printerMac = (string) $request->query->get('mac', '');
        if (!$this->authentication->isAuthorized($request, $printerMac)) {
            return $this->authentication->challenge();
        }

        $this->server->confirmJob(new JobConfirmation(
            printerMac: $printerMac,
            token: $request->query->get('token'),
            code: rawurldecode((string) $request->query->get('code', '200 OK')),
            uniqueId: $request->query->get('uid'),
        ));

        return new JsonResponse([]);
    }
}
