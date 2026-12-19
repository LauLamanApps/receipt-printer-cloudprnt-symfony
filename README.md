# LauLaman Receipt Printer CloudPRNT Symfony Bundle

Symfony integration for the [Star CloudPRNT server](https://github.com/LauLamanApps/receipt-printer-cloudprnt):
http endpoints, configuration, Symfony events and Doctrine storage for printers
and jobs.

## Installation

```bash
composer require laulamanapps/receipt-printer-cloudprnt-symfony
```

Register the bundle (done automatically with Symfony Flex):

```php
// config/bundles.php
LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\LauLamanAppsReceiptPrinterCloudPrntBundle::class => ['all' => true],
```

```yaml
# config/packages/receipt_printer_cloudprnt.yaml
receipt_printer_cloudprnt:
    queue: doctrine   # or "filesystem" (default) with queue_dir
    # queue_dir: '%kernel.project_dir%/var/cloudprnt'
    # tables:         # only for "doctrine"; these are the defaults
    #     printer: cloudprnt_printer
    #     print_job: cloudprnt_print_job
```

```yaml
# config/routes/receipt_printer_cloudprnt.yaml
receipt_printer_cloudprnt:
    resource: '@LauLamanAppsReceiptPrinterCloudPrntBundle/config/routes.php'
    prefix: /cloudprnt
    trailing_slash_on_root: false
```

Point the printer's CloudPRNT server URL at `https://your-app/cloudprnt`. The
endpoint has no authentication of its own; protect it with a Symfony firewall.

With `queue: doctrine` jobs are stored in the `cloudprnt_print_job` table and
printers that poll in `cloudprnt_printer`. The entity mappings are registered
automatically: just generate and run a migration
(`doctrine:migrations:diff` && `doctrine:migrations:migrate`).

Both table names can be changed under `tables`. If the tables already hold data,
write the migration by hand with `ALTER TABLE ... RENAME TO ...`: a generated
diff creates new, empty tables and drops the old ones.

## Printing

With [`receipt-printer-symfony`](https://github.com/LauLamanApps/receipt-printer-symfony), give
a printer the `cloudprnt` transport and print to it like to any other printer:

```yaml
# config/packages/receipt_printer.yaml
receipt_printer:
    printers:
        front_desk:
            model: 'mC-Print2'
            paper: small
            transport:
                type: cloudprnt
                mac: '00:11:62:aa:bb:cc'
```

`$printer->print($receipt)` enqueues a job which the printer downloads on its
next poll. Without that bundle, enqueue a `PrintJob` on the autowired
`PrintJobQueueInterface`, or build a `Printer` with `CloudPrntQueueTransport`.

### Events

CloudPRNT events are regular Symfony events, from the
`LauLamanApps\ReceiptPrinter\CloudPrnt\Event` namespace:

| Event | When |
|---|---|
| `PrinterDetected` | an unknown printer polls for the first time |
| `PrinterPolled` | every poll (every few seconds: keep listeners cheap) |
| `PrinterStatusChanged` | the status code changed, e.g. `200 OK` → `410 Out of paper` |
| `PrinterStartedPrinting` / `PrinterFinishedPrinting` | the reported printing state changed between two polls |
| `JobQueued` | a job was enqueued |
| `JobDownloaded` | the printer downloaded a job (again on every re-download) |
| `JobPrinted` / `JobFailed` | the printer confirmed the result |

```php
#[AsEventListener]
final readonly class RetryTimedOutJobs
{
    public function __construct(private PrintJobQueueInterface $queue) {}

    public function __invoke(JobFailed $event): void
    {
        if (str_starts_with($event->resultCode, '520')) {
            $this->queue->enqueue($event->job->retry());
        }
    }
}
```

The `Printer*` events need `queue: doctrine`; job events work with every queue.
Listeners run while the printer waits for its response, so hand slow work to
Messenger. An exception in a listener makes the request fail.

### Managing printers and jobs

Autowire `PrinterRepositoryInterface` to list, find and rename printers:

```php
$printer = $printers->findByMac('00:11:62:aa:bb:cc');
$printer->rename('Front desk');
$printers->save($printer);

$printer->isOnline();      // polled in the last 60 seconds
$printer->getStatusCode(); // "200 OK"
```

Jobs are `DoctrinePrintJob` entities with a status (`queued`, `downloaded`,
`printed`, `failed`) and the result code. They are kept as history: call
`DoctrinePrintJobQueue::purgeCompleted()` from a scheduled task to clean up.

## Tests

```bash
composer install
composer test
```
