<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\MacAddress;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Security\BasicAuthenticator;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security\CurrentPrinterAccount;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security\PrinterAuthenticatorInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks the configured authenticator, if any, whether a printer may use the endpoints.
 *
 * @internal
 */
final readonly class PrinterAuthentication
{
    public function __construct(
        private ?PrinterAuthenticatorInterface $authenticator = null,
    ) {
    }

    public function isAuthorized(Request $request, string $printerMac): bool
    {
        if ($this->authenticator === null) {
            return true;
        }

        $account = $this->authenticator->authenticate(
            MacAddress::normalize($printerMac),
            $request->getUser(),
            $request->getPassword()
        );
        $request->attributes->set(CurrentPrinterAccount::REQUEST_ATTRIBUTE, $account);

        return $account !== null;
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
