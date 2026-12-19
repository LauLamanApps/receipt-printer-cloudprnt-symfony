<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security;

/**
 * Decides whether a printer may use the CloudPRNT endpoints. Implement it to
 * check credentials yourself, e.g. a login per customer, and configure the
 * service id under "authenticator".
 */
interface PrinterAuthenticatorInterface
{
    /**
     * Called on every request of a printer, so every few seconds.
     *
     * @param string $printerMac MAC address the request is for, in lower case with colons, or an empty string if
     *                           it is missing. It is only a claim: check that it belongs to the account, or
     *                           serve jobs per account. Otherwise one account can download the
     *                           jobs of another.
     * @param string|null $username null when the printer sent no credentials
     * @param string|null $password null when the printer sent no credentials
     *
     * @return string|null the account that logged in, available from CurrentPrinterAccount; null refuses the printer
     */
    public function authenticate(
        string $printerMac,
        ?string $username,
        #[\SensitiveParameter] ?string $password,
    ): ?string;
}
