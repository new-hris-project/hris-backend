<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AttachmentStore;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\PdcChange;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/**
 * Files of an employee or a transaction. The content is checked (not the name), encrypted, and kept outside the web
 * folder under a random name. The rights are those of the employee or the transaction.
 */
class AttachmentController extends HrisController
{
    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private AttachmentStore $files, private SalaryVault $vault, private SensitiveData $sensitive)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request)
    {
        $v = $request->validate(['owner_type' => ['required', 'in:employee,transaction'], 'owner_id' => ['required', 'integer', 'min:1']]);
        $this->owner($request, $v['owner_type'], (int) $v['owner_id']);

        return $this->ok($this->db()->table('attachments')->where('owner_type', $v['owner_type'])->where('owner_id', $v['owner_id'])->where('is_active', true)->orderBy('id')
            ->get()->map(fn ($a) => $this->view($a)));
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'owner_type' => ['required', 'in:employee,transaction'],
            'owner_id' => ['required', 'integer', 'min:1'],
            'category' => ['nullable', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:200'],
            'content' => ['required', 'string'],
        ]);
        $employee = $this->owner($request, $v['owner_type'], (int) $v['owner_id'], 'Edit');
        [$content, $type] = $this->files->checked($v['content']);
        $me = $this->user($request);
        $key = null;
        try {
            return $this->ok($this->atomic(function () use ($v, $employee, $type, $content, $me, &$key) {
                $a = $this->files->save($v['owner_type'], (int) $v['owner_id'], $employee, $v['category'] ?? null, $v['name'], $content, $type, $me->id);
                $key = $a->storage_key;
                $this->log($me, 'Add', $v['owner_type'], (int) $v['owner_id'], $a->id);

                return $this->view($a);
            }), 201);
        } catch (\Throwable $e) {
            if ($key !== null) {
                AttachmentStore::forget($key);
            }
            throw $e;
        }
    }

    /** The content as base64. Opening a file is written in the audit. */
    public function show(Request $request, string $id)
    {
        $a = $this->find((int) $id);
        // the proof of a profile change from ESS is also opened by who decides the request, without Personal Data Center (16-12-2026)
        $this->owner($request, $a->owner_type, (int) $a->owner_id, null, $a->category === AttachmentStore::PDC ? [PdcChange::MENU] : []);
        $me = $this->user($request);
        $content = base64_decode((string) $this->sensitive->open('attachment:'.$a->storage_key, AttachmentStore::disk()->get($a->storage_key)), true);
        if ($content === false || ! hash_equals($a->content_hash, hash_hmac('sha256', $content, 'attachment|'.config('hris.hash_key')))) {
            throw new HrisStop(500, 'DAMAGED', 'This file was changed or is damaged.');
        }
        $this->atomic(fn () => $this->log($me, 'Open', $a->owner_type, (int) $a->owner_id, $a->id));

        return $this->ok($this->view($a) + ['content' => base64_encode($content)]);
    }

    /** The file is hidden and stays stored. */
    public function remove(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $a = $this->find((int) $id);
        $this->owner($request, $a->owner_type, (int) $a->owner_id, 'Edit');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($a, $v, $me) {
            $this->saveVersion('attachments', $a->id, $v['version'], ['is_active' => false], $me);
            $this->log($me, 'Delete', $a->owner_type, (int) $a->owner_id, $a->id);

            return ['id' => $a->id];
        }));
    }

    private function find(int $id): object
    {
        return $this->db()->table('attachments')->where('id', $id)->where('is_active', true)->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This file is not found.');
    }

    /** Checks the menu, the button and the data scope. @return ?int the employee */
    private function owner(Request $request, string $type, int $id, ?string $button = null, array $also = []): ?int
    {
        $missing = new HrisStop(404, 'NOT_FOUND', 'The record of this file is not found.');
        $side = $button === null ? 'open' : 'edit';
        if ($type === 'employee') {
            $menu = config('hris_employee.menu');
            $this->allow($request, $menu, array_merge($this->schema->menus($menu)[$side], $also), $button);

            return $this->scope->employees($this->user($request))->where('employees.id', $id)->exists() ? $id : throw $missing;
        }
        $name = $this->db()->table('transactions')->where('id', $id)->value('type') ?? throw $missing;
        $menus = $this->schema->transaction($name)['menus'] ?? $this->schema->menus($name);
        $this->allow($request, $name, $menus[$side], $button);
        $t = $this->scope->transactions($this->user($request))->where('transactions.id', $id)->first(['transactions.employee_id']) ?? throw $missing;

        return $t->employee_id;
    }

    private function view(object $a): array
    {
        return ['id' => $a->id, 'version' => $a->version, 'category' => $a->category, 'name' => $this->vault->open(SalaryVault::purpose('attachments.file_name', $a->storage_key), $a->file_name_encrypted),
            'mime_type' => $a->mime_type, 'size' => $a->size, 'created_at' => $a->created_at];
    }

    private function log(object $me, string $action, string $type, int $owner, int $file): void
    {
        $this->audit->add(['action' => $action, 'route' => $type === 'employee' ? config('hris_employee.menu') : $this->db()->table('transactions')->where('id', $owner)->value('type'),
            'record' => "File #$file", 'detail' => "$type #$owner"], $me);
    }
}
