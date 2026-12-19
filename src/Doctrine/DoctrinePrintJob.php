<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobStatus;

/**
 * Doctrine row backing a CloudPRNT job. The auto-increment id provides the
 * FIFO order; the row is kept as history once the printer confirms.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cloudprnt_print_job')]
#[ORM\Index(name: 'idx_cloudprnt_job_mac_status', columns: ['printer_mac', 'status'])]
#[ORM\UniqueConstraint(name: 'uniq_cloudprnt_job_token', columns: ['printer_mac', 'token'])]
class DoctrinePrintJob
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'token', length: 64)]
    private string $token;

    #[ORM\Column(name: 'printer_mac', length: 32)]
    private string $printerMac;

    #[ORM\Column(name: 'media_type', length: 255)]
    private string $mediaType;

    /** @var string|resource */
    #[ORM\Column(name: 'payload', type: Types::BLOB)]
    private $payload;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'status', length: 16, enumType: PrintJobStatus::class, options: ['default' => 'queued'])]
    private PrintJobStatus $status = PrintJobStatus::QUEUED;

    #[ORM\Column(name: 'downloaded_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $downloadedAt = null;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    /** The result the printer reported, e.g. "200 OK". */
    #[ORM\Column(name: 'result_code', length: 255, nullable: true)]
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
