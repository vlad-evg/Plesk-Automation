<?php

declare(strict_types=1);

use SslPlugin\Order\CertBundle;

/**
 * The certificate each website uses. Installing means: the certificate joins its key in the website's
 * storage entry (or a new entry is made), then the website is pointed at that entry and Plesk is asked what
 * the website uses now.
 */
final class Modules_Sslplugin_Sites implements \SslPlugin\Panel\Sites
{
    public function __construct(
        private readonly Modules_Sslplugin_Repository $repository,
        private readonly Modules_Sslplugin_Domains $domains,
        private readonly string $label = 'SSL plugin',
    ) {
    }

    /** @return array{fingerprint:string,certificate:string,key:string,chain:string}|null */
    public function current(string $domain): ?array
    {
        $site  = $this->domains->domainFor($domain);
        $entry = $site === null ? null : $this->repository->bound($site);
        if ($entry === null || $entry['certificate'] === '') {
            return null;
        }

        return [
            'fingerprint' => CertBundle::fingerprintOf($entry['certificate']),
            'certificate' => $entry['certificate'],
            'key'         => $entry['key'],
            'chain'       => $entry['chain'],
        ];
    }

    public function fingerprint(string $domain): string
    {
        return $this->current($domain)['fingerprint'] ?? '';
    }

    public function install(string $domain, string $certificate, string $key, string $chain): void
    {
        $site = $this->domains->domainFor($domain);
        if ($site === null) {
            throw new Modules_Sslplugin_PleskException('This domain is not one of your websites.');
        }
        $public = Modules_Sslplugin_Keys::publicPart($key);
        if ($public === '') {
            throw new Modules_Sslplugin_PleskException('The private key of this certificate could not be read.');
        }
        $print = CertBundle::fingerprintOf($certificate);

        // the entry in this website's storage that already holds the key, if there is one
        $entry = null;
        foreach ($this->repository->entries((int)$site->getId()) as $candidate) {
            if (Modules_Sslplugin_Keys::publicPart($candidate['key']) !== $public) {
                continue;
            }
            if ($candidate['certificate'] !== '' && CertBundle::fingerprintOf($candidate['certificate']) === $print) {
                $entry = $candidate; // exactly this certificate is stored already
                break;
            }
            $entry ??= $candidate;
        }

        if ($entry === null) {
            $name  = substr($this->label . ' ' . strtolower($site->getName()), 0, 200) . ' ' . gmdate('Y-m-d His') . ' ' . bin2hex(random_bytes(2));
            $entry = $this->repository->create($site, $name, $key, '', $certificate, $chain);
        } elseif ($entry['certificate'] === '' || CertBundle::fingerprintOf($entry['certificate']) !== $print) {
            $this->repository->update($site, $entry, $certificate, $chain);
            $entry = $this->repository->entry($entry['id']) ?? $entry;
        }

        $before = $this->repository->bound($site);
        $this->repository->bind($site, $entry);
        $this->alongside($site, $entry, (int)($before['id'] ?? 0), $certificate);
    }

    /**
     * Mail and webmail of the domain follow the website: they get the certificate when they had none, or had
     * the one the website used until now. A certificate the customer chose for mail on purpose stays. Webmail
     * only gets a certificate that names it. A failure here never undoes the website's certificate.
     */
    private function alongside(pm_Domain $site, array $entry, int $before, string $certificate): void
    {
        try {
            $mail = $this->repository->mailBound($site);
            if ($mail === null) {
                return;
            }
            $follows = static fn (int $now): bool => ($now === 0 || $now === $before) && $now !== $entry['id'];
            if ($follows($mail)) {
                $this->repository->bindMail($site, $entry);
            }
            $webmail = $this->repository->webmailBound($site);
            if ($webmail !== null && $follows($webmail) && self::names($certificate, 'webmail.' . strtolower($site->getName()))) {
                $this->repository->bindMail($site, $entry, true);
            }
        } catch (\Throwable $e) {
            pm_Log::err('sslplugin: mail certificate of ' . $site->getName() . ': ' . $e->getMessage());
        }
    }

    /** Does the certificate carry this name, itself or through a wildcard one level up. */
    private static function names(string $certificate, string $host): bool
    {
        $data  = @openssl_x509_parse($certificate);
        $names = [];
        foreach (explode(',', (string)($data['extensions']['subjectAltName'] ?? '')) as $part) {
            $part = trim($part);
            if (stripos($part, 'DNS:') === 0) {
                $names[] = strtolower(substr($part, 4));
            }
        }

        return in_array($host, $names, true) || in_array('*' . substr($host, (int)strpos($host, '.')), $names, true);
    }

    public function restore(string $domain, array $previous): bool
    {
        if (($previous['key'] ?? '') === '' || ($previous['certificate'] ?? '') === '') {
            return false;
        }
        try {
            $this->install($domain, $previous['certificate'], $previous['key'], (string)($previous['chain'] ?? ''));
        } catch (\SslPlugin\Panel\PanelException $e) {
            return false;
        }

        return true;
    }
}
