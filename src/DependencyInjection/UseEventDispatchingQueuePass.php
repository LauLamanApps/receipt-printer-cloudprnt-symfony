<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\DependencyInjection;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobQueueInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Symfony aliases an interface to the application's only implementation of it.
 * For a custom queue that would replace the bundle's alias, so jobs would be
 * enqueued without events.
 *
 * @internal
 */
final readonly class UseEventDispatchingQueuePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('receipt_printer_cloudprnt.queue') || !$container->hasAlias(PrintJobQueueInterface::class)) {
            return;
        }

        $storage = (string) $container->getDefinition('receipt_printer_cloudprnt.queue')->getArgument(0);
        $alias = $container->getAlias(PrintJobQueueInterface::class);
        if ((string) $alias === $storage) {
            $container->setAlias(PrintJobQueueInterface::class, 'receipt_printer_cloudprnt.queue')
                ->setPublic($alias->isPublic());
        }
    }
}
