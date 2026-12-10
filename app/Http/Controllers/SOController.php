<?php

namespace App\Http\Controllers;

use App\Models\BiodataModel;
use App\Services\Hris\EmployeeSlotCheck;
use App\Models\GroupTingkatJabatanModel;
use App\Models\JabatanModel;
use App\Models\PosisiModel;
use App\Models\SODetailModel;
use App\Models\SOModel;
use App\Models\TingkatJabatanModel;
use App\Models\TrnChangeRequestApprovalModel;
use App\Models\TrnChangeRequestModel;
use App\Models\TrnChangeRequestSODetailModel;
use App\Models\TrnChangeRequestTrnPeopleModel;
use App\Models\TrnCoordinatedModel;
use App\Models\TrnPosisiModel;
use App\Models\TrnSOModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SOController extends BaseController
{
    private function getAllChildren($parent)
    {
        $parent->load('child');

        $children = collect();

        foreach ($parent->child as $child) {
            $children->push($child);
            $children = $children->merge($this->getAllChildren($child)); // recursive
        }

        return $children;
    }

    /**
     * Why level group $group does not fit position $id_trn_posisi (trn_posisi.id): the group has no active job level, or none of
     * its levels lies in the position's range mst_posisi.kode_tingkat_jabatan_awal..akhir (natural order of the active levels).
     * Null when it fits or there is nothing to check (no position, a position without a range).
     */
    private function groupOutsidePosition($id_trn_posisi, string $group): ?string
    {
        $levels = TingkatJabatanModel::where('aktif', 1)->get(['kode', 'kode_grup_tingkat_jabatan']);
        $allowed = $levels->where('kode_grup_tingkat_jabatan', $group)->pluck('kode')->all();
        if ($allowed === []) {
            return "Tingkat jabatan $group tidak punya level aktif";
        }
        $trn = is_numeric($id_trn_posisi) ? TrnPosisiModel::where('id', $id_trn_posisi)->first() : null;
        $posisi = $trn ? PosisiModel::where('kode', $trn->kode_posisi)->first() : null;
        $first = trim((string) ($posisi->kode_tingkat_jabatan_awal ?? ''));
        if ($first === '') {
            return null;
        }
        $codes = $levels->pluck('kode')->all();
        usort($codes, 'strnatcasecmp');
        $a = array_search($first, $codes, true);
        $z = array_search(trim((string) ($posisi->kode_tingkat_jabatan_akhir ?? '')) ?: $first, $codes, true);
        if ($a === false || $z === false) {
            return null;
        }
        $range = array_slice($codes, min($a, $z), abs($z - $a) + 1);
        if (array_intersect($allowed, $range) === []) {
            return "Tingkat jabatan $group tidak sesuai dengan jabatan {$posisi->nama} (level ".$range[0].'–'.end($range).')';
        }

        return null;
    }

    // Karyawan dianggap aktif menurut data karyawan HRIS baru (New Employee, PCN, Termination); trn_riwayat_posisi tidak lagi
    // diisi sejak HRIS baru, jadi tidak dibaca (pengguna, 10-12-2026). Struktur tetap diedit manual: selisih = peringatan saja.
    private ?EmployeeSlotCheck $slotCheck = null;

    // satu pembanding per request: data karyawan HRIS dimuat sekali
    private function slotCheck(): EmployeeSlotCheck
    {
        return $this->slotCheck ??= new EmployeeSlotCheck();
    }

    private function isPeopleActive($biodata)
    {
        return $this->slotCheck()->active($biodata->nik ?? null);
    }

    private function peopleWarning($id_trn_posisi, $kode_group_tingkat_jabatan, $biodata)
    {
        return $this->slotCheck()->warning($id_trn_posisi, $kode_group_tingkat_jabatan, $biodata->nik ?? null);
    }

    // $so_detail diisi jika perlu cek kesesuaian jabatan & tingkat jabatan
    private function formatPeople($trn, $so_detail = null)
    {
        $active = $this->isPeopleActive($trn->biodata);

        return [
            "id" => (string) $trn->id,
            "nik" => $trn->biodata->nik,
            "nama_lengkap" => ucwords(strtolower($trn->biodata->nama)),
            "tanggal_join" => $trn->biodata->tanggal_bergabung,
            "vacant" => !$active,
            "warning" => $active && isset($so_detail) ? $this->peopleWarning($so_detail->id_trn_posisi, $so_detail->kode_group_tingkat_jabatan, $trn->biodata) : null,
            "changed" => false,
        ];
    }

    public function struktur_organisasi(Request $request, $return = true)
    {
        $input = $request->all();

        $management_allowed_id = [];
        $id_all_children = null;

        if (isset($input["id"])) {
            $so_id = [$input["id"]];
        }
        else if (isset($input["id_so_detail"])) {

            $so_detail = SODetailModel::with("so")->where('id', $input["id_so_detail"])->first();
            $all_children = $this->getAllChildren($so_detail);

            $id_all_children = array_merge([(int) $input["id_so_detail"]], $all_children->pluck('id')->toArray());

            if ($so_detail->id_so == 1) {
                $management_allowed_id = array_merge([$so_detail->id], $all_children->filter(function ($item) {
                    return $item->id_so == 1;
                })->pluck('id')->toArray()); 
            }
            $so_id = $all_children->pluck('id_so')->unique()->reject(fn($item) => $item === null)->toArray();

            if (isset($so_detail->so)) {
                $so_id = array_merge($so_id, [$so_detail->so->id]);
            }
        }
        else {
            $so_id = $this->list_department(new Request([
                "text" => null
            ]), false, false);
        }

        if (!isset($input["id"]) && isset($input["type"]) && $input["type"] == "draft") {
            $res["message"] = "Tidak boleh melihat draft pada SO yang luas";
            $this->jsonFalse($res);
        }

        if (isset($input["id"])) {
            $cr = TrnChangeRequestModel::with(['approval', 'cr_so_detail'])->whereNotNull('approved_at')->where("id_so", $input["id"])->latest()->first();
        }
        else {
            $cr = false;
        }

        if (!$cr) {
            $date = Carbon::now()->format('Y:m:d');
        }
        else if (isset($input["date"])) {
            $date = $input["date"];
        }
        else {
            $date = Carbon::parse($cr->approved_at)->format('Y:m:d');
        }

        // Data masih berlaku pada $date
        $active_on = function ($query) use ($date) {
            $query->whereNull('end_date')->orWhere('end_date', '>', $date);
        };

        $trn_with = function ($query) use ($active_on) {
            $query->with([
                'biodata.riwayat_posisi',
                'biodata.riwayat_tingkat_jabatan.tingkat_jabatan'
            ])->where($active_on);
        };

        $coordinated_with = function ($query) use ($active_on, $trn_with) {
            $query->with([
                'child.trn' => $trn_with,
                'child.jabatan.posisi',
                'child.parent.jabatan.posisi'
            ])->where($active_on)->whereHas('child', $active_on);
        };

        $so_detail_with = [
            "trn" => $trn_with,
            "parent" => function ($query) use ($active_on, $trn_with, $coordinated_with) {
                $query->with([
                    "trn" => $trn_with,
                    "jabatan.posisi",
                    "coordinated" => $coordinated_with
                ])->where($active_on);
            },
            "jabatan.posisi",
            "coordinated" => $coordinated_with
        ];

        $so = SOModel::with([
            'change_request' => function ($query) {
                $query->where('status', "Open")->orWhere('status', 'Verified')->orWhere('status', 'Approved');
            },
            'so_detail' => function ($query) use ($so_detail_with, $id_all_children) {
                $query->with($so_detail_with)->when(isset($id_all_children), function ($query) use ($id_all_children) {
                    $query->whereIn('id', $id_all_children);
                });
            }
        ])->whereIn('id', $so_id)->get();
        
        if (!$so) {
            $res["message"] = "Data belum masuk";
            $this->jsonFalse($res);
        }

        $result = [];
        $coordinated = [];

        $mpp = [
            [
                "kode_group_tingkat_posisi" => "J",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "I",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "H",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "G",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "F",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "E",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "D",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "C",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "B",
                "actual" => 0,
                "budget" => 0
            ],
            [
                "kode_group_tingkat_posisi" => "A",
                "actual" => 0,
                "budget" => 0
            ],
        ];

        if ($so) {
            
            // Get highest parent
            if (!isset($input["id_so_detail"]) || in_array($input["id_so_detail"], $so->pluck("so_detail")->flatten()->pluck("id")->toArray())) {
                $parent = $so->pluck('so_detail')->flatten()->pluck('parent')->flatten()->filter(fn($item) => !is_null($item))->map(function ($item) use (&$coordinated, $input) {

                    if (count($item->coordinated) > 0 && !isset($input["id"]) && !isset($input["id_so_detail"])) {
                        $coordinated = array_merge($coordinated, $item->coordinated->pluck('child')->flatten(1)->all());
                    }
                    
                    $actual = count($item->trn);
                    $budget = $item->budget;
                    $add_vacant = [];

                    for ($idx = 0; $idx < $budget - $actual; $idx++) {
                        $add_vacant[] = [
                            "id" => null,
                            "nik" => null,
                            "nama_lengkap" => null,
                            "tanggal_join" => null,
                            "vacant" => true,
                            "warning" => null,
                            "changed" => false
                        ];
                    }

                    return [
                        "id" => (string) $item->id,
                        "people" => collect($item->trn->map(fn($trn) => $this->formatPeople($trn, $item)))->merge(collect($add_vacant)),
                        "id_parent" => null,
                        "parent_nama_posisi" => null,
                        "parent_kode_group_tingkat_jabatan" => null,
                        "kode_group_tingkat_posisi" => $item->kode_group_tingkat_jabatan,
                        "allow_request_ptk" => (int) $item->allow_request_ptk,
                        "nama_posisi" => $item->alias ?? $item->jabatan->posisi->nama ?? null,
                        "kode_posisi" => (string) $item->id_trn_posisi,
                        "alias" => $item->alias,
                        "budget" => (string) $item->budget,
                        "is_coordinated" => false,
                        "layer" => (string) $item->layer,
                        "original_layer" => (string) $item->layer,
                        "horizontal" => (string) $item->horizontal,
                        "changed" => false
                    ];
                });

                if (count($parent) > 0 && !isset($input["id_so_detail"])) {
                    $result[] = $parent->unique()->sortBy([
                        ['kode_group_tingkat_posisi', 'desc'],
                        ['layer', 'asc']
                    ])->values()->toArray()[0];
                    if ($result[0]["layer"] != 1) {
                        $result[0]["layer"] = (string) 1;
                    }
                }

                if (!isset($input["id_so_detail"]) && isset($result[0]) && $result[0]["kode_group_tingkat_posisi"] == "G") {
                    $so_detail = SODetailModel::with($so_detail_with)->where('id', $result[0]["id"])->first();

                    if (isset($so_detail->parent) && $so_detail->parent->kode_group_tingkat_jabatan <= "H") {
                        $actual = count($so_detail->parent->trn);
                        $budget = $so_detail->parent->budget;
                        $add_vacant = [];

                        for ($idx = 0; $idx < $budget - $actual; $idx++) {
                            $add_vacant[] = [
                                "id" => null,
                                "nik" => null,
                                "nama_lengkap" => null,
                                "tanggal_join" => null,
                                "vacant" => true,
                                "warning" => null,
                                "changed" => false
                            ];
                        }

                        $result = [[
                            "id" => (string) $so_detail->parent->id,
                            "people" => collect($so_detail->parent->trn->map(fn($trn) => $this->formatPeople($trn, $so_detail->parent)))->merge(collect($add_vacant)),
                            "id_parent" => null,
                            "parent_nama_posisi" => null,
                            "parent_kode_group_tingkat_jabatan" => null,
                            "kode_group_tingkat_posisi" => $so_detail->parent->kode_group_tingkat_jabatan,
                            "allow_request_ptk" => (int) $so_detail->parent->allow_request_ptk,
                            "nama_posisi" => $so_detail->parent->alias ?? $so_detail->parent->jabatan->posisi->nama ?? null,
                            "kode_posisi" => (string) $so_detail->parent->id_trn_posisi,
                            "alias" => $so_detail->parent->alias,
                            "budget" => (string) $so_detail->parent->budget,
                            "is_coordinated" => false,
                            "layer" => (string) $so_detail->parent->layer,
                            "original_layer" => (string) $so_detail->parent->layer,
                            "horizontal" => (string) $so_detail->parent->horizontal,
                            "changed" => false
                        ], ...$result];

                        $result[1]["id_parent"] = $so_detail->parent->id;
                        $result[1]["parent_nama_posisi"] = $so_detail->parent->alias ?? $so_detail->parent->jabatan->posisi->nama ?? null;
                        $result[1]["parent_kode_group_tingkat_jabatan"] = $so_detail->parent->kode_group_tingkat_jabatan;
                    }
                }
            }

            $child = $so->pluck('so_detail')->flatten()->filter(fn($item) => !is_null($item))->map(function ($item) use (&$coordinated, $management_allowed_id, $input) {

                if (isset($input["id_so_detail"]) && $item->id_so == 1 && !in_array($item->id, $management_allowed_id) || isset($item->parent) && in_array($item->id, $item->parent->coordinated->pluck('id_so_detail_child')->toArray())) {
                    return null;
                }

                if (count($item->coordinated) > 0) {
                    $coordinated = array_merge($coordinated, $item->coordinated->pluck('child')->flatten(1)->all());
                }

                $actual = count($item->trn);
                $budget = $item->budget;
                $add_vacant = [];

                for ($idx = 0; $idx < $budget - $actual; $idx++) {
                    $add_vacant[] = [
                        "id" => null,
                        "nik" => null,
                        "nama_lengkap" => null,
                        "tanggal_join" => null,
                        "vacant" => true,
                        "warning" => null,
                        "changed" => false
                    ];
                }

                return [
                    "id" => (string) $item->id,
                    "people" => collect($item->trn->map(fn($trn) => $this->formatPeople($trn, $item)))->merge($add_vacant),
                    "id_parent" => isset($item->parent->id) ? (string) $item->parent->id : null,
                    "parent_nama_posisi" => isset($item->parent) ? $item->parent->alias ?? $item->parent->jabatan->posisi->nama ?? null : null,
                    "parent_kode_group_tingkat_jabatan" => isset($item->parent) ? $item->parent->kode_group_tingkat_jabatan : null,
                    "kode_group_tingkat_posisi" => $item->kode_group_tingkat_jabatan,
                    "allow_request_ptk" => (int) $item->allow_request_ptk,
                    "nama_posisi" => $item->alias ?? $item->jabatan->posisi->nama ?? null,
                    "kode_posisi" => (string) $item->id_trn_posisi,
                    "alias" => $item->alias,
                    "budget" => (string) $item->budget,
                    "is_coordinated" => false,
                    "layer" => (string) $item->layer,
                    "original_layer" => (string) $item->layer,
                    "horizontal" => (string) $item->horizontal,
                    "changed" => false
                ];
            });

            $child = $child->reject(fn($item) => $item === null)->values();

            $coordinated = array_unique($coordinated);

            $coordinated = collect(array_map(function ($item) {
                return [
                    "id" => (string) $item->id,
                    "people" => count($item->trn) > 0 ? $item->trn->map(fn($trn) => $this->formatPeople($trn)) : [[
                        "id" => null,
                        "nik" => null,
                        "nama_lengkap" => null,
                        "tanggal_join" => null,
                        "vacant" => true,
                        "warning" => null,
                        "changed" => false
                    ]],
                    "id_parent" => isset($item->parent->id) ? (string) $item->parent->id : null,
                    "parent_nama_posisi" => isset($item->parent) ? $item->parent->alias ?? $item->parent->jabatan->posisi->nama ?? null : null,
                    "parent_kode_group_tingkat_jabatan" => isset($item->parent) ? $item->parent->kode_group_tingkat_jabatan : null,
                    "kode_group_tingkat_posisi" => $item->kode_group_tingkat_jabatan,
                    "allow_request_ptk" => (int) $item->allow_request_ptk,
                    "nama_posisi" => $item->alias ?? $item->jabatan->posisi->nama ?? null,
                    "kode_posisi" => (string) $item->id_trn_posisi,
                    "alias" => $item->alias,
                    "budget" => (string) $item->budget,
                    "is_coordinated" => true,
                    "layer" => (string) $item->layer,
                    "original_layer" => (string) $item->layer,
                    "horizontal" => (string) $item->horizontal,
                    "changed" => false
                ];
            }, $coordinated));

            $child = $child->merge($coordinated)->unique();

            if (isset($input["type"]) && $input["type"] == "draft" && isset($input["id"]) && isset($so[0]->change_request) && $so[0]->change_request->status != "Approved" && $so[0]->change_request->status != "Rejected") {

                $change_request = TrnChangeRequestModel::with([
                    'cr_so_detail',
                    'cr_trn_people'
                ])->where('id_so', $input["id"])->latest()->first();

                $change_request = array_merge($change_request->cr_so_detail->toArray(), $change_request->cr_trn_people->toArray());

                usort($change_request, function ($a, $b) {
                    return $a["created_at"] <=> $b["created_at"];
                });

                foreach ($change_request as $index => $change) {
                    $payload = json_decode($change["payload"]);
                    
                    if ($payload->type_cr == "so_detail") {
                        if ($payload->type == "Create") {

                            $budget = $payload->budget;

                            $add_vacant = [];
                            for ($idx = 0; $idx < $payload->budget; $idx++) {
                                $add_vacant[] = [
                                    "id" => null,
                                    "nik" => null,
                                    "nama_lengkap" => null,
                                    "tanggal_join" => null,
                                    "vacant" => true,
                                    "warning" => null,
                                    "changed" => true
                                ];
                            }

                            $parent_draft = $child->where('id', $payload->id_parent)->first();

                            if (!isset($parent_draft)) {
                                if ($result[0]["id"] == $payload->id_parent) {
                                    $parent_nama_posisi = $result[0]["nama_posisi"];
                                    $parent_kode_group_tingkat_jabatan = $result[0]["kode_group_tingkat_posisi"];
                                }
                                else {
                                    $parent_nama_posisi = null;
                                    $parent_kode_group_tingkat_jabatan = null;
                                }
                            }
                            else {
                                $parent_nama_posisi = $parent_draft["nama_posisi"];
                                $parent_kode_group_tingkat_jabatan = $parent_draft["kode_group_tingkat_posisi"];
                            }
                            
                            $posisi = TrnPosisiModel::with('posisi')->where('id', $payload->id_trn_posisi)->first();

                            $child[] = [
                                "id" => (string) $payload->id,
                                "people" => collect($add_vacant),
                                "id_parent" => (string) $payload->id_parent,
                                "parent_nama_posisi" => $parent_nama_posisi,
                                "parent_kode_group_tingkat_jabatan" => $parent_kode_group_tingkat_jabatan,
                                "kode_group_tingkat_posisi" => $payload->kode_group_tingkat_jabatan,
                                "allow_request_ptk" => SODetailModel::allowRequestPtk($payload),
                                "kode_posisi" => (string) $payload->id_trn_posisi,
                                "alias" => $payload->alias,
                                "nama_posisi" => $payload->alias ?? $posisi->posisi->nama ?? null,
                                "budget" => (string) $payload->budget,
                                "is_coordinated" => $payload->is_coordinated,
                                "layer" => (string) $payload->layer,
                                "original_layer" => (string) $payload->layer,
                                "horizontal" => (string) $payload->horizontal,
                                "changed" => true
                            ];
                        }
                        else {

                            $child = $child->transform(function ($item) use ($payload, $child, $result) {
                                if ($item["id"] == $payload->id) {
                                    $posisi = TrnPosisiModel::with('posisi')->where('id', $payload->id_trn_posisi)->first();
                                    $parent_draft = $child->where('id', $payload->id_parent)->first();

                                    if (!isset($parent_draft)) {
                                        if ($result[0]["id"] == $payload->id_parent) {
                                            $parent_nama_posisi = $result[0]["nama_posisi"];
                                            $parent_kode_group_tingkat_jabatan = $result[0]["kode_group_tingkat_posisi"];
                                        }
                                        else {
                                            $parent_nama_posisi = null;
                                            $parent_kode_group_tingkat_jabatan = null;
                                        }
                                    }
                                    else {
                                        $parent_nama_posisi = $parent_draft["nama_posisi"];
                                        $parent_kode_group_tingkat_jabatan = $parent_draft["kode_group_tingkat_posisi"];
                                    }

                                    $item["id_parent"] = (string) $payload->id_parent;
                                    $item["parent_nama_posisi"] = $parent_nama_posisi;
                                    $item["parent_kode_group_tingkat_jabatan"] = $parent_kode_group_tingkat_jabatan;
                                    $item["kode_posisi"] = (string) $payload->id_trn_posisi;
                                    $item["alias"] = $payload->alias;
                                    $item["nama_posisi"] = $payload->alias ?? $posisi->posisi->nama ?? null;
                                    $item["kode_group_tingkat_posisi"] = $payload->kode_group_tingkat_jabatan;
                                    $item["allow_request_ptk"] = SODetailModel::allowRequestPtk($payload);
                                    $item["budget"] = (string) $payload->budget;
                                    $item["layer"] = (string) $payload->layer;
                                    $item["original_layer"] = (string) $payload->layer;
                                    $item["horizontal"] = (string)  $payload->horizontal;
                                    $item["is_coordinated"] = $payload->is_coordinated;
                                    $item["changed"] = true;

                                    $actual = count($item["people"]);
                                    $budget = (int) $item["budget"];

                                    if ($actual > $budget) {
                                        $item["people"] = $item["people"]->reject(fn($item) => $item["id"] === null);
                                    }
                                    else {
                                        $add_vacant = [];

                                        for ($idx = 0; $idx < $budget - $actual; $idx++) {
                                            $add_vacant[] = [
                                                "id" => null,
                                                "nik" => null,
                                                "nama_lengkap" => null,
                                                "tanggal_join" => null,
                                                "vacant" => true,
                                                "warning" => null,
                                                "changed" => false,
                                            ];
                                        }

                                        $item["people"] = $item["people"]->merge($add_vacant);
                                    }

                                    
                                }
                                return $item;
                            });
                        }
                    }
                    else {
                        $biodata = BiodataModel::with([
                            'riwayat_posisi',
                            'riwayat_tingkat_jabatan.tingkat_jabatan'
                        ])->where('nik', $payload->nik)->first();

                        if (!$biodata) {
                            $res["message"] = "Biodata untuk nik ".$payload->nik." tidak ditemukan";
                            $this->jsonFalse($res);
                        }

                        if ($payload->type == "Create") {

                            $index = $child->search(function ($item) use ($payload) {
                                return $item["id"] == $payload->id_so_detail;
                            });

                            $active = $this->isPeopleActive($biodata);
                            $warning = $active ? $this->peopleWarning($child[$index]["kode_posisi"], $child[$index]["kode_group_tingkat_posisi"], $biodata) : null;
                            $filled = false;

                            $child[$index] = [
                                "id" => $child[$index]["id"],
                                "people" => in_array(null, $child[$index]["people"]->pluck('id')->toArray()) ? $child[$index]["people"]->transform(function ($people) use (&$filled, $active, $warning, $biodata, $payload) {
                                    // Isi satu slot vacant saja
                                    if (!$filled && !isset($people["nik"])) {
                                        $people["id"] = $payload->id;
                                        $people["nik"] = $biodata->nik;
                                        $people["nama_lengkap"] = ucwords(strtolower($biodata->nama));
                                        $people["tanggal_join"] = $biodata->tanggal_bergabung;
                                        $people["vacant"] = !$active;
                                        $people["warning"] = $warning;
                                        $people["changed"] = true;
                                        $filled = true;
                                    }
                                    return $people;
                                }) : $child[$index]["people"]->merge([
                                    
                                ]),
                                "id_parent"=> (string) $child[$index]["id_parent"],
                                "parent_nama_posisi"=> $child[$index]["parent_nama_posisi"],
                                "parent_kode_group_tingkat_jabatan" => $child[$index]["parent_kode_group_tingkat_jabatan"],
                                "kode_posisi" => $child[$index]["kode_posisi"],
                                "alias" => $child[$index]["alias"],
                                "kode_group_tingkat_posisi" => $child[$index]["kode_group_tingkat_posisi"],
                                "nama_posisi" => $child[$index]["nama_posisi"],
                                "budget" => (string) $child[$index]["budget"],
                                "is_coordinated" => $child[$index]["is_coordinated"],
                                "layer" => (string) $child[$index]["layer"],
                                "original_layer" => (string) $child[$index]["layer"],
                                "horizontal" => (string) $child[$index]["horizontal"],
                                "changed" => $child[$index]["changed"]
                            ];
                        }
                        else {

                            $index = $child->search(function ($item) use ($payload) {
                                return $item["id"] == $payload->id_so_detail;
                            });

                            $actual = count(array_filter($child[$index]["people"]->pluck('vacant')->toArray(), fn($v) => $v === false));
                            $budget = (string) $child[$index]["budget"];

                            $child[$index] = [
                                "id" => (string) $child[$index]["id"],
                                "people" => $actual > $budget ?
                                $child[$index]["people"]->reject(fn($item) => $item["nik"] == $payload->nik)->values()
                                : $child[$index]["people"]->reject(fn($item) => $item["nik"] == $payload->nik)->push(
                                    [
                                        "id" => null,
                                        "nik" => null,
                                        "nama_lengkap" => null,
                                        "tanggal_join" => null,
                                        "vacant" => true,
                                        "warning" => null,
                                        "changed" => true
                                    ]
                                )->values(),
                                "id_parent"=> (string) $child[$index]["id_parent"],
                                "parent_nama_posisi"=> $child[$index]["parent_nama_posisi"],
                                "parent_kode_group_tingkat_jabatan" => $child[$index]["parent_kode_group_tingkat_jabatan"],
                                "kode_posisi" => $child[$index]["kode_posisi"],
                                "alias" => $child[$index]["alias"],
                                "kode_group_tingkat_posisi" => $child[$index]["kode_group_tingkat_posisi"],
                                "nama_posisi" => $child[$index]["nama_posisi"],
                                "budget" => (string) $child[$index]["budget"],
                                "is_coordinated" => $child[$index]["is_coordinated"],
                                "layer" => (string) $child[$index]["layer"],
                                "original_layer" => (string) $child[$index]["layer"],
                                "horizontal" => (string) $child[$index]["horizontal"],
                                "changed" => $child[$index]["changed"]
                            ];
                        }
                    }
                }
            }

            // no slot of the structure has a parent (a new structure): nothing to put above the chosen slot
            if (isset($input["id_so_detail"]) && isset($parent) && $parent->isNotEmpty()) {
                $parent = $parent->values();
                $result[] = $parent[0];
            }

            $child = $child->sortBy([
                ['kode_group_tingkat_posisi', 'desc'], 
                ['layer', 'asc'],
                ['id_parent', 'desc'],
                ['horizontal', 'asc'],
            ])->values()->toArray();

            if (isset($input["id_so_detail"])) {
                $layer = 0;
            }
            else {
                $layer = 1;
            }
            
            $last_tingkat_posisi = '';

            foreach ($child as $index => $c) {

                if (!isset($c)) {
                    continue;
                }

                if ($c && !$c["is_coordinated"]) {
                    $idx_mpp = array_search($c["kode_group_tingkat_posisi"], array_column($mpp, "kode_group_tingkat_posisi"));
                    $mpp[$idx_mpp]["actual"] += count($c["people"]->pluck("vacant")->filter(fn($item) => $item === false));
                    $mpp[$idx_mpp]["budget"] += count($c["people"]);
                }

                if (in_array($c["id"], array_column($result, 'id'))) {
                    continue;
                }

                if ($last_tingkat_posisi != $c["kode_group_tingkat_posisi"] || $c["kode_group_tingkat_posisi"] == $c["parent_kode_group_tingkat_jabatan"]) {
                    if ($c["kode_group_tingkat_posisi"] == $c["parent_kode_group_tingkat_jabatan"]) {
                        $parent = collect($child)->first(fn($item) => $item["id"] == $c["id_parent"]);
                        if ($parent["layer"] >= $layer) {
                            $last_layer = (string) $layer + 1;
                            $last_tingkat_posisi = (string) $c["kode_group_tingkat_posisi"];
                            $layer += 1;
                            $child[$index]["layer"] = (string) $layer;
                        }
                        else {
                            $child[$index]["layer"] = (string) ($parent["layer"] + 1);
                        }
                    }
                    else {
                        $last_layer = (string) $layer + 1;
                        $last_tingkat_posisi = (string) $c["kode_group_tingkat_posisi"];
                        $layer += 1;
                        $child[$index]["layer"] = (string) $layer;
                    }
                }
                else {
                    $child[$index]["layer"] = (string) $layer;
                }

                if (isset($input["budget"])) {
                    unset($child[$index]["horizontal"]);
                    unset($child[$index]["layer"]);
                }

                if (!$c["is_coordinated"]) {
                    $actual = count(array_filter($c["people"]->pluck('vacant')->toArray(), fn($v) => $v === false));
                    $budget = (string) $c["budget"];

                    if ($actual > $budget) {
                        $child[$index]["warning"] = "Struktur diluar dari budget";
                    }
                    else {
                        $child[$index]["warning"] = null;
                    }
                }
                
            }
            
            $result = array_merge($result, $child);
        }

        $result = collect($result)->unique()->values()->toArray();

        // Tambah hitung budget untuk parent
        if (isset($parent) && isset($result[0]) && !in_array($result[0]["id"], array_column($child, "id"))) {
            $idx_mpp = array_search($result[0]["kode_group_tingkat_posisi"], array_column($mpp, "kode_group_tingkat_posisi"));
            $mpp[$idx_mpp]["actual"] += count($result[0]["people"]->pluck("vacant")->filter(fn($item) => $item === false));
            $mpp[$idx_mpp]["budget"] += count($result[0]["people"]);
        }

        $mpp = array_values(array_filter($mpp, function ($item) {
            return $item["budget"] != 0;
        }));

        $status = "Approved";
        if (isset($input["id"]) && isset($input["type"]) && $input["type"] == "draft" && isset($so[0]->change_request)) {
            if ($so[0]->change_request->status == "Verified") {
                $status = "Waiting for Approval";
            }
            else if ($so[0]->change_request->status == "Open"|| $so[0]->change_request->status == "Approved") {
                $status = $so[0]->change_request->status;
            }
        }
        
        if (isset($result[0])) {
            $result[0]["id_parent"] = null;
        }

        if(!isset($input["date"])) {
            $trn_change = TrnChangeRequestModel::whereIn("id_so", $so_id)->where("status", "Approved")->whereYear("approved_at", Carbon::now()->addYear(-1)->format("Y") - 1)->get();
        
            if (count($trn_change) > 0) {
                $last_year = Carbon::parse(Carbon::now()->addYear(-1)->format("Y")."-12-31");
                $new_request = new Request([
                    "id" => isset($input["id"]) ? $input["id"] : null,
                    "type" => "mpp",
                    "id_so_detail" => isset($input["id_so_detail"]) ? $input["id_so_detail"] : null,
                    "date" => $last_year
                ]);
                $mpp_last = $this->struktur_organisasi($new_request, false);
            }
            else {
                $mpp_last = $mpp;
            }
        }

        if ($return) {
            $res["data"] = [
                "id" => isset($input["id"]) ? $so[0]->id : null,
                "nama" => isset($input["id"]) ? $so[0]->nama : null,
                'id_cr' => isset($input["id"]) && isset($so[0]->change_request) ? $so[0]->change_request->id : null,
                "status" => $status,
                "detail" => $result,
                "mpp_year" => Carbon::now()->format('Y'),
                "mpp" => $mpp,
                "mpp_last_year" => Carbon::now()->addYear(-1)->format("Y"),
                "mpp_last" => $mpp_last
            ];
            $this->jsonTrue($res);
        }
        else {
            if (isset($input["type"]) && $input["type"] == "mpp") {
                return $mpp;
            }
            else {
                return $result;
            }
        }
    }

    private function formatDepartment($item)
    {
        $status = "Approved";
        if (isset($item->change_request->id)) {
            if ($item->change_request->status == "Verified") {
                $status = "Waiting for Approval";
            }
            else if ($item->change_request->status == "Open" || $item->change_request->status == "Approved") {
                $status = $item->change_request->status;
            }
        }

        $approved = $item->change_requests->filter(fn($cr) => $cr->status == "Approved");
        $version = count($approved) + 1;

        return [
            "id" => $item->id,
            "version" => "v". (string) $version,
            "nama" => $item->nama,
            "id_cr" => isset($item->change_request->id) ? $item->change_request->id : null,
            "status" => $status,
        ];
    }

    public function list_department(Request $request, $return = true, $pagination = true)
    {
        $input = $request->all();

        // TODO: batasi SO sesuai permission user jika tabel permission sudah tersedia di api-hris
        $query = SOModel::with(['change_request' => function ($query) {
            $query->whereIn('status', ["Open", "Verified", "Approved"]);
        }, "change_requests"])->when(isset($input["text"]), function ($query) use ($input) {
            $query->where('nama', "LIKE", "%".$input["text"]."%");
        })->orderBy('nama');

        if ($pagination) {
            $limit = isset($input["limit"]) ? $input["limit"] : 10;

            $so = $query->paginate($limit);

            $currentPage = $so->currentPage();
            $lastPage = $so->lastPage();

            $so = $so->getCollection()->map(fn($item) => $this->formatDepartment($item));
        }
        else {
            $so = $query->get()->map(fn($item) => $this->formatDepartment($item));
        }

        if ($return) {
            $res["data"] = $so;
            if ($pagination) {
                $res["current_page"] = $currentPage;
                $res["total_page"] = $lastPage;
            }
            $this->jsonTrue($res);
        }
        else {
            return $so->pluck('id');
        }
    }

    // Cek apakah id (uuid) sudah dibuat sebagai "Create" di draft change request
    private function inDraft($cr_rows, $id)
    {
        foreach ($cr_rows as $cr_row) {
            if ($cr_row->type != "Create") {
                continue;
            }

            $payload = json_decode($cr_row->payload);

            if (isset($payload->id) && $payload->id == $id) {
                return true;
            }
        }

        return false;
    }

    public function change_request(Request $request)
    {
        $input = $request->all();

        $nik = $this->getNik($request->bearerToken());

        $changes = $input["change_so"] ?? $input["change_people"] ?? null;

        if (!isset($input["id_so"]) || !isset($changes["type_cr"]) || !isset($changes["type"])) {
            $res["message"] = "Data change request tidak lengkap";
            $this->jsonFalse($res);
        }

        $so = $this->struktur_organisasi(new Request([
            "id" => $input["id_so"],
            "type" => "draft"
        ]), false);

        $latest = TrnChangeRequestModel::where("id_so", $input["id_so"])->latest()->first();

        if (isset($latest) && $latest->status == "Verified") {
            $res["message"] = "Tidak bisa mengubah request, request sedang disetujui. Silahkan membatalkan request.";
            $this->jsonFalse($res);
        }

        // Pakai CR yang masih Open, jangan buat CR baru
        if (isset($input["id"])) {
            $change_request = TrnChangeRequestModel::with(["cr_so_detail", "cr_trn_people"])->where('id', $input["id"])->where('id_so', $input["id_so"])->first();

            if (!$change_request || $change_request->status != "Open") {
                $res["message"] = "Change request tidak ditemukan atau sudah tidak bisa diubah";
                $this->jsonFalse($res);
            }
        }
        else if (isset($latest) && $latest->status == "Open") {
            $change_request = $latest->load(["cr_so_detail", "cr_trn_people"]);
        }
        else {
            $change_request = null;
        }

        $draft_so_detail = isset($change_request) ? $change_request->cr_so_detail : collect();
        $draft_people = isset($change_request) ? $change_request->cr_trn_people : collect();

        if ($changes["type_cr"] == "so_detail") {
            // a slot always has a position: mst_struktur_organisasi_detail.id_trn_posisi is NOT NULL, so a slot with only an alias
            // was saved in the draft and failed at Submit Draft (10-12-2026); the alias stays an optional display name
            if (empty($changes["id_trn_posisi"])) {
                $res["message"] = "Posisi wajib dipilih";
                $this->jsonFalse($res);
            }
            if (isset($changes["id_trn_posisi"]) && ($changes["type"] == "Create" || !isset($changes["alias"]))) {
                $posisi = TrnPosisiModel::where('id', $changes["id_trn_posisi"])->first();

                if (!$posisi) {
                    $res["message"] = "Posisi tidak ditemukan";
                    $this->jsonFalse($res);
                }
            }

            $tingkat_jabatan = GroupTingkatJabatanModel::where('kode', $changes["kode_group_tingkat_jabatan"] ?? null)->first();
            if (!$tingkat_jabatan) {
                $res["message"] = "Tingkat Jabatan tidak dikenal";
                $this->jsonFalse($res);
            }
            // the level group of a slot lies inside the job level range of its position (the user, 10-12-2026): otherwise a PTK for
            // the slot finds no job level to offer
            if ($problem = $this->groupOutsidePosition($changes["id_trn_posisi"] ?? null, (string) $changes["kode_group_tingkat_jabatan"])) {
                $res["message"] = $problem;
                $this->jsonFalse($res);
            }

            if ($changes["type"] == "Create") {
                $siblings = array_filter($so, fn($item) => $item["id_parent"] == ($changes["id_parent"] ?? null));
                $horizontal = count($siblings) > 0 ? max(array_map('intval', array_column($siblings, "horizontal"))) : 0;

                $changes["id"] = (string) Str::uuid();
                $changes["horizontal"] = $horizontal + 1;

                $cr_row = new TrnChangeRequestSODetailModel();
                $cr_row->type = "Create";
            }
            else {
                if (!isset($changes["id"])) {
                    $res["message"] = "SO tidak ditemukan";
                    $this->jsonFalse($res);
                }

                // id uuid berarti SO detail baru di draft, jangan dicari di master
                $mst_so_detail = is_numeric($changes["id"]) ? SODetailModel::where('id', $changes["id"])->first() : null;

                if (!$mst_so_detail && !$this->inDraft($draft_so_detail, $changes["id"])) {
                    $res["message"] = "SO tidak dikenal dengan id ".$changes["id"];
                    $this->jsonFalse($res);
                }

                $cr_row = new TrnChangeRequestSODetailModel();
                $cr_row->id_so_detail = isset($mst_so_detail) ? $mst_so_detail->id : null;
                $cr_row->type = "Update";
            }
        }
        else {
            $id_so_detail = $changes["id_so_detail"] ?? null;
            $mst_so_detail = is_numeric($id_so_detail) ? SODetailModel::where('id', $id_so_detail)->first() : null;

            if (!$mst_so_detail && !$this->inDraft($draft_so_detail, $id_so_detail)) {
                $res["message"] = "SO tidak dikenal dengan id ".$id_so_detail;
                $this->jsonFalse($res);
            }

            $biodata = BiodataModel::where('nik', $changes["nik"] ?? null)->first();

            if (!$biodata) {
                $res["message"] = "Biodata tidak ditemukan silahkan cek ulang NIK";
                $this->jsonFalse($res);
            }

            // menambah karyawan: harus ada dan aktif di HRIS baru (jabatan yang berbeda tetap boleh, tampil sebagai peringatan)
            if ($changes["type"] == "Create" && !$this->slotCheck()->active($biodata->nik)) {
                $res["message"] = "Karyawan ".$biodata->nik." tidak aktif atau tidak ditemukan di HRIS";
                $this->jsonFalse($res);
            }

            if ($changes["type"] == "Create") {
                foreach ($so as $so_detail) {
                    if (in_array($biodata->nik, collect($so_detail["people"])->pluck('nik')->toArray())) {
                        $res["message"] = "NIK sudah ada terdaftar pada SO yang sama";
                        $this->jsonFalse($res);
                    }
                }

                $changes["id"] = (string) Str::uuid();

                $cr_row = new TrnChangeRequestTrnPeopleModel();
                $cr_row->type = "Create";
            }
            else {
                $id = $changes["id"] ?? null;
                $trn_so = is_numeric($id) ? TrnSOModel::where('id', $id)->first() : null;

                if (!$trn_so && !$this->inDraft($draft_people, $id)) {
                    $res["message"] = "Tidak ada karyawan dengan id ".$id;
                    $this->jsonFalse($res);
                }

                $cr_row = new TrnChangeRequestTrnPeopleModel();
                $cr_row->type = "Delete";
            }
        }

        DB::beginTransaction();
        try {
            if (!isset($change_request)) {
                $change_request = new TrnChangeRequestModel();
                $change_request->id_so = $input["id_so"];
                $change_request->status = "Open";
                $change_request->created_at = Carbon::now();
                $change_request->created_by = $nik;
            }
            $change_request->updated_at = Carbon::now();
            $change_request->updated_by = $nik;
            $change_request->save();

            $cr_row->id_trn_so_cr = $change_request->id;
            $cr_row->payload = json_encode($changes);
            $cr_row->created_at = Carbon::now();
            $cr_row->created_by = $nik;
            $cr_row->save();

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $res["message"] = "Terjadi kesalahan pada sistem";
            $this->jsonFalse($res);
        }

        $res["message"] = "Success change request";
        $res["data"] = [
            "id_cr" => $change_request->id
        ];
        $this->jsonTrue($res);
    }

    // Ganti id uuid draft dengan id asli pada sisa change request setelah datanya disimpan
    private function remapDraftId($change_request, $type_cr, $draft_id, $new_id)
    {
        $fields = $type_cr == "so_detail"
            ? ["so_detail" => ["id", "id_parent"], "trn_people" => ["id_so_detail"]]
            : ["trn_people" => ["id"]];

        foreach ($change_request as $index => $change) {
            $payload = json_decode($change["payload"]);

            foreach ($fields[$payload->type_cr] ?? [] as $field) {
                if (isset($payload->$field) && (string) $payload->$field === (string) $draft_id) {
                    $payload->$field = $new_id;
                }
            }

            $change_request[$index]["payload"] = json_encode($payload);
        }

        return $change_request;
    }

    // Terapkan isi change request ke master SO lalu set Approved, dipanggil di dalam transaksi
    /**
     * A slot made in the draft and edited later in the same draft has one Create row and Update rows: the edits are put into the
     * Create row, so the slot is made once with its last values (10-12-2026: a slot made with only an alias, then given a position,
     * failed at Submit Draft because the Create row ran first without the position). A slot still without a position is refused here.
     */
    private function mergeDraftSlotEdits(array $change_request): array
    {
        $created = [];
        foreach ($change_request as $i => $row) {
            $payload = json_decode($row["payload"], true) ?: [];
            if (($payload["type_cr"] ?? null) !== "so_detail" || is_numeric($payload["id"] ?? null)) {
                continue;
            }
            if (($payload["type"] ?? null) === "Create") {
                $created[(string) $payload["id"]] = $i;
            }
            elseif (isset($created[(string) ($payload["id"] ?? '')])) {
                $c = $created[(string) $payload["id"]];
                $first = json_decode($change_request[$c]["payload"], true);
                $change_request[$c]["payload"] = json_encode(array_merge($first, $payload, ["type" => "Create", "id" => $first["id"]]));
                unset($change_request[$i]);
            }
        }
        foreach ($created as $c) {
            $payload = json_decode($change_request[$c]["payload"], true);
            if (empty($payload["id_trn_posisi"])) {
                DB::rollBack();
                $res["message"] = "Posisi wajib dipilih untuk jabatan ".($payload["alias"] ?? "baru")." sebelum Submit Draft";
                $this->jsonFalse($res);
            }
        }

        return array_values($change_request);
    }

    private function applyChangeRequest($trn_cr, $nik)
    {
        // so_detail diproses lebih dulu supaya id draft sudah diganti sebelum people diproses
        $change_request = array_merge(
            $trn_cr->cr_so_detail()->orderBy('id')->get()->toArray(),
            $trn_cr->cr_trn_people()->orderBy('id')->get()->toArray()
        );
        $today = Carbon::now()->format('Y-m-d');
        $change_request = $this->mergeDraftSlotEdits($change_request);

        foreach (array_keys($change_request) as $idx_cr) {
            $payload = json_decode($change_request[$idx_cr]["payload"]);
            $is_coordinated = (bool) ($payload->is_coordinated ?? false);

            if ($payload->type_cr == "so_detail") {
                if ($payload->type == "Create") {
                    $so_detail = new SODetailModel();
                    $so_detail->id_so = $trn_cr->id_so;
                    $so_detail->created_by = $nik;
                }
                else {
                    $so_detail = SODetailModel::where('id', $payload->id)->first();

                    if (!$so_detail) {
                        DB::rollBack();
                        $res["message"] = "SO dengan id ".$payload->id." tidak ditemukan";
                        $this->jsonFalse($res);
                    }
                }

                $so_detail->id_trn_posisi = $payload->id_trn_posisi;
                $so_detail->alias = $payload->alias ?? null;
                $so_detail->kode_group_tingkat_jabatan = $payload->kode_group_tingkat_jabatan;
                // Boleh request PTK di ESS: dari payload, atau default per grup (E ke atas) untuk node baru / yang belum diatur
                if (isset($payload->allow_request_ptk) || $payload->type == "Create") $so_detail->allow_request_ptk = SODetailModel::allowRequestPtk($payload);
                $so_detail->id_so_detail = $payload->id_parent ?? null;
                $so_detail->budget = $payload->budget;
                $so_detail->layer = $payload->layer;
                $so_detail->horizontal = $payload->horizontal;
                $so_detail->updated_by = $nik;

                if ($payload->type == "Create") {
                    $so_detail->start_date = $today;
                }

                $so_detail->save();

                $coordinated = TrnCoordinatedModel::where('id_so_detail_child', $so_detail->id)->whereNull("end_date")->first();

                if ($is_coordinated && !isset($coordinated)) {
                    $coordinated = new TrnCoordinatedModel();
                    $coordinated->id_so_detail_parent = $so_detail->id_so_detail;
                    $coordinated->id_so_detail_child = $so_detail->id;
                    $coordinated->start_date = $today;
                    $coordinated->save();
                }
                else if ($is_coordinated && $coordinated->id_so_detail_parent != $so_detail->id_so_detail) {
                    $coordinated->id_so_detail_parent = $so_detail->id_so_detail;
                    $coordinated->save();
                }
                else if (!$is_coordinated && isset($coordinated)) {
                    $coordinated->end_date = $today;
                    $coordinated->save();
                }

                if ($payload->type == "Create") {
                    $change_request = $this->remapDraftId($change_request, "so_detail", $payload->id, $so_detail->id);
                }
            }
            else {
                if ($payload->type == "Create") {
                    $trn_people = new TrnSOModel();
                    $trn_people->id_so_detail = $payload->id_so_detail;
                    $trn_people->nik = $payload->nik;
                    $trn_people->start_date = $today;
                    $trn_people->created_at = Carbon::now();
                    $trn_people->updated_at = Carbon::now();
                    $trn_people->created_by = $nik;
                    $trn_people->updated_by = $nik;
                    $trn_people->save();

                    $change_request = $this->remapDraftId($change_request, "trn_people", $payload->id, $trn_people->id);
                }
                else {
                    $trn_people = TrnSOModel::where('id', $payload->id)->first();

                    if (!$trn_people) {
                        DB::rollBack();
                        $res["message"] = "Tidak ada karyawan dengan id ".$payload->id;
                        $this->jsonFalse($res);
                    }

                    $trn_people->end_date = $today;
                    $trn_people->updated_at = Carbon::now();
                    $trn_people->updated_by = $nik;
                    $trn_people->save();
                }
            }
        }

        $trn_cr->status = "Approved";
        $trn_cr->approved_at = Carbon::now();
        $trn_cr->approved_by = $nik;
        $trn_cr->updated_at = Carbon::now();
        $trn_cr->updated_by = $nik;
        $trn_cr->save();
    }

    public function submit_draft(Request $request, $id)
    {
        $nik = $this->getNik($request->bearerToken());

        // TODO: cek permission user jika tabel permission sudah tersedia di api-hris

        $trn_cr = TrnChangeRequestModel::with(['cr_so_detail', 'cr_trn_people'])->where('id_so', $id)->where('status', 'Open')->latest()->first();

        if (!$trn_cr || count($trn_cr->cr_so_detail) + count($trn_cr->cr_trn_people) == 0) {
            $res["message"] = "Tidak ada perubahan pada SO";
            $this->jsonFalse($res);
        }

        DB::beginTransaction();
        try {
            $this->applyChangeRequest($trn_cr, $nik);

            DB::commit();
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            // a refusal with its own message (e.g. a slot without a position): rolled back, the message reaches the user
            DB::rollBack();
            throw $e;
        } catch (Throwable $e) {
            DB::rollBack();
            report($e);
            $res["message"] = "Terjadi kesalahan ketika memasukkan change request";
            $this->jsonFalse($res);
        }

        $res["message"] = "Berhasil mengunggah draft";
        $this->jsonTrue($res);

        // TODO: alur approval berjenjang (belum dipakai, masih memakai skema lama)

        // $so = $this->struktur_organisasi(new Request([
        //     "id" => $id
        // ]), false);

        // $approved = [];

        // if ($id != 1) {
        //     $department_head = array_filter($so, function ($item) {
        //         return $item["kode_group_tingkat_jabatan"] >= "G";
        //     });

        //     foreach ($department_head as $dept_head) {
        //         foreach ($dept_head["people"] as $head) {
        //             if (!isset($head["nik"])) {
        //                 continue;
        //             }
        //             $approved[] = [
        //                 "nik" => $head["nik"],
        //                 "level" => 1
        //             ];
        //         }
        //     }
        // }

        // $biodata_special = Biodata::with('pekerjaan_terakhir.jabatan')->whereHas('pekerjaan_terakhir.jabatan', function ($query) use ($id) {
        //     if ($id == 1) {
        //         $query->where('nama_jabatan', "Chief Operation Officer");
        //     }
        //     else {
        //         $query->where('nama_jabatan', "VP HR")->orWhere('nama_jabatan', "Chief Operation Officer");
        //     }
        // })->get();
        
        // foreach ($biodata_special as $bio) {
        //     $approved[] = [
        //         "nik" => $bio["nik"],
        //         "level" => $bio["pekerjaan_terakhir"]->jabatan->nama_jabatan == "VP HR" ? 2 : 3
        //     ];
        // }

        // $approved = collect($approved)->sortByDesc('level')->unique('nik')->values()->toArray();

        // foreach ($approved as $people) {
        //     $trn_cr_approval = TrnChangeRequestApprovalModel::where('nik', $people["nik"])->where('id_trn_so_cr', $trn_cr->id)->first();

        //     if (isset($trn_cr_approval)) {
        //         $trn_cr_approval->approved_at = null;
        //         $trn_cr_approval->updated_at = Carbon::now();
        //         $trn_cr_approval->save();
        //         continue;
        //     }

        //     $trn_cr_approval = new TrnChangeRequestApprovalModel();
        //     $trn_cr_approval->id_trn_so_cr = $trn_cr->id;
        //     $trn_cr_approval->nik = $people["nik"];
        //     $trn_cr_approval->level = $people["level"];
        //     $trn_cr_approval->created_at = Carbon::now();
        //     $trn_cr_approval->updated_at = Carbon::now();
        //     $trn_cr_approval->save();
        // }
    }

    // Nanti vacant g ush diambil
    public function approval_list(Request $request)
    {
        $nik = $this->getNik($request->bearerToken());

        $biodata = BiodataModel::with('riwayat_tingkat_jabatan.tingkat_jabatan')->where('nik', $nik)->first();
        $kode_grup_tingkat_jabatan = $biodata->riwayat_tingkat_jabatan->tingkat_jabatan->kode_grup_tingkat_jabatan ?? null;

        if (!isset($kode_grup_tingkat_jabatan) || $kode_grup_tingkat_jabatan < 'G') {
            $res["message"] = "Kode tingkat jabatan tidak sesuai";
            $this->jsonFalse($res);
        }

        $so = SOModel::with('change_request.cr_trn_approval')->whereHas("change_request", function ($query) use ($nik) {
            $query->where('status', "Verified")->whereHas('cr_trn_approval', function ($query) use ($nik) {
                $query->where('nik', $nik);
            });
        })->get()->map(function ($item) use ($nik) {
            $approvals = $item->change_request->cr_trn_approval;
            $level = $approvals->where('nik', $nik)->first();

            // Tampilkan hanya yang menunggu persetujuan user ini (level di bawahnya sudah approve semua)
            $approved = isset($level->approved_at);
            $waiting = $approvals->where('level', '<', $level->level)->contains(fn($below) => !isset($below->approved_at));

            if ($approved || $waiting) {
                return null;
            }

            return [
                "id" => $item->id,
                "nama" => $item->nama,
                "id_cr" => $item->change_request->id,
                "status" => "Waiting for approved"
            ];
        })->reject(fn($item) => $item === null)->values();

        $res["data"] = $so;
        $this->jsonTrue($res);
    }

    public function approved_so(Request $request, $id)
    {
        $nik = $this->getNik($request->bearerToken());

        $approval = TrnChangeRequestApprovalModel::with("change_request.cr_trn_approval")->where('id_trn_so_cr', $id)->where('nik', $nik)->first();

        if (!$approval) {
            $res["message"] = "Approval tidak valid";
            $this->jsonFalse($res);
        }

        if ($approval->change_request->status != "Verified") {
            $res["message"] = "SO tidak sedang menunggu persetujuan";
            $this->jsonFalse($res);
        }

        if (isset($approval->approved_at)) {
            $res["message"] = "Request sudah disetujui";
            $this->jsonFalse($res);
        }

        $waiting = $approval->change_request->cr_trn_approval->where('level', '<', $approval->level)->contains(fn($below) => !isset($below->approved_at));

        if ($waiting) {
            $res["message"] = "Masih menunggu persetujuan level sebelumnya";
            $this->jsonFalse($res);
        }

        DB::beginTransaction();
        try {
            $approval->approved_at = Carbon::now();
            $approval->approved_by = $nik;
            $approval->updated_at = Carbon::now();
            $approval->updated_by = $nik;
            $approval->save();

            $this->update_so($id, $nik);

            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            report($e);
            $res["message"] = "Terjadi kesalahan ketika menyetujui SO";
            $this->jsonFalse($res);
        }

        $res["message"] = "SO telah disetujui";
        $this->jsonTrue($res);
    }

    public function rejected_so(Request $request, $id)
    {
        $input = $request->all();

        $nik = $this->getNik($request->bearerToken());

        if (!isset($input["reason"]) || trim($input["reason"]) == "") {
            $res["message"] = "Alasan penolakan wajib diisi";
            $this->jsonFalse($res);
        }

        $approval = TrnChangeRequestApprovalModel::with("change_request")->where('id_trn_so_cr', $id)->where('nik', $nik)->first();

        if (!$approval) {
            $res["message"] = "Approval tidak valid";
            $this->jsonFalse($res);
        }

        if ($approval->change_request->status != "Verified") {
            $res["message"] = "SO masih dalam tahap draft dan belum diajukan";
            $this->jsonFalse($res);
        }

        $cr = $approval->change_request;
        $cr->status = "Rejected";
        $cr->rejected_by = $nik;
        $cr->rejected_at = Carbon::now();
        $cr->rejected_reason = $input["reason"];
        $cr->updated_at = Carbon::now();
        $cr->updated_by = $nik;
        $cr->save();

        $res["message"] = "Draft SO has been rejected";
        $this->jsonTrue($res);
    }

    // Terapkan change request jika semua approver sudah menyetujui, dipanggil di dalam transaksi
    private function update_so($id, $nik)
    {
        $cr = TrnChangeRequestModel::with('cr_trn_approval')->where('id', $id)->where('status', "Verified")->first();

        if (!$cr || $cr->cr_trn_approval->contains(fn($approval) => !isset($approval->approved_at))) {
            return;
        }

        $this->applyChangeRequest($cr, $nik);
    }

    public function create_people(Request $request)
    {
        $input = $request->all();

        $nik = $this->getNik($request->bearerToken());

        $people = new TrnSOModel();
        $people->id_so_detail = $input["id_so_detail"];
        $people->nik = $input["nik"];
        $people->start_date = Carbon::now()->format('Y-m-d');
        $people->created_at = Carbon::now();
        $people->updated_at = Carbon::now();
        $people->created_by = $nik;
        $people->updated_by = $nik;
        $people->save();

        $res["message"] = "Karyawan telah diperbaharui";
        $this->jsonTrue($res);
    }

    public function remove_people(Request $request)
    {
        $input = $request->all();

        $nik = $this->getNik($request->bearerToken());

        $people = TrnSOModel::where('id', $input["id"])->first();

        if (!$people) {
            $res["message"] = "Karyawan tidak ditemukan";
            $this->jsonFalse($res);
        }

        $people->end_date = Carbon::now()->format('Y-m-d');
        $people->updated_at = Carbon::now();
        $people->updated_by = $nik;
        $people->save();

        $res["message"] = "Karyawan telah dikeluarkan dari SO";
        $this->jsonTrue($res);
    }

    public function so_history($id)
    {
        // TODO: cek permission user jika tabel permission sudah tersedia di api-hris

        $trn_so = TrnChangeRequestModel::where('status', 'Approved')->where('id_so', $id)->get();

        if (count($trn_so) <= 0) {
            $result = [];
        }
        else {
            $result = $trn_so->pluck('approved_at')->toArray();
            foreach ($result as $index => $approved_at) {
                $result[$index] = Carbon::parse($approved_at)->format('Y-m-d');
            }
        }

        $res["data"] = $result;
        $this->jsonTrue($res);
    }

    public function so_jabatan()
    {
        $so_detail = SODetailModel::with('jabatan.posisi')->where('kode_group_tingkat_jabatan', '>=', "G")->get()->sortBy([
            ['kode_group_tingkat_jabatan', 'desc'],
            ['id', 'asc'],
        ])->values()->map(function ($item) {
            return [
                "id_so_detail" => $item->id,
                "nama_jabatan" => $item->alias ?? $item->jabatan->posisi->nama ?? null,
                "kode_group_tingkat_jabatan" => $item->kode_group_tingkat_jabatan
            ];
        });
        
        $res["data"] = $so_detail;
        $this->jsonTrue($res);
    }
}
