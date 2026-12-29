<?php

namespace App\Services\Ad;

interface LdapTransportInterface
{
    /**
     * With countsOnly, read only OU names and GUIDs plus the DN, employee ID and status needed for counts.
     *
     * @return array{ous: list<array>, users: list<array>}
     */
    public function snapshot(AdConfigData $config, bool $countsOnly = false): array;

    /** @return list<array> */
    public function findEmployee(AdConfigData $config, string $employeeNo): array;

    public function bindUser(AdConfigData $config, string $dn, #[\SensitiveParameter] string $password): bool;
}
