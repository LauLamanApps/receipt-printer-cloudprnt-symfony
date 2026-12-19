<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\CloudPrntPrinter;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\PrinterRepositoryInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\MacAddress;

final readonly class DoctrinePrinterRepository implements PrinterRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByMac(string $mac): ?CloudPrntPrinter
    {
        return $this->entityManager->getRepository(CloudPrntPrinter::class)
            ->findOneBy(['mac' => MacAddress::normalize($mac)]);
    }

    public function all(): array
    {
        return $this->entityManager->getRepository(CloudPrntPrinter::class)->findBy([], ['firstSeenAt' => 'ASC', 'mac' => 'ASC']);
    }

    public function save(CloudPrntPrinter $printer): void
    {
        $this->entityManager->persist($printer);
        $this->entityManager->flush();
    }
}
