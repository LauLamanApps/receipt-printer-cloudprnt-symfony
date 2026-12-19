<?php

declare(strict_types=1);

namespace LauLamanApps\ReceiptPrinter\CloudPrnt\Symfony\Command;

use LauLamanApps\ReceiptPrinter\CloudPrnt\Security\Certificate;
use LauLamanApps\ReceiptPrinter\CloudPrnt\Security\CertificateGenerator;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'receipt-printer:cloudprnt:certificate',
    description: 'Creates a CA certificate for the printer and an https certificate for the CloudPRNT server',
)]
final readonly class GenerateCertificateCommand
{
    public function __construct(
        private string $defaultDirectory,
    ) {
    }

    /** @param list<string> $hosts */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Host names and IP addresses in the printer\'s server URL')] array $hosts,
        #[Option('Directory to write the files to')] ?string $dir = null,
        #[Option('Days the server certificate is valid')] int $days = 825,
    ): int {
        $dir = rtrim($dir ?? $this->defaultDirectory, '/');
        $generator = new CertificateGenerator();

        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Could not create directory "%s".', $dir));
        }
        if (!is_file($dir . '/.gitignore')) {
            $this->write($dir . '/.gitignore', "*.key\n*.p12\n");
        }

        // The CA is reused, so a renewed server certificate needs no new upload to the printers.
        $hasCertificate = is_file($dir . '/ca.pem');
        if ($hasCertificate !== is_file($dir . '/ca.key')) {
            $io->error(sprintf('"%s" has only one of ca.pem and ca.key. Restore the other, or remove it to start over.', $dir));

            return Command::FAILURE;
        }
        if ($hasCertificate) {
            $authority = new Certificate($this->read($dir . '/ca.pem'), $this->read($dir . '/ca.key'));
        } else {
            $authority = $generator->createAuthority();
        }
        $server = $generator->createServerCertificate($authority, $hosts, $days);

        if (!$hasCertificate) {
            $this->write($dir . '/ca.key', $authority->privateKey, 0600);
            $this->write($dir . '/ca.pem', $authority->certificate);
        }
        $this->write($dir . '/server.key', $server->privateKey, 0600);
        $this->write($dir . '/server.pem', $server->certificate);

        $io->success(sprintf('Certificate for %s, valid until %s.', implode(', ', $hosts), $server->expiresAt()->format('Y-m-d')));
        $io->listing([
            sprintf('%s/ca.pem: %s', $dir, $hasCertificate
                ? 'unchanged, printers that have it need nothing'
                : 'upload to the printer, CloudPRNT > HTTPS trust level > Use custom CA-Certificate set'),
            sprintf('%s/server.pem and server.key: install in the web server', $dir),
            sprintf('%s/ca.key: keep secret, only needed to renew the server certificate', $dir),
        ]);

        return Command::SUCCESS;
    }

    private function read(string $file): string
    {
        $contents = file_get_contents($file);

        return $contents !== false ? $contents : throw new \RuntimeException(sprintf('Could not read "%s".', $file));
    }

    private function write(string $file, #[\SensitiveParameter] string $contents, int $mode = 0644): void
    {
        // Set the mode before there is anything secret to read.
        if (!touch($file) || !chmod($file, $mode) || file_put_contents($file, $contents) === false) {
            throw new \RuntimeException(sprintf('Could not write "%s".', $file));
        }
    }
}
