<?php

namespace App\Services;

use App\Models\Compat\BiodataModel;
use App\Models\GoldenTicketModel;
use App\Models\DinasSpecialAccessModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DinasConfigurationService
{
    /** Request types a golden ticket covers, with the value a new ticket gets when the request omits the flag. */
    private const TICKET_FLAGS = ['for_dinas' => true, 'for_leave' => false, 'for_medical' => false];

    protected function model_class(string $resource): string
    {
        return match ($resource) {
            'special_access' => DinasSpecialAccessModel::class,
            'golden_ticket' => GoldenTicketModel::class,
            default => throw new InvalidArgumentException('Unknown dinas configuration'),
        };
    }

    protected function query(string $resource): Builder
    {
        return ($this->model_class($resource))::query();
    }

    public function listing(string $resource, array $filters): LengthAwarePaginator
    {
        $class = $this->model_class($resource);
        $input = Validator::make($filters, [
            'page' => 'sometimes|integer|min:1', 'limit' => 'sometimes|integer|min:1|max:100',
            'active' => 'sometimes|boolean', 'text' => 'sometimes|nullable|string|max:100',
            'requester_nik' => 'sometimes|string|max:10', 'target_nik' => 'sometimes|string|max:10',
        ])->validate();
        $query = $class::query();
        if (array_key_exists('active', $input)) {
            $query->where('active', $input['active']);
        }
        $columns = $resource === 'special_access' ? ['requester_nik', 'target_nik'] : ['nik'];
        foreach ($columns as $column) {
            if (isset($input[$column])) {
                $query->where($column, $input[$column]);
            }
        }
        if (! empty($input['text'])) {
            $query->where(function (Builder $query) use ($columns, $input): void {
                foreach ($columns as $column) {
                    $query->orWhere($column, 'like', '%'.$input['text'].'%');
                }
            });
        }

        return $query->orderBy('id')->paginate((int) ($input['limit'] ?? 50), ['*'], 'page', (int) ($input['page'] ?? 1));
    }

    public function find(string $resource, int $id): Model
    {
        return $this->query($resource)->find($id) ?? throw new HttpException(404, 'Dinas configuration not found');
    }

    public function create(string $resource, array $input, string $actor): Model
    {
        $values = $this->validated($resource, $input, false);
        if ($resource === 'golden_ticket') {
            $values += self::TICKET_FLAGS;
            $this->require_a_request_type(array_intersect_key($values, self::TICKET_FLAGS));
        }
        $class = $this->model_class($resource);

        return $this->write(function () use ($class, $values, $actor): Model {
            $row = new $class();
            $row->fill($values + ['active' => true]);
            $row->created_by = $actor;
            $row->updated_by = $actor;
            $row->save();

            return $row;
        }, $class);
    }

    public function update(string $resource, int $id, array $input, string $actor): Model
    {
        $values = $this->validated($resource, $input, true);
        $class = $this->model_class($resource);

        return $this->write(function () use ($resource, $id, $values, $actor): Model {
            $row = $this->query($resource)->lockForUpdate()->find($id) ?? throw new HttpException(404, 'Dinas configuration not found');
            $row->fill($values);
            if ($resource === 'special_access' && $row->requester_nik === $row->target_nik) {
                throw ValidationException::withMessages(['target_nik' => ['Self access is already available']]);
            }
            if ($resource === 'golden_ticket') {
                $this->require_a_request_type($row->only(array_keys(self::TICKET_FLAGS)));
            }
            $row->updated_by = $actor;
            $row->save();

            return $row;
        }, $class);
    }

    public function deactivate(string $resource, int $id, string $actor): void
    {
        $this->update($resource, $id, ['active' => false], $actor);
    }

    protected function employee_exists(string $nik): bool
    {
        return BiodataModel::where('nik', $nik)->exists();
    }

    private function validated(string $resource, array $input, bool $updating): array
    {
        $this->model_class($resource);
        $niks = $resource === 'special_access' ? ['requester_nik', 'target_nik'] : ['nik'];
        $rules = ['active' => 'sometimes|boolean'];
        if ($resource === 'golden_ticket') {
            foreach (array_keys(self::TICKET_FLAGS) as $flag) {
                $rules[$flag] = 'sometimes|boolean';
            }
        }
        foreach ($niks as $field) {
            $rules[$field] = ($updating ? 'sometimes|' : '').'required|string|max:10';
        }
        $values = Validator::make($input, $rules)->validate();
        foreach ($niks as $field) {
            if (isset($values[$field])) {
                $values[$field] = trim($values[$field]);
            }
        }
        if ($resource === 'special_access' && isset($values['requester_nik'], $values['target_nik']) && $values['requester_nik'] === $values['target_nik']) {
            throw ValidationException::withMessages(['target_nik' => ['Self access is already available']]);
        }
        foreach ($niks as $field) {
            if (isset($values[$field])) {
                if ($values[$field] === '' || ! $this->employee_exists($values[$field])) {
                    throw ValidationException::withMessages([$field => ['Employee not found']]);
                }
            }
        }

        return $values;
    }

    /** A ticket with every request type off would cover nothing, so it is refused. */
    private function require_a_request_type(array $flags): void
    {
        if (array_filter(array_map('boolval', $flags)) === []) {
            throw ValidationException::withMessages(['for_dinas' => ['Choose at least one request type']]);
        }
    }

    private function write(callable $work, string $class): Model
    {
        try {
            return (new $class())->getConnection()->transaction($work);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new HttpException(409, 'Dinas configuration already exists; update the existing row', $e);
            }
            throw $e;
        }
    }
}
