<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\JobConfirmation;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\JobRequest;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\PollRequest;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP endpoints for the Star CloudPRNT protocol. Point the printer's
 * CloudPRNT server URL at the route these actions are mounted on.
 */
final readonly class CloudPrntController
{
    public function __construct(
        private CloudPrntServer $server,
    ) {
    }

    public function poll(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'Invalid CloudPRNT poll body'], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse($this->server->poll(PollRequest::fromArray($data))->toArray());
    }

    public function getJob(Request $request): Response
    {
        $job = $this->server->getJob(new JobRequest(
            printerMac: (string) $request->query->get('mac', ''),
            token: $request->query->get('token'),
            type: $request->query->get('type'),
            uniqueId: $request->query->get('uid'),
        ));

        if ($job === null) {
            return new JsonResponse(['error' => 'No job queued'], Response::HTTP_NOT_FOUND);
        }

        return new Response($job->payload, Response::HTTP_OK, ['Content-Type' => $job->mediaType]);
    }

    public function confirmJob(Request $request): JsonResponse
    {
        $this->server->confirmJob(new JobConfirmation(
            printerMac: (string) $request->query->get('mac', ''),
            token: $request->query->get('token'),
            code: rawurldecode((string) $request->query->get('code', '200 OK')),
            uniqueId: $request->query->get('uid'),
        ));

        return new JsonResponse([]);
    }
}
