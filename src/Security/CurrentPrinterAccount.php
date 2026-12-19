<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The account a printer logged in with, as returned by the authenticator.
 * Inject it into your own queue or an event listener to tell accounts apart.
 */
final readonly class CurrentPrinterAccount
{
    /** @internal */
    public const REQUEST_ATTRIBUTE = '_cloudprnt_account';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Null outside a printer's request, e.g. when your application enqueues a
     * job, and when no authentication is configured.
     */
    public function get(): ?string
    {
        return $this->requestStack->getCurrentRequest()?->attributes->get(self::REQUEST_ATTRIBUTE);
    }
}
