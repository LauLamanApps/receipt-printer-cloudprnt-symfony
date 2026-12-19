<?php

declare(strict_types=1);

namespace Tests\Unit\LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony;

use Doctrine\ORM\EntityManagerInterface;
use LauLamanApps\ReceiptPrinter\Application\Printer;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Event\JobPrinted;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Event\JobQueued;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Event\PrinterDetected;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\InMemoryPrinterRepository;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\PrinterRepositoryInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\InMemoryPrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobQueueInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Command\GenerateCertificateCommand;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\ConfirmJobController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\DownloadJobController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\PollController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrinterRepository;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\LauLamanAppsReceiptPrinterCloudPrntBundle;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security\CurrentPrinterAccount;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security\PrinterAuthenticatorInterface;
use LauLamanApps\ReceiptPrinter\Symfony\LauLamanAppsReceiptPrinterBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class LoginPerCustomer implements PrinterAuthenticatorInterface
{
    public function authenticate(string $printerMac, ?string $username, ?string $password): ?string
    {
        if ($printerMac !== '00:11:62:aa:bb:cc') {
            return null;
        }

        return match ([$username, $password]) {
            ['front', 'desk'] => 'customer-1',
            ['back', 'office'] => 'customer-2',
            default => null,
        };
    }
}

/** Keeps the jobs of every customer apart, also for the same printer. */
final class QueuePerCustomer implements PrintJobQueueInterface
{
    /** @var array<string, InMemoryPrintJobQueue> */
    public array $queues = [];

    public function __construct(private readonly CurrentPrinterAccount $account)
    {
        $this->queues = ['customer-1' => new InMemoryPrintJobQueue(), 'customer-2' => new InMemoryPrintJobQueue()];
    }

    public function enqueue(PrintJob $job): void
    {
        throw new \LogicException('Not used.');
    }

    public function peek(string $printerMac): ?PrintJob
    {
        return $this->queues[$this->account->get()]->peek($printerMac);
    }

    public function find(string $printerMac, string $token): ?PrintJob
    {
        return $this->queues[$this->account->get()]->find($printerMac, $token);
    }

    public function markDownloaded(string $printerMac, string $token): ?PrintJob
    {
        return $this->queues[$this->account->get()]->markDownloaded($printerMac, $token);
    }

    public function complete(string $printerMac, string $token, bool $success, string $resultCode): ?PrintJob
    {
        return $this->queues[$this->account->get()]->complete($printerMac, $token, $success, $resultCode);
    }

    public function remove(string $printerMac, string $token): ?PrintJob
    {
        return $this->queues[$this->account->get()]->remove($printerMac, $token);
    }
}

final class CloudPrntIntegrationTest extends TestCase
{
    private const MAC = '00:11:62:aa:bb:cc';

    private string $queueDir;

    protected function setUp(): void
    {
        $this->queueDir = sys_get_temp_dir() . '/cloudprnt-bundle-test-' . uniqid();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->queueDir)) {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->queueDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->queueDir);
        }
    }

    /** @param array<string, mixed> $config */
    private function compileContainer(?callable $configure = null, array $config = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->register('request_stack', RequestStack::class);

        $bundles = [
            [new LauLamanAppsReceiptPrinterBundle(), [
                'printers' => [
                    'front_desk' => [
                        'model' => 'mC-Print2',
                        'paper' => 'small',
                        'transport' => ['type' => 'cloudprnt', 'mac' => self::MAC],
                    ],
                ],
            ]],
            [new LauLamanAppsReceiptPrinterCloudPrntBundle(), $config + ['queue_dir' => $this->queueDir]],
        ];
        foreach ($bundles as [$bundle, $bundleConfig]) {
            $extension = $bundle->getContainerExtension();
            $container->registerExtension($extension);
            $container->loadFromExtension($extension->getAlias(), $bundleConfig);
            $bundle->build($container);
        }

        if ($configure !== null) {
            $configure($container);
        }
        $container->compile();

        return $container;
    }

    #[Test]
    public function itRegistersTheCloudPrntServices(): void
    {
        $container = $this->compileContainer();

        $this->assertInstanceOf(CloudPrntServer::class, $container->get('receipt_printer_cloudprnt.server'));
        foreach ([PollController::class, DownloadJobController::class, ConfirmJobController::class] as $controller) {
            $this->assertInstanceOf($controller, $container->get($controller));
        }
    }

    #[Test]
    public function itPrintsThroughTheFullCloudPrntRoundTrip(): void
    {
        $container = $this->compileContainer();

        /** @var Printer $printer */
        $printer = $container->get(Printer::class);

        // 1. The application prints a receipt: the job lands in the queue.
        $receipt = \LauLamanApps\ReceiptPrinter\Domain\ReceiptBuilder::create()
            ->text('CloudPRNT test')
            ->cut(partial: true)
            ->build();
        $printer->print($receipt);

        // 2. The printer polls and is offered the job.
        $poll = $container->get(PollController::class)(Request::create('/cloudprnt', 'POST', content: json_encode([
            'printerMAC' => self::MAC,
            'statusCode' => '200%20OK',
            'printingInProgress' => false,
        ])));
        $pollData = json_decode((string) $poll->getContent(), true);

        $this->assertTrue($pollData['jobReady']);
        $this->assertSame(['application/vnd.star.starprnt'], $pollData['mediaTypes']);
        $token = $pollData['jobToken'];

        // 3. The printer downloads the job.
        $job = $container->get(DownloadJobController::class)(Request::create('/cloudprnt', 'GET', [
            'mac' => self::MAC,
            'token' => $token,
            'type' => 'application/vnd.star.starprnt',
        ]));

        $this->assertSame('application/vnd.star.starprnt', $job->headers->get('Content-Type'));
        $this->assertStringContainsString('CloudPRNT test', (string) $job->getContent());

        // 4. The printer confirms; the queue is now empty.
        $container->get(ConfirmJobController::class)(Request::create(
            '/cloudprnt?' . http_build_query(['mac' => self::MAC, 'token' => $token, 'code' => '200 OK']),
            'DELETE'
        ));

        $poll = $container->get(PollController::class)(Request::create('/cloudprnt', 'POST', content: json_encode([
            'printerMAC' => self::MAC,
        ])));

        $this->assertFalse(json_decode((string) $poll->getContent(), true)['jobReady']);
    }

    #[Test]
    public function itDispatchesJobEventsThroughTheSymfonyEventDispatcher(): void
    {
        $container = $this->compileContainer(static function (ContainerBuilder $container): void {
            $container->register('event_dispatcher', EventDispatcher::class)->setPublic(true);
        });

        $printed = [];
        $container->get('event_dispatcher')->addListener(
            JobPrinted::class,
            static function (JobPrinted $event) use (&$printed): void {
                $printed[] = $event->job->printerMac;
            }
        );

        $container->get(Printer::class)->print(
            \LauLamanApps\ReceiptPrinter\Domain\ReceiptBuilder::create()->text('Hi')->build()
        );
        $container->get(ConfirmJobController::class)(
            Request::create('/cloudprnt?' . http_build_query(['mac' => self::MAC, 'code' => '200 OK']), 'DELETE')
        );

        $this->assertSame([self::MAC], $printed);
    }

    #[Test]
    public function itReturns404WhenNoJobIsQueued(): void
    {
        $container = $this->compileContainer();

        $response = $container->get(DownloadJobController::class)(Request::create('/cloudprnt', 'GET', ['mac' => self::MAC]));

        $this->assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function itRejectsAnInvalidPollBody(): void
    {
        $container = $this->compileContainer();

        $response = $container->get(PollController::class)(Request::create('/cloudprnt', 'POST', content: 'not-json'));

        $this->assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function itRequiresTheConfiguredCredentialsOnEveryEndpoint(): void
    {
        $container = $this->compileContainer(config: ['username' => 'printer', 'password' => 's3cret']);

        $request = static function (string $method, ?string $password): Request {
            $server = $password === null ? [] : ['PHP_AUTH_USER' => 'printer', 'PHP_AUTH_PW' => $password];

            return Request::create(
                '/cloudprnt?' . http_build_query(['mac' => self::MAC]),
                $method,
                server: $server,
                content: json_encode(['printerMAC' => self::MAC])
            );
        };

        foreach ([null, 'wrong'] as $password) {
            foreach ([PollController::class => 'POST', DownloadJobController::class => 'GET', ConfirmJobController::class => 'DELETE'] as $controller => $method) {
                $response = $container->get($controller)($request($method, $password));
                $this->assertSame(401, $response->getStatusCode(), $controller);
                $this->assertStringStartsWith('Basic realm=', (string) $response->headers->get('WWW-Authenticate'));
            }
        }

        $this->assertSame(200, $container->get(PollController::class)($request('POST', 's3cret'))->getStatusCode());
        $this->assertSame(404, $container->get(DownloadJobController::class)($request('GET', 's3cret'))->getStatusCode());
        $this->assertSame(200, $container->get(ConfirmJobController::class)($request('DELETE', 's3cret'))->getStatusCode());
    }

    #[Test]
    public function itAsksACustomAuthenticatorOnEveryEndpoint(): void
    {
        $container = $this->compileContainer(
            static fn (ContainerBuilder $container) => $container->register('app.authenticator', LoginPerCustomer::class),
            ['authenticator' => 'app.authenticator']
        );
        $statusCodes = static function (string $mac, array $credentials) use ($container): array {
            $codes = [];
            foreach ([PollController::class => 'POST', DownloadJobController::class => 'GET', ConfirmJobController::class => 'DELETE'] as $controller => $method) {
                $codes[] = $container->get($controller)(Request::create(
                    // A poll must be judged by the MAC in its body, which is the one that gets used.
                    '/cloudprnt?' . http_build_query(['mac' => $method === 'POST' ? self::MAC : $mac]),
                    $method,
                    server: $credentials,
                    content: json_encode(['printerMAC' => $mac])
                ))->getStatusCode();
            }

            return $codes;
        };
        $valid = ['PHP_AUTH_USER' => 'front', 'PHP_AUTH_PW' => 'desk'];

        $this->assertSame([200, 404, 200], $statusCodes(self::MAC, $valid));
        $this->assertSame([200, 404, 200], $statusCodes('00-11-62-AA-BB-CC', $valid));
        $this->assertSame([401, 401, 401], $statusCodes('00:11:62:00:00:01', $valid));
        $this->assertSame([401, 401, 401], $statusCodes(self::MAC, []));
    }

    #[Test]
    public function itUsesACustomQueueAndStillDispatchesEvents(): void
    {
        $container = $this->compileContainer(static function (ContainerBuilder $container): void {
            $container->register('event_dispatcher', EventDispatcher::class)->setPublic(true);
            $container->register('app.queue', InMemoryPrintJobQueue::class)->setPublic(true);
            // Symfony does this when the application has one class that implements the interface.
            $container->setAlias(PrintJobQueueInterface::class, 'app.queue')->setPublic(true);
        }, ['queue' => 'app.queue']);

        $queued = [];
        $container->get('event_dispatcher')->addListener(
            JobQueued::class,
            static function (JobQueued $event) use (&$queued): void {
                $queued[] = $event->job;
            }
        );
        $job = PrintJob::create(self::MAC, 'Hi');
        $container->get(PrintJobQueueInterface::class)->enqueue($job);

        $this->assertSame([$job], $queued);
        $this->assertSame($job, $container->get('app.queue')->peek(self::MAC));
        $response = $container->get(DownloadJobController::class)(Request::create('/cloudprnt', 'GET', ['mac' => self::MAC]));
        $this->assertSame('Hi', $response->getContent());
    }

    #[Test]
    public function itServesTheQueueOfTheAccountThatLoggedIn(): void
    {
        $container = $this->compileContainer(static function (ContainerBuilder $container): void {
            $container->register('app.authenticator', LoginPerCustomer::class);
            $container->register('app.queue', QueuePerCustomer::class)->setAutowired(true)->setPublic(true);
            $container->getDefinition('request_stack')->setPublic(true);
        }, ['authenticator' => 'app.authenticator', 'queue' => 'app.queue']);
        $queues = $container->get('app.queue')->queues;
        $job1 = PrintJob::create(self::MAC, 'For customer 1');
        $job2 = PrintJob::create(self::MAC, 'For customer 2');
        $queues['customer-1']->enqueue($job1);
        $queues['customer-2']->enqueue($job2);

        $download = static function (string $username, string $password, string $token) use ($container): string {
            $request = Request::create('/cloudprnt', 'GET', ['mac' => self::MAC, 'token' => $token], server: [
                'PHP_AUTH_USER' => $username,
                'PHP_AUTH_PW' => $password,
            ]);
            $container->get('request_stack')->push($request);
            try {
                return (string) $container->get(DownloadJobController::class)($request)->getContent();
            } finally {
                $container->get('request_stack')->pop();
            }
        };

        $this->assertSame('For customer 1', $download('front', 'desk', $job1->token));
        $this->assertSame('For customer 2', $download('back', 'office', $job2->token));
        $this->assertStringNotContainsString('For customer 2', $download('front', 'desk', $job2->token));
    }

    #[Test]
    public function itRejectsAnAuthenticatorCombinedWithAPassword(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->compileContainer(config: ['authenticator' => 'app.authenticator', 'username' => 'a', 'password' => 'b']);
    }

    #[Test]
    public function itRejectsAnEmptyAuthenticator(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->compileContainer(config: ['authenticator' => '']);
    }

    #[Test]
    public function itRejectsAUserNameWithoutPassword(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->compileContainer(config: ['username' => 'printer']);
    }

    #[Test]
    public function itGeneratesCertificatesAndReusesTheAuthority(): void
    {
        $command = new Command('test');
        $command->setCode(new GenerateCertificateCommand($this->queueDir));
        $tester = new CommandTester($command);

        $tester->execute(['hosts' => ['printers.example.com']]);
        $tester->assertCommandIsSuccessful();
        $authority = file_get_contents($this->queueDir . '/ca.pem');
        $server = file_get_contents($this->queueDir . '/server.pem');
        $this->assertSame(1, openssl_x509_verify($server, $authority));
        $this->assertSame(0600, fileperms($this->queueDir . '/ca.key') & 0777);
        $this->assertSame(0600, fileperms($this->queueDir . '/server.key') & 0777);

        $tester->execute(['hosts' => ['10.0.0.5']]);
        $this->assertStringEqualsFile($this->queueDir . '/ca.pem', $authority);
        $this->assertStringNotEqualsFile($this->queueDir . '/server.pem', $server);

        unlink($this->queueDir . '/ca.key');
        $this->assertSame(Command::FAILURE, $tester->execute(['hosts' => ['10.0.0.5']]));
        $this->assertStringEqualsFile($this->queueDir . '/ca.pem', $authority);
    }

    #[Test]
    public function itWiresTheDoctrineStorageWhenConfigured(): void
    {
        $container = $this->compileContainer(static function (ContainerBuilder $container): void {
            // Stand in for DoctrineBundle's entity manager service.
            $container->register('doctrine.orm.entity_manager', EntityManagerInterface::class)
                ->setSynthetic(true)
                ->setPublic(true);

            $container->setAlias('test.queue', new Alias(DoctrinePrintJobQueue::class, true));
            $container->setAlias('test.printers', new Alias(PrinterRepositoryInterface::class, true));
        }, ['queue' => 'doctrine']);
        $container->set('doctrine.orm.entity_manager', $this->createStub(EntityManagerInterface::class));

        $this->assertInstanceOf(DoctrinePrintJobQueue::class, $container->get('test.queue'));
        $this->assertInstanceOf(DoctrinePrinterRepository::class, $container->get('test.printers'));
        $this->assertInstanceOf(CloudPrntServer::class, $container->get('receipt_printer_cloudprnt.server'));
    }

    #[Test]
    public function itTracksPrintersWithAnyQueue(): void
    {
        $container = $this->compileContainer(static function (ContainerBuilder $container): void {
            $container->register('app.printers', InMemoryPrinterRepository::class)->setPublic(true);
            $container->register('event_dispatcher', EventDispatcher::class)->setPublic(true);
        }, ['printers' => 'app.printers']);
        $detected = [];
        $container->get('event_dispatcher')->addListener(
            PrinterDetected::class,
            static function (PrinterDetected $event) use (&$detected): void {
                $detected[] = $event->printer->getMac();
            }
        );

        $container->get(PollController::class)(Request::create('/cloudprnt', 'POST', content: json_encode(['printerMAC' => self::MAC])));

        $this->assertSame([self::MAC], $detected);
        $this->assertNotNull($container->get('app.printers')->findByMac(self::MAC));
    }

    /** @param array<string, string> $config */
    #[Test]
    #[DataProvider('doctrineProvider')]
    public function itOnlyMapsTheDoctrineStorageInUse(array $config, bool $queue, bool $printers): void
    {
        $container = $this->compileContainer(static function (ContainerBuilder $container): void {
            $container->register('doctrine.orm.entity_manager', EntityManagerInterface::class)->setSynthetic(true);
        }, $config);

        $this->assertSame($queue, $container->hasParameter('receipt_printer_cloudprnt.doctrine_queue'));
        $this->assertSame($printers, $container->hasParameter('receipt_printer_cloudprnt.doctrine_printers'));
    }

    public static function doctrineProvider(): iterable
    {
        yield 'defaults' => [[], false, false];
        yield 'doctrine queue also tracks printers' => [['queue' => 'doctrine'], true, true];
        yield 'doctrine queue only' => [['queue' => 'doctrine', 'printers' => 'none'], true, false];
        yield 'doctrine printers only' => [['printers' => 'doctrine'], false, true];
    }
}
