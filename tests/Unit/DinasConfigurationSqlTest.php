<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class DinasConfigurationSqlTest extends TestCase
{
    public function test_shared_configuration_tables_have_unique_directional_permissions(): void
    {
        $sql = (string) file_get_contents(__DIR__.'/../../database/full-api/10-ess_master.sql');
        $access = $this->table($sql, 'mst_dinas_special_access');
        $this->assertStringContainsString('UNIQUE KEY `uq_dinas_target_access` (`requester_nik`,`target_nik`)', $access);
        $this->assertStringContainsString('`active` tinyint(1) unsigned NOT NULL DEFAULT 1', $access);
        $ticket = $this->table($sql, 'mst_golden_ticket');
        $this->assertStringContainsString('UNIQUE KEY `uq_golden_ticket` (`nik`)', $ticket);
        $this->assertStringContainsString('`active` tinyint(1) unsigned NOT NULL DEFAULT 1', $ticket);
        // the employees are in another database (HRIS): no foreign key across databases
        $this->assertStringNotContainsString('REFERENCES', $access.$ticket);
    }

    private function table(string $sql, string $name): string
    {
        $this->assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `'.$name.'` \(.*?\n\)/s', $sql, $m), $name);

        return $m[0];
    }
}
