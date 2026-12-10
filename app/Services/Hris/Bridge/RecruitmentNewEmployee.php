<?php

namespace App\Services\Hris\Bridge;

use Illuminate\Support\Facades\DB;

/**
 * Turns the new employee the recruitment portal sends (the body of the old api-hris new_employee_form, built by the portal's
 * HrisTransfer::build) into the data of HRIS New Employee. Nothing is decided here: New Employee checks everything as when HR
 * types it. (the user, 04-12-2026)
 */
class RecruitmentNewEmployee
{
    /** the old relation words => the codes of the Family Relation master, found by name */
    private const RELATIONS = ['ayah' => 'father', 'ibu' => 'mother', 'suami' => 'spouse', 'istri' => 'spouse', 'anak' => 'child'];

    /** the old marital status codes => the choice of a family member */
    private const MARRIED = ['MS001' => 'Single', 'MS004' => 'Married', 'MS002' => 'Widowed', 'MS003' => 'Widowed'];

    private const NO_END = '2999-12-31';

    public function map(array $in): array
    {
        $p = $this->one($in['employee_profile'] ?? []);
        $rows = fn (string $k) => array_values(array_filter(is_array($in[$k] ?? null) ? (array_is_list($in[$k]) ? $in[$k] : [$in[$k]]) : [], 'is_array'));
        $contacts = $rows('contact_information');
        $contact = fn (string $kind) => collect($contacts)->first(fn ($c) => strtolower((string) ($c['tipe_kontak'] ?? '')) === $kind)['kontak'] ?? '';
        $address = $rows('address')[0] ?? [];
        $jobs = $rows('job_experience');
        $country = (string) ($p['kode_negara'] ?? '');
        $end = (string) ($p['tanggal_akhir'] ?? '');

        $out = ['profile' => [
            'recruitment_type' => ($p['tipe_rekrut'] ?? '') === 'rehire' ? 'Rehire' : 'New Hire',
            'employee_no' => (string) ($p['nik_manual'] ?? ''),
            'previous_employee_no' => (string) ($p['nik_rehire'] ?? ''),
            'full_name' => (string) ($p['nama'] ?? ''),
            'gender' => match ($p['jekel'] ?? null) { 'L' => 'Male', 'P' => 'Female', default => '' },
            'birth_date' => (string) ($p['tanggal_lahir'] ?? ''),
            'birth_city_code' => (string) ($p['kode_kota'] ?? ''),
            'marital_status_code' => (string) ($p['kode_status_pernikahan'] ?? ''),
            'religion_code' => (string) ($p['kode_agama'] ?? ''),
            'nationality_code' => $country,
            'is_foreign_worker' => $country !== '' && $country !== $this->homeCountry() ? 'Yes' : 'No',
            'personal_email' => (string) $contact('email'),
            'phone_1' => (string) $contact('telepon'),
            'id_card_address' => (string) ($address['alamat_ktp'] ?? ''),
            'domicile_address' => (string) ($address['alamat_domisili'] ?? ''),
            'company_code' => (string) ($p['kode_perusahaan'] ?? ''),
            'physical_location_code' => (string) ($p['kode_lokasi_fisik'] ?? ''),
            'payroll_location_code' => (string) ($p['kode_lokasi_payroll'] ?? ''),
            'department_code' => (string) ($p['kode_department'] ?? ''),
            'job_title_code' => (string) ($p['kode_posisi'] ?? ''),
            'job_level_code' => (string) ($p['kode_tingkat_jabatan'] ?? ''),
            'employee_type_code' => (string) ($p['kode_tipe_karyawan'] ?? ''),
            'join_date' => (string) ($p['tanggal_bergabung'] ?? ''),
            'start_date' => (string) ($p['tanggal_awal'] ?? ''),
            'contract_start' => $end !== '' && $end !== self::NO_END ? (string) ($p['tanggal_awal'] ?? '') : '',
            'contract_end' => $end !== self::NO_END ? $end : '',
            'point_of_hire_code' => (string) ($rows('poh')[0]['kode_provinsi'] ?? ''),
            'is_fresh_graduate' => $jobs ? 'No' : 'Yes',
        ]];
        // the direct superior from the offer (Report To), only once New Employee has the field (Core HR adds it; the user,
        // 10-12-2026); HR can change it in New Employee before approving
        if (isset(config('hris_new_employee.profile')['manager_employee_no']) && filled($p['nik_atasan'] ?? null)) {
            $out['profile']['manager_employee_no'] = (string) $p['nik_atasan'];
        }

        // the additional BPJS Kesehatan members: 0-based positions in the family list (old api-hris) => "kes" of that family row
        $kes = array_map('intval', (array) ($rows('bpjs_kes')[0]['additional_family'] ?? []));
        $family = $rows('family');
        $cards = $rows('identity_card');
        $out['lists'] = [
            'family' => array_map(fn ($f, $i) => [
                'rel' => $this->relation((string) ($f['relasi'] ?? '')),
                'nama' => (string) ($f['nama'] ?? ''),
                'jk' => match ($f['jekel'] ?? null) { 'L' => 'Male', 'P' => 'Female', default => '' },
                'tgl' => (string) ($f['tanggal_lahir'] ?? ''),
                'hidup' => ($f['masih_hidup'] ?? 'yes') === 'no' ? 'No' : 'Yes',
                'kawin' => self::MARRIED[$f['kode_status_pernikahan'] ?? ''] ?? '',
                'tgl_nikah' => (string) ($f['tanggal_nikah'] ?? ''),
                'kes' => in_array($i, $kes, true) ? 'Yes' : '',
            ], $family, array_keys($family)),
            'education' => array_map(fn ($e) => [
                'tipe' => 'Formal',
                'jenjang' => $this->byName('/jenjang_pendidikan', (string) ($e['tingkat_edukasi'] ?? '')),
                'inst' => $this->nameOf('/institusi_pendidikan', (string) ($e['kode_institusi'] ?? '')),
                'jurusan' => $this->nameOf('/jurusan_pendidikan', (string) ($e['kode_jurusan_pendidikan'] ?? '')),
                'fakultas' => (string) ($e['nama_fakultas'] ?? ''),
                'mulai_th' => (string) ($e['tahun_mulai'] ?? ''),
                'lulus' => (string) ($e['tahun_akhir'] ?? ''),
                'ipk' => (string) ($e['gpa_score'] ?? ''),
                'terakhir' => ($e['edukasi_terakhir'] ?? '') === 'yes' ? 'Yes' : 'No',
            ], $rows('formal_education')),
            'id_card' => array_map(fn ($c) => [
                'tipe' => $this->cardType((string) ($c['tipe_kartu'] ?? '')),
                'no' => (string) ($c['nomor_kartu'] ?? ''),
                'seumur' => ($c['tanggal_kadaluarsa'] ?? self::NO_END) === self::NO_END ? 'Yes' : 'No',
                'exp' => ($c['tanggal_kadaluarsa'] ?? self::NO_END) === self::NO_END ? '' : (string) $c['tanggal_kadaluarsa'],
            ], $rows('identity_card')),
            'emergency' => array_map(fn ($c) => [
                'nama' => (string) ($c['nama_kontak'] ?? ''),
                'rel' => $this->relation((string) ($c['relasi_kontak'] ?? '')),
                'telp' => (string) ($c['nomor_kontak'] ?? ''),
            ], $rows('emergency_contact')),
            'job_experience' => array_map(fn ($j) => [
                'pers' => (string) ($j['nama_perusahaan'] ?? ''),
                'jab' => (string) ($j['nama_jabatan'] ?? ''),
                'mulai' => (string) ($j['tanggal_awal'] ?? ''),
                'akhir' => (string) ($j['tanggal_akhir'] ?? ''),
            ], $jobs),
        ];

        $salary = $rows('salary');
        $out['salary'] = [
            'template' => (string) ($salary[0]['kode_template_gaji'] ?? ''),
            'salary_items' => json_encode((object) collect($salary)->mapWithKeys(fn ($s) => [(string) ($s['kode_komponen_gaji'] ?? '') => (string) ($s['upah'] ?? '')])->all()),
        ];
        $bank = $rows('bank_account')[0] ?? [];
        if ($bank) {
            $out['bank'] = array_filter([
                'bank_code' => (string) ($bank['kode_bank'] ?? ''), 'account' => (string) ($bank['nomor_akun'] ?? ''),
                'account_holder' => (string) ($bank['atas_nama'] ?? ''), 'account_type' => (string) ($bank['tipe_akun'] ?? ''),
            ], fn ($v) => $v !== '');
        }
        $tax = $rows('pph_status')[0] ?? [];
        // a WNI uses the KTP number as the NPWP (ktp_as_npwp yes and no NPWP number sent)
        $ktp = collect($cards)->first(fn ($c) => strtoupper((string) ($c['tipe_kartu'] ?? '')) === 'KTP')['nomor_kartu'] ?? '';
        $npwp = (string) ($tax['nomor_npwp'] ?? '');
        if ($npwp === '' && ($tax['ktp_as_npwp'] ?? '') === 'yes') {
            $npwp = (string) $ktp;
        }
        // the PPh template: the one payroll's criteria picked (its code or name), else the default template, as the old api-hris
        // filled it from its mapping; the KPP is mapped again when the employee is posted (Membership)
        $pph = (string) ($tax['kode_pph_template'] ?? '');
        $out['tax'] = array_filter(['ptkp' => (string) ($tax['kode_ptkp'] ?? ''), 'tax_number' => $npwp, 'effective_from' => (string) ($tax['tanggal_awal'] ?? ''),
            'kpp' => (string) ($tax['kode_kpp'] ?? ''), 'pph_template' => $pph !== '' ? $this->codeOrName('/pph_template', $pph) : $this->defaultCode('/pph_template')], fn ($v) => $v !== '');
        // BPJS: the template the C&B proposal used; the NPP (BU) when HRIS knows it, else HRIS maps it at posting (Membership)
        foreach (['bpjs_kes' => ['bpjs_health', '/npp_bpjs_kes'], 'bpjs_tk' => ['bpjs_employment', '/npp_bpjs_tk']] as $old => [$new, $npp]) {
            $b = $rows($old)[0] ?? [];
            $b = array_filter(['template' => (string) ($b['kode_bpjs'] ?? ''), 'registration_code' => $this->known($npp, (string) ($b['kode_npp'] ?? '')),
                'member_no' => (string) ($b['nomor_member'] ?? ''), 'effective_from' => (string) ($b['tanggal_membership'] ?? '')], fn ($v) => $v !== '');
            if ($b) {
                $out[$new] = $b;
            }
        }
        $spt = $rows('last_spt')[0] ?? [];
        if ($spt) {
            $out['last_spt'] = array_filter(['spt_process_date' => (string) ($spt['spt_process'] ?? ''), 'spt_13' => (string) ($spt['spt13'] ?? ''), 'spt_18' => (string) ($spt['spt18'] ?? '')],
                fn ($v) => $v !== '');
        }

        return $out;
    }

    private function one(mixed $v): array
    {
        return is_array($v) ? (array_is_list($v) ? (is_array($v[0] ?? null) ? $v[0] : []) : $v) : [];
    }

    private function relation(string $word): string
    {
        $name = self::RELATIONS[strtolower(trim($word))] ?? null;

        return $name === null ? $word : $this->byName('/family_relation', $name);
    }

    private function cardType(string $type): string
    {
        $t = trim($type);
        $key = DB::connection('hris')->table('master_records')->where('collection', '/id_card_type')->where(fn ($q) => $q->where('record_key', $t)->orWhere('name', $t))->value('record_key');

        return (string) ($key ?? $t);
    }

    /** a master code by its name, case ignored; the text itself when no record has that name (New Employee then says what is wrong) */
    private function byName(string $collection, string $name): string
    {
        $key = DB::connection('hris')->table('master_records')->where('collection', $collection)->where('status', '!=', 'Deleted')->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])->value('record_key');

        return (string) ($key ?? $name);
    }

    /** a master code given as its code or its name; the text itself when neither is found (New Employee then says what is wrong) */
    private function codeOrName(string $collection, string $text): string
    {
        $q = DB::connection('hris')->table('master_records')->where('collection', $collection)->where('status', 'Active');

        return (string) ((clone $q)->where('record_key', $text)->value('record_key') ?? (clone $q)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($text))])->value('record_key') ?? $text);
    }

    /** the active record marked as the default (is_default Yes), or '' */
    private function defaultCode(string $collection): string
    {
        return (string) (DB::connection('hris')->table('master_records')->where('collection', $collection)->where('status', 'Active')
            ->where('data->is_default', 'Yes')->orderBy('record_key')->value('record_key') ?? '');
    }

    /** the code when it is an active record of the master, else '' */
    private function known(string $collection, string $code): string
    {
        return $code !== '' && DB::connection('hris')->table('master_records')->where('collection', $collection)->where('record_key', $code)->where('status', 'Active')->exists() ? $code : '';
    }

    /** the name of a master record by its code; the code itself when there is none */
    private function nameOf(string $collection, string $code): string
    {
        return $code === '' ? '' : (string) (DB::connection('hris')->table('master_records')->where('collection', $collection)->where('record_key', $code)->value('name') ?? $code);
    }

    /** the country of the companies: Indonesia in the Country master */
    private function homeCountry(): string
    {
        return (string) (DB::connection('hris')->table('master_records')->where('collection', '/negara')->whereRaw('LOWER(name) = ?', ['indonesia'])->value('record_key') ?? 'INA');
    }
}
