<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\JobRequest;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET: a printer downloads the job that was announced in the poll response.
 */
final readonly class DownloadJobController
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

        $job = $this->server->getJob(new JobRequest(
            printerMac: $printerMac,
            token: $request->query->get('token'),
            type: $request->query->get('type'),
            uniqueId: $request->query->get('uid'),
        ));

        if ($job === null) {
            return new JsonResponse(['error' => 'No job queued'], Response::HTTP_NOT_FOUND);
        }

        return new Response($job->payload, Response::HTTP_OK, ['Content-Type' => $job->mediaType]);
    }
}
