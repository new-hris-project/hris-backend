<?php

namespace App\Services\Hris\Organization;

use App\Models\Hris\So\JobTitle;
use App\Models\Hris\So\OrgPosition;
use App\Models\Hris\So\SoChangeApproval;
use App\Models\Hris\So\SoChangePeople;
use App\Models\Hris\So\SoChangeRequest;
use App\Models\Hris\So\SoChangeSlot;
use App\Models\Hris\So\SoCoordinated;
use App\Models\Hris\So\SoEmployee;
use App\Models\Hris\So\SoHolder;
use App\Models\Hris\So\SoSlot;
use App\Models\Hris\So\SoStructure;
use App\Services\Hris\EmployeeSlotCheck;
use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The organization structure (Organization Structure and SO Setup screens) on the HRIS database only (full-api, the user
 * 11-12-2026: "the same concept as the old one, on the new database, no connection to the old databases any more").
 * A port of the old SOController: the same routes, rules, messages and answers. What came from the old tables now comes from HRIS:
 * the employee (biodata) is employees; the org position (trn_posisi) is the master /trn_posisi (by id, as the slots keep it);
 * the job title (mst_posisi) is the master /posisi; job levels and level groups are /tingkat_jabatan and /jl_group; the level
 * group of a user is the one of the job level HRIS keeps for the employee.
 * A refusal is a SoRefusal (success false, HTTP 400); an answer is the array the old jsonTrue sent (without success).
 */
class SoStructureService
{
    private ?EmployeeSlotCheck $slotCheck = null;

    private function db(): Connection
    {
        return DB::connection('hris');
    }

    private function refuse(string $message): never
    {
        throw new SoRefusal($message);
    }

    private function slotCheck(): EmployeeSlotCheck
    {
        return $this->slotCheck ??= new EmployeeSlotCheck();
    }

    private function vacantPerson(bool $changed = false): array
    {
        return ['id' => null, 'nik' => null, 'nama_lengkap' => null, 'tanggal_join' => null, 'vacant' => true, 'warning' => null, 'changed' => $changed];
    }

    private function getAllChildren($parent)
    {
        $parent->load('child');
        $children = collect();
        foreach ($parent->child as $child) {
            $children->push($child);
            $children = $children->merge($this->getAllChildren($child));
        }

        return $children;
    }

    /** the active job levels as the old mst_tingkat_jabatan: kode + kode_grup_tingkat_jabatan */
    private function activeLevels()
    {
        return $this->db()->table('master_records')->where('collection', '/tingkat_jabatan')->where('status', 'Active')->get(['record_key', 'data'])
            ->map(fn ($r) => (object) ['kode' => (string) $r->record_key,
                'kode_grup_tingkat_jabatan' => (string) ((json_decode((string) $r->data, true) ?: [])['kode_jl_group'] ?? '')]);
    }

    /** why level group $group does not fit org position $id (null when it fits or there is nothing to check) */
    private function groupOutsidePosition($id_trn_posisi, string $group): ?string
    {
        $levels = $this->activeLevels();
        $allowed = $levels->where('kode_grup_tingkat_jabatan', $group)->pluck('kode')->all();
        if ($allowed === []) {
            return "Tingkat jabatan $group tidak punya level aktif";
        }
        $trn = is_numeric($id_trn_posisi) ? OrgPosition::where('id', $id_trn_posisi)->first() : null;
        $posisi = $trn ? JobTitle::where('record_key', $trn->kode_posisi)->first() : null;
        // the groups of the job level range of the job title, by the points of the job levels (JobLevelRange, the user 12-12-2026)
        $groups = $posisi ? $this->range()->jobTitleGroups((string) $posisi->record_key) : [];
        if ($groups !== [] && ! in_array($group, $groups, true)) {
            return "Tingkat jabatan $group tidak sesuai dengan jabatan {$posisi->nama} (grup ".implode(', ', $groups).')';
        }

        return null;
    }

    private function formatPeople($trn, $so_detail = null): array
    {
        $nik = isset($trn->biodata) ? $trn->biodata->nik : (string) $trn->nik;
        $active = $this->slotCheck()->active($nik);

        return [
            'id' => (string) $trn->id,
            'nik' => $nik,
            'nama_lengkap' => isset($trn->biodata) ? ucwords(strtolower((string) $trn->biodata->nama)) : null,
            'tanggal_join' => isset($trn->biodata) ? $trn->biodata->tanggal_bergabung : null,
            'vacant' => ! $active,
            'warning' => $active && isset($so_detail) ? $this->slotCheck()->warning($so_detail->id_trn_posisi, $so_detail->kode_group_tingkat_jabatan, $nik) : null,
            'changed' => false,
        ];
    }

    private ?\App\Services\Hris\JobLevelRange $range = null;

    private function range(): \App\Services\Hris\JobLevelRange
    {
        return $this->range ??= new \App\Services\Hris\JobLevelRange;
    }

    private function nameOf($slot): ?string
    {
        return $slot->alias ?? $slot->jabatan->posisi->nama ?? null;
    }

    /** a slot as the screen shows it; $withParent fills the parent fields from the slot's parent */
    private function slotRow($item, $people, bool $withParent, bool $coordinated): array
    {
        $p = $withParent ? $item->parent : null;

        return [
            'id' => (string) $item->id,
            'people' => $people,
            'id_parent' => isset($p->id) ? (string) $p->id : null,
            'parent_nama_posisi' => isset($p) ? $this->nameOf($p) : null,
            'parent_kode_group_tingkat_jabatan' => isset($p) ? $p->kode_group_tingkat_jabatan : null,
            'kode_group_tingkat_posisi' => $item->kode_group_tingkat_jabatan,
            // the level groups this slot may have: the job level range of its job title
            'level_groups' => $this->range()->jobTitleGroups($item->jabatan->posisi->kode ?? null),
            // a slot whose position has no job title in the master: kept, marked to be mapped (12-12-2026)
            'needs_mapping' => ! isset($item->jabatan->posisi),
            'allow_request_ptk' => (int) $item->allow_request_ptk,
            'nama_posisi' => $this->nameOf($item),
            'kode_posisi' => (string) $item->id_trn_posisi,
            'alias' => $item->alias,
            'budget' => (string) $item->budget,
            'is_coordinated' => $coordinated,
            'layer' => (string) $item->layer,
            'original_layer' => (string) $item->layer,
            'horizontal' => (string) $item->horizontal,
            'changed' => false,
        ];
    }

    /** the people of a slot plus one vacancy for every seat of the budget not filled */
    private function peopleWithVacancies($item)
    {
        $add = [];
        for ($i = 0; $i < $item->budget - count($item->trn); $i++) {
            $add[] = $this->vacantPerson();
        }

        return collect($item->trn->map(fn ($trn) => $this->formatPeople($trn, $item)))->merge(collect($add));
    }

    /** GET struktur_organisasi: id (a structure), id_so_detail (a slot and everything under it), or every structure */
    public function struktur_organisasi(array $input, bool $return = true)
    {
        $management_allowed_id = [];
        $id_all_children = null;

        if (isset($input['id'])) {
            $so_id = [$input['id']];
        } elseif (isset($input['id_so_detail'])) {
            $so_detail = SoSlot::with('so')->where('id', $input['id_so_detail'])->first();
            if (! $so_detail) {
                $this->refuse('Data belum masuk');
            }
            $all_children = $this->getAllChildren($so_detail);
            $id_all_children = array_merge([(int) $input['id_so_detail']], $all_children->pluck('id')->toArray());
            if ($so_detail->id_so == 1) {
                $management_allowed_id = array_merge([$so_detail->id], $all_children->filter(fn ($item) => $item->id_so == 1)->pluck('id')->toArray());
            }
            $so_id = $all_children->pluck('id_so')->unique()->reject(fn ($item) => $item === null)->toArray();
            if (isset($so_detail->so)) {
                $so_id = array_merge($so_id, [$so_detail->so->id]);
            }
        } else {
            $so_id = $this->list_department(['text' => null], false, false);
        }

        if (! isset($input['id']) && isset($input['type']) && $input['type'] == 'draft') {
            $this->refuse('Tidak boleh melihat draft pada SO yang luas');
        }

        $cr = isset($input['id'])
            ? SoChangeRequest::whereNotNull('approved_at')->where('id_so', $input['id'])->latest()->first()
            : null;

        if (! $cr) {
            $date = Carbon::now()->format('Y-m-d');
        } elseif (isset($input['date'])) {
            $date = Carbon::parse($input['date'])->format('Y-m-d');
        } else {
            $date = Carbon::parse($cr->approved_at)->format('Y-m-d');
        }

        $active_on = function ($query) use ($date) {
            $query->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>', $date));
        };
        $trn_with = function ($query) use ($active_on) {
            $query->with(['biodata'])->where($active_on);
        };
        $coordinated_with = function ($query) use ($active_on, $trn_with) {
            $query->with(['child.trn' => $trn_with, 'child.jabatan.posisi', 'child.parent.jabatan.posisi'])->where($active_on)->whereHas('child', $active_on);
        };
        $so_detail_with = [
            'trn' => $trn_with,
            'parent' => function ($query) use ($active_on, $trn_with, $coordinated_with) {
                $query->with(['trn' => $trn_with, 'jabatan.posisi', 'coordinated' => $coordinated_with])->where($active_on);
            },
            'jabatan.posisi',
            'coordinated' => $coordinated_with,
        ];

        $so = SoStructure::with([
            'change_request' => fn ($q) => $q->whereIn('status', ['Open', 'Verified', 'Approved']),
            'so_detail' => function ($query) use ($so_detail_with, $id_all_children) {
                $query->with($so_detail_with)->when(isset($id_all_children), fn ($q) => $q->whereIn('id', $id_all_children));
            },
        ])->whereIn('id', $so_id)->get();

        $result = [];
        $coordinated = [];
        $child = [];
        $mpp = array_map(fn ($g) => ['kode_group_tingkat_posisi' => $g, 'actual' => 0, 'budget' => 0], ['J', 'I', 'H', 'G', 'F', 'E', 'D', 'C', 'B', 'A']);

        // the highest parent
        if (! isset($input['id_so_detail']) || in_array($input['id_so_detail'], $so->pluck('so_detail')->flatten()->pluck('id')->toArray())) {
            $parent = $so->pluck('so_detail')->flatten()->pluck('parent')->flatten()->filter(fn ($item) => ! is_null($item))->map(function ($item) use (&$coordinated, $input) {
                if (count($item->coordinated) > 0 && ! isset($input['id']) && ! isset($input['id_so_detail'])) {
                    $coordinated = array_merge($coordinated, $item->coordinated->pluck('child')->flatten(1)->all());
                }

                return $this->slotRow($item, $this->peopleWithVacancies($item), false, false);
            });

            if (count($parent) > 0 && ! isset($input['id_so_detail'])) {
                $result[] = $parent->unique()->sortBy([['kode_group_tingkat_posisi', 'desc'], ['layer', 'asc']])->values()->toArray()[0];
                if ($result[0]['layer'] != 1) {
                    $result[0]['layer'] = (string) 1;
                }
            }

            if (! isset($input['id_so_detail']) && isset($result[0]) && $result[0]['kode_group_tingkat_posisi'] == 'G') {
                $top = SoSlot::with($so_detail_with)->where('id', $result[0]['id'])->first();
                if (isset($top->parent) && $top->parent->kode_group_tingkat_jabatan <= 'H') {
                    $p = $top->parent;
                    $result = [$this->slotRow($p, $this->peopleWithVacancies($p), false, false), ...$result];
                    $result[1]['id_parent'] = $p->id;
                    $result[1]['parent_nama_posisi'] = $this->nameOf($p);
                    $result[1]['parent_kode_group_tingkat_jabatan'] = $p->kode_group_tingkat_jabatan;
                }
            }
        }

        $child = $so->pluck('so_detail')->flatten()->filter(fn ($item) => ! is_null($item))->map(function ($item) use (&$coordinated, $management_allowed_id, $input) {
            if (isset($input['id_so_detail']) && $item->id_so == 1 && ! in_array($item->id, $management_allowed_id)
                || isset($item->parent) && in_array($item->id, $item->parent->coordinated->pluck('id_so_detail_child')->toArray())) {
                return null;
            }
            if (count($item->coordinated) > 0) {
                $coordinated = array_merge($coordinated, $item->coordinated->pluck('child')->flatten(1)->all());
            }

            return $this->slotRow($item, $this->peopleWithVacancies($item), true, false);
        })->reject(fn ($item) => $item === null)->values();

        $coordinated = collect(array_unique($coordinated))->map(function ($item) {
            $people = count($item->trn) > 0 ? $item->trn->map(fn ($trn) => $this->formatPeople($trn)) : collect([$this->vacantPerson()]);

            return $this->slotRow($item, $people, true, true);
        });

        $child = $child->merge($coordinated)->unique();

        if (isset($input['type']) && $input['type'] == 'draft' && isset($input['id']) && isset($so[0]->change_request)
            && $so[0]->change_request->status != 'Approved' && $so[0]->change_request->status != 'Rejected') {
            $child = $this->applyDraft($child, $result, (int) $input['id']);
        }

        // no slot of the structure has a parent (a new structure): nothing to put above the chosen slot
        if (isset($input['id_so_detail']) && isset($parent) && $parent->isNotEmpty()) {
            $result[] = $parent->values()[0];
        }

        $child = $child->sortBy([['kode_group_tingkat_posisi', 'desc'], ['layer', 'asc'], ['id_parent', 'desc'], ['horizontal', 'asc']])->values()->toArray();

        $layer = isset($input['id_so_detail']) ? 0 : 1;
        $last_tingkat_posisi = '';

        foreach ($child as $index => $c) {
            if (! isset($c)) {
                continue;
            }
            $people = collect($c['people']);
            if (! $c['is_coordinated']) {
                $idx_mpp = array_search($c['kode_group_tingkat_posisi'], array_column($mpp, 'kode_group_tingkat_posisi'));
                if ($idx_mpp !== false) {
                    $mpp[$idx_mpp]['actual'] += count($people->pluck('vacant')->filter(fn ($v) => $v === false));
                    $mpp[$idx_mpp]['budget'] += count($people);
                }
            }
            if (in_array($c['id'], array_column($result, 'id'))) {
                continue;
            }
            if ($last_tingkat_posisi != $c['kode_group_tingkat_posisi'] || $c['kode_group_tingkat_posisi'] == $c['parent_kode_group_tingkat_jabatan']) {
                if ($c['kode_group_tingkat_posisi'] == $c['parent_kode_group_tingkat_jabatan']) {
                    $p = collect($child)->first(fn ($item) => $item['id'] == $c['id_parent']);
                    if ($p === null || $p['layer'] >= $layer) {
                        $last_tingkat_posisi = (string) $c['kode_group_tingkat_posisi'];
                        $layer += 1;
                        $child[$index]['layer'] = (string) $layer;
                    } else {
                        $child[$index]['layer'] = (string) ($p['layer'] + 1);
                    }
                } else {
                    $last_tingkat_posisi = (string) $c['kode_group_tingkat_posisi'];
                    $layer += 1;
                    $child[$index]['layer'] = (string) $layer;
                }
            } else {
                $child[$index]['layer'] = (string) $layer;
            }
            if (isset($input['budget'])) {
                unset($child[$index]['horizontal'], $child[$index]['layer']);
            }
            if (! $c['is_coordinated']) {
                $actual = count(array_filter($people->pluck('vacant')->toArray(), fn ($v) => $v === false));
                $child[$index]['warning'] = $actual > (int) $c['budget'] ? 'Struktur diluar dari budget' : null;
            }
        }

        $result = collect(array_merge($result, $child))->unique()->values()->toArray();

        // the budget of the parent shown on top
        if (isset($parent) && isset($result[0]) && ! in_array($result[0]['id'], array_column($child, 'id'))) {
            $idx_mpp = array_search($result[0]['kode_group_tingkat_posisi'], array_column($mpp, 'kode_group_tingkat_posisi'));
            if ($idx_mpp !== false) {
                $people = collect($result[0]['people']);
                $mpp[$idx_mpp]['actual'] += count($people->pluck('vacant')->filter(fn ($v) => $v === false));
                $mpp[$idx_mpp]['budget'] += count($people);
            }
        }
        $mpp = array_values(array_filter($mpp, fn ($item) => $item['budget'] != 0));

        $status = 'Approved';
        if (isset($input['id']) && isset($input['type']) && $input['type'] == 'draft' && isset($so[0]->change_request)) {
            if ($so[0]->change_request->status == 'Verified') {
                $status = 'Waiting for Approval';
            } elseif (in_array($so[0]->change_request->status, ['Open', 'Approved'], true)) {
                $status = $so[0]->change_request->status;
            }
        }
        if (isset($result[0])) {
            $result[0]['id_parent'] = null;
        }

        if (! $return) {
            return isset($input['type']) && $input['type'] == 'mpp' ? $mpp : $result;
        }

        // the manpower plan at the end of last year, when the structure changed in the year before
        $mpp_last = $mpp;
        if (! isset($input['date'])) {
            $lastYear = (int) Carbon::now()->addYear(-1)->format('Y');
            if (SoChangeRequest::whereIn('id_so', $so_id)->where('status', 'Approved')->whereYear('approved_at', $lastYear - 1)->exists()) {
                $mpp_last = $this->struktur_organisasi(['id' => $input['id'] ?? null, 'type' => 'mpp', 'id_so_detail' => $input['id_so_detail'] ?? null,
                    'date' => $lastYear.'-12-31'], false);
            }
        }

        return ['data' => [
            'id' => isset($input['id']) ? ($so[0]->id ?? null) : null,
            'nama' => isset($input['id']) ? ($so[0]->nama ?? null) : null,
            'id_cr' => isset($input['id']) && isset($so[0]->change_request) ? $so[0]->change_request->id : null,
            'status' => $status,
            'detail' => $result,
            'mpp_year' => Carbon::now()->format('Y'),
            'mpp' => $mpp,
            'mpp_last_year' => Carbon::now()->addYear(-1)->format('Y'),
            'mpp_last' => $mpp_last,
        ]];
    }

    /** the changes of the open draft of structure $id, laid over the slots (as the old screen showed a draft) */
    private function applyDraft($child, array $result, int $id)
    {
        $change_request = SoChangeRequest::with(['cr_so_detail', 'cr_trn_people'])->where('id_so', $id)->latest()->first();
        $rows = array_merge($change_request->cr_so_detail->toArray(), $change_request->cr_trn_people->toArray());
        usort($rows, fn ($a, $b) => $a['created_at'] <=> $b['created_at']);

        $parentOf = function ($child, $payload) use ($result) {
            $parent_draft = $child->where('id', $payload->id_parent ?? null)->first();
            if (! isset($parent_draft)) {
                return isset($result[0]) && $result[0]['id'] == ($payload->id_parent ?? null)
                    ? [$result[0]['nama_posisi'], $result[0]['kode_group_tingkat_posisi']] : [null, null];
            }

            return [$parent_draft['nama_posisi'], $parent_draft['kode_group_tingkat_posisi']];
        };

        foreach ($rows as $change) {
            $payload = json_decode($change['payload']);
            if ($payload->type_cr == 'so_detail') {
                $posisi = OrgPosition::with('posisi')->where('id', $payload->id_trn_posisi ?? null)->first();
                if ($payload->type == 'Create') {
                    [$pName, $pGroup] = $parentOf($child, $payload);
                    $child[] = [
                        'id' => (string) $payload->id,
                        'people' => collect(array_fill(0, max(0, (int) $payload->budget), $this->vacantPerson(true))),
                        'id_parent' => (string) ($payload->id_parent ?? ''),
                        'parent_nama_posisi' => $pName,
                        'parent_kode_group_tingkat_jabatan' => $pGroup,
                        'kode_group_tingkat_posisi' => $payload->kode_group_tingkat_jabatan,
                        'allow_request_ptk' => SoSlot::allowRequestPtk($payload),
                        'kode_posisi' => (string) ($payload->id_trn_posisi ?? ''),
                        'alias' => $payload->alias ?? null,
                        'nama_posisi' => $payload->alias ?? $posisi->posisi->nama ?? null,
                        'budget' => (string) $payload->budget,
                        'is_coordinated' => $payload->is_coordinated ?? false,
                        'layer' => (string) $payload->layer,
                        'original_layer' => (string) $payload->layer,
                        'horizontal' => (string) $payload->horizontal,
                        'changed' => true,
                    ];
                } else {
                    $child = $child->transform(function ($item) use ($payload, $child, $posisi, $parentOf) {
                        if ($item['id'] != $payload->id) {
                            return $item;
                        }
                        [$pName, $pGroup] = $parentOf($child, $payload);
                        $item['id_parent'] = (string) ($payload->id_parent ?? '');
                        $item['parent_nama_posisi'] = $pName;
                        $item['parent_kode_group_tingkat_jabatan'] = $pGroup;
                        $item['kode_posisi'] = (string) ($payload->id_trn_posisi ?? '');
                        $item['alias'] = $payload->alias ?? null;
                        $item['nama_posisi'] = $payload->alias ?? $posisi->posisi->nama ?? null;
                        $item['kode_group_tingkat_posisi'] = $payload->kode_group_tingkat_jabatan;
                        $item['allow_request_ptk'] = SoSlot::allowRequestPtk($payload);
                        $item['budget'] = (string) $payload->budget;
                        $item['layer'] = (string) $payload->layer;
                        $item['original_layer'] = (string) $payload->layer;
                        $item['horizontal'] = (string) $payload->horizontal;
                        $item['is_coordinated'] = $payload->is_coordinated ?? false;
                        $item['changed'] = true;
                        $people = collect($item['people']);
                        $budget = (int) $item['budget'];
                        $item['people'] = count($people) > $budget
                            ? $people->reject(fn ($p) => $p['id'] === null)
                            : $people->merge(array_fill(0, $budget - count($people), $this->vacantPerson()));

                        return $item;
                    });
                }

                continue;
            }

            $biodata = SoEmployee::where('employee_no', $payload->nik)->first();
            if (! $biodata) {
                $this->refuse('Biodata untuk nik '.$payload->nik.' tidak ditemukan');
            }
            $index = $child->search(fn ($item) => $item['id'] == $payload->id_so_detail);
            if ($index === false) {
                continue;
            }
            $row = $child[$index];
            $people = collect($row['people']);
            if ($payload->type == 'Create') {
                $active = $this->slotCheck()->active($biodata->nik);
                $warning = $active ? $this->slotCheck()->warning($row['kode_posisi'], $row['kode_group_tingkat_posisi'], $biodata->nik) : null;
                $filled = false;
                // fills one vacant seat only
                $people = $people->map(function ($p) use (&$filled, $active, $warning, $biodata, $payload) {
                    if (! $filled && ! isset($p['nik'])) {
                        $filled = true;

                        return ['id' => $payload->id, 'nik' => $biodata->nik, 'nama_lengkap' => ucwords(strtolower((string) $biodata->nama)),
                            'tanggal_join' => $biodata->tanggal_bergabung, 'vacant' => ! $active, 'warning' => $warning, 'changed' => true];
                    }

                    return $p;
                });
            } else {
                $actual = count(array_filter($people->pluck('vacant')->toArray(), fn ($v) => $v === false));
                $people = $people->reject(fn ($p) => $p['nik'] == $payload->nik);
                if ($actual <= (int) $row['budget']) {
                    $people = $people->push($this->vacantPerson(true));
                }
                $people = $people->values();
            }
            $row['people'] = $people;
            $row['id_parent'] = (string) $row['id_parent'];
            $row['budget'] = (string) $row['budget'];
            $row['original_layer'] = (string) $row['layer'];
            $child[$index] = $row;
        }

        return $child;
    }

    private function formatDepartment($item): array
    {
        $status = 'Approved';
        if (isset($item->change_request->id)) {
            if ($item->change_request->status == 'Verified') {
                $status = 'Waiting for Approval';
            } elseif (in_array($item->change_request->status, ['Open', 'Approved'], true)) {
                $status = $item->change_request->status;
            }
        }
        $version = count($item->change_requests->filter(fn ($cr) => $cr->status == 'Approved')) + 1;

        return ['id' => $item->id, 'version' => 'v'.$version, 'nama' => $item->nama,
            'id_cr' => isset($item->change_request->id) ? $item->change_request->id : null, 'status' => $status];
    }

    /** GET list_department: the structures by name, with paging (limit, default 10) */
    public function list_department(array $input, bool $return = true, bool $pagination = true)
    {
        $text = isset($input['text']) ? trim((string) $input['text']) : '';
        $query = SoStructure::with(['change_request' => fn ($q) => $q->whereIn('status', ['Open', 'Verified', 'Approved']), 'change_requests'])
            ->when($text !== '', fn ($q) => $q->whereRaw('LOWER(nama) LIKE ?', ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($text)).'%']))
            ->orderBy('nama');
        if (! $pagination) {
            $so = $query->get()->map(fn ($item) => $this->formatDepartment($item));

            return $return ? ['data' => $so] : $so->pluck('id')->all();
        }
        $limit = isset($input['limit']) && ctype_digit((string) $input['limit']) ? max(1, min(500, (int) $input['limit'])) : 10;
        $pageNo = isset($input['page']) && ctype_digit((string) $input['page']) ? max(1, (int) $input['page']) : 1;
        $page = $query->paginate($limit, ['*'], 'page', $pageNo);

        return ['data' => $page->getCollection()->map(fn ($item) => $this->formatDepartment($item))->values(),
            'current_page' => $page->currentPage(), 'total_page' => $page->lastPage()];
    }

    private function inDraft($cr_rows, $id): bool
    {
        foreach ($cr_rows as $cr_row) {
            if ($cr_row->type != 'Create') {
                continue;
            }
            $payload = json_decode($cr_row->payload);
            if (isset($payload->id) && $payload->id == $id) {
                return true;
            }
        }

        return false;
    }

    /** POST change_request: one change of a slot (change_so) or of a person (change_people) into the open draft */
    public function change_request(array $input, string $nik): array
    {
        $changes = $input['change_so'] ?? $input['change_people'] ?? null;
        if (! isset($input['id_so']) || ! is_array($changes) || ! isset($changes['type_cr']) || ! isset($changes['type'])) {
            $this->refuse('Data change request tidak lengkap');
        }
        if (! SoStructure::where('id', $input['id_so'])->exists()) {
            $this->refuse('SO tidak ditemukan');
        }
        $so = $this->struktur_organisasi(['id' => $input['id_so'], 'type' => 'draft'], false);
        $latest = SoChangeRequest::where('id_so', $input['id_so'])->latest()->first();
        if (isset($latest) && $latest->status == 'Verified') {
            $this->refuse('Tidak bisa mengubah request, request sedang disetujui. Silahkan membatalkan request.');
        }
        if (isset($input['id'])) {
            $change_request = SoChangeRequest::with(['cr_so_detail', 'cr_trn_people'])->where('id', $input['id'])->where('id_so', $input['id_so'])->first();
            if (! $change_request || $change_request->status != 'Open') {
                $this->refuse('Change request tidak ditemukan atau sudah tidak bisa diubah');
            }
        } elseif (isset($latest) && $latest->status == 'Open') {
            $change_request = $latest->load(['cr_so_detail', 'cr_trn_people']);
        } else {
            $change_request = null;
        }
        $draft_so_detail = isset($change_request) ? $change_request->cr_so_detail : collect();
        $draft_people = isset($change_request) ? $change_request->cr_trn_people : collect();

        if ($changes['type_cr'] == 'so_detail') {
            // a slot always has a position (id_trn_posisi is NOT NULL); the alias stays an optional display name
            if (empty($changes['id_trn_posisi'])) {
                $this->refuse('Posisi wajib dipilih');
            }
            if ($changes['type'] == 'Create' || ! isset($changes['alias'])) {
                if (! OrgPosition::where('id', $changes['id_trn_posisi'])->exists()) {
                    $this->refuse('Posisi tidak ditemukan');
                }
            }
            $group = (string) ($changes['kode_group_tingkat_jabatan'] ?? '');
            if ($group === '' || ! $this->db()->table('master_records')->where('collection', '/jl_group')->where('record_key', $group)->exists()) {
                $this->refuse('Tingkat Jabatan tidak dikenal');
            }
            // the level group of a slot lies inside the job level range of its position
            if ($problem = $this->groupOutsidePosition($changes['id_trn_posisi'], $group)) {
                $this->refuse($problem);
            }
            if ($changes['type'] == 'Create') {
                $siblings = array_filter($so, fn ($item) => $item['id_parent'] == ($changes['id_parent'] ?? null));
                $horizontal = count($siblings) > 0 ? max(array_map('intval', array_column($siblings, 'horizontal'))) : 0;
                $changes['id'] = (string) Str::uuid();
                $changes['horizontal'] = $horizontal + 1;
                $cr_row = new SoChangeSlot();
                $cr_row->type = 'Create';
            } else {
                if (! isset($changes['id'])) {
                    $this->refuse('SO tidak ditemukan');
                }
                // a uuid is a slot made in the draft, not in the structure
                $mst_so_detail = is_numeric($changes['id']) ? SoSlot::where('id', $changes['id'])->first() : null;
                if (! $mst_so_detail && ! $this->inDraft($draft_so_detail, $changes['id'])) {
                    $this->refuse('SO tidak dikenal dengan id '.$changes['id']);
                }
                $cr_row = new SoChangeSlot();
                $cr_row->id_so_detail = $mst_so_detail->id ?? null;
                $cr_row->type = 'Update';
            }
        } else {
            $id_so_detail = $changes['id_so_detail'] ?? null;
            $mst_so_detail = is_numeric($id_so_detail) ? SoSlot::where('id', $id_so_detail)->first() : null;
            if (! $mst_so_detail && ! $this->inDraft($draft_so_detail, $id_so_detail)) {
                $this->refuse('SO tidak dikenal dengan id '.$id_so_detail);
            }
            $biodata = SoEmployee::where('employee_no', (string) ($changes['nik'] ?? ''))->first();
            if (! $biodata) {
                $this->refuse('Biodata tidak ditemukan silahkan cek ulang NIK');
            }
            // a person added must be an active employee of HRIS (another job title is allowed, shown as a warning)
            if ($changes['type'] == 'Create' && ! $this->slotCheck()->active($biodata->nik)) {
                $this->refuse('Karyawan '.$biodata->nik.' tidak aktif atau tidak ditemukan di HRIS');
            }
            if ($changes['type'] == 'Create') {
                foreach ($so as $so_detail) {
                    if (in_array($biodata->nik, collect($so_detail['people'])->pluck('nik')->toArray())) {
                        $this->refuse('NIK sudah ada terdaftar pada SO yang sama');
                    }
                }
                $changes['id'] = (string) Str::uuid();
                $cr_row = new SoChangePeople();
                $cr_row->type = 'Create';
            } else {
                $id = $changes['id'] ?? null;
                $trn_so = is_numeric($id) ? SoHolder::where('id', $id)->first() : null;
                if (! $trn_so && ! $this->inDraft($draft_people, $id)) {
                    $this->refuse('Tidak ada karyawan dengan id '.$id);
                }
                $cr_row = new SoChangePeople();
                $cr_row->type = 'Delete';
            }
        }

        try {
            $this->db()->transaction(function () use (&$change_request, $cr_row, $changes, $input, $nik) {
                if (! isset($change_request)) {
                    $change_request = new SoChangeRequest();
                    $change_request->id_so = $input['id_so'];
                    $change_request->status = 'Open';
                    $change_request->created_by = $nik;
                }
                $change_request->updated_by = $nik;
                $change_request->save();
                $cr_row->id_trn_so_cr = $change_request->id;
                $cr_row->payload = json_encode($changes);
                $cr_row->created_at = Carbon::now();
                $cr_row->created_by = $nik;
                $cr_row->save();
            });
        } catch (Throwable $e) {
            report($e);
            $this->refuse('Terjadi kesalahan pada sistem');
        }

        return ['message' => 'Success change request', 'data' => ['id_cr' => $change_request->id]];
    }

    private function remapDraftId(array $change_request, string $type_cr, $draft_id, $new_id): array
    {
        $fields = $type_cr == 'so_detail' ? ['so_detail' => ['id', 'id_parent'], 'trn_people' => ['id_so_detail']] : ['trn_people' => ['id']];
        foreach ($change_request as $index => $change) {
            $payload = json_decode($change['payload']);
            foreach ($fields[$payload->type_cr] ?? [] as $field) {
                if (isset($payload->$field) && (string) $payload->$field === (string) $draft_id) {
                    $payload->$field = $new_id;
                }
            }
            $change_request[$index]['payload'] = json_encode($payload);
        }

        return $change_request;
    }

    /** a slot made and edited in the same draft is made once with its last values; a slot without a position is refused */
    private function mergeDraftSlotEdits(array $change_request): array
    {
        $created = [];
        foreach ($change_request as $i => $row) {
            $payload = json_decode($row['payload'], true) ?: [];
            if (($payload['type_cr'] ?? null) !== 'so_detail' || is_numeric($payload['id'] ?? null)) {
                continue;
            }
            if (($payload['type'] ?? null) === 'Create') {
                $created[(string) $payload['id']] = $i;
            } elseif (isset($created[(string) ($payload['id'] ?? '')])) {
                $c = $created[(string) $payload['id']];
                $first = json_decode($change_request[$c]['payload'], true);
                $change_request[$c]['payload'] = json_encode(array_merge($first, $payload, ['type' => 'Create', 'id' => $first['id']]));
                unset($change_request[$i]);
            }
        }
        foreach ($created as $c) {
            $payload = json_decode($change_request[$c]['payload'], true);
            if (empty($payload['id_trn_posisi'])) {
                $this->refuse('Posisi wajib dipilih untuk jabatan '.($payload['alias'] ?? 'baru').' sebelum Submit Draft');
            }
        }

        return array_values($change_request);
    }

    /** puts the draft into the structure and marks it Approved; runs inside a transaction */
    private function applyChangeRequest($trn_cr, string $nik): void
    {
        // the slots first, so the draft ids are replaced before the people are added
        $change_request = array_merge($trn_cr->cr_so_detail()->orderBy('id')->get()->toArray(), $trn_cr->cr_trn_people()->orderBy('id')->get()->toArray());
        $today = Carbon::now()->format('Y-m-d');
        $change_request = $this->mergeDraftSlotEdits($change_request);

        foreach (array_keys($change_request) as $idx) {
            $payload = json_decode($change_request[$idx]['payload']);
            $is_coordinated = (bool) ($payload->is_coordinated ?? false);
            if ($payload->type_cr == 'so_detail') {
                if ($payload->type == 'Create') {
                    $so_detail = new SoSlot();
                    $so_detail->id_so = $trn_cr->id_so;
                    $so_detail->created_by = $nik;
                } else {
                    $so_detail = SoSlot::where('id', $payload->id)->first();
                    if (! $so_detail) {
                        $this->refuse('SO dengan id '.$payload->id.' tidak ditemukan');
                    }
                }
                $so_detail->id_trn_posisi = $payload->id_trn_posisi;
                $so_detail->alias = $payload->alias ?? null;
                $so_detail->kode_group_tingkat_jabatan = $payload->kode_group_tingkat_jabatan;
                if (isset($payload->allow_request_ptk) || $payload->type == 'Create') {
                    $so_detail->allow_request_ptk = SoSlot::allowRequestPtk($payload);
                }
                $so_detail->id_so_detail = $payload->id_parent ?? null;
                $so_detail->budget = $payload->budget;
                $so_detail->layer = $payload->layer;
                $so_detail->horizontal = $payload->horizontal;
                $so_detail->updated_by = $nik;
                if ($payload->type == 'Create') {
                    $so_detail->start_date = $today;
                }
                $so_detail->save();

                $coordinated = SoCoordinated::where('id_so_detail_child', $so_detail->id)->whereNull('end_date')->first();
                if ($is_coordinated && ! isset($coordinated)) {
                    $coordinated = new SoCoordinated();
                    $coordinated->id_so_detail_parent = $so_detail->id_so_detail;
                    $coordinated->id_so_detail_child = $so_detail->id;
                    $coordinated->start_date = $today;
                    $coordinated->save();
                } elseif ($is_coordinated && $coordinated->id_so_detail_parent != $so_detail->id_so_detail) {
                    $coordinated->id_so_detail_parent = $so_detail->id_so_detail;
                    $coordinated->save();
                } elseif (! $is_coordinated && isset($coordinated)) {
                    $coordinated->end_date = $today;
                    $coordinated->save();
                }
                if ($payload->type == 'Create') {
                    $change_request = $this->remapDraftId($change_request, 'so_detail', $payload->id, $so_detail->id);
                }
            } elseif ($payload->type == 'Create') {
                $trn_people = new SoHolder();
                $trn_people->id_so_detail = $payload->id_so_detail;
                $trn_people->nik = $payload->nik;
                $trn_people->start_date = $today;
                $trn_people->created_by = $nik;
                $trn_people->updated_by = $nik;
                $trn_people->save();
                $change_request = $this->remapDraftId($change_request, 'trn_people', $payload->id, $trn_people->id);
            } else {
                $trn_people = SoHolder::where('id', $payload->id)->first();
                if (! $trn_people) {
                    $this->refuse('Tidak ada karyawan dengan id '.$payload->id);
                }
                $trn_people->end_date = $today;
                $trn_people->updated_by = $nik;
                $trn_people->save();
            }
        }
        $trn_cr->status = 'Approved';
        $trn_cr->approved_at = Carbon::now();
        $trn_cr->approved_by = $nik;
        $trn_cr->updated_by = $nik;
        $trn_cr->save();
    }

    /** POST submit_draft/{id}: puts the open draft of structure $id into the structure */
    public function submit_draft($id, string $nik): array
    {
        $trn_cr = SoChangeRequest::with(['cr_so_detail', 'cr_trn_people'])->where('id_so', $id)->where('status', 'Open')->latest()->first();
        if (! $trn_cr || count($trn_cr->cr_so_detail) + count($trn_cr->cr_trn_people) == 0) {
            $this->refuse('Tidak ada perubahan pada SO');
        }
        try {
            $this->db()->transaction(fn () => $this->applyChangeRequest($trn_cr, $nik));
        } catch (SoRefusal $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->refuse('Terjadi kesalahan ketika memasukkan change request');
        }

        return ['message' => 'Berhasil mengunggah draft'];
    }

    /** GET approval_list: the drafts waiting for this user (level group G and above) */
    public function approval_list(string $nik): array
    {
        $group = $this->slotCheck()->employee($nik)['group'] ?? null;
        if (! isset($group) || $group < 'G') {
            $this->refuse('Kode tingkat jabatan tidak sesuai');
        }
        $so = SoStructure::with('change_request.cr_trn_approval')->whereHas('change_request', function ($q) use ($nik) {
            $q->where('status', 'Verified')->whereHas('cr_trn_approval', fn ($a) => $a->where('nik', $nik));
        })->get()->map(function ($item) use ($nik) {
            $approvals = $item->change_request->cr_trn_approval;
            $level = $approvals->where('nik', $nik)->first();
            if (! $level) {
                return null;
            }
            // only what waits for this user: every lower level has approved
            $waiting = $approvals->where('level', '<', $level->level)->contains(fn ($below) => ! isset($below->approved_at));
            if (isset($level->approved_at) || $waiting) {
                return null;
            }

            return ['id' => $item->id, 'nama' => $item->nama, 'id_cr' => $item->change_request->id, 'status' => 'Waiting for approved'];
        })->reject(fn ($item) => $item === null)->values();

        return ['data' => $so];
    }

    public function approved_so($id, string $nik): array
    {
        $approval = SoChangeApproval::with('change_request.cr_trn_approval')->where('id_trn_so_cr', $id)->where('nik', $nik)->first();
        if (! $approval) {
            $this->refuse('Approval tidak valid');
        }
        if ($approval->change_request->status != 'Verified') {
            $this->refuse('SO tidak sedang menunggu persetujuan');
        }
        if (isset($approval->approved_at)) {
            $this->refuse('Request sudah disetujui');
        }
        if ($approval->change_request->cr_trn_approval->where('level', '<', $approval->level)->contains(fn ($below) => ! isset($below->approved_at))) {
            $this->refuse('Masih menunggu persetujuan level sebelumnya');
        }
        try {
            $this->db()->transaction(function () use ($approval, $id, $nik) {
                $approval->approved_at = Carbon::now();
                $approval->approved_by = $nik;
                $approval->updated_by = $nik;
                $approval->save();
                $cr = SoChangeRequest::with('cr_trn_approval')->where('id', $id)->where('status', 'Verified')->first();
                if ($cr && ! $cr->cr_trn_approval->contains(fn ($a) => ! isset($a->approved_at))) {
                    $this->applyChangeRequest($cr, $nik);
                }
            });
        } catch (SoRefusal $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->refuse('Terjadi kesalahan ketika menyetujui SO');
        }

        return ['message' => 'SO telah disetujui'];
    }

    public function rejected_so(array $input, $id, string $nik): array
    {
        if (! isset($input['reason']) || trim((string) $input['reason']) == '') {
            $this->refuse('Alasan penolakan wajib diisi');
        }
        $approval = SoChangeApproval::with('change_request')->where('id_trn_so_cr', $id)->where('nik', $nik)->first();
        if (! $approval) {
            $this->refuse('Approval tidak valid');
        }
        if ($approval->change_request->status != 'Verified') {
            $this->refuse('SO masih dalam tahap draft dan belum diajukan');
        }
        $cr = $approval->change_request;
        $cr->status = 'Rejected';
        $cr->rejected_by = $nik;
        $cr->rejected_at = Carbon::now();
        $cr->rejected_reason = mb_substr((string) $input['reason'], 0, 1000);
        $cr->updated_by = $nik;
        $cr->save();

        return ['message' => 'Draft SO has been rejected'];
    }

    public function create_people(array $input, string $nik): array
    {
        if (! isset($input['id_so_detail'], $input['nik']) || ! SoSlot::where('id', $input['id_so_detail'])->exists()) {
            $this->refuse('SO tidak dikenal dengan id '.($input['id_so_detail'] ?? ''));
        }
        if (! $this->slotCheck()->active((string) $input['nik'])) {
            $this->refuse('Karyawan '.$input['nik'].' tidak aktif atau tidak ditemukan di HRIS');
        }
        $people = new SoHolder();
        $people->id_so_detail = $input['id_so_detail'];
        $people->nik = (string) $input['nik'];
        $people->start_date = Carbon::now()->format('Y-m-d');
        $people->created_by = $nik;
        $people->updated_by = $nik;
        $people->save();

        return ['message' => 'Karyawan telah diperbaharui'];
    }

    public function remove_people(array $input, string $nik): array
    {
        $people = SoHolder::where('id', $input['id'] ?? null)->first();
        if (! $people) {
            $this->refuse('Karyawan tidak ditemukan');
        }
        $people->end_date = Carbon::now()->format('Y-m-d');
        $people->updated_by = $nik;
        $people->save();

        return ['message' => 'Karyawan telah dikeluarkan dari SO'];
    }

    public function so_history($id): array
    {
        return ['data' => SoChangeRequest::where('status', 'Approved')->where('id_so', $id)->pluck('approved_at')
            ->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'))->values()->all()];
    }

    /**
     * The org positions (master /trn_posisi, the id is the id a slot keeps) for the position picker of SO Setup: job title,
     * department and the level groups of the job level range of the job title (the user, 12-12-2026). text = part of the job title
     * name or code; aktif=1 = active only.
     */
    public function trn_posisi(array $input): array
    {
        $db = $this->db();
        $limit = max(1, min(50, (int) ($input['limit'] ?? 20)));
        $page = max(1, (int) ($input['page'] ?? 1));
        $q = $db->table('master_records')->where('collection', '/trn_posisi');
        if ((string) ($input['aktif'] ?? '') === '1') {
            $q->where('status', 'Active');
        }
        $text = trim((string) ($input['text'] ?? ''));
        if ($text !== '') {
            $codes = $db->table('master_records')->where('collection', '/posisi')
                ->where(fn ($w) => $w->where('name', 'like', '%'.$text.'%')->orWhere('record_key', 'like', '%'.$text.'%'))->limit(500)->pluck('record_key')->all();
            $q->whereIn($db->raw("JSON_UNQUOTE(JSON_EXTRACT(data, '$.kode_posisi'))"), $codes ?: ['']);
        }
        $total = (clone $q)->count();
        $rows = $q->orderBy('id')->forPage($page, $limit)->get(['id', 'data']);
        $data = $rows->map(fn ($r) => json_decode((string) $r->data, true) ?: []);
        $names = fn (string $c, array $keys) => $db->table('master_records')->where('collection', $c)->whereIn('record_key', array_values(array_unique(array_filter($keys))))->pluck('name', 'record_key');
        $titles = $names('/posisi', $data->pluck('kode_posisi')->all());
        $departments = $names('/department', $data->pluck('kode_department')->all());

        return ['data' => $rows->values()->map(function ($r, $i) use ($data, $titles, $departments) {
            $d = $data[$i];
            $job = (string) ($d['kode_posisi'] ?? '');
            $dept = (string) ($d['kode_department'] ?? '');

            return ['id' => $r->id, 'kode_posisi' => $job, 'nama_posisi' => $titles[$job] ?? null, 'kode_department' => $dept,
                'nama_department' => $departments[$dept] ?? null, 'level_groups' => $this->range()->jobTitleGroups($job)];
        })->all(), 'total' => $total, 'current_page' => $page];
    }

    public function so_jabatan(): array
    {
        return ['data' => SoSlot::with('jabatan.posisi')->where('kode_group_tingkat_jabatan', '>=', 'G')->get()
            ->sortBy([['kode_group_tingkat_jabatan', 'desc'], ['id', 'asc']])->values()
            ->map(fn ($item) => ['id_so_detail' => $item->id, 'nama_jabatan' => $this->nameOf($item),
                'kode_group_tingkat_jabatan' => $item->kode_group_tingkat_jabatan])];
    }
}
