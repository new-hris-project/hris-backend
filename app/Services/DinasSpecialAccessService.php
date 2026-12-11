<?php

namespace App\Services;

use Illuminate\Database\Query\Builder as QueryBuilder;

use App\Models\Compat\BiodataModel;
use App\Models\GoldenTicketModel;
use App\Models\DinasSpecialAccessModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class DinasSpecialAccessService
{
    public function allowed_niks(string $requester_nik): array
    {
        if ($requester_nik === '') {
            return [];
        }
        $niks = array_values(array_unique(array_merge([$requester_nik], $this->explicit_niks($requester_nik), $this->superior_niks($requester_nik))));

        return array_values($this->active_niks($niks));
    }

    public function can_request_for(string $requester_nik, string $target_nik): bool
    {
        return $requester_nik !== '' && $target_nik !== '' && in_array($target_nik, $this->allowed_niks($requester_nik), true);
    }

    public function options_for(string $requester_nik, string $text = '', int $page = 1, int $limit = 50): LengthAwarePaginator
    {
        $query = BiodataModel::whereIn('nik', $this->allowed_niks($requester_nik));
        if ($text !== '') {
            $query->where(static fn (Builder $q): Builder => $q->where('nik', 'like', '%'.$text.'%')->orWhere('nama', 'like', '%'.$text.'%'));
        }
        $data = $query->orderBy('nama')->orderBy('nik')->paginate($limit, ['nik', 'nama'], 'page', $page);
        $tickets = GoldenTicketModel::where('active', 1)->where('for_dinas', 1)->whereIn('nik', $data->getCollection()->pluck('nik'))->pluck('nik')->all();
        $data->setCollection($data->getCollection()->map(static fn (BiodataModel $row): array => [
            'nik' => (string) $row->nik, 'nama' => $row->nama, 'is_golden_ticket' => in_array((string) $row->nik, $tickets, true),
        ]));

        return $data;
    }

    protected function explicit_niks(string $nik): array
    {
        return DinasSpecialAccessModel::where('requester_nik', $nik)->where('active', 1)->pluck('target_nik')->map(static fn (mixed $value): string => (string) $value)->all();
    }

    protected function superior_niks(string $nik): array
    {
        return config('dinas.include_superiors', false)
            ? app(DinasHierarchyService::class)->superior_niks($nik, Carbon::now(resolve('app_timezone'))->toDateString())
            : [];
    }

    protected function active_niks(array $niks): array
    {
        // full-api: the termination comes from HRIS (Compat\TrnTerminasiModel on the same hris connection)
        $active = BiodataModel::whereIn('nik', $niks)
            ->where(static fn (Builder $q): Builder => $q->whereNull('tanggal_resign')->orWhere('tanggal_resign', '0000-00-00'))
            ->whereDoesntHave('trn_terminasi', static fn (Builder $q): Builder => $q->whereNotNull('approved_at'))->pluck('nik')->map(static fn (mixed $value): string => (string) $value)->all();

        return array_values(array_intersect($niks, $active));
    }
}
