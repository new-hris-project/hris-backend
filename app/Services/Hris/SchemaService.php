<?php

namespace App\Services\Hris;

use RuntimeException;

/** The lists and fields HRIS knows (resources/hris/schema.json). What is not in this file is refused. */
class SchemaService
{
    private ?array $schema = null;

    public function collection(string $name): ?array
    {
        return $this->all()['collections'][$name] ?? null;
    }

    /** @return string[] */
    public function collections(): array
    {
        return array_keys($this->all()['collections']);
    }

    /** @return array<string, array> */
    public function modules(): array
    {
        return $this->all()['modules'];
    }

    /** @return array<string, array> */
    public function transactions(): array
    {
        return $this->all()['transactions'];
    }

    public function transaction(string $type): ?array
    {
        return $this->all()['transactions'][$type] ?? null;
    }

    /** The format of an automatic number when the policy was never changed. */
    public function numbering(string $policy, string $setting): array
    {
        return $this->all()['policies'][$policy][$setting] ?? throw new RuntimeException("There is no number format for $policy.$setting.");
    }

    /** @return array<string, array{open:string[], edit:string[]}> */
    public function allMenus(): array
    {
        return $this->all()['menus'];
    }

    /** @return array{open:string[], edit:string[]} the menus that give access to a page */
    public function menus(string $page): array
    {
        return $this->all()['menus'][$page] ?? ['open' => [$page], 'edit' => [$page]];
    }

    private function all(): array
    {
        if ($this->schema === null) {
            $s = json_decode(file_get_contents(resource_path('hris/schema.json')) ?: throw new RuntimeException('The HRIS schema is missing.'), true, 64, JSON_THROW_ON_ERROR);
            // the masters a Job Profile Criteria can use are the HRIS masters themselves (the user, 15-12-2026), not a list in the file
            if (isset($s['collections'][JobProfile::CRITERIA]['fields']['master_list'])) {
                $s['collections'][JobProfile::CRITERIA]['fields']['master_list']['options'] = JobProfile::masters($s['collections']);
            }
            $this->schema = $s;
        }

        return $this->schema;
    }
}
