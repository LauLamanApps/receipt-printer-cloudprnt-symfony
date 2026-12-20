# Star CloudPRNT for Symfony

Symfony bundle for [`receipt-printer-cloudprnt`](https://github.com/LauLamanApps/receipt-printer-cloudprnt): printers collect their jobs from your
app. With routes, a login, events, and printers and jobs in Doctrine. Only for Star printers: the printer itself must speak
the protocol.

**[Full documentation](https://laulamanapps.github.io/receipt-printer/)** · [CloudPRNT in Symfony](https://laulamanapps.github.io/receipt-printer/cloudprnt/symfony/) · [Printers and jobs](https://laulamanapps.github.io/receipt-printer/cloudprnt/printers-and-jobs/) · [Events](https://laulamanapps.github.io/receipt-printer/cloudprnt/events/) · [Security](https://laulamanapps.github.io/receipt-printer/cloudprnt/security/)

## Installation

```bash
composer require laulamanapps/receipt-printer-cloudprnt-symfony
```

Symfony Flex registers the bundle. Without Flex, add
`LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\LauLamanAppsReceiptPrinterCloudPrntBundle` to `config/bundles.php`.

```yaml
# config/packages/receipt_printer_cloudprnt.yaml
receipt_printer_cloudprnt:
    queue: doctrine
    username: '%env(CLOUDPRNT_USERNAME)%'
    password: '%env(CLOUDPRNT_PASSWORD)%'
```

```yaml
# config/routes/receipt_printer_cloudprnt.yaml
receipt_printer_cloudprnt:
    resource: '@LauLamanAppsReceiptPrinterCloudPrntBundle/config/routes.php'
    prefix: /cloudprnt
    trailing_slash_on_root: false
```

```bash
bin/console doctrine:migrations:diff
bin/console doctrine:migrations:migrate
```

Without a login, anyone who can reach the URL can download print jobs.

In the CloudPRNT settings of the printer, enter the same user name and password, and the server URL
`https://your-app.example/cloudprnt`.

## Quick reference

Print to any printer that has polled. It needs no configuration:

```php
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\PrinterRepositoryInterface;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Printer\ReceiptPrinterFactory;

/** @var PrinterRepositoryInterface $printers */
/** @var ReceiptPrinterFactory $receiptPrinters */
$printer = $printers->findByMac('00:11:62:aa:bb:cc'); // null when it has not polled yet
$receiptPrinters->create($printer)->print($receipt);
```

| To | Use |
|---|---|
| Print to a named printer | The `cloudprnt` transport of [receipt-printer-symfony](https://github.com/LauLamanApps/receipt-printer-symfony) |
| [Keep jobs somewhere else](https://laulamanapps.github.io/receipt-printer/cloudprnt/symfony/#configuration) | `queue`: `doctrine`, `filesystem` or your own service |
| [Give every printer its own login](https://laulamanapps.github.io/receipt-printer/cloudprnt/security/#a-login-per-printer) | `authenticator`: your `PrinterAuthenticatorInterface` |
| [React to a job or printer](https://laulamanapps.github.io/receipt-printer/cloudprnt/events/) | Events such as `JobPrinted`, `JobFailed` and `PrinterConditionsChanged` |
| [Delete old jobs](https://laulamanapps.github.io/receipt-printer/cloudprnt/symfony/#clean-up-old-jobs) | `DoctrinePrintJobQueue::purgeCompleted()` |
| [Make a certificate](https://laulamanapps.github.io/receipt-printer/cloudprnt/security/#https) | `bin/console receipt-printer:cloudprnt:certificate <host>` |

Upgrading from 1.0? Make and run a [migration](https://laulamanapps.github.io/receipt-printer/cloudprnt/symfony/#upgrade-from-10).

## Tests

```bash
composer install
composer test
```

## License

[MIT](LICENSE)
