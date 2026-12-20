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
    queue: doctrine   # or "filesystem" (default) with queue_dir, or your own service
    # queue_dir: '%kernel.project_dir%/var/cloudprnt'
    # printers: doctrine # or "none", or your own service; see "Tracking printers"
    # tables:         # only for "doctrine"; these are the defaults
    #     printer: cloudprnt_printer
    #     print_job: cloudprnt_print_job
    # username: '%env(CLOUDPRNT_USERNAME)%'
    # password: '%env(CLOUDPRNT_PASSWORD)%'
    # authenticator: App\CloudPrnt\PrinterAuthenticator # instead of username and password
```

```yaml
# config/routes/receipt_printer_cloudprnt.yaml
receipt_printer_cloudprnt:
    resource: '@LauLamanAppsReceiptPrinterCloudPrntBundle/config/routes.php'
    prefix: /cloudprnt
    trailing_slash_on_root: false
```

Point the printer's CloudPRNT server URL at `https://your-app/cloudprnt`.

With `queue: doctrine` jobs are stored in the `cloudprnt_print_job` table and
printers that poll in `cloudprnt_printer`. The entity mappings are registered
automatically: just generate and run a migration
(`doctrine:migrations:diff` && `doctrine:migrations:migrate`).

Both table names can be changed under `tables`. If the tables already hold data,
write the migration by hand with `ALTER TABLE ... RENAME TO ...`: a generated
diff creates new, empty tables and drops the old ones.

### Upgrading from 1.0

`queue: doctrine` stores more about a printer since 1.1. Generate and run a
migration when deploying: polls fail while the new columns are missing.

### Tracking printers

The bundle can remember every printer that polls, with its status, model and
paper width. This is needed for the `Printer*` events, `PrinterRepositoryInterface`
and [detected printers](#detected-printers). The `printers` setting chooses how,
independent of the queue:

| `printers` | |
|---|---|
| `doctrine` | in the `cloudprnt_printer` table; the default with `queue: doctrine` |
| `none` | printers are not tracked; the default with other queues |
| a service id | your own `PrinterRepositoryInterface` |

### Your own job queue

Implement `PrintJobQueueInterface` to keep jobs somewhere else, such as Redis,
and configure the service id:

```yaml
receipt_printer_cloudprnt:
    queue: App\CloudPrnt\RedisPrintJobQueue
```

The interface documents what each method must do. Most importantly, a job stays
available until `complete()` or `remove()`, because a printer may download it
more than once. Keep the job's `token`, `printerMac`, `payload` (binary) and
`mediaType`.

To serve jobs per account, store the account with each job and inject
`CurrentPrinterAccount`. While a printer makes a request, `get()` returns what
your [authenticator](#your-own-authenticator) returned:

```php
public function peek(string $printerMac): ?PrintJob
{
    return $this->firstJob($this->account->get(), $printerMac);
}
```

Use it in `peek()`, `find()`, `markDownloaded()` and `complete()`. It is `null`
when your application calls `enqueue()` or `remove()`, so determine the account
there yourself.

Enqueue through the autowired `PrintJobQueueInterface`, not through your class:
the bundle wraps your queue to dispatch the job events. Set `printers: doctrine`
to also [track printers](#tracking-printers).

## Securing the endpoint

Without `username` and `password`, or your own `authenticator`, anyone who can reach the endpoint can download
print jobs. With them set, requests without those credentials get a 401. Enter
the same ones in the printer's CloudPRNT settings (at most 63 characters each)
and use https. If a Symfony firewall with its own `http_basic` already protects
the path, leave them out.

### Your own authenticator

To give every customer, location or printer its own login, implement
`PrinterAuthenticatorInterface` and configure the service instead of `username`
and `password`. Return the account that logged in, or `null` to refuse the
printer with a 401:

```php
use LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Security\PrinterAuthenticatorInterface;

final readonly class PrinterAuthenticator implements PrinterAuthenticatorInterface
{
    public function __construct(private CustomerRepository $customers) {} // your own storage

    public function authenticate(string $printerMac, ?string $username, #[\SensitiveParameter] ?string $password): ?string
    {
        $customer = $this->customers->findByPrinterLogin($username ?? '');
        if ($customer === null || !hash_equals($customer->printerPassword, $password ?? '')) {
            return null;
        }

        return $customer->ownsPrinter($printerMac) ? $customer->id : null;
    }
}
```

```yaml
receipt_printer_cloudprnt:
    authenticator: App\CloudPrnt\PrinterAuthenticator
```

It is called on every poll, so every few seconds per printer. The MAC address is
only what the request claims. The built-in queues look up jobs by MAC address
alone, so check that the printer belongs to the account as above. If printers
move between accounts, use [your own queue](#your-own-job-queue) and keep the
jobs per account.

### Certificates

Printers trust the usual public certificate authorities. For a server without
such a certificate, create one for the host names and IP addresses in the
printer's server URL:

```bash
bin/console receipt-printer:cloudprnt:certificate printers.example.com 10.0.0.5
```

This writes to `config/cloudprnt-tls` (change it with `--dir`):

1. Install `server.pem` and `server.key` in the web server.
2. In the printer's web configuration open *CloudPRNT*, choose *Use custom
   CA-Certificate set* as HTTPS trust level and upload `ca.pem`.
3. Keep `ca.key` secret. Run the command again before the server certificate
   expires; it reuses the CA, so the printers need no new upload.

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

### Detected printers

When [printers are tracked](#tracking-printers), a printer needs no configuration at all. It is asked for
its type and paper width when it first polls, and the autowired
`ReceiptPrinterFactory` picks the right settings from the answers:

```php
$factory->create($printers->findByMac('00:11:62:aa:bb:cc'))->print($receipt);
```

It throws `PrinterNotConfigured` when those are unknown or unsupported. Set them
yourself with `$printer->configure('TSP650 II', PaperWidth::LARGE)`, which also
overrules what the printer reports.

### Events

CloudPRNT events are regular Symfony events, from the
`LauLamanApps\ReceiptPrinter\CloudPrnt\Event` namespace:

| Event | When |
|---|---|
| `PrinterDetected` | an unknown printer polls for the first time |
| `PrinterIdentified` | a printer reported its type, media types or paper width |
| `PrinterPolled` | every poll (every few seconds: keep listeners cheap) |
| `PrinterStatusChanged` | the status code changed, e.g. `200 OK` → `410 Out of paper` |
| `PrinterConditionsChanged` | the conditions in the automatic status changed, e.g. the cover was opened |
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

The `Printer*` events need [tracked printers](#tracking-printers); job events always work.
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
$printer->getConditions(); // e.g. [PrinterCondition::PaperNearEnd]
```

The conditions and `PrinterConditionsChanged` need `receipt-printer-cloudprnt` 1.3 or later. They come
from the printer's automatic status, see
[Paper, cover and errors](https://github.com/LauLamanApps/receipt-printer-cloudprnt#paper-cover-and-errors).

Jobs are `DoctrinePrintJob` entities with a status (`queued`, `downloaded`,
`printed`, `failed`) and the result code. They are kept as history: call
`DoctrinePrintJobQueue::purgeCompleted()` from a scheduled task to clean up.

## Tests

```bash
composer install
composer test
```

## License

[MIT](LICENSE)
