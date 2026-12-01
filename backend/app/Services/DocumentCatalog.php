<?php

namespace App\Services;

final class DocumentCatalog
{
    public function types(): array
    {
        return config('erp.types');
    }

    public function definition(string $type): array
    {
        $definition = $this->types()[$type] ?? null;
        abort_if($definition === null, 404, 'Unknown document type.');

        return $definition;
    }

    public function workspace(): array
    {
        $profiles = config('erp.profiles');
        $profile = config('erp.profile');
        if (! isset($profiles[$profile])) {
            $profile = 'all';
        }

        return [
            'name' => config('erp.workspace_name'),
            'profile' => ['id' => $profile] + $profiles[$profile],
        ];
    }
}
