<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobQueueInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobStatus;

/**
 * Database-backed CloudPRNT job queue. Jobs are served oldest-first per
 * printer. Completed jobs stay in the table as history; call
 * purgeCompleted() periodically to keep it small.
 */
final readonly class DoctrinePrintJobQueue implements PrintJobQueueInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function enqueue(PrintJob $job): void
    {
        $this->entityManager->persist(DoctrinePrintJob::fromPrintJob($job));
        $this->entityManager->flush();
    }

    public function peek(string $printerMac): ?PrintJob
    {
        $entity = $this->entityManager->createQueryBuilder()
            ->select('job')
            ->from(DoctrinePrintJob::class, 'job')
            ->where('job.printerMac = :mac')
            ->andWhere('job.status IN (:open)')
            ->setParameter('mac', $printerMac)
            ->setParameter('open', PrintJobStatus::open())
            ->orderBy('job.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $entity?->toPrintJob();
    }

    public function find(string $printerMac, string $token): ?PrintJob
    {
        return $this->findEntity($printerMac, $token)?->toPrintJob();
    }

    public function markDownloaded(string $printerMac, string $token): ?PrintJob
    {
        $entity = $this->findEntity($printerMac, $token);
        if ($entity === null) {
            return null;
        }

        $entity->markDownloaded();
        $this->entityManager->flush();

        return $entity->toPrintJob();
    }

    public function complete(string $printerMac, string $token, bool $success, string $resultCode): ?PrintJob
    {
        $entity = $this->findEntity($printerMac, $token);
        if ($entity === null) {
            return null;
        }

        $entity->complete($success, $resultCode);
        $this->entityManager->flush();

        return $entity->toPrintJob();
    }

    /**
     * Delete printed and failed jobs completed before the given moment.
     *
     * @return int number of deleted jobs
     */
    public function purgeCompleted(\DateTimeImmutable $before): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->delete(DoctrinePrintJob::class, 'job')
            ->where('job.completedAt < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    public function remove(string $printerMac, string $token): ?PrintJob
    {
        $entity = $this->findEntity($printerMac, $token);
        if ($entity === null) {
            return null;
        }

        $job = $entity->toPrintJob();

        $this->entityManager->remove($entity);
        $this->entityManager->flush();

        return $job;
    }

    private function findEntity(string $printerMac, string $token): ?DoctrinePrintJob
    {
        return $this->entityManager->getRepository(DoctrinePrintJob::class)->findOneBy([
            'printerMac' => $printerMac,
            'token' => $token,
            'status' => PrintJobStatus::open(),
        ]);
    }
}
