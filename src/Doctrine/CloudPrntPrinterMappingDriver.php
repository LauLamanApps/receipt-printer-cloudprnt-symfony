<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata as OrmClassMetadata;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Doctrine\Persistence\Mapping\Driver\MappingDriver;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\CloudPrntPrinter;

/**
 * Maps CloudPrntPrinter. That class is in the framework-agnostic package, so
 * it cannot carry Doctrine attributes itself.
 */
final class CloudPrntPrinterMappingDriver implements MappingDriver
{
    /** @param OrmClassMetadata<object> $metadata */
    public function loadMetadataForClass(string $className, ClassMetadata $metadata): void
    {
        $metadata->setPrimaryTable(['name' => 'cloudprnt_printer']);

        $metadata->mapField(['fieldName' => 'mac', 'columnName' => 'mac', 'type' => Types::STRING, 'length' => 17, 'id' => true]);
        $this->field($metadata, 'name', 'name', Types::STRING, nullable: true);
        $this->field($metadata, 'uniqueId', 'unique_id', Types::STRING, nullable: true);
        $this->field($metadata, 'statusCode', 'status_code', Types::STRING);
        $this->field($metadata, 'rawStatus', 'raw_status', Types::STRING, nullable: true);
        $this->field($metadata, 'printingInProgress', 'printing_in_progress', Types::BOOLEAN);
        $this->field($metadata, 'firstSeenAt', 'first_seen_at', Types::DATETIME_IMMUTABLE);
        $this->field($metadata, 'lastSeenAt', 'last_seen_at', Types::DATETIME_IMMUTABLE);
        $this->field($metadata, 'clientType', 'client_type', Types::STRING, nullable: true);
        $this->field($metadata, 'clientVersion', 'client_version', Types::STRING, nullable: true);
        $this->field($metadata, 'mediaTypes', 'media_types', Types::TEXT, nullable: true);
        $this->field($metadata, 'paperWidthMm', 'paper_width_mm', Types::FLOAT, nullable: true);
        $this->field($metadata, 'printWidthMm', 'print_width_mm', Types::FLOAT, nullable: true);
        $this->field($metadata, 'detailsRequestedAt', 'details_requested_at', Types::DATETIME_IMMUTABLE, nullable: true);
        $this->field($metadata, 'detailsReceivedAt', 'details_received_at', Types::DATETIME_IMMUTABLE, nullable: true);
        $this->field($metadata, 'model', 'model', Types::STRING, nullable: true);
        $this->field($metadata, 'configuredPaperWidthMm', 'configured_paper_width_mm', Types::SMALLINT, nullable: true);
    }

    public function getAllClassNames(): array
    {
        return [CloudPrntPrinter::class];
    }

    public function isTransient(string $className): bool
    {
        return $className !== CloudPrntPrinter::class;
    }

    /** @param OrmClassMetadata<object> $metadata */
    private function field(
        OrmClassMetadata $metadata,
        string $property,
        string $column,
        string $type,
        bool $nullable = false,
    ): void {
        $mapping = ['fieldName' => $property, 'columnName' => $column, 'type' => $type, 'nullable' => $nullable];
        if ($type === Types::STRING) {
            $mapping['length'] = 255;
        }
        $metadata->mapField($mapping);
    }
}
