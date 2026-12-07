<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

class PressMaterialDnsResolver
{
    /** @var array<int, string> */
    private const TESTING_SAFE_PUBLIC_HOSTS = [
        'dropbox.com',
        'www.dropbox.com',
        'dl.dropboxusercontent.com',
        'dropboxusercontent.com',
        'drive.google.com',
        'drive.usercontent.google.com',
        'docs.google.com',
        'cdn.example.test',
        'files.band.test',
        'press.label.test',
        'example.com',
        'www.example.com',
        'press.example.org',
    ];

    /**
     * Resuelve registros DNS A/AAAA de un host público una sola vez por salto.
     * En entorno testing permite hosts públicos simulados explícitos cuando no hay DNS externo.
     *
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $cleanHost = strtolower(trim($host));
        $ips = [];

        $records = @dns_get_record($cleanHost, DNS_A + DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip'])) {
                    $ips[] = (string) $record['ip'];
                }
                if (isset($record['ipv6'])) {
                    $ips[] = (string) $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $v4 = @gethostbynamel($cleanHost);
            if (is_array($v4)) {
                $ips = array_merge($ips, $v4);
            }
        }

        if ($ips === [] && app()->environment('testing')) {
            foreach (self::TESTING_SAFE_PUBLIC_HOSTS as $allowedTestHost) {
                if ($cleanHost === $allowedTestHost || str_ends_with($cleanHost, '.' . $allowedTestHost)) {
                    $ips = ['93.184.216.34'];
                    break;
                }
            }
        }

        return array_values(array_unique(array_filter($ips)));
    }
}
