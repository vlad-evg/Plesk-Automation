<?php

declare(strict_types=1);

/**
 * DNS validation records. Not placed automatically yet: every zone is reported as kept elsewhere, so the
 * customer is shown the record to add. Placing records in zones Plesk hosts comes with the DNS step.
 */
final class Modules_Sslplugin_ProofZones implements \SslPlugin\Panel\ProofZones
{
    /** @return array{zone:string,local:bool} */
    public function authority(string $name): array
    {
        return ['zone' => '', 'local' => false];
    }

    public function place(string $zone, string $host, string $type, string $value): void
    {
        throw new \SslPlugin\Panel\ProofException('Please add this record where the DNS of the domain is managed.');
    }

    public function remove(string $zone, string $host, string $type, string $value): void
    {
    }
}
