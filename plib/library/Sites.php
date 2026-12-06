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

        $this->repository->bind($site, $entry);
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
