<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Security\BasicAuthenticator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks the configured user name and password, if any, for the endpoints.
 *
 * @internal
 */
final readonly class PrinterAuthentication
{
    public function __construct(
        private ?BasicAuthenticator $authenticator = null,
    ) {
    }

    public function isAuthorized(Request $request): bool
    {
        return $this->authenticator === null
            || $this->authenticator->accepts($request->getUser(), $request->getPassword());
    }

    public function challenge(): Response
    {
        return new JsonResponse(
            ['error' => 'Invalid CloudPRNT user name or password'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => BasicAuthenticator::CHALLENGE]
        );
    }
}
