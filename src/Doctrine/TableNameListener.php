<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine;

use Doctrine\ORM\Event\LoadClassMetadataEventArgs;

/**
 * Applies the configured table names to the entity mappings.
 */
final readonly class TableNameListener
{
    /** @param array<class-string, string> $tables table name per entity class */
    public function __construct(
        private array $tables,
    ) {
    }

    public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
    {
        $metadata = $event->getClassMetadata();
        $table = $this->tables[$metadata->getName()] ?? null;

        if ($table !== null) {
            $metadata->setPrimaryTable(['name' => $table]);
        }
    }
}
