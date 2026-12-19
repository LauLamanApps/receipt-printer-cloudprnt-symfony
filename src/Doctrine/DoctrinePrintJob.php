<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobStatus;

/**
 * Doctrine row backing a CloudPRNT job. The auto-increment id provides the
 * FIFO order; the row is kept as history once the printer confirms.
 *
 * Mapped in config/doctrine/entity.
 */
class DoctrinePrintJob
{
    private ?int $id = null;

    private string $token;

    private string $printerMac;

    private string $mediaType;

    /** @var string|resource */
    private $payload;

    private \DateTimeImmutable $createdAt;

    private PrintJobStatus $status = PrintJobStatus::QUEUED;

    private ?\DateTimeImmutable $downloadedAt = null;

    private ?\DateTimeImmutable $completedAt = null;

    /** The result the printer reported, e.g. "200 OK". */
    private ?string $resultCode = null;

    public static function fromPrintJob(PrintJob $job): self
    {
        $entity = new self();
        $entity->token = $job->token;
        $entity->printerMac = $job->printerMac;
        $entity->mediaType = $job->mediaType;
        $entity->payload = $job->payload;
        $entity->createdAt = new \DateTimeImmutable();

        return $entity;
    }

    public function markDownloaded(): void
    {
        $this->status = PrintJobStatus::DOWNLOADED;
        $this->downloadedAt = new \DateTimeImmutable();
    }

    public function complete(bool $success, string $resultCode): void
    {
        $this->status = $success ? PrintJobStatus::PRINTED : PrintJobStatus::FAILED;
        $this->completedAt = new \DateTimeImmutable();
        $this->resultCode = $resultCode;
    }

    public function toPrintJob(): PrintJob
    {
        // Doctrine hydrates BLOB columns as streams on most platforms. Read
        // from the start: the same entity may be converted more than once.
        $payload = \is_resource($this->payload)
            ? (string) stream_get_contents($this->payload, offset: 0)
            : $this->payload;

        return new PrintJob(
            token: $this->token,
            printerMac: $this->printerMac,
            payload: $payload,
            mediaType: $this->mediaType,
        );
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getPrinterMac(): string
    {
        return $this->printerMac;
    }

    public function getMediaType(): string
    {
        return $this->mediaType;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getStatus(): PrintJobStatus
    {
        return $this->status;
    }

    public function getDownloadedAt(): ?\DateTimeImmutable
    {
        return $this->downloadedAt;
    }

    public function getCompletedAt(): ?\DateTimeImmutable
    {
        return $this->completedAt;
    }

    public function getResultCode(): ?string
    {
        return $this->resultCode;
    }
}
