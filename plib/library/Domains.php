<?php

declare(strict_types=1);

/**
 * The websites of the current owner, as the shared core wants them. Only domains with hosting: a certificate
 * needs a website to be installed on.
 */
final class Modules_Sslplugin_Domains implements \SslPlugin\Panel\Domains
{
    /** @var array<string,pm_Domain>|null by lower-case name */
    private ?array $byName = null;

    public function __construct(private readonly Modules_Sslplugin_Guard $guard, private readonly string $email)
    {
    }

    /** @return array<int,array{name:string,type:string,root:string}> */
    public function all(): array
    {
        $rows = [];
        foreach ($this->map() as $name => $domain) {
            $rows[] = ['name' => $name, 'type' => '', 'root' => (string)$domain->getDocumentRoot()];
        }

        return $rows;
    }

    /** @return string[] */
    public function names(): array
    {
        return array_keys($this->map());
    }

    /** @return array{name:string,type:string,root:string}|null */
    public function owner(string $certificateName): ?array
    {
        $domain = $this->domainFor($certificateName);

        return $domain === null ? null : ['name' => strtolower($domain->getName()), 'type' => '', 'root' => (string)$domain->getDocumentRoot()];
    }

    public function contactEmail(): string
    {
        return filter_var($this->email, FILTER_VALIDATE_EMAIL) !== false ? $this->email : '';
    }

    /** The owner's website a certificate name belongs to: the name itself, or the domain behind "www." or "*.". */
    public function domainFor(string $certificateName): ?pm_Domain
    {
        $name = strtolower(trim($certificateName));
        $base = str_starts_with($name, '*.') ? substr($name, 2) : $name;
        $map  = $this->map();
        if (isset($map[$base])) {
            return $map[$base];
        }
        if (!str_starts_with($name, '*.') && str_starts_with($name, 'www.') && isset($map[substr($name, 4)])) {
            return $map[substr($name, 4)];
        }

        return null;
    }

    /** The owner's website with this Plesk ID, null when it is not theirs. */
    public function domainById(int $id): ?pm_Domain
    {
        foreach ($this->map() as $domain) {
            if ((int)$domain->getId() === $id) {
                return $domain;
            }
        }

        return null;
    }

    /** The owner's website whose folder holds this path, for the file manager. */
    public function domainOfPath(string $path): ?pm_Domain
    {
        $best = null;
        $long = 0;
        foreach ($this->map() as $domain) {
            $root = rtrim((string)$domain->getDocumentRoot(), '/');
            if ($root !== '' && ($path === $root || str_starts_with($path, $root . '/')) && strlen($root) > $long) {
                $best = $domain;
                $long = strlen($root);
            }
        }

        return $best;
    }

    /**
     * The active DNS zone Plesk keeps for a name: the zone of the owner's domain the name is, or lies under.
     * Only the owner's own domains are looked at, with or without hosting.
     */
    public function zoneFor(string $name): ?pm_Dns_Zone
    {
        $own = [];
        foreach ($this->guard->domains() as $domain) {
            $own[strtolower($domain->getName())] = $domain;
        }
        for ($n = rtrim(strtolower(trim($name)), '.'); substr_count($n, '.') >= 1; $n = substr($n, strpos($n, '.') + 1)) {
            if (!isset($own[$n])) {
                continue;
            }
            try {
                $zone = $own[$n]->getDnsZone();
                if ($zone->isEnabled() && $zone->isMaster() && rtrim(strtolower((string)$zone->getName()), '.') === $n) {
                    return $zone;
                }
            } catch (\Throwable $e) {
                // no zone of its own (a subdomain kept in the parent's zone): look further up
            }
        }

        return null;
    }

    /** @return array<string,pm_Domain> */
    private function map(): array
    {
        if ($this->byName !== null) {
            return $this->byName;
        }
        $map = [];
        foreach ($this->guard->domains() as $domain) {
            if ($domain->hasHosting()) {
                $map[strtolower($domain->getName())] = $domain;
            }
        }
        ksort($map);

        return $this->byName = $map;
    }
}
