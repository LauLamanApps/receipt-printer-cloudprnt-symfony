<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Security\BasicAuthenticator;

/**
 * One user name and password for all printers, from the configuration.
 */
final readonly class SharedCredentialsAuthenticator implements PrinterAuthenticatorInterface
{
    private BasicAuthenticator $authenticator;

    public function __construct(string $username, #[\SensitiveParameter] string $password)
    {
        $this->authenticator = new BasicAuthenticator($username, $password);
    }

    public function authenticate(
        string $printerMac,
        ?string $username,
        #[\SensitiveParameter] ?string $password,
    ): ?string {
        return $this->authenticator->accepts($username, $password) ? $username : null;
    }
}
