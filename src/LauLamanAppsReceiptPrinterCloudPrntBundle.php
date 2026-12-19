<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\CloudPrntPrinter;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\PrinterRepositoryInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\PrinterTracker;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\ReceiptPrinterFactory;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\EventDispatchingPrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\FilesystemPrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Queue\PrintJobQueueInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Command\GenerateCertificateCommand;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\ConfirmJobController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\DownloadJobController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\PollController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\PrinterAuthentication;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\DependencyInjection\UseEventDispatchingQueuePass;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\CloudPrntPrinterMappingDriver;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrinterRepository;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\TableNameListener;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security\CurrentPrinterAccount;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security\SharedCredentialsAuthenticator;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class LauLamanAppsReceiptPrinterCloudPrntBundle extends AbstractBundle
{
    private const DOCTRINE_QUEUE_PARAMETER = 'receipt_printer_cloudprnt.doctrine_queue';
    private const DOCTRINE_PRINTERS_PARAMETER = 'receipt_printer_cloudprnt.doctrine_printers';

    protected string $extensionAlias = 'receipt_printer_cloudprnt';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new UseEventDispatchingQueuePass());

        // An entity is only mapped when its parameter is set, so storage that is
        // not used does not add a table to the application's schema.
        if (class_exists(DoctrineOrmMappingsPass::class)) {
            $container->addCompilerPass(DoctrineOrmMappingsPass::createAttributeMappingDriver(
                ['LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine'],
                [__DIR__ . '/Doctrine'],
                enabledParameter: self::DOCTRINE_QUEUE_PARAMETER,
            ));
            $container->addCompilerPass(new DoctrineOrmMappingsPass(
                new Definition(CloudPrntPrinterMappingDriver::class),
                ['LauLamanApps\ReceiptPrinter\CloudPrnt\Printer'],
                [],
                self::DOCTRINE_PRINTERS_PARAMETER,
            ));
        }
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        // @formatter:off
        $definition->rootNode()
            ->children()
                ->scalarNode('queue')
                    ->info('"filesystem" writes jobs to queue_dir, "doctrine" stores jobs in the database; or the id of your own PrintJobQueueInterface service')
                    ->defaultValue('filesystem')
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('queue_dir')
                    ->info('Directory where queued jobs are stored (filesystem queue only)')
                    ->defaultValue('%kernel.project_dir%/var/cloudprnt')
                ->end()
                ->scalarNode('printers')
                    ->info('Keeps track of printers that poll: "doctrine", "none" or the id of your own PrinterRepositoryInterface service; defaults to "doctrine" with the doctrine queue, otherwise "none"')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $printers): bool => $printers !== null && (!\is_string($printers) || $printers === ''))
                        ->thenInvalid('"printers" must be "doctrine", "none" or a service id, got %s.')
                    ->end()
                ->end()
                ->scalarNode('username')
                    ->info('User name the printer must send (HTTP Basic authentication); null disables authentication')
                    ->defaultNull()
                ->end()
                ->scalarNode('password')
                    ->info('Password the printer must send, preferably an environment variable')
                    ->defaultNull()
                ->end()
                ->scalarNode('authenticator')
                    ->info('Id of your own PrinterAuthenticatorInterface service, instead of "username" and "password"')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $id): bool => $id !== null && (!\is_string($id) || $id === ''))
                        ->thenInvalid('The "authenticator" must be a service id, got %s.')
                    ->end()
                ->end()
                ->arrayNode('tables')
                    ->info('Database table names (doctrine only)')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('printer')->defaultValue('cloudprnt_printer')->cannotBeEmpty()->end()
                        ->scalarNode('print_job')->defaultValue('cloudprnt_print_job')->cannotBeEmpty()->end()
                    ->end()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => ($config['username'] === null) !== ($config['password'] === null))
                ->thenInvalid('Set both "username" and "password", or neither.')
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['authenticator'] !== null && $config['username'] !== null)
                ->thenInvalid('Set either "authenticator", or "username" and "password".')
            ->end();
        // @formatter:on
    }

    /** @param array{queue: string, queue_dir: string, printers: ?string, username: ?string, password: ?string, authenticator: ?string, tables: array{printer: string, print_job: string}} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $printers = $config['printers'] ?? ($config['queue'] === 'doctrine' ? 'doctrine' : 'none');

        $tables = [];
        if ($config['queue'] === 'doctrine') {
            $tables[DoctrinePrintJob::class] = $config['tables']['print_job'];
        }
        if ($printers === 'doctrine') {
            $tables[CloudPrntPrinter::class] = $config['tables']['printer'];
        }
        if ($tables !== []) {
            $services->set('receipt_printer_cloudprnt.table_name_listener', TableNameListener::class)
                ->args([$tables])
                ->tag('doctrine.event_listener', ['event' => 'loadClassMetadata']);
        }

        if ($printers !== 'none') {
            $repository = $printers;
            if ($printers === 'doctrine') {
                $builder->setParameter(self::DOCTRINE_PRINTERS_PARAMETER, true);
                $repository = 'receipt_printer_cloudprnt.printer_repository';
                $services->set($repository, DoctrinePrinterRepository::class)
                    ->args([service('doctrine.orm.entity_manager')]);
            }
            $services->alias(PrinterRepositoryInterface::class, $repository);

            $services->set('receipt_printer_cloudprnt.printer_tracker', PrinterTracker::class)
                ->args([
                    service($repository),
                    service('event_dispatcher')->nullOnInvalid(),
                ]);
        }

        if ($config['queue'] === 'doctrine') {
            $builder->setParameter(self::DOCTRINE_QUEUE_PARAMETER, true);

            $services->set('receipt_printer_cloudprnt.queue.storage', DoctrinePrintJobQueue::class)
                ->args([service('doctrine.orm.entity_manager')]);
            // For purgeCompleted(); enqueue through PrintJobQueueInterface to get events.
            $services->alias(DoctrinePrintJobQueue::class, 'receipt_printer_cloudprnt.queue.storage');
        } elseif ($config['queue'] === 'filesystem') {
            $services->set('receipt_printer_cloudprnt.queue.storage', FilesystemPrintJobQueue::class)
                ->args([$config['queue_dir']]);
        }

        $storage = \in_array($config['queue'], ['filesystem', 'doctrine'], true)
            ? 'receipt_printer_cloudprnt.queue.storage'
            : $config['queue'];
        $services->set('receipt_printer_cloudprnt.queue', EventDispatchingPrintJobQueue::class)
            ->args([
                service($storage),
                service('event_dispatcher')->nullOnInvalid(),
            ]);
        $services->alias(PrintJobQueueInterface::class, 'receipt_printer_cloudprnt.queue');

        $services->set('receipt_printer_cloudprnt.server', CloudPrntServer::class)
            ->args([
                service('receipt_printer_cloudprnt.queue'),
                $printers !== 'none' ? service('receipt_printer_cloudprnt.printer_tracker') : null,
            ])
            ->public();
        $services->alias(CloudPrntServer::class, 'receipt_printer_cloudprnt.server');

        $services->set('receipt_printer_cloudprnt.receipt_printer_factory', ReceiptPrinterFactory::class)
            ->args([
                service('receipt_printer_cloudprnt.queue'),
                // Configured by receipt-printer-symfony, e.g. to allow images from a URL.
                service('laulamanapps_receipt_printer.driver.star_micronics')->nullOnInvalid(),
            ]);
        $services->alias(ReceiptPrinterFactory::class, 'receipt_printer_cloudprnt.receipt_printer_factory');

        if (class_exists(Command::class)) {
            $services->set(GenerateCertificateCommand::class)
                ->args(['%kernel.project_dir%/config/cloudprnt-tls'])
                ->tag('console.command');
        }

        $authenticator = $config['authenticator'];
        if ($config['username'] !== null) {
            $authenticator = 'receipt_printer_cloudprnt.authenticator';
            $services->set($authenticator, SharedCredentialsAuthenticator::class)
                ->args([$config['username'], $config['password']]);
        }

        $services->set('receipt_printer_cloudprnt.current_printer_account', CurrentPrinterAccount::class)
            ->args([service('request_stack')]);
        $services->alias(CurrentPrinterAccount::class, 'receipt_printer_cloudprnt.current_printer_account');

        $services->set('receipt_printer_cloudprnt.printer_authentication', PrinterAuthentication::class)
            ->args([$authenticator !== null ? service($authenticator) : null]);

        foreach ([PollController::class, DownloadJobController::class, ConfirmJobController::class] as $controller) {
            $services->set($controller)
                ->args([
                    service('receipt_printer_cloudprnt.server'),
                    service('receipt_printer_cloudprnt.printer_authentication'),
                ])
                ->tag('controller.service_arguments')
                ->public();
        }
    }
}
