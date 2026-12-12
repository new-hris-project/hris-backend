<?php

namespace Tests\Unit;

use App\Models\TemplateMedicalModel;
use PHPUnit\Framework\TestCase;

class TemplateMedicalNationalityTest extends TestCase
{
    private array $base = ['lokasi' => 'L1', 'jenis_kelamin' => 'L', 'status_pernikahan' => 'K', 'grup_tingkat_jabatan' => 'G', 'tipe_karyawan' => 'T'];

    public function test_nationality_code_is_read_as_wni_or_wna(): void
    {
        $this->assertSame('WNI', TemplateMedicalModel::kewarganegaraan('INA'));
        $this->assertSame('WNI', TemplateMedicalModel::kewarganegaraan(' ina '));
        $this->assertSame('WNI', TemplateMedicalModel::kewarganegaraan(null));
        $this->assertSame('WNA', TemplateMedicalModel::kewarganegaraan('MAL'));
    }

    public function test_a_template_without_nationality_matches_everyone(): void
    {
        $all = array_fill_keys(array_keys($this->base), ['*']);
        $index = TemplateMedicalModel::field_index_input($all);

        $this->assertTrue(TemplateMedicalModel::field_match($index, $this->base + ['kewarganegaraan' => 'WNI']));
        $this->assertTrue(TemplateMedicalModel::field_match($index, $this->base + ['kewarganegaraan' => 'WNA']));
    }

    public function test_a_template_for_foreigners_matches_only_foreigners(): void
    {
        $wna = array_fill_keys(array_keys($this->base), ['*']) + ['kewarganegaraan' => ['WNA']];
        $index = TemplateMedicalModel::field_index_input($wna);

        $this->assertTrue(TemplateMedicalModel::field_match($index, $this->base + ['kewarganegaraan' => 'WNA']));
        $this->assertFalse(TemplateMedicalModel::field_match($index, $this->base + ['kewarganegaraan' => 'WNI']));
    }
}
