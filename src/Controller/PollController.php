<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\PollRequest;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST: a printer reports its status and asks whether there is a job to print.
 */
final readonly class PollController
{
    public function __construct(
        private CloudPrntServer $server,
        private PrinterAuthentication $authentication,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        $printerMac = \is_array($data) && \is_string($data['printerMAC'] ?? null) ? $data['printerMAC'] : '';
        if (!$this->authentication->isAuthorized($request, $printerMac)) {
            return $this->authentication->challenge();
        }

        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'Invalid CloudPRNT poll body'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->server->poll(PollRequest::fromArray($data))->toArray());
    }
}
