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
use LauLamanApps\ReceiptPrinter\CloudPrnt\Security\BasicAuthenticator;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Server\CloudPrntServer;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Command\GenerateCertificateCommand;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\ConfirmJobController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\DownloadJobController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\PollController;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Controller\PrinterAuthentication;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrinterRepository;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrintJob;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\DoctrinePrintJobQueue;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine\TableNameListener;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class LauLamanAppsReceiptPrinterCloudPrntBundle extends AbstractBundle
{
    private const DOCTRINE_PARAMETER = 'receipt_printer_cloudprnt.doctrine';

    protected string $extensionAlias = 'receipt_printer_cloudprnt';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Only maps the entities when "queue: doctrine" sets the parameter, so
        // other queues do not add tables to the application's schema.
        if (class_exists(DoctrineOrmMappingsPass::class)) {
            $mappings = \dirname(__DIR__) . '/config/doctrine';

            $container->addCompilerPass(DoctrineOrmMappingsPass::createXmlMappingDriver(
                [
                    $mappings . '/entity' => 'LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Doctrine',
                    $mappings . '/printer' => 'LauLamanApps\ReceiptPrinter\CloudPrnt\Printer',
                ],
                enabledParameter: self::DOCTRINE_PARAMETER,
            ));
        }
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        // @formatter:off
        $definition->rootNode()
            ->children()
                ->enumNode('queue')
                    ->values(['filesystem', 'doctrine'])
                    ->info('"filesystem" writes jobs to queue_dir, "doctrine" stores jobs in the database and also keeps track of printers')
                    ->defaultValue('filesystem')
                ->end()
                ->scalarNode('queue_dir')
                    ->info('Directory where queued jobs are stored (filesystem queue only)')
                    ->defaultValue('%kernel.project_dir%/var/cloudprnt')
                ->end()
                ->scalarNode('username')
                    ->info('User name the printer must send (HTTP Basic authentication); null disables authentication')
                    ->defaultNull()
                ->end()
                ->scalarNode('password')
                    ->info('Password the printer must send, preferably an environment variable')
                    ->defaultNull()
                ->end()
                ->arrayNode('tables')
                    ->info('Database table names (doctrine queue only)')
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
            ->end();
        // @formatter:on
    }

    /** @param array{queue: string, queue_dir: string, username: ?string, password: ?string, tables: array{printer: string, print_job: string}} $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $useDoctrine = $config['queue'] === 'doctrine';

        if ($useDoctrine) {
            $builder->setParameter(self::DOCTRINE_PARAMETER, true);

            $services->set('receipt_printer_cloudprnt.table_name_listener', TableNameListener::class)
                ->args([[
                    CloudPrntPrinter::class => $config['tables']['printer'],
                    DoctrinePrintJob::class => $config['tables']['print_job'],
                ]])
                ->tag('doctrine.event_listener', ['event' => 'loadClassMetadata']);

            $services->set('receipt_printer_cloudprnt.queue.storage', DoctrinePrintJobQueue::class)
                ->args([service('doctrine.orm.entity_manager')]);
            // For purgeCompleted(); enqueue through PrintJobQueueInterface to get events.
            $services->alias(DoctrinePrintJobQueue::class, 'receipt_printer_cloudprnt.queue.storage');

            $services->set('receipt_printer_cloudprnt.printer_repository', DoctrinePrinterRepository::class)
                ->args([service('doctrine.orm.entity_manager')]);
            $services->alias(PrinterRepositoryInterface::class, 'receipt_printer_cloudprnt.printer_repository');

            $services->set('receipt_printer_cloudprnt.printer_tracker', PrinterTracker::class)
                ->args([
                    service('receipt_printer_cloudprnt.printer_repository'),
                    service('event_dispatcher')->nullOnInvalid(),
                ]);
        } else {
            $services->set('receipt_printer_cloudprnt.queue.storage', FilesystemPrintJobQueue::class)
                ->args([$config['queue_dir']]);
        }

        $services->set('receipt_printer_cloudprnt.queue', EventDispatchingPrintJobQueue::class)
            ->args([
                service('receipt_printer_cloudprnt.queue.storage'),
                service('event_dispatcher')->nullOnInvalid(),
            ]);
        $services->alias(PrintJobQueueInterface::class, 'receipt_printer_cloudprnt.queue');

        $services->set('receipt_printer_cloudprnt.server', CloudPrntServer::class)
            ->args([
                service('receipt_printer_cloudprnt.queue'),
                $useDoctrine ? service('receipt_printer_cloudprnt.printer_tracker') : null,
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

        $useAuthentication = $config['username'] !== null;
        if ($useAuthentication) {
            $services->set('receipt_printer_cloudprnt.authenticator', BasicAuthenticator::class)
                ->args([$config['username'], $config['password']]);
        }

        $services->set('receipt_printer_cloudprnt.printer_authentication', PrinterAuthentication::class)
            ->args([$useAuthentication ? service('receipt_printer_cloudprnt.authenticator') : null]);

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
