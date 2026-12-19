<?php

declare(strict_types=1);

namespace Tests\Unit\LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\Mapping\Driver\MappingDriverChain;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\CloudPrntPrinterMappingDriver;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrinterRepository;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\CloudPrntPrinter;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\PrinterTracker;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Protocol\PollRequest;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\TableNameListener;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobStatus;
use LauLamanApps\ReceiptPrinter\Domain\Enum\PaperWidth;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DoctrineStorageTest extends TestCase
{
    private const MAC = '00:11:62:aa:bb:cc';

    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = self::createEntityManager();
    }

    /** @param array<class-string, string> $tables */
    private static function createEntityManager(array $tables = []): EntityManager
    {
        $config = ORMSetup::createConfiguration(isDevMode: true);
        $config->enableNativeLazyObjects(true);
        $driver = new MappingDriverChain();
        $driver->addDriver(
            new AttributeDriver([\dirname(__DIR__, 2) . '/src/Doctrine']),
            'LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine'
        );
        $driver->addDriver(new CloudPrntPrinterMappingDriver(), 'LauLamanApps\ReceiptPrinter\CloudPrnt\Printer');
        $config->setMetadataDriverImpl($driver);
        $eventManager = new EventManager();
        $eventManager->addEventListener('loadClassMetadata', new TableNameListener($tables));

        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config),
            $config,
            $eventManager
        );
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        return $entityManager;
    }

    #[Test]
    public function itStoresWhatAPrinterReportsAndIsConfiguredAs(): void
    {
        $repository = new DoctrinePrinterRepository($this->entityManager);
        $printer = (new PrinterTracker($repository))->track(PollRequest::fromArray([
            'printerMAC' => self::MAC,
            'clientAction' => [
                ['request' => 'ClientType', 'result' => 'Star mC-Print2'],
                ['request' => 'Encodings', 'result' => 'application/vnd.star.starprnt; text/plain'],
                ['request' => 'PageInfo', 'result' => ['paperWidth' => '58', 'printWidth' => '48']],
            ],
        ]));
        $printer->configure('mC-Print3', PaperWidth::LARGE);
        $repository->save($printer);
        $this->entityManager->clear();

        $printer = $repository->findByMac(self::MAC);
        $this->assertSame('Star mC-Print2', $printer?->getClientType());
        $this->assertSame(['application/vnd.star.starprnt', 'text/plain'], $printer->getMediaTypes());
        $this->assertSame(58.0, $printer->getPaperWidthMm());
        $this->assertSame(48.0, $printer->getPrintWidthMm());
        $this->assertSame('mC-Print3', $printer->getModel());
        $this->assertSame(80, $printer->getConfiguredPaperWidthMm());
        $this->assertFalse($printer->needsIdentification());
    }

    #[Test]
    public function itRemembersPrinters(): void
    {
        $printers = new DoctrinePrinterRepository($this->entityManager);
        $tracker = new PrinterTracker($printers);

        $tracker->track(new PollRequest(self::MAC, uniqueId: 'till-1'))->rename('Front desk');
        $tracker->track(new PollRequest(self::MAC, statusCode: '410 Out of paper', uniqueId: 'till-1'));
        $this->entityManager->clear();

        $this->assertCount(1, $printers->all());
        $printer = $printers->findByMac('00-11-62-AA-BB-CC');
        $this->assertSame('Front desk', $printer?->getName());
        $this->assertSame('till-1', $printer->getUniqueId());
        $this->assertSame('410 Out of paper', $printer->getStatusCode());
        $this->assertTrue($printer->isOnline());
        $this->assertFalse($printer->isOnline(now: new \DateTimeImmutable('+5 minutes')));
    }

    #[Test]
    public function itKeepsCompletedJobsAsHistoryWithoutServingThemAgain(): void
    {
        $queue = new DoctrinePrintJobQueue($this->entityManager);
        $queue->enqueue(new PrintJob('a', self::MAC, 'first'));
        $queue->enqueue(new PrintJob('b', self::MAC, 'second'));

        $this->entityManager->clear(); // hydrate the payload as a stream
        $this->assertSame('first', $queue->markDownloaded(self::MAC, 'a')?->payload);
        $this->assertSame('a', $queue->peek(self::MAC)?->token, 'A downloaded job is served until confirmed');
        $this->assertSame('first', $queue->complete(self::MAC, 'a', false, '520 Timeout')?->payload);

        $this->assertNull($queue->find(self::MAC, 'a'));
        $this->assertNull($queue->complete(self::MAC, 'a', true, '200 OK'));
        $this->assertSame('b', $queue->peek(self::MAC)?->token);

        $this->entityManager->clear();
        $job = $this->entityManager->getRepository(DoctrinePrintJob::class)->findOneBy(['token' => 'a']);
        $this->assertSame(PrintJobStatus::FAILED, $job?->getStatus());
        $this->assertSame('520 Timeout', $job->getResultCode());
        $this->assertNotNull($job->getDownloadedAt());
        $this->assertNotNull($job->getCompletedAt());
    }

    #[Test]
    public function itKeepsBinaryPayloadsIntact(): void
    {
        $queue = new DoctrinePrintJobQueue($this->entityManager);
        $binary = "\x1B\x1D\x53\x01\x00\xFF\x80\x7F";
        $queue->enqueue(new PrintJob('a', self::MAC, $binary));
        $this->entityManager->clear();

        $this->assertSame($binary, $queue->peek(self::MAC)?->payload);
        $this->assertSame($binary, $queue->find(self::MAC, 'a')?->payload);
    }

    #[Test]
    public function itCancelsQueuedJobsAndServesEachPrinterItsOwn(): void
    {
        $queue = new DoctrinePrintJobQueue($this->entityManager);
        $queue->enqueue(new PrintJob('a', self::MAC, 'mine'));
        $queue->enqueue(new PrintJob('b', 'ff:ff:ff:ff:ff:ff', 'theirs'));

        $this->assertSame('mine', $queue->remove(self::MAC, 'a')?->payload);
        $this->assertNull($queue->remove(self::MAC, 'a'));
        $this->assertNull($queue->peek(self::MAC));
        $this->assertSame('theirs', $queue->peek('ff:ff:ff:ff:ff:ff')?->payload);
    }

    #[Test]
    public function itPurgesOnlyCompletedJobs(): void
    {
        $queue = new DoctrinePrintJobQueue($this->entityManager);
        $queue->enqueue(new PrintJob('a', self::MAC, 'first'));
        $queue->enqueue(new PrintJob('b', self::MAC, 'second'));
        $queue->complete(self::MAC, 'a', true, '200 OK');

        $this->assertSame(0, $queue->purgeCompleted(new \DateTimeImmutable('-1 hour')));
        $this->assertSame(1, $queue->purgeCompleted(new \DateTimeImmutable('+1 hour')));
        $this->assertSame('b', $queue->peek(self::MAC)?->token);
    }

    #[Test]
    public function itUsesTheConfiguredTableNames(): void
    {
        $entityManager = self::createEntityManager([
            CloudPrntPrinter::class => 'shop_printer',
            DoctrinePrintJob::class => 'shop_job',
        ]);

        (new PrinterTracker(new DoctrinePrinterRepository($entityManager)))->track(new PollRequest(self::MAC));
        $queue = new DoctrinePrintJobQueue($entityManager);
        $queue->enqueue(new PrintJob('a', self::MAC, 'payload'));
        $this->assertSame('payload', $queue->peek(self::MAC)?->payload);

        $connection = $entityManager->getConnection();
        $this->assertSame(self::MAC, $connection->fetchOne('SELECT mac FROM shop_printer'));
        $this->assertSame('a', $connection->fetchOne('SELECT token FROM shop_job'));
        $this->assertSame(
            ['idx_cloudprnt_job_mac_status', 'uniq_cloudprnt_job_token'],
            $connection->fetchFirstColumn(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'shop_job' ORDER BY name"
            )
        );
    }
}
