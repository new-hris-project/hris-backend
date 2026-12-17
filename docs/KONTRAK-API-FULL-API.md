# Kontrak API HRIS: full-api (v1)

Status: **draf untuk disetujui kedua tim** (tim HRIS dan tim Evan). Tanggal: 11-12-2026.
Sumber: draf kontrak tim HRIS 11-12-2026, termasuk koreksi Evan 11-12-2026.

Setelah disetujui, `v1` tidak diubah lagi. Perubahan yang mengubah bentuk respons masuk ke `v2`. Penambahan field baru yang boleh di-null tidak dianggap perubahan bentuk.

Nama endpoint dan field memakai bahasa Inggris; penjelasan memakai bahasa Indonesia.

---

## 1. Aturan umum

| Hal | Aturan |
|---|---|
| Alamat dasar | `/api/hris-api/v1/...`. Grup `v1` punya middleware sendiri (service key), terpisah dari route layar HRIS di prefix yang sama. Endpoint lama `/hris-ess/*` dan `/hris-bridge/*` tetap jalan, dengan bentuk respons yang sama, sampai semua aplikasi pindah. |
| Autentikasi | Header `X-Service-Key: <key aplikasi>`. **Satu key per aplikasi** (api-users-new, api-ess, portal, psikotes, web-career). Setiap key hanya membuka endpoint yang dicatat untuk aplikasinya (tabel di bagian 9). Key disimpan di `.env` aplikasi pemakai dan dicatat HRIS sebagai hash. Kode tidak pernah berisi key. |
| Endpoint atas nama karyawan | Slip gaji untuk ESS tetap memakai **token karyawan** (`BridgeToken:ess`, seperti `hris-ess/payslip` sekarang). HRIS hanya memberikan data milik NIK pemilik token. |
| Format | JSON UTF-8. |
| Tanggal | `YYYY-MM-DD`. |
| Waktu | `YYYY-MM-DDTHH:mm:ss+07:00`. |
| Nama field | snake_case bahasa Inggris (`employee_no`, `company_code`). |
| Kode | Selalu kode master HRIS, yang nilainya sama dengan kode lama (`kode_perusahaan` → `company_code`, nilai sama). |
| Null | Field yang tidak ada nilainya dikirim `null`, tidak dihilangkan. Daftar selalu `[]`, tidak pernah `null`. |
| Huruf besar/kecil | Pencarian (`q`) dan pencocokan kode tidak membedakan huruf besar/kecil. Ini ditulis jelas di kode, tidak bergantung pada collation database (collation database `_api` berbeda-beda). |
| Paging | `?page=1&per_page=100`, dengan `per_page` maksimal 500. Respons daftar: `{ "data": [...], "meta": { "page": 1, "per_page": 100, "total": 1234 } }`. Urutan bawaan: kode atau `employee_no` naik. |
| Perubahan sejak | `?updated_since=<waktu>` di semua daftar, untuk sinkron cache. Record yang dinonaktifkan ikut dikirim (dengan `active: false`), supaya cache bisa menghapusnya. |
| Respons satu record | `{ "data": { ... } }` |
| Batas | Per key, sesuai aplikasinya. api-ess minimal 6.000 permintaan per menit; angka final dari tes beban. Endpoint atas nama satu karyawan (slip, status, profil) dibatasi **per NIK**. Lebih dari batas: 429 dengan header `Retry-After`. |
| Cache | Master: `ETag` dan `Cache-Control: max-age=300`. Aplikasi boleh menyimpan cache dan memperbaruinya lewat `updated_since` atau webhook `master.changed`. Data karyawan tidak di-cache lebih dari 5 menit. |
| Log | Setiap panggilan dicatat: key (nama aplikasi), endpoint, waktu, kode hasil, lama proses. Isi data sensitif tidak dicatat. |

### 1.1 Error

```json
{ "error": { "code": "employee_not_found", "message": "Employee not found", "fields": {} } }
```

| HTTP | `code` | Kapan |
|---|---|---|
| 400 | `bad_request` | Parameter salah bentuk (tanggal, angka) |
| 401 | `service_key_invalid` / `token_invalid` | Key atau token salah atau tidak ada |
| 403 | `forbidden` | Key tidak punya izin untuk endpoint atau field ini |
| 404 | `not_found`, `employee_not_found`, `master_not_found` | Data tidak ada |
| 422 | `validation_failed` | Isi body tidak lolos cek; `fields` berisi pesan per field |
| 429 | `rate_limited` | Lebih dari batas |
| 500 | `server_error` | Kesalahan server; tanpa detail teknis |

`message` berbahasa Inggris, sama seperti pesan layar HRIS.

### 1.2 Data sensitif

| Data | Aturan bawaan | Pengecualian |
|---|---|---|
| Nomor KTP, KK, paspor, NPWP, rekening bank | Dikirim tersamar, hanya 4 digit terakhir (`************1234`) | Key api-ess dan portal mendapat nomor lengkap, **hanya** di endpoint yang dipakai layar yang sekarang menampilkannya. Daftarnya dari inventaris tim Evan. |
| Gaji dan komponen gaji | Tidak pernah dikirim lewat service key | Slip gaji, lewat token karyawan pemiliknya |
| Tanggal lahir, alamat, telepon, email pribadi | Hanya untuk key yang tercatat membutuhkannya | |

---

## 2. Karyawan

| Method | Endpoint | Untuk |
|---|---|---|
| GET | `/employees/{employee_no}` | Satu karyawan |
| POST | `/employees/batch` | Banyak NIK sekaligus. Body `{ "employee_no": ["..", ".."] }`, maksimal 500. NIK yang tidak ada dikembalikan di `meta.not_found`. |
| GET | `/employees` | Cari dan filter: `q`, `company_code`, `location_code`, `department_code`, `position_code`, `job_title_code`, `job_level_code`, `employee_type_code`, `status=active\|inactive\|all` (bawaan `active`), `updated_since`, `employee_no=a,b` (daftar NIK, maks. 500; 17-12-2026), paging |
| GET | `/employees/{employee_no}/status` | Ringan, untuk login api-users-new |
| GET | `/employees/{employee_no}/superiors` | Atasan 1 dan 2 (approval ESS) |
| GET | `/employees/{employee_no}/subordinates?level=1\|2` | Bawahan (MSS) |
| GET | `/employees/{employee_no}/history?type=position\|company\|job_level\|employee_type` | Riwayat; pengganti `trn_riwayat_*` |
| GET | `/employees/{employee_no}/family` | Keluarga; pengganti `trn_keluarga` |
| GET | `/employees/{employee_no}/education` | Pendidikan; pengganti `trn_pendidikan` |
| GET | `/employees/{employee_no}/work-experience` | Pengalaman kerja; pengganti `trn_pengalaman_kerja` |
| GET | `/employees/{employee_no}/emergency-contacts` | Kontak darurat; pengganti `trn_emergency_contact` |
| GET | `/employees/{employee_no}/id-cards` | Kartu identitas; pengganti `trn_kartu_tanda_pengenal`. Nomor tersamar (1.2). |

### 2.1 Isi satu karyawan

| Field | Tipe | Null | Keterangan |
|---|---|---|---|
| `employee_no` | string | tidak | NIK |
| `full_name` | string | tidak | |
| `gender` | string | tidak | `M` / `F` |
| `birth_place` | string | ya | |
| `birth_date` | date | ya | |
| `religion_code`, `marital_status_code`, `ethnic_code`, `nationality_code` | string | ya | kode master |
| `office_email`, `personal_email` | string | ya | |
| `phone_1`, `phone_2` | string | ya | |
| `id_card_address`, `domicile_address` | string | ya | |
| `npwp` | string | ya | tersamar (1.2) |
| `npwp_address` | string | ya | |
| `join_date` | date | tidak | |
| `termination_date` | date | ya | tanggal efektif resign |
| `status` | string | tidak | `active` / `inactive` |
| `company_code`, `company_name` | string | tidak | |
| `location_code`, `location_name` | string | tidak | |
| `payroll_location_code` | string | ya | |
| `department_code`, `department_name` | string | ya | |
| `position_code`, `position_name` | string | ya | |
| `job_title_code`, `job_title_name` | string | ya | |
| `job_level_code`, `job_level_name`, `job_level_group_code` | string | ya | |
| `employee_type_code`, `employee_type_name` | string | tidak | |
| `business_group_code`, `business_unit_code` | string | ya | |
| `superior_1`, `superior_2` | string | ya | NIK atasan |
| `updated_at` | datetime | tidak | |

Contoh (data contoh, bukan data asli):

```json
{
  "data": {
    "employee_no": "9900000001",
    "full_name": "CONTOH NAMA 1",
    "gender": "M",
    "birth_place": "Medan", "birth_date": "1990-01-31",
    "religion_code": "ISL", "marital_status_code": "K1", "ethnic_code": null, "nationality_code": "ID",
    "office_email": "contoh1@example.invalid", "personal_email": null, "phone_1": "081200000001", "phone_2": null,
    "id_card_address": "...", "domicile_address": "...",
    "npwp": "***********1234", "npwp_address": null,
    "join_date": "2022-01-03", "termination_date": null, "status": "active",
    "company_code": "C01", "company_name": "...",
    "location_code": "L01", "location_name": "...", "payroll_location_code": "L01",
    "department_code": "D01", "department_name": "...",
    "position_code": "P01", "position_name": "...",
    "job_title_code": "J01", "job_title_name": "...",
    "job_level_code": "G05", "job_level_name": "...", "job_level_group_code": "GG2",
    "employee_type_code": "PERM", "employee_type_name": "...",
    "business_group_code": null, "business_unit_code": null,
    "superior_1": "9900000002", "superior_2": "9900000003",
    "updated_at": "2026-12-11T10:00:00+07:00"
  }
}
```

### 2.2 Status (login)

```json
{ "data": { "employee_no": "9900000001", "active": true, "termination_date": "2026-12-31", "can_login": true } }
```

- `can_login` = `true` sampai akhir tanggal resign. Contoh: resign 31-12-2026 → masih bisa login sampai 31-12-2026 23:59:59; mulai **01-01-2027 00:00** `can_login` = `false`.
- Terminasi yang di-Post **tidak** langsung memblok login, supaya karyawan masih bisa menyelesaikan Exit Clearance di mobile ESS.
- Respons ini tidak di-cache oleh pemakai.

---

## 3. Master

Semua master memakai bentuk yang sama.

| Method | Endpoint | Isi |
|---|---|---|
| GET | `/masters` | Daftar master yang tersedia: `name`, `updated_at` (untuk cache) |
| GET | `/masters/{name}?active=1&updated_since=&page=` | Isi master |
| GET | `/masters/{name}/{code}` | Satu record |
| GET | `/masters-bundle?names=a,b[&codes=X,Y]` | Beberapa master sekaligus, semua baris tanpa paging: `{data: {a: [baris], b: [baris]}}` (maks. 30 master). `codes` = hanya kode itu (maks. 500). Hak per master sama dengan `/masters/{name}` (tim Evan, 17-12-2026) |

Isi satu record master: `code` (string), `name` (string), `active` (boolean), `updated_at` (datetime), ditambah field khusus per master (`attributes`, objek). Contoh `cities`: `attributes.province_code`, `attributes.is_big_city` (pengganti `is_kota_besar`), `attributes.show_regional` (pengganti `tampil_regional`).

| Tabel lama | `{name}` |
|---|---|
| `mst_perusahaan`, `trn_detail_perusahaan` | `companies`, `company-locations` |
| `mst_grup_bisnis`, `mst_unit_bisnis` | `business-groups`, `business-units` |
| `mst_lokasi`, `mst_lokasi_grup`, `mst_tipe_lokasi` | `locations`, `location-groups`, `location-types` |
| `mst_department`, `trn_department`, `mst_tipe_organisasi` | `departments`, `department-locations`, `organization-types` |
| `mst_posisi`, `mst_posisi_detail`, `trn_posisi` | `job-titles` (dengan uraian jabatan), `positions` |
| `mst_tingkat_jabatan`, `mst_grup_tingkat_jabatan` | `job-levels`, `job-level-groups` |
| (urutan PTK, user 12-12-2026) | `job-level-groups` `attributes.ptk_order`, `job-titles` `attributes.level_groups`: urutan PTK tidak diketik lagi (`urutan_ptk` tidak dikirim): grup diurutkan dari poin terendah job level-nya (`job-levels` `attributes.lower_point`), 1 = terendah. `level_groups` = grup dari job level di antara `level_start` dan `level_end` job title (menurut poin), terendah dulu. |
| `mst_tipe_karyawan` | `employee-types` |
| `mst_agama`, `mst_status_pernikahan`, `mst_etnis`, `mst_negara` | `religions`, `marital-statuses`, `ethnics`, `countries` |
| `mst_provinsi`, `mst_kota`, `mst_kecamatan` | `provinces`, `cities`, `districts` |
| `mst_bank` | `banks` |
| `mst_institusi_pendidikan`, `mst_jurusan_pendidikan` | `schools`, `majors` |
| `mst_komponen_gaji` | `salary-items` (kode, nama, jenis; tanpa nominal) |
| `trn_hari_libur` | `holidays?year=` |
| `mst_kop_surat` + `mst_logo_perusahaan` (tim Evan, 12-12-2026) | `letterheads`: code = kode perusahaan; attributes `kota_alamat_1`, `alamat_1`, `kota_alamat_2`, `alamat_2`, `show_alamat_di_kop` (Yes/No), `logo` (data URI, kosong = tanpa logo). Koleksi `/kop_surat`; `districts` = koleksi `/kecamatan` (`parent_code` = kode kota). Keduanya diubah HR di Recruitment › Configuration › Letterhead & District; isi awal `database/full-api/recruitment-letterhead-district-from-hr-master.sql`. |
| `trn_cutoff_period` | `payroll-cutoffs?year=` |
| `mst_talent_request_rule` | `ptk-rules` |
| — (baru 17-12-2026) | `ptk-verifiers` (kode = `<lokasi>|<NIK>`; `attributes.kode_lokasi`, `attributes.nik`) |

**Master payroll (scope `masters.payroll`, dibuat tim Evan 12-12-2026, untuk C&B portal):** `bpjs-employment`, `bpjs-health`, `bpjs-employment-npp`, `bpjs-health-npp`, `salary-templates`, `salary-criteria`, `salary-item-groups`, `tax-templates`, `tax-ter-rates`, `ptkp`, `job-allowance-rates`, `minimum-wages`. Nominal ikut dikirim; nilai yang disegel kunci gaji (`s1:...`) tidak. `masters.read` saja tidak membuka master ini.

Master kecil dari `hr_master_2026` (`mst_kop_surat`, `mst_tipe_ptkp`, `mst_terminasi`, `mst_pelanggaran`, `mst_tingkat_peringatan*`, `mst_penomoran`, dan lain-lain) menjadi koleksi di `master_records` HRIS. Nama `{name}`-nya ditambahkan ke tabel ini bila ada aplikasi lain yang membutuhkannya.

---

## 4. Struktur organisasi (SO)

| Method | Endpoint | Untuk |
|---|---|---|
| GET | `/org/structure?company_code=` | Pohon SO |
| GET | `/org/slots?department_code=&position_code=&vacant=1&under=` | Slot dan pemegangnya. `vacant=1` untuk PTK. `under=<so_detail_id>` untuk daftar recruiter (slot di bawah `recruiter_root_so_detail_id`). |
| — | (tidak ada `ptk-approvers`) | Approver PTK tetap dihitung aplikasi rekrutmen seperti sebelumnya (Evan, 11-12-2026). HRIS memberi datanya: `masters/ptk-rules` (`attributes.approvers_needed`, `lowest_requester_group`, `lowest_approver_group`; sejak 17-12-2026 `levels_above_requester` tidak dipakai lagi), `org/slots` dan `employees`. |
| GET | `/org/report-to?employee_no=` | Report-to menurut SO |
| GET | `/org/role-holders?role=` | Pemegang peran. Bentuk sama dengan `hris-ess/role-holders` yang sudah ada. Kunci penyetuju (`ess.leave.unpaid_approve`, 12-12-2026) wajib `&employee_no=`: hanya pemegang hak yang data scope-nya mencakup karyawan itu; tanpa `employee_no` = daftar kosong. |

Isi slot: `so_detail_id`, `parent_so_detail_id`, `company_code`, `department_code`, `position_code`, `job_title_code`, `job_level_code`, `holder_employee_no` (null bila vacant), `vacant` (boolean). Tambahan 11-12-2026 (api-ess, full-api): `budget` (jumlah kursi slot; kursi kosong = `budget` − jumlah `holders`). `?history=1` (tambahan 11-12-2026, api-ess): ikut slot yang sudah berakhir dan pemegang lama; tiap `holders[]` lalu punya `end_date`. `holder_employee_no` dan `vacant` tetap hanya dari pemegang yang berlaku hari ini. Tanpa `history` isi tidak berubah. Tambahan 12-12-2026 (portal, tim Evan): `so_name` (nama struktur organisasi slot, `mst_struktur_organisasi.nama`), juga `alias`, `job_title_name`, `job_level_group_code`, `start_date`, `end_date` dipakai portal.

---

## 5. Yang ditulis aplikasi lain ke HRIS

Aplikasi lain tidak pernah menulis tabel HRIS langsung.

| Method | Endpoint | Dari | Isi |
|---|---|---|---|
| POST | `/personal-data-changes` | ESS | `{employee_no, requested_by, changes:[{section, action: add\|edit\|delete, row_id, field, new_value, row}], note?, attachments?: [{name, content}]}` → `{number, status: "Open"}`. `attachments` (sejak 16-12-2026): maksimal 3 file PDF/JPG/PNG, `content` = base64, batas ukuran per file ikut Personnel Policy (bawaan 2 MB); disimpan sebagai lampiran karyawan dan tampil di kolom Reason / Document. `GET ?employee_no=` memberi `documents` (nama file) per pengajuan. Data karyawan baru berubah setelah HR Approve dan Post. Dipakai mobile ESS menu PTKP change; layar edit profil lain di mobile belum ada. |
| GET | `/personal-data-changes?employee_no=` | ESS | Status request karyawan itu |
| POST | `/new-employees` | Portal rekrutmen | Kandidat yang diterima menjadi draf New Employee. Proses yang sama dengan `hris-bridge/new_employee_form` (`RecruitmentNewEmployee`). |
| POST | `/offboarding/...` | ESS | Exit clearance dan exit interview. Sudah ada di `hris-ess`, bentuk tetap. |

---

## 6. Webhook dari HRIS

HRIS mengirim `POST` ke alamat yang didaftarkan tiap aplikasi.

- Header `X-HRIS-Event`, `X-HRIS-Delivery` (id unik), `X-HRIS-Signature: sha256=<HMAC body dengan secret aplikasi>`.
- Body: `{ "event": "...", "id": "...", "occurred_at": "...", "data": { ... } }`. Isinya hanya kunci (`employee_no`, nama master, periode), tanpa data sensitif. Penerima mengambil detail lewat API.
- Penerima membalas 2xx. Kalau gagal, HRIS mengulang: 1 menit, 5 menit, 30 menit, 2 jam, 12 jam. Penerima harus tahan menerima event yang sama dua kali (pakai `id`).

| Event | Dikirim saat | Penerima |
|---|---|---|
| `employee.deactivated` | Karyawan menjadi Inactive: pukul 00:00 sehari setelah tanggal resign, atau langsung saat Post kalau tanggalnya sudah lewat | api-users-new: cabut semua token NIK itu dan tolak login berikutnya (wajib, karena token `ess_mobile` tidak kedaluwarsa) |
| `employee.reactivated` | Terminasi di-Unpost, atau karyawan Inactive kembali Active | api-users-new: buka login |
| `employee.created` | New Employee di-Post (record karyawan baru muncul) | api-users-new membuat akun login (keputusan Evan, 11-12-2026). Karyawan baru tidak dikirim lagi sebagai `employee.changed`. |
| `employee.changed` | PCN atau Personal Data Change di-Post | api-ess |
| `master.changed` | Master berubah | api-ess, portal |
| `payslip.published` | Payroll di-Post / slip dikirim | api-ess (notifikasi) |

---

### 2.3 Cari karyawan lewat nomor kartu (tim Evan, 12-12-2026)

| Method | Endpoint | Isi |
|---|---|---|
| POST | `/employees/by-id-card` body `{type, number}` | `data: [{employee_no, full_name, active, termination_date}]` dari kartu aktif yang hash nomornya cocok. Nomor tidak dikirim balik; POST agar nomor tidak masuk URL/log. Scope `employees.id-card`. |

### 2.4 Data Face Card mobile ESS (tim Evan, 12-12-2026)

Face Card disusun api-ess; HRIS hanya memberi data. Semua body `{employee_no: [1–500 NIK]}`, urutan baris sama dengan Facecard HRIS.

| Method | Endpoint | Isi | Scope |
|---|---|---|---|
| GET | `/employees/{no}/visible?menu=/rpt_facecard` | `data: {by: data_scope\|team, employee_no: [...]}`: siapa yang boleh dilihat karyawan (user HRIS-nya membuka menu Facecard → data scope user; selain itu dirinya + bawahan berjenjang). Hanya karyawan aktif yang aksesnya belum berakhir, plus dirinya; urut nama. | `employees.visible` |
| POST | `/employees/job-history` | `data: [{id, employee_no, effective_date, job_title, job_level_code, employee_type_code}]` riwayat jabatan impor | `employees.history` |
| POST | `/employees/appraisals` | `data: [{id, employee_no, year, rating}]` semua tahun PA | `employees.appraisals` |
| POST | `/employees/details` body `+ type: family\|education\|work-experience` | baris detail aktif seperti `GET employees/{no}/{type}` + `id`, `employee_no` (tanpa nomor/`active`/`updated_at`) | `employees.details` |
| POST | `/employees/ptkp` | `data: [{employee_no, ptkp_code}]` PTKP hari ini | `employees.ptkp` |
| GET | `/report-settings` | `data: {facecard_title, facecard_pa_years, facecard_pdr_years}` (Report Settings; null = belum diisi) | `settings.report` |

### 7.1 Periode payroll yang sudah diposting (tim Evan, 12-12-2026)

| Method | Endpoint | Isi |
|---|---|---|
| GET | `/payroll/periods?employee_no=&company_code=&type=&from=YYYY-MM&to=YYYY-MM` | Run payroll Posted/Transferred/Paid tanpa nominal: `code, type, period, status, cutoff_date, transfer_date, payment_date`. Dengan `employee_no`/`company_code`: hanya run yang punya hasil Posted karyawan/perusahaan itu. Scope `payroll.periods`. Dipakai api-ess untuk mengunci koreksi absensi bulan yang sudah diposting. |

### 7.2 Cut-off dan Salary by Criteria untuk calon karyawan (tim Evan, 12-12-2026)

| Method | Endpoint | Isi |
|---|---|---|
| GET | `/payroll/cutoff?month=YYYY-MM` | Cut-off Payroll Policy (`pay.cutoff`, default 16): `{month, cutoff_day, cutoff_date}`. `cutoff_date` = tanggal bergabung terakhir yang masih dibayar bulan itu (hari cut-off − 1, maks akhir bulan). Bulan Salary yang di-Generate dengan cut-off sendiri (`payroll_runs.cutoff_date`, 12-12-2026) memakai tanggal itu. Scope `payroll.periods`. Portal: tanggal mulai PPh/BPJS di kiriman Onboarding → New Employee (dulu `payroll_2026.trn_cutoff_period`). |
| POST | `/payroll/criteria-amounts` | Body `{date: YYYY-MM-DD, salary_items: [kode], job: {company_code, location_code, payroll_location_code, department_code, job_title_code, job_level_code, employee_type_code, point_of_hire}}`. HRIS mencocokkan Salary by Criteria dengan aturan payroll/New Employee (`Engine::criteriaOfJob`). Jawaban `{date, items: [{code, amount (teks), prorate, matched: [{criterion, value}]}], no_criteria: [kode], not_for_new_hire: [kode]}`. `no_criteria` = tidak ada kriteria aktif yang berlaku; `not_for_new_hire` = "Paid from Salary Decision". Kode yang tidak cocok tidak muncul. Scope baru `payroll.criteria` (hanya portal). 400 + `fields` bila input salah. |

### 7.3 Pengaturan C&B Proposal (master, tim Evan, 12-12-2026)

Pengaturan yang hanya dipakai C&B Proposal portal (dulu kolom/tabel `payroll_2026`), sekarang master HRIS dengan layar **Recruitment › Configuration › C&B Proposal Settings** (`/recruitment_cnb_settings`, 9 tab). Dibaca lewat `GET /masters/{name}` (scope `masters.payroll`).

| Nama v1 | Koleksi | Kunci | Isi | Dulu |
|---|---|---|---|---|
| `cnb-salary-items` | `/cnb_setting/item` | kode | `jenis` (Individual, Editable, Items by Criteria, Items by Schedule, BPJS Ketenagakerjaan, BPJS Kesehatan by Employee/Company, PPh-21), `tampil`, `kategori` (gross/net/annual), `rumus`, `tampil_awal`, `bpjs` (jht_tk/jp_tk), `urutan` | `mst_komponen_gaji.type`, `is_cnb`, `kategori`, `formula_cnb`, `init_show_cnb_proposal`; `mst_bpjs_komponen_gaji`; urutan `mst_template_gaji_detail` |
| `cnb-company-templates` | `/cnb_setting/company_template` | perusahaan + template | `is_default` | `trn_template_gaji_perusahaan` |
| `cnb-bpjs-formulas` | `/cnb_setting/bpjs_formula` | template + jenis (BPJS TK/BPJS Kesehatan) + kode BPJS | `rumus` (kode dijumlah `+`) | `mst_bpjs_tk_formula`, `mst_bpjs_kes_formula` |
| `cnb-bpjs-employment-map` | `/cnb_setting/bpjs_tk_map` | perusahaan + lokasi + tipe karyawan + BPJS TK | | `mst_bpjs_tk_detail` |
| `cnb-bpjs-health-map` | `/cnb_setting/bpjs_kes_map` | tingkat jabatan + BPJS Kes | | `mst_bpjs_kes_detail` |

KPP, BU BPJS TK, BU BPJS Kesehatan dan PPh 21 Template kandidat **tidak** diatur di sini (keputusan user 12-12-2026: pakai aturan HRIS rekan, jangan buat pengaturan baru). Portal memanggil:

`POST payroll/memberships` (scope `payroll.criteria`), body `{company_code*, location_code, payroll_location_code, job_level_code, employee_type_code}` → `{data: {tax_office, bpjs_employment, bpjs_health, tax_template, errors}}`; tiap isi `{code, name}` atau `null`, alasannya di `errors.<kind>` (`not_set` = setting Members belum diisi; `not_registered` (hanya `bpjs_health`) = kombinasi Not registered cocok, mis. tipe Magang, jadi karyawan tanpa BPJS Kesehatan; `employee_type_code` opsional, tanpa itu aturan per tipe karyawan tidak cocok; selain itu pesan HRIS, mis. tidak ada yang cocok / perusahaan di lebih dari satu template). Aturannya sama dengan New Employee dan PCN (`Membership::resolve` / `pphTemplate`: KPP Master / BU BPJS TK / BU BPJS Kesehatan › Members per perusahaan, lokasi kerja, lokasi payroll, tingkat jabatan; PPh 21 Template › Members per perusahaan). Tanpa `company_code` → 400.

Juga ditambah ke master payroll: `tax-offices` (`/kpp`), `tax-rates` (`/pph_pajak`). Pengisian awal sekali dari `payroll_2026`: `database/full-api/cnb-settings-from-payroll.sql` (INSERT IGNORE, `legacy_table`/`legacy_id`).

## 7. Slip gaji

| Method | Endpoint | Isi |
|---|---|---|
| GET | `/payslips?year=` | Daftar slip pemilik token, semua tahun (termasuk 2018–2025 setelah diimpor) |
| GET | `/payslips/{period}` | Isi slip pemilik token. Bentuk sama dengan `hris-ess/payslip`. |
| GET | `/payslips/{period}/pdf` | PDF slip pemilik token |

- Memakai token karyawan, bukan service key.
- Slip 2018–2025 diimpor ke HRIS sebagai data hanya-baca, dengan bentuk respons yang sama.
- Batas per NIK. Tes beban: 5.000 karyawan membuka slip berdekatan pada hari gajian.

---

## 8. Yang HRIS butuhkan dari API ESS (tim Evan)

| Data | Bentuk yang diusulkan |
|---|---|
| Cuti final per periode | `GET /leave?from=&to=&status=approved&updated_since=` |
| Absensi harian final | `GET /attendance?from=&to=&employee_no[]=` (jam masuk/keluar, shift, status) |
| Izin | `GET /permits?from=&to=&status=approved` |
| Medical yang disetujui HRD (dibayar lewat payroll dengan salary item) | `GET /medical-claims?period=&status=approved` |
| Dinas (tidak dibayar lewat payroll; dicatat di HRIS untuk analisa biaya tiket/hotel oleh Office Management) | `GET /business-trips?from=&to=&status=Closed` beserta rincian realisasi tiket/hotel |
| Shift dan jadwal | `GET /shifts`, `GET /shift-assignments?from=&to=` (pengganti bacaan langsung `ess_transaction.trn_shift` di Work Schedule) |

- Semua daftar memakai paging, `updated_since`, dan service key seperti bagian 1.
- Pada cut-off payroll, HRIS mengambil data final dan menyimpannya di tabel HRIS (`leave_entries`, `attendance_days`, `daily_*`, `medical_*`). Setelah payroll bulan itu diproses, data itu terkunci. Perubahan di ESS sesudahnya masuk ke periode berikutnya sebagai koreksi.
- **Lembur** tidak ada di ESS dan tidak punya layar sendiri. Lembur memakai salary item **I51 "Lembur"** (Income, Editable), di-upload lewat **Other Income & Deduction**.

---

## 9. Izin per key (awal; dilengkapi dari inventaris tim Evan)

| Key | Endpoint |
|---|---|
| api-users-new | `employees/{no}/status`, `employees/{no}`, `employees/batch`, `employees/{no}/superiors` |
| api-ess | semua `employees/*` (termasuk `by-id-card` dan data Face Card bagian 2.4), `report-settings`, `masters/*` (tanpa master payroll), `org/*`, `payroll/periods`, `personal-data-changes`, `offboarding/*` |
| portal | `employees` (cari), `masters/*` termasuk master payroll + pengaturan C&B (`masters.payroll`), `org/slots`, `org/report-to`, `payroll/periods`, `payroll/cutoff`, `payroll/criteria-amounts` (`payroll.criteria`), `new-employees` |
| psikotes | `employees/{no}`, `masters/companies`, `masters/locations` |
| web-career | `masters/*` (master publik saja) |

---

## 10. Tanggung jawab tes

| Tes | Siapa |
|---|---|
| Setiap endpoint HRIS: isi, paging, error, key salah, izin per key, data sensitif | Tim HRIS |
| Setiap aplikasi tim Evan setelah pindah ke API (login → psikotes → ESS + mobile → portal + web-career → modul T&B/Talent) | Tim Evan |
| Beban: hari gajian, panggilan massal, batas per key dan per NIK | Tim HRIS |
| Tes akhir bersama sebelum foreign key dan tabel salinan dihapus | Kedua tim |

---

## 11. Yang masih terbuka

1. ~~`employee.created`~~: dijawab Evan 11-12-2026, akun login dibuat saat karyawan di-Post.
2. Inventaris field per aplikasi dari tim Evan, untuk melengkapi bagian 1.2 dan 9.
3. Daftar field medical dan dinas yang dibutuhkan payroll dan laporan biaya tiket (tim HRIS mengirim ke Evan).
4. Alamat webhook tiap aplikasi (diberikan saat endpoint penerimanya dibuat).
